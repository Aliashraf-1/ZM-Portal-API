<?php

namespace Tests\Feature;

use App\Models\TrainingCourse;
use App\Models\TrainingResource;
use App\Models\TrainingProgress;
use App\Models\TrainingVideoProgress;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VideoLifecycleRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_unique_watched_intervals_cannot_be_replayed_and_position_does_not_grant_time(): void
    {
        $this->travelTo(now()->startOfSecond());
        $user = User::create(['name' => 'Video fixture', 'email' => 'video-fixture@example.test', 'password' => 'test-only', 'role' => 'user']);
        $this->withToken($user->createToken('isolated-test')->plainTextToken);
        $course = TrainingCourse::create(['slug' => 'video-lifecycle', 'title' => 'Video fixture', 'estimated_minutes' => 1, 'is_active' => true, 'sort_order' => 1]);
        $video = $course->allResources()->create(['type' => 'video', 'source' => 'url', 'title' => 'Video', 'url' => 'https://example.test/video.mp4', 'required_minutes' => 1, 'duration_minutes' => 2, 'sort_order' => 1]);
        TrainingProgress::create(['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => 'course', 'seconds_spent' => 0, 'last_activity_at' => now()->subSeconds(15)]);
        $payload = ['course_slug' => $course->slug, 'resource_id' => $video->id, 'seconds' => 15, 'video_position_ms' => 15000,
            'video_intervals' => [['start' => 0, 'end' => 15000]]];
        $endpoint = '/api/training/progress/heartbeat';
        $this->postJson($endpoint, $payload)->assertOk()->assertJsonPath('creditedSeconds', 15);
        $this->travel(15)->seconds();
        $this->postJson($endpoint, $payload)->assertOk()->assertJsonPath('creditedSeconds', 0);
        $this->travel(15)->seconds();
        $this->postJson($endpoint, array_replace($payload, ['video_intervals' => [['start' => 90000, 'end' => 120000]]]))->assertUnprocessable();
        $this->postJson($endpoint, ['course_slug' => $course->slug, 'resource_id' => $video->id, 'seconds' => 15])->assertUnprocessable();
        $this->postJson('/api/training/resources/'.$video->id.'/position', ['position_ms' => 100000])->assertOk();
        $this->assertSame(15, (int) TrainingProgress::where('user_id', $user->id)->sum('seconds_spent'));
        $this->assertSame([[0, 15000]], TrainingVideoProgress::firstOrFail()->watched_ranges);
        $this->getJson('/api/training/courses/'.$course->slug)->assertOk()->assertJsonPath('course.resources.0.videoPositionMs', 100000);
        $this->getJson('/api/training/history')->assertOk()->assertJsonPath('videos.0.seconds', 15)->assertJsonPath('videos.0.positionMs', 100000);
    }

    public function test_private_video_ticket_requires_both_nonce_and_active_issuing_session(): void
    {
        Storage::fake('local');
        $user = User::create(['name' => 'Private video fixture', 'email' => 'private-video-fixture@example.test', 'password' => 'test-only', 'role' => 'user']);
        $token = $user->createToken('isolated-test');
        $course = TrainingCourse::create(['slug' => 'private-video', 'title' => 'Video fixture', 'estimated_minutes' => 0, 'is_active' => true, 'sort_order' => 1]);
        $video = $course->allResources()->create(['type' => 'video', 'source' => 'upload', 'title' => 'Video', 'file_path' => 'training/fixture.mp4', 'duration_minutes' => 1, 'required_minutes' => 0]);
        $video->forceFill(['storage_disk' => 'local'])->save();
        Storage::disk('local')->put($video->file_path, "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08mdat");
        $ticket = $this->withToken($token->plainTextToken)->getJson('/api/training/resources/'.$video->id.'/playback')->assertOk();
        $url = $ticket->json('url');
        $cookie = collect($ticket->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === 'zd_video_'.$video->id);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertStringStartsWith('/api/training/media/', $url);
        $this->flushHeaders()->get($url)->assertForbidden();
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())->get($url)->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $token->accessToken->delete();
        $this->get($url)->assertUnauthorized();
    }

    public function test_missing_video_table_can_be_prepared_idempotently_without_altering_existing_data(): void
    {
        $user = User::create(['name' => 'Existing learner', 'email' => 'schema-fixture@example.test', 'password' => 'test-only', 'role' => 'user']);
        $course = TrainingCourse::create(['slug' => 'schema-fixture', 'title' => 'Existing course', 'estimated_minutes' => 0, 'is_active' => true, 'sort_order' => 1]);
        $video = $course->allResources()->create(['type' => 'video', 'source' => 'url', 'title' => 'Existing video', 'url' => 'https://example.test/video.mp4', 'required_minutes' => 1]);
        TrainingProgress::create(['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => 'resource:'.$video->id, 'resource_id' => $video->id, 'seconds_spent' => 19]);
        $before = \Illuminate\Support\Facades\DB::table('training_progress')->get()->toJson();
        $beforeMigrations = \Illuminate\Support\Facades\DB::table('migrations')->get()->toJson();
        \Illuminate\Support\Facades\Schema::drop('training_video_progress');
        $this->getJson('/api/health')->assertStatus(503);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('training_video_progress'));
        $this->postJson('/api/training/resources/'.$video->id.'/position', ['position_ms' => 4000])->assertUnauthorized();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('training_video_progress'));
        $this->withToken($user->createToken('schema-fixture')->plainTextToken)
            ->postJson('/api/training/resources/'.$video->id.'/position', ['position_ms' => 4000])->assertOk();
        $this->assertSame(4000, TrainingVideoProgress::firstOrFail()->position_ms);
        $this->artisan('portal:prepare-video-progress')->assertSuccessful();
        app(\App\Services\VideoProgressSchema::class)->ensure();
        $this->assertSame(4000, TrainingVideoProgress::firstOrFail()->position_ms);
        $this->assertSame($before, \Illuminate\Support\Facades\DB::table('training_progress')->get()->toJson());
        $this->assertSame($beforeMigrations, \Illuminate\Support\Facades\DB::table('migrations')->get()->toJson());
        $this->getJson('/api/health')->assertOk();
    }

}
