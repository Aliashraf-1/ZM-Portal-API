<?php

namespace Tests\Feature;

use App\Models\TrainingCourse;
use App\Models\TrainingResource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MediaUploadRegressionTest extends TestCase
{
    use RefreshDatabase;

    private TrainingCourse $module;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->module = TrainingCourse::create(['slug' => 'media-audit', 'title' => 'Media audit']);
        $this->admin = User::create([
            'name' => 'Media administrator', 'email' => 'media-admin@example.test',
            'password' => 'test-password', 'role' => 'admin',
        ]);
    }

    #[DataProvider('uploadEndpoints')]
    public function test_pdf_upload_rejects_html_renamed_as_pdf_before_saving_anything(bool $legacy): void
    {
        Sanctum::actingAs($this->admin);
        $this->postJson($this->uploadEndpoint($legacy), [
            'type' => 'pdf', 'title' => 'Invalid document',
            'file' => UploadedFile::fake()->createWithContent('guide.pdf', '<!doctype html><html><body>This is not a PDF.</body></html>'),
        ])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('training_resources', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    #[DataProvider('uploadEndpoints')]
    public function test_pdf_upload_preserves_the_file_bytes_and_returns_a_pdf_source(bool $legacy): void
    {
        Sanctum::actingAs($this->admin);
        $bytes = file_get_contents(__DIR__.'/../Fixtures/generation-source.pdf');
        $response = $this->postJson($this->uploadEndpoint($legacy), [
            'type' => 'pdf', 'title' => 'Uploaded lesson',
            'file' => UploadedFile::fake()->createWithContent('guide.PDF', $bytes),
        ])->assertCreated();
        $resource = TrainingResource::findOrFail($response->json('resource.id'));
        $this->assertSame('application/pdf', $resource->mime_type);
        $this->assertStringEndsWith('.pdf', $resource->file_path);
        $this->assertSame($bytes, Storage::disk('public')->get($resource->file_path));
        $response->assertJsonPath('resource.url', '/storage/'.$resource->file_path);
        $this->assertDatabaseCount('training_resources', 1);
    }

    public static function uploadEndpoints(): array
    {
        return ['current editor' => [false], 'compatibility editor' => [true]];
    }

    public function test_unauthenticated_and_learner_uploads_are_rejected_without_storing_files(): void
    {
        $this->postJson($this->uploadEndpoint(false), [])->assertUnauthorized();
        $learner = User::create([
            'name' => 'Learner', 'email' => 'media-learner@example.test',
            'password' => 'test-password', 'role' => 'user',
        ]);
        Sanctum::actingAs($learner);
        $this->postJson($this->uploadEndpoint(false), [])->assertForbidden();
        $this->postJson($this->uploadEndpoint(true), [])->assertForbidden();
        $this->postJson('/api/admin/uploads/chunk', [])->assertForbidden();
        $this->postJson('/api/admin/uploads/complete', [])->assertForbidden();
        $this->assertDatabaseCount('training_resources', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_section_from_another_module_cannot_receive_an_upload(): void
    {
        Sanctum::actingAs($this->admin);
        $other = TrainingCourse::create(['slug' => 'other-media', 'title' => 'Other media']);
        $section = $other->subsections()->create(['slug' => 'other', 'title' => 'Other section']);
        $this->postJson($this->uploadEndpoint(false), [
            'type' => 'pdf', 'section_id' => $section->id,
            'file' => UploadedFile::fake()->createWithContent('guide.pdf', file_get_contents(__DIR__.'/../Fixtures/generation-source.pdf')),
        ])->assertUnprocessable()->assertJsonPath('message', 'The section does not belong to this module.');
        $this->assertDatabaseCount('training_resources', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_chunked_pdf_upload_is_owned_by_its_uploader_and_assembles_without_changing_bytes(): void
    {
        Sanctum::actingAs($this->admin);
        $uploadId = (string) Str::uuid();
        $bytes = file_get_contents(__DIR__.'/../Fixtures/generation-source.pdf');
        $split = intdiv(strlen($bytes), 2);
        foreach ([substr($bytes, 0, $split), substr($bytes, $split)] as $index => $part) {
            $this->postJson('/api/admin/uploads/chunk', [
                'upload_id' => $uploadId, 'chunk_index' => $index, 'total_chunks' => 2,
                'file' => UploadedFile::fake()->createWithContent('part.bin', $part),
            ])->assertOk()->assertJsonPath('stored', true);
        }
        $payload = [
            'upload_id' => $uploadId, 'total_chunks' => 2, 'file_name' => 'guide.pdf',
            'module_id' => $this->module->id, 'type' => 'pdf', 'title' => 'Assembled lesson',
        ];
        $otherAdmin = User::create([
            'name' => 'Other administrator', 'email' => 'other-media-admin@example.test',
            'password' => 'test-password', 'role' => 'admin',
        ]);
        Sanctum::actingAs($otherAdmin);
        $this->postJson('/api/admin/uploads/complete', $payload)->assertNotFound();
        $this->assertDatabaseCount('training_resources', 0);
        Sanctum::actingAs($this->admin);
        $response = $this->postJson('/api/admin/uploads/complete', $payload)->assertCreated();
        $resource = TrainingResource::findOrFail($response->json('resource.id'));
        $this->assertSame($bytes, Storage::disk('public')->get($resource->file_path));
        $this->assertSame('application/pdf', $resource->mime_type);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->postJson('/api/admin/uploads/complete', $payload)->assertOk()->assertJsonPath('resource.id', $resource->id);
        $this->assertDatabaseCount('training_resources', 1);
    }

    public function test_non_browser_url_schemes_are_rejected_at_creation_and_edit(): void
    {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/admin/training-modules/'.$this->module->id.'/resources', [
            'type' => 'pdf', 'title' => 'Unsupported link', 'url' => 'ftp://files.example.test/guide.pdf',
        ])->assertUnprocessable()->assertJsonValidationErrors('url');
        $resource = $this->module->allResources()->create([
            'type' => 'pdf', 'source' => 'url', 'title' => 'Existing lesson', 'url' => 'https://files.example.test/guide.pdf',
        ]);
        $before = $resource->fresh()->getRawOriginal();
        $this->putJson('/api/admin/training-resources/'.$resource->id, ['url' => 'ftp://files.example.test/guide.pdf'])
            ->assertUnprocessable()->assertJsonValidationErrors('url');
        $this->assertSame($before, $resource->fresh()->getRawOriginal());
    }

    public function test_clearing_a_link_source_is_rejected_and_does_not_break_an_existing_resource(): void
    {
        Sanctum::actingAs($this->admin);
        $resource = $this->module->allResources()->create([
            'type' => 'pdf', 'source' => 'url', 'title' => 'Existing lesson', 'url' => 'https://files.example.test/guide.pdf',
        ]);
        $before = $resource->fresh()->getRawOriginal();
        $this->putJson('/api/admin/training-resources/'.$resource->id, ['url' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('url');
        $this->assertSame($before, $resource->fresh()->getRawOriginal());
        // Unrelated metadata edits remain valid without having to resend the URL.
        $this->putJson('/api/admin/training-resources/'.$resource->id, ['title' => 'Renamed lesson'])
            ->assertOk()->assertJsonPath('resource.url', 'https://files.example.test/guide.pdf');
    }

    public function test_direct_receipt_recovers_after_lost_response_and_never_replaces_existing_bytes(): void
    {
        Sanctum::actingAs($this->admin);
        $uploadId = (string) Str::uuid();
        $bytes = file_get_contents(__DIR__.'/../Fixtures/generation-source.pdf');
        $existing = $this->module->allResources()->create([
            'type' => 'pdf', 'source' => 'upload', 'title' => 'Historical document',
            'file_path' => 'training/legacy.pdf',
        ]);
        Storage::disk('public')->put($existing->file_path, $bytes);
        $before = $existing->fresh()->getRawOriginal();
        $payload = ['upload_id' => $uploadId, 'type' => 'pdf', 'title' => 'New document', 'required_minutes' => 7];
        $first = $this->postJson($this->uploadEndpoint(false), $payload + [
            'file' => UploadedFile::fake()->createWithContent('lesson with spaces.PDF', $bytes),
        ])->assertCreated()->assertJsonPath('resource.required_minutes', 7);
        $id = $first->json('resource.id');
        $receipt = '/api/admin/training-modules/'.$this->module->id.'/uploads/'.$uploadId;
        $this->getJson($receipt)->assertOk()->assertJsonPath('resource.id', $id);
        $this->postJson($this->uploadEndpoint(false), $payload + [
            'file' => UploadedFile::fake()->createWithContent('lesson with spaces.PDF', $bytes),
        ])->assertOk()->assertJsonPath('resource.id', $id);
        $this->postJson($this->uploadEndpoint(false), $payload + [
            'file' => UploadedFile::fake()->createWithContent('lesson with spaces.PDF', $bytes."\n"),
        ])->assertConflict();
        $this->assertDatabaseCount('training_resources', 2);
        $this->assertSame($before, $existing->fresh()->getRawOriginal());
        $this->assertSame($bytes, Storage::disk('public')->get($existing->file_path));
        $this->assertSame($bytes, Storage::disk('public')->get(TrainingResource::findOrFail($id)->file_path));
        $other = User::create(['name' => 'Other', 'email' => 'other-receipt@example.test', 'password' => 'password', 'role' => 'admin']);
        Sanctum::actingAs($other);
        $this->getJson($receipt)->assertNotFound();
    }

    public function test_conflicting_chunk_cannot_overwrite_an_acknowledged_chunk(): void
    {
        Sanctum::actingAs($this->admin);
        $id = (string) Str::uuid();
        $payload = ['upload_id' => $id, 'chunk_index' => 0, 'total_chunks' => 1];
        $this->postJson('/api/admin/uploads/chunk', $payload + [
            'file' => UploadedFile::fake()->createWithContent('part.bin', 'first'),
        ])->assertOk();
        $this->postJson('/api/admin/uploads/chunk', $payload + [
            'file' => UploadedFile::fake()->createWithContent('part.bin', 'first'),
        ])->assertOk();
        $this->postJson('/api/admin/uploads/chunk', $payload + [
            'file' => UploadedFile::fake()->createWithContent('part.bin', 'different'),
        ])->assertConflict();
        $this->assertSame('first', Storage::disk('local')->get('training-chunks/'.$this->admin->id.'/'.$id.'/chunks/0.part'));
    }

    public function test_chunked_database_failure_retains_chunks_and_recovers_without_duplicate_files(): void
    {
        Sanctum::actingAs($this->admin);
        $id = (string) Str::uuid();
        $bytes = file_get_contents(__DIR__.'/../Fixtures/generation-source.pdf');
        $this->postJson('/api/admin/uploads/chunk', [
            'upload_id' => $id, 'chunk_index' => 0, 'total_chunks' => 1,
            'file' => UploadedFile::fake()->createWithContent('part.bin', $bytes),
        ])->assertOk();
        $payload = [
            'upload_id' => $id, 'total_chunks' => 1, 'module_id' => $this->module->id,
            'file_name' => 'sample.pdf', 'title' => 'Recovered document', 'type' => 'pdf',
        ];
        $fail = true;
        TrainingResource::creating(function () use (&$fail): void {
            if ($fail) throw new \RuntimeException('Isolated database failure fixture');
        });
        $this->postJson('/api/admin/uploads/complete', $payload)->assertStatus(500);
        $this->assertDatabaseCount('training_resources', 0);
        $this->assertSame($bytes, Storage::disk('local')->get('training-chunks/'.$this->admin->id.'/'.$id.'/chunks/0.part'));
        $this->assertCount(1, Storage::disk('public')->allFiles());
        $fail = false;
        $response = $this->postJson('/api/admin/uploads/complete', $payload)->assertCreated();
        $this->assertDatabaseCount('training_resources', 1);
        $this->assertCount(1, Storage::disk('public')->allFiles());
        $this->assertSame($bytes, Storage::disk('public')->get(TrainingResource::findOrFail($response->json('resource.id'))->file_path));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }


    public function test_video_chunk_checkpoint_is_read_only_owned_and_hash_checked(): void
    {
        Sanctum::actingAs($this->admin);
        $id = (string) Str::uuid();
        $bytes = 'isolated video chunk';
        $query = '?'.http_build_query(['total_chunks' => 2, 'chunk_bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]);
        $endpoint = '/api/admin/uploads/'.$id.'/chunks/0';
        $this->getJson($endpoint.$query)->assertOk()->assertJsonPath('stored', false);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->postJson('/api/admin/uploads/chunk', [
            'upload_id' => $id, 'chunk_index' => 0, 'total_chunks' => 2,
            'chunk_bytes' => strlen($bytes) + 1, 'file' => UploadedFile::fake()->createWithContent('part.bin', $bytes),
        ])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->postJson('/api/admin/uploads/chunk', [
            'upload_id' => $id, 'chunk_index' => 0, 'total_chunks' => 2,
            'chunk_bytes' => strlen($bytes), 'file' => UploadedFile::fake()->createWithContent('part.bin', $bytes),
        ])->assertOk();
        $this->getJson($endpoint.$query)->assertOk()->assertJsonPath('stored', true)->assertJsonPath('chunk_index', 0);
        $this->getJson($endpoint.'?'.http_build_query(['total_chunks' => 2, 'chunk_bytes' => strlen($bytes), 'sha256' => str_repeat('a', 64)]))->assertConflict();
        $this->assertSame($bytes, Storage::disk('local')->get('training-chunks/'.$this->admin->id.'/'.$id.'/chunks/0.part'));
        $other = User::create(['name'=>'Other uploader','email'=>'other-video-check@example.test','password'=>'test-password','role'=>'admin']);
        Sanctum::actingAs($other);
        $this->getJson($endpoint.$query)->assertOk()->assertJsonPath('stored', false);
        $learner = User::create(['name'=>'Learner','email'=>'video-check-learner@example.test','password'=>'test-password','role'=>'user']);
        Sanctum::actingAs($learner);
        $this->getJson($endpoint.$query)->assertForbidden();
        $this->assertDatabaseCount('training_resources', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_video_byte_count_mismatch_never_creates_or_replaces_a_resource(): void
    {
        Sanctum::actingAs($this->admin);
        // A minimal MP4 container signature for testing byte transport and MIME
        // inspection, not a video decoding or playback fixture.
        $bytes = hex2bin('00000018667479706d703432000000006d70343269736f6d');
        $existing = $this->module->allResources()->create([
            'type'=>'video','source'=>'upload','title'=>'Existing historical video',
            'file_path'=>'training/historical.mp4','mime_type'=>'video/mp4','duration_minutes'=>3,
        ]);
        Storage::disk('public')->put($existing->file_path, $bytes.'old');
        $before = $existing->fresh()->getRawOriginal();
        $id = (string) Str::uuid();
        $this->postJson($this->uploadEndpoint(false), [
            'upload_id'=>$id,'type'=>'video','title'=>'New video','duration_minutes'=>2,
            'file_size'=>strlen($bytes)+1,'file'=>UploadedFile::fake()->createWithContent('video.mp4',$bytes),
        ])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('training_resources', 1);
        // Concurrent requests may arrive in reverse order. Assembly must still
        // reconstruct by index and must never mutate the historical video.
        foreach ([1=>substr($bytes,12),0=>substr($bytes,0,12)] as $index=>$part) {
            $this->postJson('/api/admin/uploads/chunk', [
                'upload_id'=>$id,'chunk_index'=>$index,'total_chunks'=>2,'chunk_bytes'=>strlen($part),
                'file'=>UploadedFile::fake()->createWithContent('part.bin',$part),
            ])->assertOk();
        }
        $payload=['upload_id'=>$id,'total_chunks'=>2,'file_name'=>'video.mp4','module_id'=>$this->module->id,'type'=>'video','title'=>'New video','duration_minutes'=>2];
        $this->postJson('/api/admin/uploads/complete', $payload+['file_size'=>strlen($bytes)+1])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('training_resources', 1);
        $this->assertSame($before,$existing->fresh()->getRawOriginal());
        $this->assertSame($bytes.'old',Storage::disk('public')->get($existing->file_path));
        $this->assertTrue(Storage::disk('local')->exists('training-chunks/'.$this->admin->id.'/'.$id.'/chunks/0.part'));
        $response=$this->postJson('/api/admin/uploads/complete', $payload+['file_size'=>strlen($bytes)])->assertCreated();
        $created=TrainingResource::findOrFail($response->json('resource.id'));
        $this->assertSame($bytes,Storage::disk('public')->get($created->file_path));
        $this->postJson('/api/admin/uploads/complete', $payload+['file_size'=>strlen($bytes)])->assertOk()->assertJsonPath('resource.id',$created->id);
        $this->postJson('/api/admin/uploads/complete', $payload+['file_size'=>strlen($bytes)+1])->assertConflict();
        $this->assertSame($before,$existing->fresh()->getRawOriginal());
        $this->assertSame($bytes.'old',Storage::disk('public')->get($existing->file_path));
        $this->assertDatabaseCount('training_resources', 2);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_direct_video_limit_and_receipt_need_no_chunks(): void
    {
        Sanctum::actingAs($this->admin);
        $id = (string) Str::uuid();
        $payload = ['upload_id'=>$id,'type'=>'video','title'=>'Direct video','duration_minutes'=>2];
        // Fake reported size tests the policy without allocating a gigabyte.
        $this->postJson($this->uploadEndpoint(false), $payload + [
            'file'=>UploadedFile::fake()->create('large.mp4', 1048577, 'video/mp4'),
        ])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('training_resources', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());

        $bytes = hex2bin('00000018667479706d703432000000006d70343269736f6d');
        $response = $this->postJson($this->uploadEndpoint(false), $payload + [
            'file_size'=>strlen($bytes),
            'file'=>UploadedFile::fake()->createWithContent('video.mp4',$bytes),
        ])->assertCreated();
        $resource=TrainingResource::findOrFail($response->json('resource.id'));
        $this->assertSame($bytes, Storage::disk('public')->get($resource->file_path));
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->getJson('/api/admin/training-modules/'.$this->module->id.'/uploads/'.$id)
            ->assertOk()->assertJsonPath('resource.id',$resource->id);
        $this->postJson($this->uploadEndpoint(false), $payload + [
            'file_size'=>strlen($bytes),
            'file'=>UploadedFile::fake()->createWithContent('video.mp4',$bytes),
        ])->assertOk()->assertJsonPath('resource.id',$resource->id);
        $this->assertDatabaseCount('training_resources', 1);
    }

    public function test_production_origin_can_preflight_direct_upload(): void
    {
        $this->call('OPTIONS', $this->uploadEndpoint(false), [], [], [], [
            'HTTP_ORIGIN'=>'https://zameendost.online',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD'=>'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS'=>'authorization,x-request-id',
        ])->assertSuccessful()->assertHeader('Access-Control-Allow-Origin','https://zameendost.online');
    }

    private function uploadEndpoint(bool $legacy): string
    {
        return $legacy
            ? '/api/admin/courses/'.$this->module->slug.'/resources'
            : '/api/admin/training-modules/'.$this->module->id.'/resources/upload';
    }
}
