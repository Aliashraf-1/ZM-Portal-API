<?php

namespace Tests\Feature;

use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingQuestion;
use App\Models\TrainingResource;
use App\Models\TrainingTest;
use App\Models\TrainingTestAttempt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrainingPortalAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_learner_time_requires_the_current_resource_and_is_capped_by_server_elapsed_time(): void
    {
        $learner = $this->user();
        $course = $this->course();
        $first = $this->resource($course, 'pdf', 'First PDF', 0);
        $second = $this->resource($course, 'video', 'Second video', 1);

        $this->actingAs($learner, 'sanctum');

        $this->postJson('/api/training/progress/heartbeat', [
            'course_slug' => $course->slug,
            'seconds' => 120,
        ])->assertUnprocessable();

        $this->postJson('/api/training/progress/heartbeat', [
            'course_slug' => $course->slug,
            'resource_id' => $second->id,
            'seconds' => 120,
        ])->assertForbidden();

        $this->postJson('/api/training/progress/heartbeat', [
            'course_slug' => $course->slug,
            'resource_id' => $first->id,
            'seconds' => 120,
        ])->assertOk()->assertJsonPath('creditedSeconds', 0);

        $this->travel(180)->seconds();

        $this->postJson('/api/training/progress/heartbeat', [
            'course_slug' => $course->slug,
            'resource_id' => $first->id,
            'seconds' => 120,
        ])->assertOk()
            ->assertJsonPath('creditedSeconds', 120)
            ->assertJsonPath('resourceCompleted', true);

        $this->assertSame(120, (int) TrainingProgress::query()
            ->where('user_id', $learner->id)
            ->where('course_id', $course->id)
            ->where('scope_key', 'resource:'.$first->id)
            ->value('seconds_spent'));

        $this->postJson('/api/training/progress/heartbeat', [
            'course_slug' => $course->slug,
            'resource_id' => $second->id,
            'seconds' => 120,
        ])->assertOk();
    }

    public function test_learner_test_attempt_is_resumable_server_backed_and_limited(): void
    {
        $learner = $this->user();
        $course = $this->course();
        $test = TrainingTest::create([
            'course_id' => $course->id,
            'title' => 'Module assessment',
            'pass_percentage' => 70,
            'is_published' => true,
            'max_attempts' => 1,
            'show_answers_after_submit' => false,
        ]);
        $question = TrainingQuestion::create([
            'training_test_id' => $test->id,
            'question' => 'Which answer is correct?',
            'question_type' => 'multiple_choice',
            'options' => ['Correct', 'Incorrect'],
            'correct_answer' => 'Correct',
            'points' => 1,
            'sort_order' => 0,
        ]);
        $test->forceFill([
            'published_snapshot' => [
                'title' => 'Module assessment',
                'pass_percentage' => 70,
                'max_attempts' => 1,
                'show_answers_after_submit' => false,
                'questions' => [[
                    'id' => $question->id,
                    'question' => $question->question,
                    'question_type' => $question->question_type,
                    'options' => $question->options,
                    'correct_answer' => $question->correct_answer,
                    'points' => 1,
                    'sort_order' => 0,
                ]],
            ],
        ])->save();

        $this->actingAs($learner, 'sanctum');

        $start = $this->postJson('/api/training/courses/'.$course->slug.'/test/start')
            ->assertOk()
            ->assertJsonMissingPath('test.questions.0.correct_answer')
            ->assertJsonPath('attemptNumber', 1);
        $attemptId = $start->json('attemptId');

        $this->getJson('/api/training/courses/'.$course->slug.'/test')
            ->assertOk()
            ->assertJsonPath('test.hasInProgressAttempt', true);

        $this->postJson('/api/training/courses/'.$course->slug.'/test/submit', [
            'attempt_id' => $attemptId,
            'answers' => [(string) $question->id => 'Correct'],
        ])->assertOk()
            ->assertJsonPath('result.score', 100)
            ->assertJsonPath('result.passed', true);

        $this->assertDatabaseHas('training_test_attempts', [
            'id' => $attemptId,
            'user_id' => $learner->id,
            'status' => 'submitted',
            'score' => 100,
            'passed' => true,
        ]);

        $this->postJson('/api/training/courses/'.$course->slug.'/test/start')
            ->assertStatus(409);
    }

    public function test_admin_analytics_requires_admin_authorization(): void
    {
        $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/admin/training-analytics')
            ->assertForbidden();

        $this->actingAs($this->user('admin'), 'sanctum')
            ->getJson('/api/admin/training-analytics')
            ->assertOk();
    }

    public function test_only_admins_can_publish_tests_and_learners_receive_the_frozen_snapshot(): void
    {
        $learner = $this->user();
        $admin = $this->user('admin');
        $course = $this->course();
        $test = TrainingTest::create([
            'course_id' => $course->id,
            'title' => 'Draft assessment',
            'pass_percentage' => 70,
            'is_published' => false,
        ]);
        $question = TrainingQuestion::create([
            'training_test_id' => $test->id,
            'question' => 'Original question',
            'question_type' => 'multiple_choice',
            'options' => ['A', 'B'],
            'correct_answer' => 'A',
            'points' => 1,
            'sort_order' => 0,
        ]);

        $this->actingAs($learner, 'sanctum')
            ->postJson('/api/admin/training-modules/'.$course->id.'/test/publish')
            ->assertForbidden();

        $this->getJson('/api/training/courses/'.$course->slug.'/test')
            ->assertNotFound();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/training-modules/'.$course->id.'/test/publish')
            ->assertOk();

        $question->update(['question' => 'Changed draft question']);

        $this->actingAs($learner, 'sanctum')
            ->getJson('/api/training/courses/'.$course->slug.'/test')
            ->assertOk()
            ->assertJsonPath('test.questions.0.question', 'Original question');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/training-modules/'.$course->id.'/test/unpublish')
            ->assertOk();

        $this->actingAs($learner, 'sanctum')
            ->getJson('/api/training/courses/'.$course->slug.'/test')
            ->assertNotFound();
    }

    public function test_an_in_progress_attempt_can_resume_and_submit_after_test_unpublishing(): void
    {
        $learner = $this->user();
        $admin = $this->user('admin');
        $course = $this->course();
        $test = TrainingTest::create([
            'course_id' => $course->id,
            'title' => 'Assessment with active attempt',
            'pass_percentage' => 70,
            'is_published' => false,
        ]);
        $question = TrainingQuestion::create([
            'training_test_id' => $test->id,
            'question' => 'Frozen question',
            'question_type' => 'multiple_choice',
            'options' => ['A', 'B'],
            'correct_answer' => 'A',
            'points' => 1,
            'sort_order' => 0,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/training-modules/'.$course->id.'/test/publish')
            ->assertOk();

        $this->actingAs($learner, 'sanctum');
        $attemptId = $this->postJson('/api/training/courses/'.$course->slug.'/test/start')
            ->assertOk()
            ->json('attemptId');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/training-modules/'.$course->id.'/test/unpublish')
            ->assertOk();

        $this->actingAs($learner, 'sanctum')
            ->getJson('/api/training/courses/'.$course->slug.'/test')
            ->assertOk()
            ->assertJsonPath('test.questions.0.question', 'Frozen question')
            ->assertJsonPath('test.hasInProgressAttempt', true);

        $this->postJson('/api/training/courses/'.$course->slug.'/test/start')
            ->assertOk()
            ->assertJsonPath('attemptId', $attemptId);

        $this->postJson('/api/training/courses/'.$course->slug.'/test/submit', [
            'attempt_id' => $attemptId,
            'answers' => [(string) $question->id => 'A'],
        ])->assertOk()
            ->assertJsonPath('result.score', 100)
            ->assertJsonPath('result.attemptsRemaining', null);
    }

    private function user(string $role = 'learner'): User
    {
        static $userNumber = 0;
        $userNumber++;

        return User::create([
            'name' => 'Test user '.$userNumber,
            'email' => 'learner'.$userNumber.'@example.test',
            'password' => 'test-password',
            'role' => $role,
        ]);
    }

    private function course(): TrainingCourse
    {
        static $courseNumber = 0;
        $courseNumber++;

        return TrainingCourse::create([
            'slug' => 'training-'.$courseNumber,
            'title' => 'Training '.$courseNumber,
            'estimated_minutes' => 1,
            'sort_order' => $courseNumber,
            'is_active' => true,
        ]);
    }

    private function resource(TrainingCourse $course, string $type, string $title, int $order): TrainingResource
    {
        return TrainingResource::create([
            'course_id' => $course->id,
            'type' => $type,
            'source' => 'url',
            'title' => $title,
            'url' => 'https://media.example.test/'.$order,
            'sort_order' => $order,
            'duration_minutes' => 1,
        ]);
    }
}
