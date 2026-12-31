<?php
namespace App\Http\Controllers\Api;

use App\Exceptions\AiGenerationException;
use App\Http\Controllers\Controller;
use App\Models\TrainingTest;
use App\Services\AiAssessmentProvider;
use App\Services\AssessmentTranslationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AssessmentTranslationController extends Controller
{
    public function __construct(private AssessmentTranslationService $service){}
    private function test(int $id):TrainingTest
    {
        abort_unless($this->service->ready(),503,'Translation storage is not prepared. Apply its additive migration after a verified backup.');
        $test=TrainingTest::with('questions')->findOrFail($id);
        abort_if($test->questions->isEmpty(),422,'Save at least one question first.');
        return $test;
    }
    private function response(TrainingTest $test,string $language,string $fingerprint,$row)
    {
        $payload=$this->service->payload($row);
        return response()->json(['translation'=>['language'=>$language,'fingerprint'=>$fingerprint,'status'=>$row->status??'ready','revision'=>(int)($row->revision??0),'calls'=>(int)($row->calls??0),'translated'=>count($payload['questions']),'total'=>$test->questions->count(),'payload'=>$payload],'source'=>['title'=>$test->title,'description'=>$test->description,'questions'=>$test->questions->map(fn($q)=>$this->service->questionSource($q))->values()]])->header('Cache-Control','private, no-store');
    }
    public function show(int $testId,string $language)
    {
        $test=$this->test($testId);$fingerprint=$this->service->fingerprint($test);
        return $this->response($test,$language,$fingerprint,$this->service->query($test,$language,$fingerprint)->first());
    }
    public function step(Request $request,int $testId,string $language,AiAssessmentProvider $provider)
    {
        $request->validate(['consent'=>'accepted']);
        $test=$this->test($testId);$fingerprint=$this->service->fingerprint($test);$lease=(string)Str::uuid();$reserved=false;
        $row=DB::transaction(function()use($test,$language,$fingerprint,$lease,$request,&$reserved){
            DB::table(AssessmentTranslationService::TABLE)->insertOrIgnore(['test_id'=>$test->id,'language'=>$language,'fingerprint'=>$fingerprint,'status'=>'ready','created_at'=>now(),'updated_at'=>now()]);
            $query=$this->service->query($test,$language,$fingerprint);
            $row=$query->lockForUpdate()->first();
            if(in_array($row->status,['complete','approved'],true)||($row->lease_until&&strtotime($row->lease_until)>time()))return $row;
            abort_if($row->calls>=max(10,(int)ceil($test->questions->count()/4)*3),422,'Translation retry limit reached. Saved work is preserved.');
            $key='zd-translation:'.$request->user()->id.':'.now()->toDateString();
            abort_if(RateLimiter::tooManyAttempts($key,100),429,'Daily translation call limit reached.');
            RateLimiter::hit($key,86400);
            $query->update(['status'=>'running','calls'=>$row->calls+1,'lease'=>$lease,'lease_until'=>now()->addSeconds(150),'updated_at'=>now()]);
            $reserved=true;
            return $this->service->query($test,$language,$fingerprint)->first();
        });
        if(!$reserved)return $this->response($test,$language,$fingerprint,$row);
        try{
            $next=$this->service->generate($test,$language,$this->service->payload($row),$provider);
            $current=TrainingTest::with('questions')->findOrFail($test->id);
            if($this->service->fingerprint($current)!==$fingerprint)throw new AiGenerationException('The original assessment changed. Open its current translation draft.',409,'translation_changed');
            $this->service->query($test,$language,$fingerprint)->where('lease',$lease)->update(['payload'=>json_encode($next,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),'revision'=>$row->revision+1,'status'=>count($next['questions'])===$test->questions->count()?'complete':'ready','lease'=>null,'lease_until'=>null,'updated_at'=>now()]);
            return $this->response($test,$language,$fingerprint,$this->service->query($test,$language,$fingerprint)->first());
        }catch(\Throwable $e){
            $this->service->query($test,$language,$fingerprint)->where('lease',$lease)->update(['status'=>'paused','lease'=>null,'lease_until'=>null,'updated_at'=>now()]);
            if(app()->runningUnitTests()&&!($e instanceof AiGenerationException))throw $e;
            return response()->json(['message'=>$e instanceof AiGenerationException?$e->getMessage():'Translation interrupted. Previously saved batches are preserved.'], $e instanceof AiGenerationException?$e->status:503);
        }
    }
    public function save(Request $request,int $testId,string $language)
    {
        $data=$request->validate(['fingerprint'=>'required|string|size:64','revision'=>'required|integer|min:0','payload'=>'required|array']);
        return DB::transaction(function()use($testId,$language,$data){
            $test=TrainingTest::whereKey($testId)->lockForUpdate()->with('questions')->firstOrFail();
            abort_unless($this->service->ready(),503,'Translation storage is not prepared.');
            $fingerprint=$this->service->fingerprint($test);
            abort_unless(hash_equals($fingerprint,$data['fingerprint']),409,'The original assessment changed. Reload the translation.');
            $query=$this->service->query($test,$language,$fingerprint);
            $row=$query->lockForUpdate()->first();
            abort_unless($row&&$row->status==='complete'&&(int)$row->revision===(int)$data['revision'],409,'Load the complete, current, unapproved translation draft first.');
            $payload=$this->service->validatePayload($test,$data['payload']);
            $query->update(['payload'=>json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),'revision'=>$row->revision+1,'updated_at'=>now()]);
            return $this->response($test,$language,$fingerprint,$this->service->query($test,$language,$fingerprint)->first());
        });
    }
    public function approve(Request $request,int $testId,string $language)
    {
        $data=$request->validate(['fingerprint'=>'required|string|size:64','revision'=>'required|integer|min:0','reviewed'=>'accepted']);
        return DB::transaction(function()use($request,$testId,$language,$data){
            abort_unless($this->service->ready(),503,'Translation storage is not prepared.');
            $test=TrainingTest::whereKey($testId)->lockForUpdate()->with('questions')->firstOrFail();
            $fingerprint=$this->service->fingerprint($test);
            abort_unless(hash_equals($fingerprint,$data['fingerprint']),409,'The original assessment changed. Reload the translation.');
            $query=$this->service->query($test,$language,$fingerprint);$row=$query->lockForUpdate()->first();
            abort_unless($row&&in_array($row->status,['complete','approved'],true)&&(int)$row->revision===(int)$data['revision'],409,'Save the current complete translation and review it first.');
            if($row->status!=='approved'){
                $this->service->validatePayload($test,$this->service->payload($row));
                $query->update(['status'=>'approved','approved_by'=>$request->user()->id,'approved_at'=>now(),'updated_at'=>now()]);
            }
            return $this->response($test,$language,$fingerprint,$this->service->query($test,$language,$fingerprint)->first());
        });
    }
}
