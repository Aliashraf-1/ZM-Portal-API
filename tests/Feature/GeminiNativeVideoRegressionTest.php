<?php
namespace Tests\Feature;

use App\Models\TrainingCourse;
use App\Models\User;
use App\Services\AiAssessmentProvider;
use App\Services\TrainingGenerationSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GeminiNativeVideoRegressionTest extends TestCase
{
    use RefreshDatabase;
    private const BASE='https://generativelanguage.googleapis.com';
    private function fixture(): array
    {
        config(['services.video_analysis.provider'=>'auto','services.video_analysis.key'=>null,'services.video_analysis.model'=>null,
            'services.video_analysis.ffmpeg'=>'/nonexistent/ffmpeg','services.video_analysis.ffprobe'=>'/nonexistent/ffprobe',
            'services.openai.url'=>self::BASE.'/v1beta/openai/','services.openai.key'=>'test-only-key','services.openai.model'=>'gemini-2.5-flash']);
        Storage::fake('public');
        Storage::disk('public')->put('training/lesson.mp4','small original test fixture');
        $module=TrainingCourse::create(['slug'=>'native-video','title'=>'Lesson','estimated_minutes'=>0,'is_active'=>true]);
        $video=$module->allResources()->create(['type'=>'video','title'=>'Lesson','file_path'=>'training/lesson.mp4','source'=>'upload']);
        $admin=User::create(['name'=>'Admin','email'=>'native-admin@example.test','password'=>'test','role'=>'admin']);
        Sanctum::actingAs($admin);
        return [$module,$video,'/api/admin/training-resources/'.$video->id.'/video-analysis'];
    }
    private function file(string $state): array
    {
        return ['name'=>'files/lesson-123','uri'=>self::BASE.'/v1beta/files/lesson-123','mimeType'=>'video/mp4',
            'sizeBytes'=>(string)strlen('small original test fixture'),'state'=>$state,'videoMetadata'=>['videoDuration'=>'12s'],'expirationTime'=>now()->addDay()->toIso8601String()];
    }
    public function test_native_pipeline_works_without_local_tools_and_preserves_original():void
    {
        [$module,$video,$url]=$this->fixture();$before=$video->fresh()->getRawOriginal();
        $provider=\Mockery::mock(AiAssessmentProvider::class);
        $provider->shouldReceive('complete')->once()->andReturn(['data'=>['topic'=>'Verification','summary'=>'Verify documents and retain evidence.','objectives'=>['Identify ownership documents'],'language'=>'English']]);
        $this->app->instance(AiAssessmentProvider::class,$provider);
        $upload=self::BASE.'/upload/v1beta/files?upload_id=test-session';
        Http::preventStrayRequests();
        Http::fake(function($request)use($upload){
            $url=$request->url();
            if($url===self::BASE.'/upload/v1beta/files'){
                $this->assertTrue($request->hasHeader('x-goog-api-key','test-only-key'));
                $this->assertTrue($request->hasHeader('X-Goog-Upload-Command','start'));
                return Http::response('',200,['X-Goog-Upload-URL'=>$upload]);
            }
            if($url===$upload){
                $this->assertTrue($request->hasHeader('X-Goog-Upload-Command','upload, finalize'));
                $this->assertFalse($request->hasHeader('x-goog-api-key'));
                $this->assertSame('small original test fixture',$request->body());
                return Http::response(['file'=>$this->file('PROCESSING')]);
            }
            if($url===self::BASE.'/v1beta/files/lesson-123'){
                if($request->method()==='DELETE')return Http::response([],200);
                return Http::response($this->file('ACTIVE'));
            }
            if($url===self::BASE.'/v1beta/models/gemini-2.5-flash:generateContent'){
                $this->assertSame(['language','speech','visual'],$request['generationConfig']['responseJsonSchema']['required']);
                $this->assertSame('application/json',$request['generationConfig']['responseMimeType']);
                $this->assertSame('0s',$request['contents'][0]['parts'][0]['videoMetadata']['startOffset']);
                $this->assertSame('12s',$request['contents'][0]['parts'][0]['videoMetadata']['endOffset']);
                $this->assertSame(self::BASE.'/v1beta/files/lesson-123',$request['contents'][0]['parts'][0]['fileData']['fileUri']);
                return Http::response(['candidates'=>[['finishReason'=>'STOP','content'=>['parts'=>[['text'=>json_encode([
                    'language'=>'English','speech'=>[['start'=>0,'text'=>'Verify legal ownership before accepting payment. Keep accurate written records.']],
                    'visual'=>[['start'=>5,'text'=>'A slide lists ownership documents and identity verification.']],
                ])]]]]]]);
            }
            $this->fail('Unexpected Gemini request');
        });
        $this->postJson($url,[])->assertUnprocessable();
        $this->postJson($url,['consent'=>true])->assertUnprocessable()->assertJsonValidationErrors('native_video_consent');
        $id=$this->postJson($url,['consent'=>true,'native_video_consent'=>true])->assertOk()->assertJsonPath('job.stage','gemini_upload')->json('job.id');
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('job.stage','gemini_wait')->assertJsonPath('job.analysis',null);
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('job.stage','gemini_wait');
        Http::assertSentCount(2);
        $row=DB::table('training_video_analyses')->find($id);$receipt=json_decode($row->analysis,true);$receipt['poll_after']=0;
        DB::table('training_video_analyses')->where('id',$id)->update(['analysis'=>json_encode($receipt)]);
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('job.stage','gemini_extract');
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('job.stage','gemini_analyze')->assertJsonPath('job.processed_seconds',12);
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('job.status','complete')->assertJsonPath('job.analysis.native_video',true)->assertJsonPath('job.analysis.topic','Verification');
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('job.status','complete');
        Http::assertSentCount(5);
        $sources=app(TrainingGenerationSource::class)->collect($module,[$video->id],[],null,true);
        $this->assertStringContainsString('Verify legal ownership',$sources[0]['text']);
        $this->assertStringContainsString('AI-observed visual evidence',$sources[0]['text']);
        $this->assertSame('Verification',$sources[0]['analysis']['topic']);
        $this->assertSame($before,$video->fresh()->getRawOriginal());
        $this->assertSame('small original test fixture',Storage::disk('public')->get('training/lesson.mp4'));
    }

    private function extractionJob(string $url,int $duration=481,int $offset=0):int
    {
        $id=$this->postJson($url,['consent'=>true,'native_video_consent'=>true])->assertOk()->json('job.id');
        DB::table('training_video_analyses')->where('id',$id)->update([
            'stage'=>'gemini_extract','status'=>'paused','offset_seconds'=>$offset,'duration_seconds'=>$duration,'calls'=>4,
            'transcript'=>$offset?'Previously saved evidence remains unchanged.':null,
            'analysis'=>json_encode(['name'=>'files/lesson-123','uri'=>self::BASE.'/v1beta/files/lesson-123','mime'=>'video/mp4','expires'=>time()+3600])
        ]);
        return $id;
    }

    private function evidenceReply(string $text,string $reason='STOP'):array
    {
        return ['candidates'=>[['finishReason'=>$reason,'content'=>['parts'=>[
            ['thought'=>true,'text'=>'This is not the final output.'],['text'=>$text]
        ]]]]];
    }

    public function test_existing_paused_481_second_video_recovers_without_reupload_or_losing_saved_progress():void
    {
        [,,$url]=$this->fixture();
        config(['services.video_analysis.native_clip_seconds'=>120]);
        $id=$this->extractionJob($url,481,120);
        Http::preventStrayRequests();
        $calls=0;
        Http::fake([self::BASE.'/v1beta/models/gemini-2.5-flash:generateContent'=>function($request)use(&$calls){
            $calls++;
            $part=$request['contents'][0]['parts'][0];
            $this->assertSame('120s',$part['videoMetadata']['startOffset']);
            $this->assertSame($calls===1?'240s':'180s',$part['videoMetadata']['endOffset']);
            $this->assertSame(['language','speech','visual'],$request['generationConfig']['responseJsonSchema']['required']);
            if($calls===1)return Http::response($this->evidenceReply('not a JSON object'));
            return Http::response($this->evidenceReply("\xEF\xBB\xBF"."\x60\x60\x60json\n".json_encode([[
                'speech'=>[['start'=>1,'text'=>'Verify the information carefully before making any commitment.']],
                'visual'=>[['start'=>12,'text'=>'The lesson shows a checklist for verification.']]
            ]])."\n\x60\x60\x60"));
        }]);
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('job.status','ready')->assertJsonPath('job.processed_seconds',120);
        $row=DB::table('training_video_analyses')->find($id);
        $this->assertSame('Previously saved evidence remains unchanged.',$row->transcript);
        $this->assertSame(60,json_decode($row->analysis,true)['clip_seconds']);
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('job.processed_seconds',180)->assertJsonPath('job.calls',6);
        $row=DB::table('training_video_analyses')->find($id);
        $this->assertStringContainsString('Previously saved evidence remains unchanged.',$row->transcript);
        $this->assertStringContainsString('[00:02:01] Verify the information',$row->transcript);
        $this->assertStringContainsString('[00:02:12] The lesson shows',$row->visual_notes);
        Http::assertSentCount(2);
        $this->assertSame('small original test fixture',Storage::disk('public')->get('training/lesson.mp4'));
    }

    public function test_invalid_evidence_at_minimum_interval_pauses_without_advancing():void
    {
        [,,$url]=$this->fixture();
        $id=$this->extractionJob($url,120,90);
        Http::preventStrayRequests();
        Http::fake([self::BASE.'/v1beta/models/gemini-2.5-flash:generateContent'=>Http::response($this->evidenceReply('{"language":"English","speech":[{"start":1,"text":"unfinished"}]}'))]);
        $this->postJson($url.'/step')->assertStatus(502)->assertJsonPath('code','gemini_evidence_format')->assertJsonPath('job.status','paused')->assertJsonPath('job.processed_seconds',90);
        $this->assertSame('Previously saved evidence remains unchanged.',DB::table('training_video_analyses')->find($id)->transcript);
        Http::assertSentCount(1);
    }

    public function test_content_restrictions_do_not_trigger_shorter_interval_retries():void
    {
        [,,$url]=$this->fixture();
        $id=$this->extractionJob($url);
        Http::preventStrayRequests();
        Http::fake([self::BASE.'/v1beta/models/gemini-2.5-flash:generateContent'=>Http::response($this->evidenceReply('', 'SAFETY'))]);
        $this->postJson($url.'/step')->assertUnprocessable()->assertJsonPath('code','gemini_content_blocked')->assertJsonPath('job.status','paused')->assertJsonPath('job.processed_seconds',0);
        $this->assertArrayNotHasKey('clip_seconds',json_decode(DB::table('training_video_analyses')->find($id)->analysis,true));
        Http::assertSentCount(1);
    }

    public function test_rejects_untrusted_upload_location_and_never_sends_video():void
    {
        [,,$url]=$this->fixture();
        Http::preventStrayRequests();
        Http::fake([self::BASE.'/upload/v1beta/files'=>Http::response('',200,['X-Goog-Upload-URL'=>'https://example.invalid/upload/private'])]);
        $this->postJson($url,['consent'=>true,'native_video_consent'=>true])->assertOk();
        $this->postJson($url.'/step')->assertStatus(502)->assertJsonPath('job.status','paused');
        Http::assertSentCount(1);
    }

    public function test_expired_remote_receipt_preserves_saved_evidence_and_requires_resume():void
    {
        [,,$url]=$this->fixture();
        Http::preventStrayRequests();Http::fake();
        $id=$this->postJson($url,['consent'=>true,'native_video_consent'=>true])->assertOk()->json('job.id');
        DB::table('training_video_analyses')->where('id',$id)->update([
            'stage'=>'gemini_extract','offset_seconds'=>120,'duration_seconds'=>240,'transcript'=>'Previously saved lesson evidence.',
            'analysis'=>json_encode(['name'=>'files/lesson-123','uri'=>self::BASE.'/v1beta/files/lesson-123','mime'=>'video/mp4','expires'=>time()-1])
        ]);
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('job.status','paused')->assertJsonPath('job.stage','gemini_upload')->assertJsonPath('job.processed_seconds',120);
        $this->assertSame('Previously saved lesson evidence.',DB::table('training_video_analyses')->find($id)->transcript);
        Http::assertNothingSent();
    }
}
