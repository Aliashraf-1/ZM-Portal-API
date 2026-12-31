<?php
namespace Tests\Feature;
use App\Models\TrainingCourse;
use App\Models\User;
use App\Services\AiAssessmentProvider;
use App\Services\AssessmentTranslationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AssessmentTranslationRegressionTest extends TestCase
{
    use RefreshDatabase;
    public function test_admin_approval_preserves_canonical_options_and_hides_answer_keys():void
    {
        $admin=User::create(['name'=>'Admin','email'=>'translate-admin@example.test','password'=>'test','role'=>'admin']);
        $learner=User::create(['name'=>'Learner','email'=>'translate-user@example.test','password'=>'test','role'=>'user']);
        $module=TrainingCourse::create(['slug'=>'translation-fixture','title'=>'Lesson','estimated_minutes'=>0,'is_active'=>true]);
        $test=$module->trainingTests()->create(['title'=>'English title','description'=>'Instructions','placement_type'=>'module','is_published'=>true,'pass_percentage'=>50]);
        $q=$test->questions()->create(['question'=>'Choose title.','question_type'=>'multiple_choice','options'=>['Title','Payment'],'correct_answer'=>'Title','points'=>1,'sort_order'=>1]);
        $text=$test->questions()->create(['question'=>'Name ownership evidence.','question_type'=>'short_answer','correct_answer'=>'Deed','points'=>1,'sort_order'=>2]);
        $before=$q->fresh()->getRawOriginal();$beforeText=$text->fresh()->getRawOriginal();
        $provider=\Mockery::mock(AiAssessmentProvider::class);
        $provider->shouldReceive('complete')->once()->andReturn(['data'=>['title'=>'اردو عنوان','description'=>'ہدایات','questions'=>[
            ['id'=>$q->id,'question'=>'عنوان منتخب کریں۔','options'=>['عنوان','ادائیگی'],'accepted_answers'=>['عنوان'],'explanation'=>'','rubric'=>''],
            ['id'=>$text->id,'question'=>'ملکیت کا ثبوت بتائیں۔','options'=>[],'accepted_answers'=>['رجسٹری'],'explanation'=>'','rubric'=>'']
        ]],'tokens'=>null]);
        $this->app->instance(AiAssessmentProvider::class,$provider);
        Sanctum::actingAs($admin);
        $url='/api/admin/training-tests/'.$test->id.'/translations/ur';
        $this->postJson($url.'/step',[])->assertUnprocessable();
        $draft=$this->postJson($url.'/step',['consent'=>true])->assertOk()->assertJsonPath('translation.status','complete')->json('translation');
        $this->assertArrayNotHasKey('translations',$test->fresh()->learnerData());
        $this->postJson($url.'/approve',['fingerprint'=>$draft['fingerprint'],'revision'=>$draft['revision'],'reviewed'=>true])->assertOk()->assertJsonPath('translation.status','approved');
        $data=$test->fresh()->learnerData();
        $this->assertSame(['Title','Payment'],$data['questions'][0]['options']);
        $serialized=json_encode($data['translations'],JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('ادائیگی',$serialized);
        $this->assertStringNotContainsString('accepted_answers',$serialized);
        $this->assertStringNotContainsString('رجسٹری',$serialized);
        $this->assertArrayNotHasKey('translations',$test->fresh()->learnerData(false));
        $aliases=app(AssessmentTranslationService::class)->aliases($test->fresh());
        $this->assertSame(1,$text->evaluate('رجسٹری',$aliases[$text->id])['points']);
        $this->assertSame($before,$q->fresh()->getRawOriginal());
        $this->assertSame($beforeText,$text->fresh()->getRawOriginal());
        Sanctum::actingAs($learner);
        $this->getJson($url)->assertForbidden();
        // Source changes invalidate old labels, never silently map them to new options.
        $q->update(['question'=>'Changed question.']);
        $this->assertArrayNotHasKey('translations',$test->fresh()->learnerData());
    }
}
