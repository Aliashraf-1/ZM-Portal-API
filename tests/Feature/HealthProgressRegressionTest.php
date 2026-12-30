<?php

namespace Tests\Feature;

use App\Models\TrainingActivityEvent;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingResource;
use App\Models\TrainingRole;
use App\Models\TrainingSubsection;
use App\Models\TrainingTest;
use App\Models\TrainingTestAttempt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HealthProgressRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function learner(): User
    {
        return User::create(['name' => 'Test learner', 'email' => 'learner@example.test', 'password' => 'test-only-password', 'role' => 'user']);
    }

    private function course(): TrainingCourse
    {
        return TrainingCourse::create(['slug' => 'health-training', 'title' => 'Training', 'estimated_minutes' => 1, 'sort_order' => 1, 'is_active' => true]);
    }

    public function test_health_checks_are_read_only_and_public_output_has_no_internal_details(): void
    {
        $user = $this->learner();
        $course = $this->course();
        TrainingProgress::create(['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => 'course', 'seconds_spent' => 60, 'test_passed' => true]);
        $before = DB::table('training_progress')->get()->toJson();

        $this->getJson('/api/health')->assertOk()->assertExactJson([
            'status' => 'ok', 'release' => '2026-12-30-ai-assessment-engine',
        ])->assertHeader('Cache-Control', 'no-store, private');
        $this->artisan('portal:health')->assertSuccessful();
        $this->assertSame($before, DB::table('training_progress')->get()->toJson());
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('training_test_attempts', 0);
    }

    public function test_missing_schema_produces_readiness_failure_without_attempting_repairs(): void
    {
        Schema::drop('training_role_sections');
        $this->getJson('/api/health')->assertStatus(503)->assertExactJson([
            'status' => 'unavailable', 'release' => '2026-12-30-ai-assessment-engine',
        ]);
        $this->assertFalse(Schema::hasTable('training_role_sections'));
    }

    public function test_resource_time_infers_its_section_and_cannot_be_double_credited(): void
    {
        $this->travelTo(now()->startOfSecond());
        $user = $this->learner();
        Sanctum::actingAs($user);
        $course = $this->course();
        $section = TrainingSubsection::create(['course_id' => $course->id, 'slug' => 'intro', 'title' => 'Intro', 'estimated_minutes' => 1, 'sort_order' => 0, 'is_active' => true]);
        $resource = TrainingResource::create(['course_id' => $course->id, 'subsection_id' => $section->id, 'type' => 'pdf', 'title' => 'Document', 'source' => 'url', 'url' => 'https://example.test/doc.pdf', 'required_minutes' => 1, 'sort_order' => 0]);
        TrainingProgress::create(['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => 'course', 'seconds_spent' => 0, 'last_activity_at' => now()->subSeconds(15)]);
        $payload = ['course_slug' => $course->slug, 'resource_id' => $resource->id, 'seconds' => 60];

        $this->postJson('/api/training/progress/heartbeat', $payload)->assertOk()->assertJsonPath('creditedSeconds', 15)->assertJsonPath('sectionSlug', 'intro');
        $this->postJson('/api/training/progress/heartbeat', $payload)->assertOk()->assertJsonPath('creditedSeconds', 0);
        $this->assertDatabaseHas('training_progress', ['scope_key' => 'resource:'.$resource->id, 'subsection_id' => $section->id, 'seconds_spent' => 15]);
        $this->assertSame(15, (int) TrainingProgress::where('user_id', $user->id)->sum('seconds_spent'));
    }

    public function test_heartbeat_rejects_a_role_hidden_resource_without_creating_progress(): void
    {
        $user = $this->learner();
        Sanctum::actingAs($user);
        $course = $this->course();
        TrainingSubsection::create(['course_id' => $course->id, 'slug' => 'public', 'title' => 'Public', 'estimated_minutes' => 1, 'sort_order' => 0, 'is_active' => true]);
        $private = TrainingSubsection::create(['course_id' => $course->id, 'slug' => 'private', 'title' => 'Private', 'estimated_minutes' => 1, 'sort_order' => 1, 'is_active' => true]);
        $role = TrainingRole::create(['name' => 'Restricted', 'slug' => 'restricted']);
        $role->sections()->attach($private->id);
        $resource = TrainingResource::create(['course_id' => $course->id, 'subsection_id' => $private->id, 'type' => 'pdf', 'title' => 'Private PDF', 'source' => 'url', 'url' => 'https://example.test/private.pdf']);

        $this->postJson('/api/training/progress/heartbeat', ['course_slug' => $course->slug, 'resource_id' => $resource->id, 'seconds' => 15])->assertForbidden();
        $this->assertDatabaseCount('training_progress', 0);
        $this->assertDatabaseCount('training_activity_events', 0);
    }

    public function test_existing_pdf_progress_with_a_missing_section_retains_earned_time_when_reading_resumes(): void
    {
        $this->travelTo(now()->startOfSecond());
        $user = $this->learner();
        Sanctum::actingAs($user);
        $course = $this->course();
        $section = TrainingSubsection::create(['course_id' => $course->id, 'slug' => 'intro', 'title' => 'Intro', 'estimated_minutes' => 1, 'is_active' => true]);
        $resource = TrainingResource::create([
            'course_id' => $course->id, 'subsection_id' => $section->id, 'type' => 'pdf',
            'title' => 'Document', 'source' => 'url', 'url' => 'https://example.test/doc.pdf', 'required_minutes' => 1,
        ]);
        $completedAt = now()->subDay();
        $existing = TrainingProgress::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => 'resource:'.$resource->id,
            'resource_id' => $resource->id, 'subsection_id' => null, 'seconds_spent' => 120,
            'completed_at' => $completedAt, 'last_activity_at' => now()->subSeconds(15),
        ]);

        $this->postJson('/api/training/progress/heartbeat', [
            'course_slug' => $course->slug, 'resource_id' => $resource->id, 'seconds' => 15,
        ])->assertOk()->assertJsonPath('creditedSeconds', 15)
            ->assertJsonPath('resourceSeconds', 135)->assertJsonPath('sectionSeconds', 135);

        $this->assertDatabaseHas('training_progress', [
            'id' => $existing->id, 'resource_id' => $resource->id, 'subsection_id' => $section->id, 'seconds_spent' => 135,
        ]);
        $this->assertTrue($existing->fresh()->completed_at->equalTo($completedAt));
        $this->assertSame(135, (int) TrainingProgress::where('user_id', $user->id)->sum('seconds_spent'));
    }

    public function test_admin_review_uses_saved_attempt_snapshot_without_regrading_or_writing_it(): void
    {
        $learner = $this->learner();
        $admin = User::create(['name' => 'Test admin', 'email' => 'admin@example.test', 'password' => 'test-only-password', 'role' => 'admin']);
        Sanctum::actingAs($admin);
        $course = $this->course();
        $test = TrainingTest::create(['course_id' => $course->id, 'title' => 'Edited title', 'pass_percentage' => 90, 'is_published' => true, 'placement_type' => 'module']);
        $attempt = TrainingTestAttempt::create([
            'user_id' => $learner->id, 'training_test_id' => $test->id, 'course_id' => $course->id,
            'test_title' => 'Original title', 'attempt_number' => 1, 'status' => 'completed',
            'score' => 79, 'points_earned' => 199, 'points_total' => 250, 'passed' => true,
            'answers' => ['12' => 'A'], 'question_snapshot' => [],
            'result_snapshot' => ['score' => 79.6, 'passed' => true, 'questions' => [['id' => 12, 'question' => 'Original question', 'answer' => 'A', 'isCorrect' => true, 'points' => 1, 'earnedPoints' => 1]]],
            'started_at' => now(), 'submitted_at' => now(),
        ]);
        $before = DB::table('training_test_attempts')->where('id', $attempt->id)->first();

        $this->getJson('/api/admin/users/'.$learner->id)->assertOk()
            ->assertJsonPath('testAttemptsTotal', 1)
            ->assertJsonPath('testAttempts.0.title', 'Original title')
            ->assertJsonPath('testAttempts.0.score', 79.6)
            ->assertJsonPath('testAttempts.0.passed', true)
            ->assertJsonPath('testAttempts.0.questions.0.question', 'Original question');
        $this->assertEquals($before, DB::table('training_test_attempts')->where('id', $attempt->id)->first());
    }
    public function test_history_reads_real_document_progress_and_events_without_revealing_hidden_roles_or_other_users(): void
    {
        $user = $this->learner();
        $other = User::create(['name' => 'Other', 'email' => 'other-history@example.test', 'password' => 'test-only-password', 'role' => 'user']);
        Sanctum::actingAs($user);
        $course = $this->course();
        $visible = $course->subsections()->create(['slug' => 'visible', 'title' => 'Visible section', 'is_active' => true]);
        $hidden = $course->subsections()->create(['slug' => 'hidden', 'title' => 'Hidden section', 'is_active' => true]);
        $role = TrainingRole::create(['name' => 'Restricted', 'slug' => 'restricted-history']);
        $role->sections()->attach($hidden->id);
        $pdf = $course->allResources()->create(['subsection_id' => $visible->id, 'type' => 'pdf', 'title' => 'Visible reading', 'source' => 'url', 'url' => 'https://example.test/visible.pdf', 'required_minutes' => 1]);
        $pending = $course->allResources()->create(['subsection_id' => $visible->id, 'type' => 'pdf', 'title' => 'Pending reading', 'source' => 'url', 'url' => 'https://example.test/pending.pdf', 'required_minutes' => 2]);
        $restricted = $course->allResources()->create(['subsection_id' => $hidden->id, 'type' => 'pdf', 'title' => 'Hidden reading', 'source' => 'url', 'url' => 'https://example.test/hidden.pdf']);
        TrainingProgress::create(['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => 'resource:'.$pdf->id, 'resource_id' => $pdf->id, 'subsection_id' => $visible->id, 'seconds_spent' => 60, 'completed_at' => now()->subDay(), 'last_activity_at' => now()]);
        foreach ([[$user, $pdf, $visible], [$user, $restricted, $hidden], [$other, $pdf, $visible]] as [$owner, $resource, $section]) {
            TrainingActivityEvent::create(['user_id' => $owner->id, 'course_id' => $course->id, 'resource_id' => $resource->id, 'subsection_id' => $section->id, 'event_type' => 'heartbeat', 'seconds_credited' => 15, 'client_seconds' => 15]);
        }
        $before = DB::table('training_progress')->orderBy('id')->get()->toJson();
        $beforeEvents = DB::table('training_activity_events')->orderBy('id')->get()->toJson();
        $result = $this->getJson('/api/training/history')->assertOk()
            ->assertJsonCount(2, 'documents')->assertJsonCount(1, 'activity')
            ->assertJsonPath('activity.0.resourceTitle', 'Visible reading')->assertJsonPath('trend.0.seconds', 15)
            ->assertJsonMissing(['title' => 'Hidden reading']);
        $byId = collect($result->json('documents'))->keyBy('id');
        $this->assertSame('completed', $byId[$pdf->id]['status']);
        $this->assertNotNull($byId[$pdf->id]['recordedCompletionAt']);
        $this->assertSame('pending', $byId[$pending->id]['status']);
        $this->assertNull($byId[$pending->id]['recordedCompletionAt']);
        $this->assertArrayNotHasKey('url', $byId[$pdf->id]);
        $this->assertSame($before, DB::table('training_progress')->orderBy('id')->get()->toJson());
        $this->assertSame($beforeEvents, DB::table('training_activity_events')->orderBy('id')->get()->toJson());
    }

}
