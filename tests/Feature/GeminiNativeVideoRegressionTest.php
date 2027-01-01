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
