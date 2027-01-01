<?php
namespace Tests\Feature;

use App\Models\TrainingAiGenerationJob;
use App\Models\TrainingCourse;
use App\Models\TrainingTestAttempt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ProviderRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AiAssessmentEngineRegressionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private TrainingCourse $module;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openai.key'=>'isolated-not-real-key','services.openai.url'=>'https://provider.example/v1',
            'services.openai.model'=>'test-model','services.openai.batch_size'=>5,'services.openai.daily_calls'=>100]);
        $this->admin=User::create(['name'=>'AI administrator','email'=>'engine-admin@example.test','password'=>'test-only','role'=>'admin']);
        $this->module=TrainingCourse::create(['slug'=>'ai-engine','title'=>'AI engine fixture','estimated_minutes'=>0,'is_active'=>true]);
        Sanctum::actingAs($this->admin);
        Http::preventStrayRequests();
        Storage::fake('public');
    }

    private function payload(array $overrides=[]): array
    {
        return array_replace([
            'request_id'=>(string)Str::uuid(),'title'=>'Mixed assessment draft','placement_type'=>'module',
            'source_resource_ids'=>[],'custom_material'=>'Verify ownership before making a payment. Record site visits and keep transaction evidence. Explain the risks of incomplete verification. Use written records to support all buyer communications.',
            'count'=>25,'distribution'=>['multiple_choice'=>10,'multiple_select'=>5,'fill_blank'=>5,'long_answer'=>5],
            'difficulty'=>'mixed','language'=>'English','style'=>'mixed','points_per_question'=>2,'pass_percentage'=>70,'partial_credit'=>true,
        ],$overrides);
    }

    private function start(array $overrides=[]): string
    {
        return $this->postJson('/api/admin/training-modules/'.$this->module->id.'/ai-jobs',$this->payload($overrides))->assertCreated()->json('job.id');
    }
    private function fakeProvider(?callable $alter=null): void
    {
        Http::fake(['https://provider.example/v1/chat/completions'=>function(ProviderRequest $request)use($alter){
            $input=json_decode($request['messages'][1]['content'],true,64,JSON_THROW_ON_ERROR);
            $rows=[];
            foreach($input['slots'] as $slot){
                $type=$slot['type'];$number=$slot['slot'];
                $options=match($type){'multiple_choice','multiple_select'=>['Ownership','Records','Weather','Furniture'],'true_false'=>['True','False'],default=>[]};
                $answers=match($type){'multiple_choice'=>['Ownership'],'multiple_select'=>['Ownership','Records'],'true_false'=>['True'],'short_answer','fill_blank'=>['Ownership','Land title'],default=>['Verify ownership and retain transaction evidence.']};
                $rows[]=['slot'=>$number,'question'=>'Verification exercise '.$number.'?','question_type'=>$type,'options'=>$options,'correct_answers'=>$answers,
                    'difficulty'=>'medium','explanation'=>'Verify ownership before payment.','rubric'=>'Award marks for ownership verification and supporting evidence.',
                    'source_id'=>$input['sources'][0]['id'],'source_quote'=>'Verify ownership before making a payment.'];
            }
            if($alter){$rows=$alter($rows,$input);if($rows===false)return Http::response(['error'=>['message'=>'PRIVATE ERROR']],429);}
            return Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode(['questions'=>$rows],JSON_THROW_ON_ERROR)]]],
                'usage'=>['prompt_tokens'=>100,'completion_tokens'=>50]]);
        }]);
    }
    public function test_advanced_engine_accepts_saved_video_evidence_without_manual_transcript(): void
    {
        $path='training/'.$this->module->id.'/lesson.mp4';
        Storage::disk('public')->put($path,'original video fixture');
        $video=$this->module->allResources()->create(['type'=>'video','source'=>'upload','title'=>'Uploaded training video','file_path'=>$path,'mime_type'=>'video/mp4']);
        $media=app(\App\Services\VideoAnalysisService::class)->media($video);
        \Illuminate\Support\Facades\DB::table('training_video_analyses')->insert([
            'resource_id'=>$video->id,'fingerprint'=>$media['native_fingerprint'],'status'=>'complete','stage'=>'complete','method'=>'gemini_native_video',
            'transcript'=>'[00:00:00] Verify ownership before making a payment. Record site visits and retain transaction evidence.',
            'analysis'=>json_encode(['topic'=>'Ownership verification']),'created_at'=>now(),'updated_at'=>now()
        ]);
        $this->fakeProvider();
        $id=$this->start(['source_resource_ids'=>[$video->id],'custom_material'=>null,'count'=>1,'distribution'=>['multiple_choice'=>1]]);
        $saved=TrainingAiGenerationJob::findOrFail($id);
        $this->assertStringContainsString('Verify ownership',$saved->sources[0]['text']);
        $this->assertSame('Ownership verification',$saved->sources[0]['analysis']['topic']);
        $this->postJson('/api/admin/ai-jobs/'.$id.'/step')->assertOk()->assertJsonPath('job.status','complete');
        Http::assertSentCount(1);
    }

    public function test_large_mixed_draft_preserves_existing_data_and_publishes_only_when_complete(): void
    {
        $existing=$this->module->trainingTests()->create(['title'=>'Existing published test','placement_type'=>'module','is_published'=>true]);
        $old=$existing->questions()->create(['question'=>'Old question?','question_type'=>'short_answer','correct_answer'=>'Old answer','points'=>1]);
        $before=$old->fresh()->getRawOriginal();
        $this->fakeProvider();
        $payload=$this->payload(['total_marks'=>57]);
        $route='/api/admin/training-modules/'.$this->module->id.'/ai-jobs';
        $id=$this->postJson($route,$payload)->assertCreated()->json('job.id');
        $this->postJson($route,$payload)->assertOk()->assertJsonPath('job.id',$id);
        Http::assertNothingSent();
        $first=$this->postJson('/api/admin/ai-jobs/'.$id.'/step')->assertOk()->assertJsonPath('job.generated',5)->assertJsonPath('job.draft.is_published',false);
        $testId=$first->json('job.test_id');
        $this->putJson('/api/admin/training-tests/'.$testId,['is_published'=>true])->assertUnprocessable();
        for($batch=2;$batch<=5;$batch++)$result=$this->postJson('/api/admin/ai-jobs/'.$id.'/step')->assertOk()->assertJsonPath('job.generated',$batch*5);
        $result->assertJsonPath('job.status','complete')->assertJsonPath('job.calls',5)->assertJsonPath('job.input_tokens',500);
        $this->assertSame(57,array_sum(array_column($result->json('job.draft.questions'),'points')));
        $this->assertSame(['multiple_choice'=>10,'multiple_select'=>5,'fill_blank'=>5,'long_answer'=>5],array_replace(['multiple_choice'=>0,'multiple_select'=>0,'fill_blank'=>0,'long_answer'=>0],array_count_values(array_column($result->json('job.draft.questions'),'question_type'))));
        $this->postJson('/api/admin/ai-jobs/'.$id.'/step')->assertOk()->assertJsonPath('job.generated',25);
        Http::assertSentCount(5);
        $this->putJson('/api/admin/training-tests/'.$testId,['is_published'=>true])->assertOk()->assertJsonPath('test.is_published',true);
        $this->assertSame($before,$old->fresh()->getRawOriginal());
        $this->assertDatabaseCount('training_tests',2);
        $learner=User::create(['name'=>'Learner','email'=>'engine-learner@example.test','password'=>'test-only','role'=>'user']);
        Sanctum::actingAs($learner);
        $response=$this->getJson('/api/training/tests/'.$testId)->assertOk()->assertJsonCount(25,'test.questions');
        $response->assertJsonMissingPath('test.questions.0.correct_answer')->assertJsonMissingPath('test.questions.0.ai_details');
        $this->getJson('/api/admin/ai-jobs/'.$id)->assertForbidden();
    }
    public function test_invalid_items_and_provider_failure_preserve_validated_batches(): void
    {
        $call=0;
        $this->fakeProvider(function($rows)use(&$call){
            $call++;
            if($call===1)$rows[1]['source_quote']='This invented claim is not present anywhere.';
            if($call===2)return false;
            return $rows;
        });
        $id=$this->start(['count'=>5,'distribution'=>['multiple_choice'=>5]]);
        $this->postJson('/api/admin/ai-jobs/'.$id.'/step')->assertOk()->assertJsonPath('job.generated',4);
        $this->postJson('/api/admin/ai-jobs/'.$id.'/step')->assertStatus(429)->assertJsonPath('job.generated',4)->assertJsonPath('job.status','paused')->assertJsonPath('job.error_code','ai_rate_limit');
        $this->postJson('/api/admin/ai-jobs/'.$id.'/step')->assertOk()->assertJsonPath('job.generated',5)->assertJsonPath('job.status','complete');
        $this->assertDatabaseCount('training_tests',1);
        $this->assertDatabaseCount('training_questions',5);
    }
    public function test_missing_key_and_invalid_distribution_do_not_create_drafts(): void
    {
        $route='/api/admin/training-modules/'.$this->module->id.'/ai-jobs';
        config(['services.openai.key'=>'']);
        $this->postJson($route,$this->payload())->assertStatus(503)->assertJsonPath('code','ai_not_configured');
        config(['services.openai.key'=>'isolated-not-real-key']);
        $this->postJson($route,$this->payload(['distribution'=>['multiple_choice'=>20]]))->assertUnprocessable();
        Http::assertNothingSent();
        $this->assertDatabaseCount('training_tests',0);
        $this->assertDatabaseCount('training_ai_generation_jobs',0);
    }
    public function test_manual_review_holds_result_and_partial_marks_then_finalizes_exact_grade(): void
    {
        $this->fakeProvider();
        $id=$this->start(['count'=>3,'distribution'=>['multiple_select'=>1,'fill_blank'=>1,'long_answer'=>1],'points_per_question'=>4,'pass_percentage'=>75]);
        $job=$this->postJson('/api/admin/ai-jobs/'.$id.'/step')->assertOk()->assertJsonPath('job.status','complete')->json('job');
        $testId=$job['test_id'];$questions=collect($job['draft']['questions'])->keyBy('question_type');
        $this->putJson('/api/admin/training-tests/'.$testId,['is_published'=>true])->assertOk();
        $learner=User::create(['name'=>'Reviewer fixture','email'=>'review-fixture@example.test','password'=>'test-only','role'=>'user']);
        Sanctum::actingAs($learner);
        $answer=['answers'=>[$questions['multiple_select']['id']=>json_encode(['Ownership']),$questions['fill_blank']['id']=>'Land title',$questions['long_answer']['id']=>'Check ownership and keep evidence.'],'submission_id'=>(string)Str::uuid()];
        $result=$this->postJson('/api/training/tests/'.$testId.'/submit',$answer)->assertOk()->assertJsonPath('result.status','pending_review')->assertJsonPath('result.passed',null)->assertJsonPath('result.score',null)->assertJsonCount(0,'result.questions')->json('result');
        $this->postJson('/api/training/tests/'.$testId.'/submit',$answer)->assertOk()->assertJsonPath('result.attemptId',$result['attemptId']);
        $this->getJson('/api/training/assessment-history')->assertOk()->assertJsonPath('pending',1);
        $this->postJson('/api/admin/assessment-reviews/'.$result['attemptId'].'/finalize',['marks'=>[$questions['long_answer']['id']=>3]])->assertForbidden();
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/training-tests/'.$testId.'/pending-reviews')->assertOk()->assertJsonPath('attempts.0.objective_points',6);
        $this->postJson('/api/admin/assessment-reviews/'.$result['attemptId'].'/finalize',['marks'=>[$questions['long_answer']['id']=>5]])->assertUnprocessable();
        $this->postJson('/api/admin/assessment-reviews/'.$result['attemptId'].'/finalize',['marks'=>[$questions['long_answer']['id']=>3]])->assertOk()->assertJsonPath('result.earned_points',9)->assertJsonPath('result.passed',true);
        $this->assertDatabaseCount('training_test_attempts',1);
        Sanctum::actingAs($learner);
        $this->getJson('/api/training/assessment-history')->assertOk()->assertJsonPath('passed',1)->assertJsonPath('pending',0)->assertJsonPath('attempts.0.earnedPoints',9);
    }
    public function test_two_hundred_questions_are_generated_in_bounded_batches_with_exact_marks(): void
    {
        config(['services.openai.batch_size'=>10]);
        $this->fakeProvider();
        $id=$this->start(['count'=>200,'distribution'=>['multiple_choice'=>200],'total_marks'=>601]);
        for($batch=1;$batch<=20;$batch++){
            $result=$this->postJson('/api/admin/ai-jobs/'.$id.'/step')->assertOk()->assertJsonPath('job.generated',$batch*10);
        }
        $result->assertJsonPath('job.status','complete')->assertJsonCount(200,'job.draft.questions');
        $this->assertSame(601,array_sum(array_column($result->json('job.draft.questions'),'points')));
        $this->assertDatabaseCount('training_questions',200);
        Http::assertSentCount(20);
    }

    public function test_timed_attempt_has_one_server_deadline_and_cannot_submit_before_start(): void
    {
        $this->fakeProvider();
        $id=$this->start(['count'=>1,'distribution'=>['true_false'=>1],'duration_minutes'=>5]);
        $job=$this->postJson('/api/admin/ai-jobs/'.$id.'/step')->assertOk()->json('job');
        $testId=$job['test_id'];$questionId=$job['draft']['questions'][0]['id'];
        $this->putJson('/api/admin/training-tests/'.$testId,['is_published'=>true])->assertOk();
        $learner=User::create(['name'=>'Timed learner','email'=>'timed-engine@example.test','password'=>'test-only','role'=>'user']);
        Sanctum::actingAs($learner);
        $endpoint='/api/training/tests/'.$testId;
        $payload=['answers'=>[$questionId=>'True'],'submission_id'=>(string)Str::uuid()];
        $this->getJson($endpoint)->assertOk()->assertJsonPath('test.requiresStart',true)->assertJsonCount(0,'test.questions');
        $this->getJson('/api/training/courses/'.$this->module->slug)->assertOk()->assertJsonPath('course.test.requiresStart',true)->assertJsonCount(0,'course.test.questions');
        $this->postJson($endpoint.'/submit',$payload)->assertUnprocessable();
        $deadline=$this->postJson($endpoint.'/start')->assertOk()->json('test.deadlineAt');
        $this->assertNotEmpty($deadline);
        $this->postJson($endpoint.'/start')->assertOk()->assertJsonPath('test.deadlineAt',$deadline);
        $this->postJson($endpoint.'/submit',$payload)->assertOk()->assertJsonPath('result.status','completed')->assertJsonPath('result.passed',true);
        $this->assertDatabaseCount('training_test_attempts',1);
    }

    public function test_completed_draft_can_be_extended_idempotently_and_regenerated_without_replacing_other_questions(): void
    {
        $calls=0;
        $this->fakeProvider(function($rows)use(&$calls){$calls++;if($calls===3)$rows[0]['question']='Revised verification exercise requiring transaction evidence?';return $rows;});
        $id=$this->start(['count'=>2,'distribution'=>['multiple_choice'=>2]]);
        $job=$this->postJson('/api/admin/ai-jobs/'.$id.'/step')->assertOk()->assertJsonPath('job.status','complete')->json('job');
        $first=$job['draft']['questions'][0];$second=$job['draft']['questions'][1];
        $extension=['extension_id'=>(string)Str::uuid(),'count'=>2,'distribution'=>['short_answer'=>2],'points_per_question'=>3];
        $this->postJson('/api/admin/ai-jobs/'.$id.'/extend',$extension)->assertOk()->assertJsonPath('job.requested',4)->assertJsonPath('job.generated',2);
        $this->postJson('/api/admin/ai-jobs/'.$id.'/extend',$extension)->assertOk()->assertJsonPath('job.requested',4);
        $next=$this->postJson('/api/admin/ai-jobs/'.$id.'/step')->assertOk()->assertJsonPath('job.generated',4)->assertJsonPath('job.status','complete')->json('job');
        $this->assertEquals($first,$next['draft']['questions'][0]);
        $this->assertEquals($second,$next['draft']['questions'][1]);
        $revision=['revision_id'=>(string)Str::uuid(),'question_id'=>$first['id']];
        $changed=$this->postJson('/api/admin/ai-jobs/'.$id.'/regenerate',$revision)->assertOk()->json('job');
        $this->assertSame($first['id'],$changed['draft']['questions'][0]['id']);
        $this->assertNotSame($first['question'],$changed['draft']['questions'][0]['question']);
        $this->assertEquals($second,$changed['draft']['questions'][1]);
        $this->assertSame($first['question'],TrainingAiGenerationJob::findOrFail($id)->state['revisions'][$revision['revision_id']]['before']['question']);
        $this->postJson('/api/admin/ai-jobs/'.$id.'/regenerate',$revision)->assertOk();
        Http::assertSentCount(3);
        $this->putJson('/api/admin/training-tests/'.$job['test_id'],['is_published'=>true])->assertOk();
        $this->postJson('/api/admin/ai-jobs/'.$id.'/regenerate',['revision_id'=>(string)Str::uuid(),'question_id'=>$first['id']])->assertConflict();
        $this->assertDatabaseCount('training_questions',4);
    }

    public function test_connection_probe_is_bounded_and_does_not_return_provider_credentials(): void
    {
        Http::fake(['https://provider.example/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'{"ok":true}']]],'usage'=>['prompt_tokens'=>10,'completion_tokens'=>4]])]);
        $this->getJson('/api/admin/ai-assessments/configuration')->assertOk()->assertJsonPath('configured',true)->assertJsonMissingPath('key');
        $result=$this->postJson('/api/admin/ai-assessments/probe')->assertOk()->assertJsonPath('connected',true);
        $this->assertStringNotContainsString('isolated-not-real-key',$result->getContent());
        Http::assertSent(fn(ProviderRequest $request)=>$request['max_tokens']===64&&$request->hasHeader('Authorization','Bearer isolated-not-real-key'));
        $this->assertDatabaseCount('training_tests',0);
    }

    public function test_section_test_requires_its_own_learning_time_and_is_serialized_without_answers(): void
    {
        $this->fakeProvider();
        $section=$this->module->subsections()->create(['slug'=>'ai-section','title'=>'Section fixture','content'=>'Verify ownership before making a payment. Record site visits and keep transaction evidence. Explain the risks of incomplete verification.','is_active'=>true,'estimated_minutes'=>1]);
        $pdf=$this->module->allResources()->create(['type'=>'pdf','source'=>'url','title'=>'Section reading','url'=>'https://example.test/lesson.pdf','subsection_id'=>$section->id,'required_minutes'=>1]);
        $id=$this->start(['count'=>1,'distribution'=>['multiple_choice'=>1],'placement_type'=>'section','section_id'=>$section->id,'include_section_text'=>true]);
        $job=$this->postJson('/api/admin/ai-jobs/'.$id.'/step')->assertOk()->json('job');
        $testId=$job['test_id'];
        $this->putJson('/api/admin/training-tests/'.$testId,['is_published'=>true])->assertOk();
        $learner=User::create(['name'=>'Section learner','email'=>'section-ai@example.test','password'=>'test-only','role'=>'user']);
        Sanctum::actingAs($learner);
        $this->getJson('/api/training/tests/'.$testId)->assertForbidden();
        $this->getJson('/api/training/courses/'.$this->module->slug)->assertOk()->assertJsonPath('course.sections.0.tests.0.isAvailable',false)->assertJsonCount(0,'course.sections.0.tests.0.questions');
        \App\Models\TrainingProgress::create(['user_id'=>$learner->id,'course_id'=>$this->module->id,'subsection_id'=>$section->id,'resource_id'=>$pdf->id,'scope_key'=>'resource:'.$pdf->id,'seconds_spent'=>60]);
        $this->getJson('/api/training/tests/'.$testId)->assertOk()->assertJsonCount(1,'test.questions')->assertJsonMissingPath('test.questions.0.correct_answer');
    }

    public function test_scanned_source_uses_optional_ocr_without_modifying_uploaded_bytes(): void
    {
        $bytes=file_get_contents(__DIR__.'/../Fixtures/generation-no-text.pdf');
        $resource=$this->module->allResources()->create(['type'=>'pdf','source'=>'upload','title'=>'Scanned learning material','file_path'=>'training/ocr-fixture.pdf','storage_disk'=>'public']);
        Storage::disk('public')->put($resource->file_path,$bytes);
        $payload=$this->payload(['count'=>1,'distribution'=>['multiple_choice'=>1],'custom_material'=>null,'source_resource_ids'=>[$resource->id]]);
        $endpoint='/api/admin/training-modules/'.$this->module->id.'/ai-jobs';
        $this->postJson($endpoint,$payload)->assertUnprocessable();
        config(['services.openai.ocr_enabled'=>true]);
        $ocr=\Mockery::mock(\App\Services\AiPdfOcr::class);
        $ocr->shouldReceive('extract')->once()->with($bytes)->andReturn('Verify ownership before making a payment. Record site visits and keep transaction evidence. Explain the risks of incomplete verification.');
        $this->app->instance(\App\Services\AiPdfOcr::class,$ocr);
        $id=$this->postJson($endpoint,$payload)->assertCreated()->json('job.id');
        $this->fakeProvider();
        $this->postJson('/api/admin/ai-jobs/'.$id.'/step')->assertOk()->assertJsonPath('job.generated',1);
        $this->assertSame($bytes,Storage::disk('public')->get($resource->file_path));
    }


    public function test_manual_section_draft_and_timing_use_the_existing_assessment_records(): void
    {
        $section = $this->module->subsections()->create(['slug'=>'manual-section','title'=>'Manual section','section_type'=>'paragraph','is_active'=>true,'estimated_minutes'=>1]);
        $other = TrainingCourse::create(['slug'=>'other-module','title'=>'Other','estimated_minutes'=>1,'is_active'=>true]);
        $foreign = $other->subsections()->create(['slug'=>'foreign','title'=>'Other section','section_type'=>'paragraph','is_active'=>true,'estimated_minutes'=>1]);
        $route = '/api/admin/training-modules/'.$this->module->id.'/test';
        $payload = ['title'=>'Manual section assessment','placement_type'=>'section','section_id'=>$section->id,'duration_minutes'=>15,'max_attempts'=>2,'is_published'=>false];
        $this->postJson($route,array_replace($payload,['section_id'=>$foreign->id]))->assertUnprocessable();
        $id = $this->postJson($route,$payload)->assertCreated()->assertJsonPath('test.duration_minutes',15)->assertJsonPath('test.section_id',$section->id)->assertJsonPath('test.max_attempts',2)->json('test.id');
        $this->getJson($route)->assertOk()->assertJsonPath('tests.0.id',$id);
        $this->postJson($route.'/questions',['test_id'=>$id,'question'=>'Manual question?','question_type'=>'short_answer','correct_answer'=>'Manual answer','points'=>2])->assertCreated();
        $this->putJson('/api/admin/training-tests/'.$id,['is_published'=>true,'duration_minutes'=>20])->assertOk()->assertJsonPath('test.is_published',true)->assertJsonPath('test.duration_minutes',20);
        $this->getJson('/api/admin/training-tests/'.$id.'/results')->assertOk()->assertJsonCount(0,'attempts');
        $this->assertDatabaseCount('training_tests',1);
        $learner=User::create(['name'=>'Manual learner','email'=>'manual-learner@example.test','password'=>'test-only','role'=>'user']);
        Sanctum::actingAs($learner);
        $this->getJson('/api/admin/training-tests/'.$id.'/results')->assertForbidden();
        Http::assertNothingSent();
    }
}
