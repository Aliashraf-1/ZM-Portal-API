<?php
namespace App\Http\Controllers\Api;

use App\Exceptions\AiGenerationException;
use App\Http\Controllers\Controller;
use App\Models\TrainingResource;
use App\Services\AiAssessmentProvider;
use App\Services\AiAssessmentSettings;
use App\Services\VideoAnalysisService;
use App\Services\GeminiVideoAnalysisService;
use App\Services\TrainingGenerationSource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class VideoAnalysisController extends Controller
{
    public function __construct(private VideoAnalysisService $service){}
    private function resource(int $id): TrainingResource
    {
        abort_unless($this->service->ready(),503,'Video analysis storage is not prepared. Run its additive migration after a verified backup.');
        return TrainingResource::where('type','video')->findOrFail($id);
    }
    private function query(TrainingResource $resource,array $media)
    {
        return DB::table(VideoAnalysisService::TABLE)->where('resource_id',$resource->id)->where('fingerprint',$media['fingerprint']);
    }
    private function result($row): array
    {
        // The analysis column temporarily holds a private remote file receipt.
        // Never expose provider file identifiers or session URLs to the browser.
        $complete=$row->status==='complete';
        return ['id'=>$row->id,'status'=>$row->status,'stage'=>$row->stage,'duration_seconds'=>(int)$row->duration_seconds,'processed_seconds'=>(int)$row->offset_seconds,'calls'=>(int)$row->calls,'language'=>$row->language,'method'=>$row->method,'message'=>$row->message,'transcript'=>$complete?$row->transcript:null,'visual_notes'=>$complete?$row->visual_notes:null,'analysis'=>$complete&&$row->analysis?json_decode($row->analysis,true):null,'retry_after_ms'=>$row->stage==='gemini_wait'?8000:1000];
    }
    private function failure(AiGenerationException $e)
    {
        return response()->json(['message'=>$e->getMessage(),'code'=>$e->errorCode],$e->status);
    }
    public function show(int $resourceId, TrainingGenerationSource $reader)
    {
        $resource=TrainingResource::where('type','video')->findOrFail($resourceId);
        $saved=$reader->savedVideoSource($resource);
        $readiness=['source_ready'=>$saved!==null,'source_kind'=>$saved['kind']??null];
        // An attached, valid transcript can be used even for older resources
        // without local media or on an installation awaiting the analysis table.
        if (!$this->service->ready()) {
            abort_unless($saved,503,'Video analysis storage is not prepared. Apply the existing additive video-analysis migration after a verified backup.');
            return response()->json(['job'=>null]+$readiness)->header('Cache-Control','private, no-store');
        }
        try{$media=$this->service->media($resource);}catch(AiGenerationException $e){
            if(!$saved)return $this->failure($e);
            return response()->json(['job'=>null]+$readiness)->header('Cache-Control','private, no-store');
        }
        $row=$this->query($resource,$media)->first();
        return response()->json(['job'=>$row?$this->result($row):null]+$readiness)->header('Cache-Control','private, no-store');
    }
    public function start(Request $request,int $resourceId)
    {
        $request->validate(['consent'=>'accepted']+($this->service->usesNativeGemini()?['native_video_consent'=>['accepted']]:[]),['native_video_consent.accepted'=>'Approve sending the complete selected video to Gemini using the updated analysis interface.']);
        $resource=$this->resource($resourceId);
        try{$media=$this->service->media($resource);}catch(AiGenerationException $e){return $this->failure($e);}
        $native=$this->service->usesNativeGemini();
        DB::table(VideoAnalysisService::TABLE)->insertOrIgnore(['resource_id'=>$resource->id,'fingerprint'=>$media['fingerprint'],'status'=>'ready','stage'=>$native?'gemini_upload':'inspect','method'=>$native?'gemini_native_video':null,'created_at'=>now(),'updated_at'=>now()]);
        return response()->json(['job'=>$this->result($this->query($resource,$media)->first())]);
    }
    public function step(Request $request,int $resourceId,AiAssessmentProvider $provider)
    {
        $resource=$this->resource($resourceId);
        try{$media=$this->service->media($resource);}catch(AiGenerationException $e){return $this->failure($e);}
        $lease=(string)Str::uuid();$reserved=false;
        $row=DB::transaction(function()use($resource,$media,$lease,$request,&$reserved){
            $query=$this->query($resource,$media);
            $row=$query->lockForUpdate()->first();
            abort_unless($row,404,'Start video analysis first.');
            if($row->status==='complete'||($row->lease_until&&strtotime($row->lease_until)>time()))return $row;
            if($row->stage==='gemini_wait'){
                $receipt=json_decode($row->analysis??'{}',true);
                if((int)($receipt['poll_after']??0)>time())return $row;
            }
            $cost=in_array($row->stage,['inspect','gemini_wait'],true)?0:1;
            if($cost){
                $cap=max(1,min(180,(int)config('services.video_analysis.max_calls',80)));
                abort_if($row->calls>=$cap,422,'Video analysis call limit reached. Saved work is preserved.');
                $key='zd-video-analysis:'.$request->user()->id.':'.now()->toDateString();
                $daily=max(1,min(200,(int)config('services.video_analysis.daily_calls',80)));
                abort_if(RateLimiter::tooManyAttempts($key,$daily),429,'Daily video analysis call limit reached.');
                RateLimiter::hit($key,86400);
            }
            $query->update(['status'=>'running','lease'=>$lease,'lease_until'=>now()->addSeconds(240),'calls'=>$row->calls+$cost,'message'=>null,'updated_at'=>now()]);
            $reserved=true;
            return $this->query($resource,$media)->first();
        });
        if(!$reserved)return response()->json(['job'=>$this->result($row)]);
        try{
            $patch=[];
            if(str_starts_with($row->stage,'gemini_')){
                if(!$this->service->usesNativeGemini())throw new AiGenerationException('Configure the Gemini video provider before resuming this job.',503,'video_provider');
                $patch=app(GeminiVideoAnalysisService::class)->advance($row,$media['path'],$provider,$this->service);
            }
            elseif($row->stage==='inspect')$patch=$this->service->inspect($resource,$media['path']);
            elseif($row->stage==='transcribe'){
                $segment=$this->service->transcribe($media['path'],(int)$row->offset_seconds,(int)$row->duration_seconds);
                $transcript=trim(($row->transcript??'')."\n".$segment['text']);
                if(mb_strlen($transcript)>AiAssessmentSettings::limits()['sourceCharacters'])throw new AiGenerationException('Transcript exceeds the source-text budget. Saved segments are preserved.',422,'video_source_limit');
                $patch=['transcript'=>$transcript,'visual_notes'=>mb_substr(trim(($row->visual_notes??'')."\n".$segment['visual']),0,20000),'language'=>$segment['language'],'offset_seconds'=>$segment['next'],'stage'=>$segment['next']>=$row->duration_seconds?'analyze':'transcribe'];
            }else{
                $analysis=$this->service->analyze((string)$row->transcript,(string)$row->visual_notes,$provider);
                $patch=['analysis'=>json_encode($analysis,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),'language'=>$analysis['language'],'stage'=>'complete'];
            }
            if(isset($patch['transcript'])&&mb_strlen($patch['transcript'])>AiAssessmentSettings::limits()['sourceCharacters'])throw new AiGenerationException('Transcript exceeds the configured source-text budget.',422,'video_source_limit');
            $current=$this->service->media($resource->fresh());
            if($current['fingerprint']!==$media['fingerprint'])throw new AiGenerationException('Video changed during processing. Start a new analysis for the current file.',409,'video_changed');
            $saved=$this->query($resource,$media)->where('lease',$lease)->update($patch+['status'=>($patch['stage']??'')==='complete'?'complete':'ready','lease'=>null,'lease_until'=>null,'message'=>null,'updated_at'=>now()]);
            // Cleanup only the remote Gemini copy belonging to this job, after
            // the final analysis has been saved. Local training files are untouched.
            if($saved&&$row->stage==='gemini_analyze'&&($patch['stage']??null)==='complete'){
                app(GeminiVideoAnalysisService::class)->cleanup($row);
            }
            return response()->json(['job'=>$this->result($this->query($resource,$media)->first())]);
        }catch(\Throwable $e){
            if (app()->runningUnitTests() && !($e instanceof AiGenerationException)) throw $e;
            if (!($e instanceof AiGenerationException)) \Illuminate\Support\Facades\Log::warning('Video analysis step failed', ['exception_class'=>get_class($e),'resource_id'=>$resourceId,'stage'=>$row->stage]);
            $error=$e instanceof AiGenerationException?$e:new AiGenerationException('Video analysis could not finish this step. Previously committed segments are preserved.',503,'video_analysis');
            $this->query($resource,$media)->where('lease',$lease)->update(['status'=>'paused','lease'=>null,'lease_until'=>null,'message'=>mb_substr($error->getMessage(),0,500),'updated_at'=>now()]);
            return response()->json(['message'=>$error->getMessage(),'code'=>$error->errorCode,'job'=>$this->result($this->query($resource,$media)->first())],$error->status);
        }
    }
}
