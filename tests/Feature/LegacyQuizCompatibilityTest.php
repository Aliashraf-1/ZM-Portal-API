<?php

namespace Tests\Feature;

use App\Models\PortalApplication;
use App\Models\Quiz;
use App\Models\TrainingCourse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LegacyQuizCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    private TrainingCourse $course;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::create(['name' => 'Test applicant', 'email' => 'legacy-applicant@example.test', 'password' => 'test-password', 'role' => 'admin']);
        Sanctum::actingAs($this->user);
        $this->course = TrainingCourse::create([
            'title' => 'Existing training', 'slug' => 'legacy-training', 'is_active' => true,
            'overview' => 'Module text must never generate new legacy questions during a read or application.',
        ]);
    }

    public function test_existing_admin_and_application_quiz_reads_issue_no_writes(): void
    {
        $quiz = $this->preparedQuiz();
        $application = $this->existingApplication();
        $before = $quiz->fresh()->getRawOriginal();
        $questionsBefore = $this->questionRows($quiz);
        $writes = [];
        DB::listen(static function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace|truncate|alter|drop|create)\b/i', $query->sql)) $writes[] = $query->sql;
        });

        $this->getJson('/api/admin/courses/'.$this->course->slug.'/quiz')
            ->assertOk()->assertJsonPath('quiz.id', $quiz->id)->assertJsonCount(1, 'quiz.questions');
        $this->getJson('/api/applications/'.$application->id.'/quiz')
            ->assertOk()->assertJsonPath('quiz.id', $quiz->id)->assertJsonCount(1, 'quiz.questions');

        $this->assertSame([], $writes);
        $this->assertSame($before, $quiz->fresh()->getRawOriginal());
        $this->assertSame($questionsBefore, $this->questionRows($quiz));
        Http::assertNothingSent();
    }

    public function test_legacy_regeneration_returns_conflict_without_deleting_questions_or_old_results(): void
    {
        $quiz = $this->preparedQuiz();
        $application = $this->existingApplication(['test_status' => 'completed', 'test_score' => 100, 'test_total' => 1, 'test_answers' => ['1' => 0], 'test_completed_at' => now()]);
        $beforeQuiz = $quiz->fresh()->getRawOriginal();
        $beforeQuestions = $this->questionRows($quiz);
        $beforeApplication = $application->fresh()->getRawOriginal();

        $response = $this->postJson('/api/admin/courses/'.$this->course->slug.'/quiz/generate', [])->assertConflict();
        $this->assertStringContainsString('PDFs or video transcripts', $response->json('message'));
        $this->assertStringContainsString('/admin/trainings/'.$this->course->id, $response->json('message'));
        $this->assertSame($beforeQuiz, $quiz->fresh()->getRawOriginal());
        $this->assertSame($beforeQuestions, $this->questionRows($quiz));
        $this->assertSame($beforeApplication, $application->fresh()->getRawOriginal());
        $this->assertDatabaseCount('training_tests', 0);
        Http::assertNothingSent();
    }

    public function test_missing_legacy_quiz_is_never_created_by_read_or_regeneration(): void
    {
        $this->getJson('/api/admin/courses/'.$this->course->slug.'/quiz')->assertConflict();
        $this->postJson('/api/admin/courses/'.$this->course->slug.'/quiz/generate', [])->assertConflict();
        $this->assertDatabaseCount('quizzes', 0);
        $this->assertDatabaseCount('quiz_questions', 0);
        Http::assertNothingSent();
    }

    public function test_take_application_with_a_missing_or_empty_quiz_does_not_save_a_partial_application(): void
    {
        $this->postJson('/api/applications', $this->applicationPayload())->assertConflict();
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('quizzes', 0);

        $quiz = $this->course->quiz()->create(['title' => 'Existing empty quiz', 'passing_percentage' => 70, 'is_active' => true]);
        $before = $quiz->fresh()->getRawOriginal();
        $this->postJson('/api/applications', $this->applicationPayload())->assertConflict();
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('quiz_questions', 0);
        $this->assertSame($before, $quiz->fresh()->getRawOriginal());
    }

    public function test_unprepared_existing_quiz_is_validated_before_an_application_is_saved(): void
    {
        $quiz = $this->preparedQuiz();
        $quiz->update(['is_active' => false]);
        $this->postJson('/api/applications', $this->applicationPayload())->assertConflict();
        $this->assertDatabaseCount('applications', 0);
        $quiz->update(['is_active' => true]);
        $quiz->questions()->first()->update(['correct_option_index' => 9]);
        $beforeQuestions = $this->questionRows($quiz);
        $this->postJson('/api/applications', $this->applicationPayload())->assertConflict();
        $this->assertDatabaseCount('applications', 0);
        $this->assertSame($beforeQuestions, $this->questionRows($quiz));
    }

    public function test_apply_without_test_still_succeeds_when_no_quiz_exists(): void
    {
        $response = $this->postJson('/api/applications', $this->applicationPayload(['test_option' => 'skip']))
            ->assertCreated()->assertJsonPath('application.testStatus', 'skipped')->assertJsonPath('application.testOption', 'skip');
        $this->assertArrayNotHasKey('quiz', $response->json());
        $this->assertDatabaseCount('applications', 1);
        $this->assertDatabaseCount('quizzes', 0);
        $this->assertDatabaseCount('quiz_questions', 0);
    }

    public function test_existing_quiz_remains_usable_for_application_and_submission_without_regeneration(): void
    {
        $quiz = $this->preparedQuiz();
        $beforeQuiz = $quiz->fresh()->getRawOriginal();
        $beforeQuestions = $this->questionRows($quiz);
        $response = $this->postJson('/api/applications', $this->applicationPayload())
            ->assertCreated()->assertJsonPath('application.testStatus', 'pending')
            ->assertJsonPath('quiz.id', $quiz->id)->assertJsonCount(1, 'quiz.questions');
        $this->assertArrayNotHasKey('correctOptionIndex', $response->json('quiz.questions.0'));
        $questionId = $response->json('quiz.questions.0.id');
        $this->postJson('/api/applications/'.$response->json('application.id').'/quiz/submit', ['answers' => [(string) $questionId => 0]])
            ->assertOk()->assertJsonPath('application.testStatus', 'completed')->assertJsonPath('passed', true);
        $this->assertSame($beforeQuiz, $quiz->fresh()->getRawOriginal());
        $this->assertSame($beforeQuestions, $this->questionRows($quiz));
        $this->assertDatabaseCount('quizzes', 1);
        $this->assertDatabaseCount('quiz_questions', 1);
        $this->assertDatabaseCount('applications', 1);
        Http::assertNothingSent();
    }

    public function test_two_of_three_correct_answers_do_not_pass_a_67_percent_threshold(): void
    {
        $quiz = $this->preparedQuiz();
        $quiz->update(['passing_percentage' => 67]);
        foreach ([2, 3] as $number) {
            $quiz->questions()->create([
                'question_text' => 'Existing question '.$number, 'options' => ['Correct', 'Incorrect'],
                'correct_option_index' => 0, 'sort_order' => $number,
            ]);
        }
        $ids = $quiz->questions()->pluck('id')->all();
        $application = $this->existingApplication();
        $this->postJson('/api/applications/'.$application->id.'/quiz/submit', [
            'answers' => [(string) $ids[0] => 0, (string) $ids[1] => 0, (string) $ids[2] => 1],
        ])->assertOk()->assertJsonPath('correctAnswers', 2)->assertJsonPath('questionCount', 3)
            ->assertJsonPath('passingPercentage', 67)->assertJsonPath('application.testScore', 66)
            ->assertJsonPath('passed', false);
        $this->assertSame(66, $application->fresh()->test_score);
    }

    public function test_fractional_option_indexes_are_rejected_without_saving_a_result(): void
    {
        $quiz = $this->preparedQuiz();
        $questionId = $quiz->questions()->first()->id;
        $application = $this->existingApplication();
        $before = $application->fresh()->getRawOriginal();
        foreach ([0.5, '0.5'] as $fraction) {
            $this->postJson('/api/applications/'.$application->id.'/quiz/submit', [
                'answers' => [(string) $questionId => $fraction],
            ])->assertUnprocessable();
            $this->assertSame($before, $application->fresh()->getRawOriginal());
        }
    }

    public function test_second_submission_cannot_replace_the_first_completed_application_result(): void
    {
        $quiz = $this->preparedQuiz();
        $questionId = $quiz->questions()->first()->id;
        $application = $this->existingApplication();
        $this->postJson('/api/applications/'.$application->id.'/quiz/submit', [
            'answers' => [(string) $questionId => 0],
        ])->assertOk()->assertJsonPath('application.testScore', 100);
        $firstResult = $application->fresh()->getRawOriginal();
        $this->postJson('/api/applications/'.$application->id.'/quiz/submit', [
            'answers' => [(string) $questionId => 1],
        ])->assertConflict();
        $this->assertSame($firstResult, $application->fresh()->getRawOriginal());
        $this->assertDatabaseCount('applications', 1);
    }

    private function preparedQuiz(): Quiz
    {
        $quiz = $this->course->quiz()->create(['title' => 'Previously prepared application quiz', 'passing_percentage' => 70, 'is_active' => true]);
        $quiz->questions()->create([
            'question_text' => 'What should be verified before payment?', 'options' => ['Land ownership', 'The weather'],
            'correct_option_index' => 0, 'explanation' => 'Existing answer explanation.', 'sort_order' => 1,
        ]);
        return $quiz;
    }

    private function existingApplication(array $overrides = []): PortalApplication
    {
        return PortalApplication::create(array_replace([
            'user_id' => $this->user->id, 'course_id' => $this->course->id, 'name' => 'Existing applicant',
            'email' => 'existing@example.test', 'phone' => 'test-phone', 'test_option' => 'take',
            'test_status' => 'pending', 'submitted_at' => now(),
        ], $overrides));
    }

    private function applicationPayload(array $overrides = []): array
    {
        return array_replace([
            'name' => 'New applicant', 'email' => 'new-applicant@example.test', 'phone' => 'test-phone',
            'field' => $this->course->slug, 'message' => 'Test application', 'test_option' => 'take',
        ], $overrides);
    }

    private function questionRows(Quiz $quiz): array
    {
        return DB::table('quiz_questions')->where('quiz_id', $quiz->id)->orderBy('id')->get()
            ->map(static fn (object $row): array => (array) $row)->all();
    }
}
