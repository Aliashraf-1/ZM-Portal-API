<?php

namespace Tests\Feature;

use App\Models\TrainingCourse;
use App\Models\TrainingQuestion;
use App\Models\TrainingResource;
use App\Models\TrainingTestAttempt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SourceGenerationRegressionTest extends TestCase
{
    use RefreshDatabase;

    private TrainingCourse $module;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config([
            'services.openai.key' => 'test-key-not-a-real-credential',
            'services.openai.url' => 'https://provider.example/v1',
            'services.openai.model' => 'mock-model',
        ]);
        $this->admin = User::create(['name' => 'Test administrator', 'email' => 'ai-admin@example.test', 'password' => 'test-password', 'role' => 'admin']);
        Sanctum::actingAs($this->admin);
        $this->module = TrainingCourse::create([
            'slug' => 'generation-regression', 'title' => 'MODULE_TITLE_MUST_NOT_BE_A_SOURCE',
            'overview' => 'MODULE_OVERVIEW_MUST_NOT_BE_A_SOURCE',
        ]);
    }

    public function test_pdf_generation_uses_actual_page_text_and_preserves_existing_questions_and_attempts(): void
    {
        $pdf = $this->pdf();
        $this->module->subsections()->create(['slug' => 'unrelated-section', 'title' => 'SECTION_TITLE_SENTINEL', 'content' => 'SECTION_BODY_MUST_NOT_BE_A_SOURCE']);
        $existing = $this->module->trainingTests()->create(['title' => 'Existing test', 'placement_type' => 'module']);
        $oldQuestion = $existing->questions()->create([
            'question' => 'EXISTING_QUESTION_MUST_NOT_BE_A_SOURCE', 'question_type' => 'multiple_choice',
            'options' => ['Original A', 'Original B'], 'correct_answer' => 'Original B', 'points' => 3,
        ]);
        $attempt = TrainingTestAttempt::create([
            'user_id' => $this->admin->id, 'training_test_id' => $existing->id, 'course_id' => $this->module->id,
            'test_title' => $existing->title, 'attempt_number' => 1, 'status' => 'submitted', 'score' => 100,
            'points_earned' => 3, 'points_total' => 3, 'passed' => true, 'question_snapshot' => [$oldQuestion->toArray()],
            'answers' => [(string) $oldQuestion->id => 'Original B'], 'result_snapshot' => ['preserved' => true],
            'started_at' => now(), 'submitted_at' => now(),
        ]);
        $beforeTest = $existing->fresh()->getRawOriginal();
        $beforeQuestion = $oldQuestion->fresh()->getRawOriginal();
        $beforeAttempt = $attempt->fresh()->getRawOriginal();

        $this->fakeQuestions($pdf, 2);
        $response = $this->postJson($this->endpoint(), $this->payload($pdf, ['count' => 2, 'answer_lock_mode' => 'lock', 'placement_type' => 'module']))
            ->assertCreated()->assertJsonCount(2, 'test.questions')
            ->assertJsonPath('test.is_published', false)->assertJsonPath('test.answer_lock_mode', 'lock');
        $this->assertNotSame($existing->id, $response->json('test.id'));
        $this->assertSame($existing->id, $this->module->trainingTest()->first()->id);
        $this->putJson('/api/admin/training-tests/'.$response->json('test.id'), ['is_published' => true])
            ->assertOk()->assertJsonPath('test.is_published', true);
        $this->assertSame($response->json('test.id'), $this->module->trainingTest()->first()->id);
        $this->assertSame($beforeTest, $existing->fresh()->getRawOriginal());
        $this->assertSame($beforeQuestion, $oldQuestion->fresh()->getRawOriginal());
        $this->assertSame($beforeAttempt, $attempt->fresh()->getRawOriginal());
        Http::assertSent(function (ClientRequest $request): bool {
            $prompt = $request['messages'][1]['content'];
            return str_contains($prompt, 'A buyer must verify land ownership before making a payment.')
                && ! str_contains($prompt, 'MODULE_TITLE_MUST_NOT_BE_A_SOURCE')
                && ! str_contains($prompt, 'MODULE_OVERVIEW_MUST_NOT_BE_A_SOURCE')
                && ! str_contains($prompt, 'SECTION_BODY_MUST_NOT_BE_A_SOURCE')
                && ! str_contains($prompt, 'EXISTING_QUESTION_MUST_NOT_BE_A_SOURCE')
                && ! str_contains($prompt, 'RESOURCE_TITLE_MUST_NOT_BE_A_SOURCE')
                && ! str_contains($prompt, 'METADATA_ONLY_NOT_A_SOURCE');
        });
        Http::assertSentCount(1);
    }

    #[DataProvider('captionFormats')]
    public function test_video_generation_reads_plain_text_srt_and_webvtt(string $transcript): void
    {
        $video = $this->video();
        $this->fakeQuestions($video);
        $this->postJson($this->endpoint(), $this->payload($video, [
            'video_transcripts' => [['resource_id' => $video->id, 'text' => $transcript]],
        ]))->assertCreated()->assertJsonCount(1, 'test.questions');
        Http::assertSent(function (ClientRequest $request): bool {
            $prompt = $request['messages'][1]['content'];
            return str_contains($prompt, 'A buyer must verify land ownership before making a payment.')
                && ! str_contains($prompt, '-->') && ! str_contains($prompt, 'WEBVTT')
                && ! str_contains($prompt, 'NOTE_MUST_NOT_BE_A_SOURCE')
                && ! str_contains($prompt, 'video.example');
        });
    }

    public static function captionFormats(): array
    {
        $text = 'A buyer must verify land ownership before making a payment. Every site visit should be recorded in the customer record.';
        return [
            'plain text' => [$text],
            'SRT' => ["1\n00:00:01,000 --> 00:00:10,000\n".$text."\n"],
            'WebVTT' => ["WEBVTT\n\nNOTE NOTE_MUST_NOT_BE_A_SOURCE\n\nintro\n00:00:01.000 --> 00:00:10.000\n<v Instructor>".$text."</v>\n"],
        ];
    }

    public function test_video_without_a_transcript_or_with_only_a_url_is_rejected(): void
    {
        $video = $this->video();
        $this->postJson($this->endpoint(), $this->payload($video))->assertUnprocessable();
        $this->postJson($this->endpoint(), $this->payload($video, [
            'video_transcripts' => [['resource_id' => $video->id, 'text' => $video->url]],
        ]))->assertUnprocessable();
        Http::assertNothingSent();
        $this->assertDatabaseCount('training_tests', 0);
    }

    public function test_external_pdfs_images_and_resources_from_another_module_are_rejected_without_fetching(): void
    {
        $external = $this->module->allResources()->create(['type' => 'pdf', 'source' => 'url', 'title' => 'External PDF', 'url' => 'https://files.example/lesson.pdf']);
        $image = $this->module->allResources()->create(['type' => 'image', 'source' => 'url', 'title' => 'Image', 'url' => 'https://files.example/image.png']);
        $otherModule = TrainingCourse::create(['title' => 'Other module', 'slug' => 'other-module']);
        $foreign = $otherModule->allResources()->create(['type' => 'video', 'source' => 'url', 'title' => 'Foreign video']);
        foreach ([$external, $image, $foreign] as $resource) {
            $this->postJson($this->endpoint(), $this->payload($resource))->assertUnprocessable();
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('training_tests', 0);
    }

    public function test_missing_duplicate_and_mismatched_source_ids_are_rejected(): void
    {
        $video = $this->video();
        $other = $this->video();
        $this->postJson($this->endpoint(), ['placement_type' => 'final'])->assertUnprocessable();
        $this->postJson($this->endpoint(), $this->payload($video, ['source_resource_ids' => [$video->id, $video->id]]))->assertUnprocessable();
        $this->postJson($this->endpoint(), $this->payload($video, [
            'video_transcripts' => [['resource_id' => $other->id, 'text' => str_repeat('Unselected source. ', 10)]],
        ]))->assertUnprocessable();
        Http::assertNothingSent();
        $this->assertDatabaseCount('training_tests', 0);
    }

    public function test_missing_unreadable_scanned_and_oversize_pdf_sources_fail_without_creating_a_test(): void
    {
        $pdf = $this->pdf();
        Storage::disk('public')->delete($pdf->file_path);
        $this->postJson($this->endpoint(), $this->payload($pdf))->assertUnprocessable();
        Storage::disk('public')->put($pdf->file_path, 'Not a PDF');
        $this->postJson($this->endpoint(), $this->payload($pdf))->assertUnprocessable();
        Storage::disk('public')->put($pdf->file_path, file_get_contents(__DIR__.'/../Fixtures/generation-no-text.pdf'));
        $response = $this->postJson($this->endpoint(), $this->payload($pdf))->assertUnprocessable();
        $this->assertStringContainsString('OCR', $response->json('message'));
        config(['services.openai.max_pdf_bytes' => 1024]);
        Storage::disk('public')->put($pdf->file_path, '%PDF-'.str_repeat('x', 1025));
        $this->postJson($this->endpoint(), $this->payload($pdf))->assertUnprocessable();
        Http::assertNothingSent();
        $this->assertDatabaseCount('training_tests', 0);
    }

    public function test_unconfigured_ai_returns_an_actionable_error_and_never_uses_offline_questions(): void
    {
        config(['services.openai.key' => '']);
        $pdf = $this->pdf();
        $this->postJson($this->endpoint(), $this->payload($pdf))->assertStatus(503)->assertJsonPath('code', 'ai_not_configured');
        Http::assertNothingSent();
        $this->assertDatabaseCount('training_tests', 0);
        $this->assertDatabaseCount('training_questions', 0);
    }

    public function test_provider_http_failure_leaves_database_unchanged(): void
    {
        $pdf = $this->pdf();
        Http::fake(['https://provider.example/*' => Http::response(['error' => ['message' => 'PRIVATE_PROVIDER_DETAIL']], 429)]);
        $response = $this->postJson($this->endpoint(), $this->payload($pdf))->assertStatus(502)->assertJsonPath('code', 'ai_provider_error');
        $this->assertStringNotContainsString('PRIVATE_PROVIDER_DETAIL', $response->getContent());
        $this->assertDatabaseCount('training_tests', 0);
        $this->assertDatabaseCount('training_questions', 0);
    }

    public function test_provider_timeout_leaves_database_unchanged(): void
    {
        $pdf = $this->pdf();
        Http::fake(['https://provider.example/*' => static fn () => throw new ConnectionException('mock timeout')]);
        $this->postJson($this->endpoint(), $this->payload($pdf))->assertStatus(503)->assertJsonPath('code', 'ai_unavailable');
        $this->assertDatabaseCount('training_tests', 0);
        $this->assertDatabaseCount('training_questions', 0);
    }

    #[DataProvider('invalidProviderCases')]
    public function test_invalid_provider_questions_are_rejected_instead_of_guessing_answers(string $case): void
    {
        $pdf = $this->pdf();
        $questions = [$this->question($pdf)];
        switch ($case) {
            case 'wrong count': $questions = []; break;
            case 'missing answer': unset($questions[0]['correct_answer']); break;
            case 'answer not in options': $questions[0]['correct_answer'] = 'Invented answer'; break;
            case 'duplicate options': $questions[0]['options'][1] = $questions[0]['options'][0]; break;
            case 'invalid question shape': $questions[0]['question'] = ['not a string']; break;
            case 'fabricated quote': $questions[0]['source_quote'] = 'This quote never appears in the source document.'; break;
            case 'unselected source': $questions[0]['source_resource_id'] = $pdf->id + 999; break;
        }
        $content = $case === 'malformed JSON' ? '{"questions":[' : json_encode(['questions' => $questions]);
        Http::fake(['https://provider.example/*' => Http::response(['choices' => [['message' => ['content' => $content], 'finish_reason' => 'stop']]])]);
        $this->postJson($this->endpoint(), $this->payload($pdf))->assertStatus(502)->assertJsonPath('code', 'invalid_ai_response');
        $this->assertDatabaseCount('training_tests', 0);
        $this->assertDatabaseCount('training_questions', 0);
    }

    public static function invalidProviderCases(): array
    {
        return array_map(static fn (string $case): array => [$case], [
            'wrong count', 'missing answer', 'answer not in options', 'duplicate options',
            'invalid question shape', 'fabricated quote', 'unselected source', 'malformed JSON',
        ]);
    }

    public function test_insufficient_source_content_from_provider_does_not_create_an_empty_test(): void
    {
        $pdf = $this->pdf();
        Http::fake(['https://provider.example/*' => Http::response(['choices' => [['message' => [
            'content' => '{"questions":[],"error":"insufficient_source_content"}',
        ]]]])]);
        $this->postJson($this->endpoint(), $this->payload($pdf))->assertUnprocessable()->assertJsonPath('code', 'insufficient_source_content');
        $this->assertDatabaseCount('training_tests', 0);
    }

    public function test_invalid_placement_is_rejected_before_the_ai_call(): void
    {
        $pdf = $this->pdf();
        $this->postJson($this->endpoint(), $this->payload($pdf, ['placement_type' => 'resource']))->assertUnprocessable();
        Http::assertNothingSent();
        $this->assertDatabaseCount('training_tests', 0);
    }

    public function test_database_failure_rolls_back_the_entire_generated_test(): void
    {
        $pdf = $this->pdf();
        $this->fakeQuestions($pdf, 2);
        $inserted = 0;
        Event::listen('eloquent.creating: '.TrainingQuestion::class, static function () use (&$inserted): void {
            if (++$inserted === 2) throw new \RuntimeException('Simulated second-question insert failure');
        });
        try {
            $this->postJson($this->endpoint(), $this->payload($pdf, ['count' => 2]))->assertStatus(500);
        } finally {
            Event::forget('eloquent.creating: '.TrainingQuestion::class);
        }
        $this->assertSame(2, $inserted);
        $this->assertDatabaseCount('training_tests', 0);
        $this->assertDatabaseCount('training_questions', 0);
    }

    public function test_generated_true_false_draft_can_be_explicitly_published(): void
    {
        $pdf = $this->pdf();
        $question = $this->question($pdf);
        $question['question'] = 'A buyer must verify land ownership before making a payment.';
        $question['options'] = ['True', 'False'];
        $question['correct_answer'] = 'True';
        Http::fake(['https://provider.example/*' => Http::response(['choices' => [['message' => ['content' => json_encode(['questions' => [$question]])]]]])]);
        $response = $this->postJson($this->endpoint(), $this->payload($pdf, ['question_type' => 'true_false']))
            ->assertCreated()->assertJsonPath('test.is_published', false)
            ->assertJsonPath('test.questions.0.options', ['True', 'False'])
            ->assertJsonPath('test.questions.0.correct_answer', 'True');
        $this->putJson('/api/admin/training-tests/'.$response->json('test.id'), ['is_published' => true])
            ->assertOk()->assertJsonPath('test.is_published', true)->assertJsonCount(1, 'test.questions');
    }

    public function test_manual_creation_keeps_answer_mode_and_accepts_questions_for_the_selected_test(): void
    {
        $moduleTest = $this->module->trainingTests()->create(['title' => 'Module test', 'placement_type' => 'module']);
        $response = $this->postJson('/api/admin/training-modules/'.$this->module->id.'/test', [
            'title' => 'Manual final test', 'placement_type' => 'final', 'answer_lock_mode' => 'lock',
        ])->assertCreated()->assertJsonPath('test.answer_lock_mode', 'lock');
        $newId = $response->json('test.id');
        $this->postJson('/api/admin/training-modules/'.$this->module->id.'/test/questions', [
            'test_id' => $newId, 'question' => 'Reviewed manual question?', 'question_type' => 'multiple_choice',
            'options' => ['Choice A', 'Choice B'], 'correct_answer' => 'Choice B',
        ])->assertCreated()->assertJsonPath('question.training_test_id', $newId);
        $this->assertSame(0, $moduleTest->questions()->count());
    }

    public function test_uploaded_video_reuses_completed_native_analysis_in_legacy_generation(): void
    {
        $path='training/'.$this->module->id.'/lesson.mp4';
        Storage::disk('public')->put($path,'original video fixture');
        $video=$this->module->allResources()->create(['type'=>'video','source'=>'upload','title'=>'Uploaded lesson','file_path'=>$path,'mime_type'=>'video/mp4']);
        $media=app(\App\Services\VideoAnalysisService::class)->media($video);
        $endpoint='/api/admin/training-resources/'.$video->id.'/video-analysis';
        $this->getJson($endpoint)->assertOk()->assertJsonPath('source_ready',false);
        $this->postJson($this->endpoint(),$this->payload($video))->assertUnprocessable()->assertJsonValidationErrors('video_transcripts');
        Http::assertNothingSent();
        \Illuminate\Support\Facades\DB::table('training_video_analyses')->insert([
            'resource_id'=>$video->id,'fingerprint'=>$media['native_fingerprint'],'status'=>'complete','stage'=>'complete','method'=>'gemini_native_video',
            'transcript'=>'[00:00:00] A buyer must verify land ownership before making a payment. Every site visit should be recorded.',
            'analysis'=>json_encode(['topic'=>'Ownership verification']),'created_at'=>now(),'updated_at'=>now()
        ]);
        $this->getJson($endpoint)->assertOk()->assertJsonPath('source_ready',true)->assertJsonPath('source_kind','analysis');
        $this->fakeQuestions($video);
        $this->postJson($this->endpoint(),$this->payload($video))->assertCreated()->assertJsonCount(1,'test.questions');
        Http::assertSentCount(1);
        $this->assertSame('original video fixture',Storage::disk('public')->get($path));
    }

    private function endpoint(): string
    {
        return '/api/admin/training-modules/'.$this->module->id.'/test/generate';
    }

    private function payload(TrainingResource $resource, array $overrides = []): array
    {
        return array_replace(['placement_type' => 'final', 'source_resource_ids' => [$resource->id], 'count' => 1], $overrides);
    }

    private function pdf(): TrainingResource
    {
        $path = 'training/'.$this->module->id.'/generation-source.pdf';
        Storage::disk('public')->put($path, file_get_contents(__DIR__.'/../Fixtures/generation-source.pdf'));
        return $this->module->allResources()->create([
            'type' => 'pdf', 'source' => 'upload', 'title' => 'RESOURCE_TITLE_MUST_NOT_BE_A_SOURCE',
            'file_path' => $path, 'mime_type' => 'application/pdf',
        ]);
    }

    private function video(): TrainingResource
    {
        return $this->module->allResources()->create([
            'type' => 'video', 'source' => 'url', 'title' => 'RESOURCE_TITLE_MUST_NOT_BE_A_SOURCE',
            'url' => 'https://video.example/lesson',
        ]);
    }

    private function question(TrainingResource $resource, int $number = 1): array
    {
        return [
            'question' => 'What must a buyer verify before making payment? ('.$number.')',
            'options' => ['Land ownership', 'The weather', 'The video title', 'The office furniture'],
            'correct_answer' => 'Land ownership', 'source_resource_id' => (int) $resource->id,
            'source_quote' => 'A buyer must verify land ownership before making a payment.',
        ];
    }

    private function fakeQuestions(TrainingResource $resource, int $count = 1): void
    {
        $questions = array_map(fn (int $number): array => $this->question($resource, $number), range(1, $count));
        Http::fake(['https://provider.example/*' => Http::response(['choices' => [['message' => [
            'content' => json_encode(['questions' => $questions]),
        ], 'finish_reason' => 'stop']]])]);
    }
}
