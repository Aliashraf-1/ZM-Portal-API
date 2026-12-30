<?php

namespace Tests\Feature;

use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingResource;
use App\Models\TrainingRole;
use App\Models\User;
use App\Services\TrainingGenerationSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

class PrivatePdfDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private TrainingCourse $module;
    private User $admin;
    private User $learner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->module = TrainingCourse::create([
            'slug' => 'private-documents', 'title' => 'Private documents', 'estimated_minutes' => 1, 'sort_order' => 1,
        ]);
        $this->admin = User::create([
            'name' => 'PDF administrator', 'email' => 'pdf-admin@example.test', 'password' => 'test-password', 'role' => 'admin',
        ]);
        $this->learner = User::create([
            'name' => 'PDF learner', 'email' => 'pdf-learner@example.test', 'password' => 'test-password', 'role' => 'user',
        ]);
    }

    public function test_document_endpoint_requires_authentication_even_with_a_known_id_and_range(): void
    {
        $resource = $this->pdf();
        $this->get($this->endpoint($resource), ['Range' => 'bytes=0-4'])
            ->assertUnauthorized()->assertHeader('Content-Type', 'application/json');
        $this->assertDatabaseCount('training_progress', 0);
    }

    public function test_admin_receives_the_original_private_pdf_with_safe_headers_and_no_record_changes(): void
    {
        $resource = $this->pdf();
        $before = $resource->fresh()->getRawOriginal();
        // An unrelated public file at the same relative name must never be used.
        Storage::disk('public')->put($resource->file_path, 'Public decoy, not the private PDF.');
        Sanctum::actingAs($this->admin);
        $response = $this->get($this->endpoint($resource))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Accept-Ranges', 'bytes')
            ->assertHeader('Vary')
            ->assertHeader('Content-Disposition', 'inline; filename=private-lesson.pdf');
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertContains('Authorization', array_map('trim', explode(',', $response->headers->get('Vary'))));
        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);
        $this->assertSame(realpath(Storage::disk('local')->path($resource->file_path)), $response->baseResponse->getFile()->getRealPath());
        $this->assertSame($this->pdfBytes(), file_get_contents($response->baseResponse->getFile()->getPathname()));
        $this->assertSame($before, $resource->fresh()->getRawOriginal());
        $this->assertDatabaseCount('training_progress', 0);
    }

    public function test_private_pdf_supports_range_and_head_without_exposing_the_whole_file(): void
    {
        $resource = $this->pdf();
        Sanctum::actingAs($this->learner);
        $range = $this->get($this->endpoint($resource), ['Range' => 'bytes=0-4'])
            ->assertStatus(206)->assertHeader('Content-Length', '5')
            ->assertHeader('Content-Range', 'bytes 0-4/'.strlen($this->pdfBytes()));
        ob_start();
        $range->baseResponse->sendContent();
        $body = ob_get_clean();
        $this->assertSame('%PDF-', $body);
        $head = $this->head($this->endpoint($resource))->assertOk()
            ->assertHeader('Content-Length', (string) strlen($this->pdfBytes()));
        ob_start();
        $head->baseResponse->sendContent();
        $this->assertSame('', ob_get_clean());
        $this->get($this->endpoint($resource), ['Range' => 'bytes=99999999-'])
            ->assertStatus(416)->assertHeader('Content-Range', 'bytes */'.strlen($this->pdfBytes()));
    }

    public function test_real_bearer_token_can_read_a_pdf_and_revocation_blocks_the_next_request(): void
    {
        $resource = $this->pdf();
        $token = $this->learner->createToken('pdf-viewer-test');
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'Range' => 'bytes=0-4'];
        $this->get($this->endpoint($resource), $headers)->assertStatus(206);
        $token->accessToken->delete();
        $this->app['auth']->forgetGuards();
        $this->get($this->endpoint($resource), $headers)->assertUnauthorized();
    }

    public function test_current_role_authorization_is_checked_for_every_pdf_request(): void
    {
        $section = $this->module->subsections()->create(['slug' => 'assigned', 'title' => 'Assigned section']);
        $role = TrainingRole::create(['name' => 'Assigned role', 'slug' => 'assigned-role']);
        $role->sections()->attach($section);
        $resource = $this->pdf(['subsection_id' => $section->id]);
        Sanctum::actingAs($this->learner);
        $this->get($this->endpoint($resource))->assertForbidden();
        $this->learner->roles()->attach($role);
        $this->get($this->endpoint($resource))->assertOk();
        $this->learner->roles()->detach($role);
        $this->get($this->endpoint($resource), ['Range' => 'bytes=0-4'])->assertForbidden();
        Sanctum::actingAs($this->admin);
        $this->get($this->endpoint($resource))->assertOk();
    }

    public function test_time_locked_resources_remain_forbidden_until_their_existing_gate_is_met(): void
    {
        $prior = $this->module->allResources()->create([
            'type' => 'pdf', 'title' => 'Required previous lesson', 'url' => 'https://files.example.test/previous.pdf',
            'required_minutes' => 1, 'sort_order' => 1,
        ]);
        $resource = $this->pdf(['sort_order' => 2]);
        Sanctum::actingAs($this->learner);
        $this->get($this->endpoint($resource))->assertForbidden();
        TrainingProgress::create([
            'user_id' => $this->learner->id, 'course_id' => $this->module->id,
            'resource_id' => $prior->id, 'scope_key' => 'resource:'.$prior->id, 'seconds_spent' => 60,
        ]);
        $this->get($this->endpoint($resource))->assertOk();
    }

    public function test_locked_or_inactive_modules_and_inactive_sections_remain_forbidden(): void
    {
        $later = TrainingCourse::create([
            'slug' => 'later-private', 'title' => 'Later module', 'estimated_minutes' => 1, 'sort_order' => 2,
        ]);
        $resource = $this->pdf(['course_id' => $later->id]);
        Sanctum::actingAs($this->learner);
        $this->get($this->endpoint($resource))->assertForbidden();
        $this->module->forceFill(['is_active' => false])->save();
        $this->get($this->endpoint($resource))->assertOk();
        $later->forceFill(['is_active' => false])->save();
        $this->get($this->endpoint($resource))->assertForbidden();
        $later->forceFill(['is_active' => true])->save();
        $section = $later->subsections()->create(['slug' => 'hidden', 'title' => 'Hidden section', 'is_active' => false]);
        $resource->forceFill(['subsection_id' => $section->id])->save();
        $this->get($this->endpoint($resource))->assertForbidden();
        Sanctum::actingAs($this->admin);
        $this->get($this->endpoint($resource))->assertOk();
    }

    #[DataProvider('unavailableStoredFiles')]
    public function test_missing_files_unsupported_disks_and_unsafe_paths_fail_without_a_public_fallback(array $attributes): void
    {
        $resource = $this->pdf();
        $resource->forceFill($attributes)->save();
        Sanctum::actingAs($this->admin);
        $response = $this->get($this->endpoint($resource))->assertNotFound()
            ->assertHeader('Content-Type', 'application/json');
        $this->assertStringNotContainsString(storage_path(), $response->getContent());
    }

    public static function unavailableStoredFiles(): array
    {
        return [
            'missing private file' => [['file_path' => 'training/999/missing.pdf']],
            'unknown disk' => [['storage_disk' => 'unconfigured-private']],
            'parent traversal' => [['file_path' => 'training/../secrets.pdf']],
            'absolute path' => [['file_path' => '/etc/passwd']],
            'backslash path' => [['file_path' => 'training\\..\\secrets.pdf']],
            'non-PDF resource' => [['type' => 'image']],
        ];
    }

    public function test_invalid_pdf_bytes_return_an_actionable_json_error(): void
    {
        $resource = $this->pdf();
        Storage::disk('local')->put($resource->file_path, '<html><body>Not a PDF</body></html>');
        Sanctum::actingAs($this->learner);
        $this->get($this->endpoint($resource))->assertUnprocessable()
            ->assertJsonPath('message', 'The stored file is not a readable PDF. Contact an administrator to replace the document.');
    }

    public function test_private_pdf_api_urls_use_authentication_while_public_upload_urls_stay_unchanged(): void
    {
        $private = $this->pdf();
        $public = $this->pdf(['title' => 'Public lesson', 'file_path' => 'training/'.$this->module->id.'/public.pdf', 'sort_order' => 2]);
        $public->forceFill(['storage_disk' => 'public'])->save();
        Sanctum::actingAs($this->admin);
        $response = $this->getJson('/api/admin/training-modules/'.$this->module->id.'/resources')->assertOk();
        $resources = collect($response->json('resources'))->keyBy('id');
        $this->assertSame($this->endpoint($private), $resources[$private->id]['url']);
        $this->assertNull($resources[$private->id]['public_url']);
        $this->assertSame('/storage/'.$public->file_path, $resources[$public->id]['url']);
        $this->getJson('/api/admin/courses/'.$this->module->slug)->assertOk()
            ->assertJsonPath('course.resources.0.url', $this->endpoint($private));
        Sanctum::actingAs($this->learner);
        $this->getJson('/api/training/courses/'.$this->module->slug)->assertOk()
            ->assertJsonPath('course.resources.0.url', $this->endpoint($private))
            ->assertJsonPath('course.resources.0.publicUrl', null);
    }

    public function test_pdf_generation_reads_the_recorded_private_disk_without_moving_or_rewriting_the_file(): void
    {
        $resource = $this->pdf();
        $before = $resource->fresh()->getRawOriginal();
        Storage::disk('public')->put($resource->file_path, 'Public decoy');
        $sources = app(TrainingGenerationSource::class)->collect($this->module, [$resource->id], []);
        $this->assertStringContainsString('A buyer must verify land ownership', $sources[0]['text']);
        $this->assertSame($this->pdfBytes(), Storage::disk('local')->get($resource->file_path));
        $this->assertSame('Public decoy', Storage::disk('public')->get($resource->file_path));
        $this->assertSame($before, $resource->fresh()->getRawOriginal());
        $this->assertDatabaseCount('training_tests', 0);
    }

    private function pdf(array $attributes = []): TrainingResource
    {
        $resource = TrainingResource::create(array_merge([
            'course_id' => $this->module->id, 'type' => 'pdf', 'source' => 'upload',
            'title' => 'Private lesson', 'file_path' => 'training/'.$this->module->id.'/private.pdf',
            'mime_type' => 'application/pdf', 'sort_order' => 1,
        ], $attributes));
        $resource->forceFill(['storage_disk' => 'local'])->save();
        Storage::disk('local')->put($resource->file_path, $this->pdfBytes());
        return $resource;
    }

    private function endpoint(TrainingResource $resource): string
    {
        return '/api/training/resources/'.$resource->id.'/content';
    }

    private function pdfBytes(): string
    {
        return file_get_contents(__DIR__.'/../Fixtures/generation-source.pdf');
    }
}
