<?php

namespace Tests\Feature;

use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingQuestion;
use App\Models\TrainingResource;
use App\Models\TrainingRole;
use App\Models\TrainingSubsection;
use App\Models\TrainingTest;
use App\Models\TrainingTestAttempt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AssessmentRegressionTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private function learner(array $attributes = []): User
    {
        $user = User::create($attributes + [
            'name' => 'Local test learner',
            'email' => 'assessment-'.(++$this->sequence).'@example.test',
            'password' => 'local-fixture-password',
            'role' => 'user',
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function course(array $attributes = []): TrainingCourse
    {
        return TrainingCourse::create($attributes + [
            'slug' => 'assessment-course-'.(++$this->sequence),
            'title' => 'Assessment fixture',
            'estimated_minutes' => 0,
            'sort_order' => $this->sequence,
            'is_active' => true,
        ]);
    }

    private function testFor(TrainingCourse $course, array $attributes = []): TrainingTest
    {
        return TrainingTest::create($attributes + [
            'course_id' => $course->id,
            'placement_type' => 'module',
            'title' => 'Fixture knowledge check',
            'pass_percentage' => 70,
            'answer_lock_mode' => 'changeable',
            'is_published' => true,
            'show_answers_after_submit' => true,
        ]);
    }

    private function question(TrainingTest $test, array $attributes = []): TrainingQuestion
    {
        $question = new TrainingQuestion($attributes + [
            'question' => 'Choose the correct fixture answer.',
            'question_type' => 'multiple_choice',
            'options' => ['Alpha', 'Beta'],
            'correct_answer' => 'Alpha',
            'points' => 1,
            'sort_order' => 0,
        ]);
        if (isset($attributes['id'])) $question->id = $attributes['id'];
        $test->questions()->save($question);

        return $question;
    }

    private function section(TrainingCourse $course, array $attributes = []): TrainingSubsection
    {
        return TrainingSubsection::create($attributes + [
            'course_id' => $course->id,
            'slug' => 'fixture-section-'.(++$this->sequence),
            'title' => 'Fixture section',
            'estimated_minutes' => 0,
            'is_active' => true,
            'sort_order' => $this->sequence,
        ]);
    }

    private function resource(TrainingCourse $course, array $attributes = []): TrainingResource
    {
        return TrainingResource::create($attributes + [
            'course_id' => $course->id,
            'type' => 'image',
            'title' => 'Fixture learning image',
            'url' => '/storage/test-fixtures/image.png',
            'required_minutes' => 0,
            'sort_order' => ++$this->sequence,
        ]);
    }

    public function test_locked_answers_keep_nonconsecutive_numeric_ids_and_history_is_immutable(): void
    {
        $user = $this->learner();
        $test = $this->testFor($this->course(), ['answer_lock_mode' => 'lock']);
        $this->question($test, ['id' => 7]);
        $this->question($test, ['id' => 29, 'correct_answer' => 'Beta']);
        $answers = ['7' => 'Alpha', '29' => 'Beta'];

        $this->postJson("/api/training/tests/{$test->id}/submit", ['answers' => $answers])
            ->assertOk()->assertJsonPath('result.score', 100)->assertJsonPath('result.passed', true);
        $first = DB::table('training_test_attempts')->first();
        $this->postJson("/api/training/tests/{$test->id}/submit", ['answers' => $answers])
            ->assertOk()->assertJsonPath('result.attemptNumber', 2)->assertJsonPath('result.score', 100);

        $second = TrainingTestAttempt::where('user_id', $user->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame($answers, $second->answers);
        $this->assertEquals($first, DB::table('training_test_attempts')->where('id', $first->id)->first());
        $this->postJson("/api/training/tests/{$test->id}/submit", ['answers' => ['7' => 'Beta', '29' => 'Beta']])
            ->assertUnprocessable()->assertJsonValidationErrors('answers.7');
        $this->assertDatabaseCount('training_test_attempts', 2);
        $this->getJson("/api/training/tests/{$test->id}/locked-answers")
            ->assertOk()->assertJsonPath('lockedAnswers.7', 'Alpha')->assertJsonPath('lockedAnswers.29', 'Beta');
    }

    public function test_legacy_double_encoded_json_is_read_without_rewriting_or_regrading_history(): void
    {
        $user = $this->learner();
        $course = $this->course();
        $test = $this->testFor($course, ['answer_lock_mode' => 'lock']);
        $question = $this->question($test, ['id' => 41]);
        DB::table('training_questions')->where('id', $question->id)->update([
            'options' => json_encode(json_encode(['Alpha', 'Beta'])),
        ]);
        $attempt = TrainingTestAttempt::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'training_test_id' => $test->id,
            'test_title' => $test->title, 'attempt_number' => 1, 'status' => 'completed',
            'score' => 37, 'points_earned' => 1, 'points_total' => 3, 'passed' => false,
            'question_snapshot' => [], 'answers' => [], 'result_snapshot' => [],
            'started_at' => now(), 'submitted_at' => now(),
        ]);
        DB::table('training_test_attempts')->where('id', $attempt->id)->update([
            'answers' => json_encode(json_encode(['41' => 'Alpha'])),
            'question_snapshot' => json_encode(json_encode([['id' => 41, 'correct_answer' => 'Beta']])),
            'result_snapshot' => json_encode(json_encode(['score' => 37, 'passed' => false, 'questions' => [
                ['id' => 41, 'question' => 'The original historical question', 'answer' => 'Alpha', 'isCorrect' => false],
            ]])),
        ]);
        $beforeAttempt = DB::table('training_test_attempts')->where('id', $attempt->id)->first();
        $beforeQuestion = DB::table('training_questions')->where('id', $question->id)->first();

        $this->getJson("/api/training/tests/{$test->id}")->assertOk()
            ->assertJsonPath('test.questions.0.options', ['Alpha', 'Beta'])
            ->assertJsonPath('test.lockedAnswers.41', 'Alpha')
            ->assertJsonPath('test.lastResult.score', 37)
            ->assertJsonPath('test.lastResult.passed', false)
            ->assertJsonPath('test.lastResult.questions.0.correctAnswer', 'Beta');
        $this->assertEquals($beforeAttempt, DB::table('training_test_attempts')->where('id', $attempt->id)->first());
        $this->assertEquals($beforeQuestion, DB::table('training_questions')->where('id', $question->id)->first());
    }

    public function test_passing_uses_exact_points_instead_of_a_rounded_percentage(): void
    {
        $this->learner();
        $test = $this->testFor($this->course(), ['pass_percentage' => 80]);
        $a = $this->question($test, ['points' => 39]);
        $b = $this->question($test, ['points' => 10]);
        $this->postJson("/api/training/tests/{$test->id}/submit", ['answers' => [$a->id => 'Alpha', $b->id => 'Beta']])
            ->assertOk()->assertJsonPath('result.score', 79.59)
            ->assertJsonPath('result.passed', false)->assertJsonPath('result.earnedPoints', 39)
            ->assertJsonPath('result.totalPoints', 49)->assertJsonPath('result.questions.1.correctAnswer', 'Alpha');
        $this->assertDatabaseHas('training_test_attempts', ['score' => 79, 'passed' => false]);
    }

    public function test_all_question_types_grade_and_snapshot_native_arrays_once(): void
    {
        $this->learner();
        $test = $this->testFor($this->course());
        $choice = $this->question($test);
        $boolean = $this->question($test, ['question_type' => 'true_false', 'options' => null, 'correct_answer' => 'true']);
        $short = $this->question($test, ['question_type' => 'short_answer', 'options' => null, 'correct_answer' => 'Client communication']);
        $this->postJson("/api/training/tests/{$test->id}/submit", ['answers' => [
            $choice->id => 'Alpha', $boolean->id => 'TRUE', $short->id => ' Client   COMMUNICATION ',
        ]])->assertOk()->assertJsonPath('result.score', 100)->assertJsonPath('result.passed', true);
        $attempt = TrainingTestAttempt::firstOrFail();
        $this->assertIsArray(json_decode($attempt->getRawOriginal('answers'), true));
        $this->assertSame('True', $attempt->answers[$boolean->id]);
        $this->assertCount(3, $attempt->question_snapshot);
    }

    public function test_future_submission_handles_invalid_utf8_without_changing_source_questions(): void
    {
        $this->learner();
        $test = $this->testFor($this->course());
        $question = $this->question($test, ['question' => "Fixture text \xB1"]);
        $rawQuestion = $question->getRawOriginal('question');
        $this->postJson("/api/training/tests/{$test->id}/submit", ['answers' => [$question->id => 'Alpha']])
            ->assertOk()->assertJsonPath('result.passed', true);
        $this->assertSame($rawQuestion, $question->fresh()->getRawOriginal('question'));
        $this->assertIsArray(TrainingTestAttempt::firstOrFail()->result_snapshot);
    }

    public function test_answer_validation_and_invalid_legacy_configuration_create_no_attempts(): void
    {
        $this->learner();
        $test = $this->testFor($this->course());
        $question = $this->question($test);
        $endpoint = "/api/training/tests/{$test->id}/submit";
        $this->postJson($endpoint, ['answers' => [$question->id => ['Alpha']]])->assertUnprocessable();
        $this->postJson($endpoint, ['answers' => [$question->id => 'Not an option']])->assertUnprocessable();
        $this->postJson($endpoint, ['answers' => [$question->id => 'Alpha', 9999 => 'Alpha']])->assertUnprocessable();
        DB::table('training_questions')->where('id', $question->id)->update(['options' => '{broken JSON']);
        $this->getJson("/api/training/tests/{$test->id}")->assertOk()
            ->assertJsonPath('test.canSubmit', false)->assertJsonPath('test.questions.0.options', []);
        $this->postJson($endpoint, ['answers' => [$question->id => 'Alpha']])->assertConflict();
        $this->assertDatabaseCount('training_test_attempts', 0);
        $this->assertSame('{broken JSON', $question->fresh()->getRawOriginal('options'));
    }

    public function test_attempt_limits_and_hidden_correct_answers_are_enforced(): void
    {
        $this->learner();
        $test = $this->testFor($this->course(), ['max_attempts' => 1, 'show_answers_after_submit' => false]);
        $question = $this->question($test);
        $this->postJson("/api/training/tests/{$test->id}/submit", ['answers' => [$question->id => 'Beta']])
            ->assertOk()->assertJsonPath('result.passed', false)->assertJsonPath('result.attemptsRemaining', 0)
            ->assertJsonMissingPath('result.questions.0.correctAnswer');
        $this->postJson("/api/training/tests/{$test->id}/submit", ['answers' => [$question->id => 'Alpha']])->assertConflict();
        $this->getJson("/api/training/tests/{$test->id}")->assertOk()->assertJsonPath('test.canSubmit', false)
            ->assertJsonPath('test.lastResult.score', 0)->assertJsonMissingPath('test.lastResult.questions.0.correctAnswer');
        $this->assertDatabaseCount('training_test_attempts', 1);
    }

    public function test_later_failure_does_not_revoke_a_previous_module_pass(): void
    {
        $user = $this->learner();
        $course = $this->course();
        $test = $this->testFor($course);
        $question = $this->question($test);
        $previousCompletion = now()->subDay()->startOfSecond();
        TrainingProgress::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => 'course',
            'seconds_spent' => 60, 'test_passed' => true, 'completed_at' => $previousCompletion,
        ]);
        $this->postJson("/api/training/tests/{$test->id}/submit", ['answers' => [$question->id => 'Beta']])
            ->assertOk()->assertJsonPath('result.passed', false)->assertJsonPath('result.testPassed', true)
            ->assertJsonPath('result.courseCompleted', true);
        $this->assertTrue(TrainingProgress::firstOrFail()->completed_at->equalTo($previousCompletion));
    }

    public function test_unpublished_tests_are_hidden_and_do_not_block_completion(): void
    {
        $this->learner();
        $course = $this->course();
        $test = $this->testFor($course, ['is_published' => false]);
        $question = $this->question($test);
        $this->getJson("/api/training/courses/{$course->slug}")->assertOk()
            ->assertJsonPath('course.testRequired', false)->assertJsonPath('course.isCompleted', true)->assertJsonMissingPath('course.test');
        $this->getJson("/api/training/tests/{$test->id}")->assertForbidden();
        $this->getJson("/api/training/courses/{$course->slug}/test")->assertNotFound();
        $this->postJson("/api/training/tests/{$test->id}/submit", ['answers' => [$question->id => 'Alpha']])->assertForbidden();
        $this->assertDatabaseCount('training_test_attempts', 0);
    }

    public function test_final_test_opens_only_after_all_accessible_courses_are_complete(): void
    {
        $user = $this->learner();
        $course = $this->course(['estimated_minutes' => 1]);
        $test = $this->testFor($course, ['placement_type' => 'final']);
        $this->question($test);
        $this->getJson("/api/training/tests/{$test->id}")->assertForbidden();
        TrainingProgress::create(['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => 'course', 'seconds_spent' => 60]);
        $this->getJson("/api/training/tests/{$test->id}")->assertOk()->assertJsonPath('test.placementType', 'final');
    }

    public function test_publishing_a_new_test_activates_it_without_changing_older_tests_or_attempts(): void
    {
        $this->learner();
        $course = $this->course();
        $published = $this->testFor($course, ['title' => 'Existing published test']);
        $oldQuestion = $this->question($published);
        $this->postJson("/api/training/tests/{$published->id}/submit", ['answers' => [$oldQuestion->id => 'Alpha']])->assertOk();
        $before = DB::table('training_test_attempts')->first();
        $draft = $this->testFor($course, ['title' => 'New AI draft', 'is_published' => false]);
        $this->question($draft);
        $this->getJson("/api/training/courses/{$course->slug}")->assertOk()->assertJsonPath('course.test.id', $published->id);
        $this->getJson("/api/training/courses/{$course->slug}/test")->assertOk()->assertJsonPath('test.id', $published->id);
        $draft->update(['is_published' => true]);
        $this->getJson("/api/training/courses/{$course->slug}")->assertOk()
            ->assertJsonPath('course.test.id', $draft->id)->assertJsonPath('course.testPassed', true);
        $this->getJson("/api/training/courses/{$course->slug}/test")->assertOk()->assertJsonPath('test.id', $draft->id);
        $this->postJson("/api/training/tests/{$published->id}/submit", ['answers' => [$oldQuestion->id => 'Alpha']])->assertForbidden();
        $this->assertDatabaseCount('training_tests', 2);
        $this->assertDatabaseCount('training_test_attempts', 1);
        $this->assertEquals($before, DB::table('training_test_attempts')->first());
    }

    public function test_role_hidden_courses_are_not_prerequisites_and_slug_access_is_protected(): void
    {
        $this->learner();
        $hidden = $this->course(['estimated_minutes' => 20, 'sort_order' => 1]);
        $section = $this->section($hidden);
        $role = TrainingRole::create(['name' => 'Restricted', 'slug' => 'restricted']);
        $role->sections()->attach($section->id);
        $hiddenTest = $this->testFor($hidden);
        $hiddenQuestion = $this->question($hiddenTest);
        $visible = $this->course(['sort_order' => 2]);
        $final = $this->testFor($visible, ['placement_type' => 'final']);
        $this->question($final);

        $this->getJson('/api/training/courses')->assertOk()->assertJsonCount(1, 'courses')->assertJsonPath('courses.0.isUnlocked', true);
        $this->getJson("/api/training/tests/{$final->id}")->assertOk();
        $this->getJson("/api/training/courses/{$hidden->slug}/test")->assertForbidden();
        $this->postJson("/api/training/courses/{$hidden->slug}/test/submit", ['answers' => [$hiddenQuestion->id => 'Alpha']])->assertForbidden();
    }

    public function test_clearing_selected_role_keeps_only_assigned_and_public_sections(): void
    {
        $user = $this->learner();
        $course = $this->course();
        $public = $this->section($course);
        $allowed = $this->section($course);
        $denied = $this->section($course);
        $allowedRole = TrainingRole::create(['name' => 'Allowed', 'slug' => 'allowed']);
        $deniedRole = TrainingRole::create(['name' => 'Denied', 'slug' => 'denied']);
        $allowedRole->sections()->attach($allowed->id);
        $deniedRole->sections()->attach($denied->id);
        $user->roles()->attach($allowedRole->id);
        $resource = $this->resource($course, ['subsection_id' => $denied->id]);
        $test = $this->testFor($course, ['placement_type' => 'resource', 'resource_id' => $resource->id]);
        $question = $this->question($test);

        $response = $this->getJson("/api/training/courses/{$course->slug}")->assertOk();
        $this->assertSame([$public->id, $allowed->id], array_column($response->json('course.sections'), 'id'));
        $this->getJson("/api/training/tests/{$test->id}")->assertForbidden();
        $this->getJson("/api/training/tests/{$test->id}/locked-answers")->assertForbidden();
        $this->postJson("/api/training/tests/{$test->id}/submit", ['answers' => [$question->id => 'Alpha']])->assertForbidden();
        $this->assertDatabaseCount('training_test_attempts', 0);
    }

    public function test_zero_time_items_cannot_bypass_an_earlier_required_resource(): void
    {
        $user = $this->learner();
        $course = $this->course();
        $first = $this->resource($course, ['sort_order' => 1, 'required_minutes' => 2]);
        $this->resource($course, ['sort_order' => 2, 'required_minutes' => 0]);
        $third = $this->resource($course, ['sort_order' => 3, 'required_minutes' => 0]);
        $test = $this->testFor($course, ['placement_type' => 'resource', 'resource_id' => $third->id]);
        $this->question($test);
        $this->getJson("/api/training/courses/{$course->slug}")->assertOk()
            ->assertJsonPath('course.resources.2.isUnlocked', false)->assertJsonPath('course.resources.2.url', null)
            ->assertJsonPath('course.resources.2.publicUrl', null)->assertJsonPath('course.resources.2.tests.0.questions', []);
        $this->getJson("/api/training/tests/{$test->id}")->assertForbidden();
        TrainingProgress::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'resource_id' => $first->id,
            'scope_key' => 'resource:'.$first->id, 'seconds_spent' => 120,
        ]);
        $this->getJson("/api/training/tests/{$test->id}")->assertOk();
    }

    public function test_zero_time_module_does_not_unlock_a_later_module_past_an_incomplete_one(): void
    {
        $user = $this->learner();
        $first = $this->course(['sort_order' => 1, 'estimated_minutes' => 1]);
        $this->course(['sort_order' => 2, 'estimated_minutes' => 0]);
        $third = $this->course(['sort_order' => 3, 'estimated_minutes' => 0]);
        $this->getJson('/api/training/courses')->assertOk()->assertJsonPath('courses.2.isUnlocked', false);
        $this->getJson("/api/training/courses/{$third->slug}")->assertForbidden();
        TrainingProgress::create(['user_id' => $user->id, 'course_id' => $first->id, 'scope_key' => 'course', 'seconds_spent' => 60]);
        $this->getJson('/api/training/courses')->assertOk()->assertJsonPath('courses.2.isUnlocked', true);
        $this->getJson("/api/training/courses/{$third->slug}")->assertOk();
    }

    public function test_inactive_section_assessment_is_unavailable_even_in_an_open_course(): void
    {
        $this->learner();
        $course = $this->course();
        $this->section($course);
        $inactive = $this->section($course, ['is_active' => false]);
        $resource = $this->resource($course, ['subsection_id' => $inactive->id]);
        $test = $this->testFor($course, ['placement_type' => 'resource', 'resource_id' => $resource->id]);
        $this->question($test);
        $this->getJson("/api/training/tests/{$test->id}")->assertForbidden();
    }

    public function test_assessment_waits_for_mandatory_resources_and_recovers_same_submission_without_new_attempt(): void
    {
        $user = $this->learner();
        $course = $this->course(['estimated_minutes' => 0]);
        $section = $this->section($course);
        $pdf = $this->resource($course, ['type' => 'pdf', 'subsection_id' => $section->id, 'required_minutes' => 1]);
        $test = $this->testFor($course, ['max_attempts' => 1, 'show_answers_after_submit' => false]);
        $question = $this->question($test);
        $id = (string) \Illuminate\Support\Str::uuid();
        $payload = ['answers' => [$question->id => 'Alpha'], 'submission_id' => $id];
        $endpoint = "/api/training/tests/{$test->id}";
        $this->getJson($endpoint)->assertForbidden();
        $this->postJson($endpoint.'/submit', $payload)->assertForbidden();
        $this->getJson("/api/training/courses/{$course->slug}")->assertOk()
            ->assertJsonPath('course.test.isAvailable', false)->assertJsonPath('course.test.questions', []);
        TrainingProgress::create(['user_id' => $user->id, 'course_id' => $course->id, 'resource_id' => $pdf->id,
            'subsection_id' => $section->id, 'scope_key' => 'resource:'.$pdf->id, 'seconds_spent' => 60]);
        $first = $this->postJson($endpoint.'/submit', $payload)->assertOk()->assertJsonPath('result.passed', true)
            ->assertJsonPath('result.submissionId', $id)->assertJsonPath('result.attemptsRemaining', 0)->json('result.attemptId');
        $before = DB::table('training_test_attempts')->first();
        $this->postJson($endpoint.'/submit', $payload)->assertOk()->assertJsonPath('result.attemptId', $first);
        $this->getJson($endpoint.'/submissions/'.$id)->assertOk()->assertJsonPath('result.attemptId', $first);
        $this->postJson($endpoint.'/submit', ['submission_id' => $id, 'answers' => [$question->id => 'Beta']])->assertConflict();
        $this->assertDatabaseCount('training_test_attempts', 1);
        $this->assertEquals($before, DB::table('training_test_attempts')->first());
        $this->getJson('/api/training/assessment-history')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('attempts.0.id', $first)->assertJsonMissingPath('attempts.0.questions');
        $this->learner();
        $this->getJson('/api/training/assessment-history')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_resource_test_requires_its_own_reading_time_not_just_an_unlocked_card(): void
    {
        $user = $this->learner();
        $course = $this->course();
        $pdf = $this->resource($course, ['type' => 'pdf', 'required_minutes' => 1]);
        $test = $this->testFor($course, ['placement_type' => 'resource', 'resource_id' => $pdf->id]);
        $question = $this->question($test);
        $this->getJson("/api/training/tests/{$test->id}")->assertForbidden();
        $this->postJson("/api/training/tests/{$test->id}/submit", ['answers' => [$question->id => 'Alpha']])->assertForbidden();
        TrainingProgress::create(['user_id' => $user->id, 'course_id' => $course->id, 'resource_id' => $pdf->id, 'scope_key' => 'resource:'.$pdf->id, 'seconds_spent' => 60]);
        $this->getJson("/api/training/tests/{$test->id}")->assertOk();
    }

}
