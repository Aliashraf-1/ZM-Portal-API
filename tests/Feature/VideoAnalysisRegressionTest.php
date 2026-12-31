<?php
namespace Tests\Feature;

use App\Models\TrainingCourse;
use App\Models\User;
use App\Services\AiAssessmentProvider;
use App\Services\TrainingGenerationSource;
use App\Services\VideoAnalysisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VideoAnalysisRegressionTest extends TestCase
{
    use RefreshDatabase;
    public function test_saved_segment_pipeline_is_resumable_and_used_as_generation_source_without_changing_video(): void
    {
        Storage::fake('public');Storage::disk('public')->put('training/lesson.mp4','video fixture');
        $course=TrainingCourse::create(['slug'=>'video-ai','title'=>'Video','estimated_minutes'=>0,'is_active'=>true]);
        $video=$course->allResources()->create(['type'=>'video','title'=>'Lesson','file_path'=>'training/lesson.mp4','source'=>'upload']);
        $before=$video->fresh()->getRawOriginal();
        $service=\Mockery::mock(VideoAnalysisService::class)->makePartial();
        $service->shouldReceive('inspect')->once()->andReturn(['duration_seconds'=>240,'offset_seconds'=>0,'stage'=>'transcribe','method'=>'speech_to_text']);
        $service->shouldReceive('transcribe')->once()->withArgs(fn($p,$offset,$d)=>$offset===0&&$d===240)->andReturn(['text'=>'[00:00:00] Verify ownership before making a payment. Keep written records.','language'=>'en','visual'=>'','next'=>120]);
        $service->shouldReceive('transcribe')->once()->withArgs(fn($p,$offset,$d)=>$offset===120&&$d===240)->andReturn(['text'=>'[00:02:00] Record site visits and explain risks to buyers before closing.','language'=>'en','visual'=>'','next'=>240]);
        $service->shouldReceive('analyze')->once()->andReturn(['topic'=>'Verification','summary'=>'Verify title and retain evidence.','objectives'=>['Explain ownership verification'],'language'=>'en','visual_sampled'=>false]);
        $this->app->instance(VideoAnalysisService::class,$service);
        $admin=User::create(['name'=>'Admin','email'=>'video-admin@example.test','password'=>'test','role'=>'admin']);
        Sanctum::actingAs($admin);
        $url='/api/admin/training-resources/'.$video->id.'/video-analysis';
        $this->postJson($url,[])->assertUnprocessable();
        $id=$this->postJson($url,['consent'=>true])->assertOk()->json('job.id');
        $this->postJson($url,['consent'=>true])->assertOk()->assertJsonPath('job.id',$id);
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('job.stage','transcribe');
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('job.processed_seconds',120);
        $this->getJson($url)->assertOk()->assertJsonPath('job.processed_seconds',120);
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('job.stage','analyze');
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('job.status','complete')->assertJsonPath('job.analysis.topic','Verification');
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('job.status','complete');
        $sources=app(TrainingGenerationSource::class)->collect($course,[$video->id],[],null,true);
        $this->assertStringContainsString('Verify ownership',$sources[0]['text']);
        $this->assertSame('Verification',$sources[0]['analysis']['topic']);
        $this->assertSame($before,$video->fresh()->getRawOriginal());
        $this->assertSame('video fixture',Storage::disk('public')->get('training/lesson.mp4'));
        $learner=User::create(['name'=>'Learner','email'=>'video-user@example.test','password'=>'test','role'=>'user']);
        Sanctum::actingAs($learner);
        $this->getJson($url)->assertForbidden();
    }
    public function test_caption_parser_preserves_timestamps_and_speech(): void
    {
        $text=app(VideoAnalysisService::class)->captions("WEBVTT\n\n00:00:01.000 --> 00:00:04.000\nVerify ownership.\n\n00:02:00.000 --> 00:02:04.000\nKeep records.");
        $this->assertSame("[00:00:01] Verify ownership.\n[00:02:00] Keep records.",$text);
    }
}
