<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PortalApplication;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingQuestion;
use App\Models\TrainingResource;
use App\Models\TrainingSubsection;
use App\Models\TrainingTest;
use App\Services\TrainingMediaStorage;
use App\Services\TrainingTestQuestionGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminTrainingModuleController extends Controller
{
    private const SECTION_TYPES = ['hero', 'paragraph', 'heading', 'callout', 'list'];
    private const QUESTION_TYPES = ['multiple_choice', 'true_false', 'short_answer'];

    public function index(): JsonResponse
    {
        $modules = TrainingCourse::query()
            ->with(['resources', 'subsections.resources', 'trainingTest.questions'])
            ->orderBy('sort_order')->orderBy('id')->get();

        return response()->json(['modules' => $modules->map(fn (TrainingCourse $module): array => $this->serializeModule($module))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'slug' => ['required', 'string', 'alpha_dash', 'max:120', 'unique:training_courses,slug'],
            'title' => ['required', 'string', 'max:255'],
            'icon' => ['nullable', 'string', 'max:32'],
            'short_description' => ['nullable', 'string', 'max:500'],
            'hero_heading' => ['nullable', 'string', 'max:255'],
            'hero_description' => ['nullable', 'string', 'max:4000'],
            'overview' => ['nullable', 'string', 'max:12000'],
            'estimated_minutes' => ['sometimes', 'integer', 'min:1', 'max:600'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $data['estimated_minutes'] ??= 15;
        $data['sort_order'] ??= (int) TrainingCourse::max('sort_order') + 1;
        $data['is_active'] ??= true;
        $module = TrainingCourse::create($data);

        return response()->json(['module' => $this->serializeModule($module->load(['resources', 'subsections.resources', 'trainingTest.questions']))], 201);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(['module' => $this->serializeModule($this->findModule($id))]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $module = TrainingCourse::findOrFail($id);
        $data = $request->validate([
            'slug' => ['sometimes', 'required', 'string', 'alpha_dash', 'max:120', 'unique:training_courses,slug,'.$module->id],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:32'],
            'short_description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'hero_heading' => ['sometimes', 'nullable', 'string', 'max:255'],
            'hero_description' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'overview' => ['sometimes', 'nullable', 'string', 'max:12000'],
            'estimated_minutes' => ['sometimes', 'integer', 'min:1', 'max:600'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $module->fill($data)->save();

        return response()->json(['module' => $this->serializeModule($this->findModule($module->id))]);
    }

    public function destroy(int $id): JsonResponse
    {
        $module = TrainingCourse::findOrFail($id);
        if (PortalApplication::query()->where('course_id', $module->id)->exists()) {
            return response()->json([
                'message' => 'This module has application history and cannot be deleted. Turn it inactive instead to preserve those records.',
            ], 409);
        }

        $module->delete();
        return response()->json(['message' => 'Training module deleted.']);
    }

    public function reorder(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['required', 'integer', 'distinct']]);
        $actual = TrainingCourse::query()->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $submitted = array_map('intval', $data['ids']);
        $compare = $submitted;
        sort($compare);
        if ($actual !== $compare) return response()->json(['message' => 'The module order must include every module exactly once.'], 422);

        DB::transaction(function () use ($submitted): void {
            foreach ($submitted as $index => $id) TrainingCourse::whereKey($id)->update(['sort_order' => $index + 1]);
        });

        return $this->index();
    }

    public function sections(int $moduleId): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);
        $sections = $module->subsections()->with('resources')->orderBy('sort_order')->orderBy('id')->get();
        return response()->json(['sections' => $sections->map(fn (TrainingSubsection $section): array => $this->serializeSection($section))->values()]);
    }

    public function storeSection(Request $request, int $moduleId): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'content' => ['nullable', 'string', 'max:20000'],
            'section_type' => ['required', 'in:'.implode(',', self::SECTION_TYPES)],
            'callout_tone' => ['sometimes', 'required', 'in:blue,amber'],
            'estimated_minutes' => ['sometimes', 'integer', 'min:1', 'max:600'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $slugBase = Str::slug($data['title']) ?: 'section';
        $slug = $slugBase;
        $suffix = 2;
        while ($module->subsections()->where('slug', $slug)->exists()) $slug = $slugBase.'-'.$suffix++;

        $section = $module->subsections()->create([
            'slug' => $slug,
            'title' => $data['title'],
            'content' => $data['content'] ?? null,
            'section_type' => $data['section_type'],
            'callout_tone' => $data['callout_tone'] ?? 'blue',
            'estimated_minutes' => $data['estimated_minutes'] ?? 10,
            'sort_order' => $data['sort_order'] ?? ((int) $module->subsections()->max('sort_order') + 1),
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json(['section' => $this->serializeSection($section->load('resources'))], 201);
    }

    public function reorderSections(Request $request, int $moduleId): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['required', 'integer', 'distinct']]);
        $actual = $module->subsections()->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $submitted = array_map('intval', $data['ids']);
        $compare = $submitted;
        sort($compare);
        if ($actual !== $compare) return response()->json(['message' => 'The section order must include every section in this module exactly once.'], 422);

        DB::transaction(function () use ($submitted): void {
            foreach ($submitted as $index => $id) TrainingSubsection::whereKey($id)->update(['sort_order' => $index + 1]);
        });
        return $this->sections($moduleId);
    }

    public function updateSection(Request $request, int $id): JsonResponse
    {
        $section = TrainingSubsection::findOrFail($id);
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'content' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'section_type' => ['sometimes', 'required', 'in:'.implode(',', self::SECTION_TYPES)],
            'callout_tone' => ['sometimes', 'required', 'in:blue,amber'],
            'estimated_minutes' => ['sometimes', 'integer', 'min:1', 'max:600'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $section->fill($data)->save();
        return response()->json(['section' => $this->serializeSection($section->fresh('resources'))]);
    }

    public function destroySection(int $id): JsonResponse
    {
        TrainingSubsection::findOrFail($id)->delete();
        return response()->json(['message' => 'Training section deleted.']);
    }

    public function resources(int $moduleId): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);
        return response()->json(['resources' => $module->allResources()->with('subsection')->orderBy('sort_order')->orderBy('id')->get()->map(fn (TrainingResource $resource): array => $this->serializeResource($resource))->values()]);
    }

    public function storeResource(Request $request, int $moduleId): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);
        $data = $request->validate([
            'type' => ['required', 'in:video,pdf,image'],
            'title' => ['required', 'string', 'max:255'],
            'url' => ['required', 'url', 'max:2048'],
            'section_id' => ['nullable', 'integer', 'exists:training_subsections,id'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
        ]);
        $section = $this->sectionForModule($module, $data['section_id'] ?? null);
        $resource = $module->allResources()->create([
            'subsection_id' => $section?->id,
            'type' => $data['type'],
            'source' => 'url',
            'title' => $data['title'],
            'url' => $data['url'],
            'file_path' => null,
            'mime_type' => null,
            'duration_minutes' => $data['duration_minutes'] ?? (in_array($data['type'], ['pdf', 'video'], true) ? 1 : null),
            'sort_order' => $data['sort_order'] ?? ((int) $this->resourceQuery($module->id, $section?->id)->max('sort_order') + 1),
        ]);

        return response()->json(['resource' => $this->serializeResource($resource)], 201);
    }

    public function uploadResource(Request $request, int $moduleId, TrainingMediaStorage $media): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);
        $data = $request->validate([
            'type' => ['required', 'in:video,pdf,image'],
            'title' => ['nullable', 'string', 'max:255'],
            'file' => ['required', 'file', 'max:2097152'],
            'section_id' => ['nullable', 'integer', 'exists:training_subsections,id'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
        ]);
        $section = $this->sectionForModule($module, $data['section_id'] ?? null);
        $fileData = $media->storeUploaded($data['file'], $module->id, $data['type']);
        $resource = $module->allResources()->create([
            'subsection_id' => $section?->id,
            'type' => $data['type'],
            'source' => 'upload',
            'title' => trim((string) ($data['title'] ?? '')) ?: pathinfo($data['file']->getClientOriginalName(), PATHINFO_FILENAME),
            'url' => null,
            'file_path' => $fileData['path'],
            'storage_disk' => $fileData['storage_disk'],
            'mime_type' => $fileData['mime_type'],
            'duration_minutes' => $data['duration_minutes'] ?? (in_array($data['type'], ['pdf', 'video'], true) ? 1 : null),
            'sort_order' => (int) $this->resourceQuery($module->id, $section?->id)->max('sort_order') + 1,
        ]);

        return response()->json(['resource' => $this->serializeResource($resource)], 201);
    }

    public function reorderResources(Request $request, int $moduleId): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['required', 'integer', 'distinct'],
            'section_id' => ['nullable', 'integer', 'exists:training_subsections,id'],
        ]);
        $section = $this->sectionForModule($module, $data['section_id'] ?? null);
        $query = $this->resourceQuery($module->id, $section?->id);
        $actual = $query->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $submitted = array_map('intval', $data['ids']);
        $compare = $submitted;
        sort($compare);
        if ($actual !== $compare) return response()->json(['message' => 'The resource order must include every resource in this sequence exactly once.'], 422);

        DB::transaction(function () use ($submitted): void {
            foreach ($submitted as $index => $id) TrainingResource::whereKey($id)->update(['sort_order' => $index + 1]);
        });
        return $this->resources($moduleId);
    }

    public function updateResource(Request $request, int $id): JsonResponse
    {
        $resource = TrainingResource::findOrFail($id);
        $module = TrainingCourse::findOrFail($resource->course_id);
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'section_id' => ['sometimes', 'nullable', 'integer', 'exists:training_subsections,id'],
            'duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:600'],
            'transcript_text' => ['sometimes', 'nullable', 'string', 'max:100000'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
        ]);
        if (in_array($resource->type, ['pdf', 'video'], true) && array_key_exists('duration_minutes', $data) && !$data['duration_minutes']) {
            throw ValidationException::withMessages(['duration_minutes' => ['Enter the required learning time in minutes (1–600).']]);
        }
        if (array_key_exists('section_id', $data)) {
            $section = $this->sectionForModule($module, $data['section_id']);
            $data['subsection_id'] = $section?->id;
            unset($data['section_id']);
        }
        if ($resource->source === 'upload') unset($data['url']);
        $resource->fill($data)->save();
        return response()->json(['resource' => $this->serializeResource($resource->fresh())]);
    }

    public function destroyResource(int $id): JsonResponse
    {
        $resource = TrainingResource::findOrFail($id);
        if ($resource->file_path) Storage::disk($resource->storage_disk ?: 'public')->delete($resource->file_path);
        $resource->delete();
        return response()->json(['message' => 'Training resource deleted.']);
    }

    public function uploadChunk(Request $request): JsonResponse
    {
        $data = $request->validate([
            'upload_id' => ['required', 'uuid'],
            'chunk_index' => ['required', 'integer', 'min:0', 'max:511'],
            'total_chunks' => ['required', 'integer', 'min:1', 'max:512'],
            'file' => ['required', 'file', 'max:10240'],
        ]);
        if ($data['chunk_index'] >= $data['total_chunks']) {
            throw ValidationException::withMessages(['chunk_index' => ['The chunk index must be lower than total_chunks.']]);
        }

        $disk = Storage::disk('local');
        $base = 'training-chunks/'.$request->user()->id.'/'.$data['upload_id'];
        $metaPath = $base.'/meta.json';
        if ($disk->exists($metaPath)) {
            $meta = json_decode((string) $disk->get($metaPath), true);
            if (($meta['total_chunks'] ?? null) !== (int) $data['total_chunks']) {
                return response()->json(['message' => 'The chunk count changed during this upload. Start a new upload.'], 409);
            }
        } else {
            $disk->put($metaPath, json_encode(['total_chunks' => (int) $data['total_chunks']], JSON_THROW_ON_ERROR));
        }

        $chunkPath = $base.'/chunks/'.$data['chunk_index'].'.part';
        $stored = $request->file('file')->storeAs($base.'/chunks', $data['chunk_index'].'.part', 'local');
        if (!$stored) return response()->json(['message' => 'Could not store this upload chunk.'], 500);

        return response()->json(['upload_id' => $data['upload_id'], 'chunk_index' => (int) $data['chunk_index'], 'stored' => true]);
    }

    public function completeUpload(Request $request, TrainingMediaStorage $media): JsonResponse
    {
        $data = $request->validate([
            'upload_id' => ['required', 'uuid'],
            'total_chunks' => ['required', 'integer', 'min:1', 'max:512'],
            'file_name' => ['required', 'string', 'max:255'],
            'module_id' => ['required', 'integer', 'exists:training_courses,id'],
            'type' => ['required', 'in:video,pdf,image'],
            'title' => ['nullable', 'string', 'max:255'],
            'section_id' => ['nullable', 'integer', 'exists:training_subsections,id'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
        ]);
        $module = TrainingCourse::findOrFail($data['module_id']);
        $section = $this->sectionForModule($module, $data['section_id'] ?? null);
        $disk = Storage::disk('local');
        $base = 'training-chunks/'.$request->user()->id.'/'.$data['upload_id'];
        $metaPath = $base.'/meta.json';
        if (!$disk->exists($metaPath)) return response()->json(['message' => 'This upload session was not found.'], 404);
        $meta = json_decode((string) $disk->get($metaPath), true);
        if (($meta['total_chunks'] ?? null) !== (int) $data['total_chunks']) {
            return response()->json(['message' => 'The chunk count does not match this upload session.'], 422);
        }

        $parts = [];
        $totalBytes = 0;
        for ($i = 0; $i < (int) $data['total_chunks']; $i++) {
            $part = $base.'/chunks/'.$i.'.part';
            if (!$disk->exists($part)) return response()->json(['message' => 'Upload is incomplete; one or more chunks are missing.'], 422);
            $parts[] = $part;
            $totalBytes += (int) $disk->size($part);
        }
        if ($totalBytes < 1 || $totalBytes > 2147483648) {
            return response()->json(['message' => 'The file must be larger than zero and no larger than 2048 MB.'], 422);
        }

        $assembledRelative = $base.'/assembled.tmp';
        $disk->makeDirectory($base);
        $assembledPath = $disk->path($assembledRelative);
        $output = fopen($assembledPath, 'wb');
        if ($output === false) return response()->json(['message' => 'Could not prepare the assembled upload.'], 500);
        try {
            foreach ($parts as $part) {
                $input = $disk->readStream($part);
                if ($input === false) throw new \RuntimeException('An upload chunk could not be read.');
                try {
                    if (stream_copy_to_stream($input, $output) === false) throw new \RuntimeException('An upload chunk could not be assembled.');
                } finally {
                    fclose($input);
                }
            }
        } catch (\Throwable $exception) {
            fclose($output);
            $disk->delete($assembledRelative);
            throw $exception;
        }
        fclose($output);

        try {
            $fileData = $media->storeAssembled($assembledPath, $data['file_name'], $module->id, $data['type']);
        } finally {
            $disk->deleteDirectory($base);
        }

        $resource = $module->allResources()->create([
            'subsection_id' => $section?->id,
            'type' => $data['type'],
            'source' => 'upload',
            'title' => trim((string) ($data['title'] ?? '')) ?: pathinfo($data['file_name'], PATHINFO_FILENAME),
            'url' => null,
            'file_path' => $fileData['path'],
            'storage_disk' => $fileData['storage_disk'],
            'mime_type' => $fileData['mime_type'],
            'duration_minutes' => $data['duration_minutes'] ?? (in_array($data['type'], ['pdf', 'video'], true) ? 1 : null),
            'sort_order' => (int) $this->resourceQuery($module->id, $section?->id)->max('sort_order') + 1,
        ]);

        return response()->json(['resource' => $this->serializeResource($resource)], 201);
    }

    public function getTest(int $moduleId): JsonResponse
    {
        $module = TrainingCourse::with('trainingTest.questions')->findOrFail($moduleId);
        return response()->json(['test' => $module->trainingTest ? $this->serializeTest($module->trainingTest, true) : null]);
    }

    public function generateTestQuestions(Request $request, int $moduleId, TrainingTestQuestionGenerator $generator): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);
        $test = $module->trainingTest()->with('questions')->firstOrFail();
        $data = $request->validate([
            'resource_ids' => ['required', 'array', 'min:1', 'max:20'],
            'resource_ids.*' => ['required', 'integer', 'distinct'],
            'question_count' => ['sometimes', 'integer', 'min:1', 'max:20'],
        ]);

        $generated = $generator->generate($module, array_map('intval', $data['resource_ids']), (int) ($data['question_count'] ?? 5));
        $nextOrder = (int) $test->questions()->max('sort_order');
        DB::transaction(function () use ($test, $generated, $nextOrder): void {
            foreach ($generated as $index => $item) {
                $test->questions()->create([
                    'question' => $item['question'],
                    'question_type' => 'multiple_choice',
                    'options' => $item['options'],
                    'correct_answer' => $item['correct_answer'],
                    'points' => 1,
                    'sort_order' => $nextOrder + $index + 1,
                ]);
            }
        });

        return response()->json([
            'test' => $this->serializeTest($test->fresh('questions'), true),
            'generatedCount' => count($generated),
            'message' => 'Draft questions were added. Review them and publish when they are ready.',
        ]);
    }

    public function createTest(Request $request, int $moduleId): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);
        if ($module->trainingTest()->exists()) return response()->json(['message' => 'This module already has a test.'], 409);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:4000'],
            'pass_percentage' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'max_attempts' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'show_answers_after_submit' => ['sometimes', 'boolean'],
        ]);
        $test = $module->trainingTest()->create($data + [
            'pass_percentage' => 70,
            'max_attempts' => null,
            'show_answers_after_submit' => true,
            'is_published' => false,
        ]);
        return response()->json(['test' => $this->serializeTest($test->load('questions'), true)], 201);
    }

    public function updateTest(Request $request, int $moduleId): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);
        $test = $module->trainingTest()->with('questions')->firstOrFail();
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'pass_percentage' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'max_attempts' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'show_answers_after_submit' => ['sometimes', 'boolean'],
        ]);
        $test->fill($data)->save();
        return response()->json(['test' => $this->serializeTest($test->fresh('questions'), true)]);
    }

    public function publishTest(int $moduleId): JsonResponse
    {
        $test = TrainingCourse::findOrFail($moduleId)->trainingTest()->with('questions')->firstOrFail();
        if ($test->questions->isEmpty()) {
            return response()->json(['message' => 'Add at least one valid question before publishing this test.'], 422);
        }

        $test->forceFill([
            'is_published' => true,
            'published_snapshot' => $test->draftSnapshot(),
        ])->save();

        return response()->json(['test' => $this->serializeTest($test->fresh('questions'), true)]);
    }

    public function unpublishTest(int $moduleId): JsonResponse
    {
        $test = TrainingCourse::findOrFail($moduleId)->trainingTest()->with('questions')->firstOrFail();
        $test->forceFill(['is_published' => false])->save();

        return response()->json(['test' => $this->serializeTest($test->fresh('questions'), true)]);
    }

    public function testAttempts(int $moduleId): JsonResponse
    {
        $test = TrainingCourse::findOrFail($moduleId)->trainingTest()->firstOrFail();
        $attempts = $test->attempts()->with('user:id,name,email')->orderByDesc('created_at')->limit(250)->get();

        return response()->json([
            'attempts' => $attempts->map(static fn ($attempt): array => [
                'id' => $attempt->id,
                'user' => $attempt->user ? ['id' => $attempt->user->id, 'name' => $attempt->user->name, 'email' => $attempt->user->email] : null,
                'attemptNumber' => (int) $attempt->attempt_number,
                'status' => $attempt->status,
                'score' => $attempt->score,
                'pointsEarned' => $attempt->points_earned,
                'pointsTotal' => $attempt->points_total,
                'passed' => $attempt->passed,
                'startedAt' => $attempt->started_at,
                'submittedAt' => $attempt->submitted_at,
                'questions' => $attempt->result_snapshot ?? [],
            ])->values(),
        ]);
    }

    public function deleteTest(int $moduleId): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);
        $test = $module->trainingTest()->firstOrFail();
        $test->delete();
        return response()->json(['message' => 'Training test and its questions deleted.']);
    }

    public function addQuestion(Request $request, int $moduleId): JsonResponse
    {
        $test = TrainingCourse::findOrFail($moduleId)->trainingTest()->firstOrFail();
        $data = $this->questionData($request);
        $data['sort_order'] ??= (int) $test->questions()->max('sort_order') + 1;
        $question = $test->questions()->create($data);
        return response()->json(['question' => $this->serializeQuestion($question, true)], 201);
    }

    public function updateQuestion(Request $request, int $id): JsonResponse
    {
        $question = TrainingQuestion::findOrFail($id);
        $question->fill($this->questionData($request, $question))->save();
        return response()->json(['question' => $this->serializeQuestion($question->fresh(), true)]);
    }

    public function deleteQuestion(int $id): JsonResponse
    {
        TrainingQuestion::findOrFail($id)->delete();
        return response()->json(['message' => 'Training question deleted.']);
    }

    public function reorderQuestions(Request $request, int $testId): JsonResponse
    {
        $test = TrainingTest::findOrFail($testId);
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['required', 'integer', 'distinct']]);
        $actual = $test->questions()->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $submitted = array_map('intval', $data['ids']);
        $compare = $submitted;
        sort($compare);
        if ($actual !== $compare) return response()->json(['message' => 'The question order must include every question in this test exactly once.'], 422);
        DB::transaction(function () use ($submitted): void {
            foreach ($submitted as $index => $id) TrainingQuestion::whereKey($id)->update(['sort_order' => $index + 1]);
        });
        return response()->json(['test' => $this->serializeTest($test->fresh('questions'), true)]);
    }

    private function findModule(int $id): TrainingCourse
    {
        return TrainingCourse::with(['resources', 'subsections.resources', 'trainingTest.questions'])
            ->whereKey($id)->firstOrFail();
    }

    private function serializeModule(TrainingCourse $module): array
    {
        $module->loadMissing(['resources', 'subsections.resources', 'trainingTest.questions']);
        return [
            'id' => $module->id,
            'slug' => $module->slug,
            'title' => $module->title,
            'icon' => $module->icon,
            'short_description' => $module->short_description,
            'hero_heading' => $module->hero_heading,
            'hero_description' => $module->hero_description,
            'overview' => $module->overview,
            'estimated_minutes' => (int) $module->estimated_minutes,
            'sort_order' => (int) $module->sort_order,
            'is_active' => (bool) $module->is_active,
            'sections' => $module->subsections->map(fn (TrainingSubsection $section): array => $this->serializeSection($section))->values(),
            'resources' => $module->resources->map(fn (TrainingResource $resource): array => $this->serializeResource($resource))->values(),
            'test' => $module->trainingTest ? $this->serializeTest($module->trainingTest, true) : null,
        ];
    }

    private function serializeSection(TrainingSubsection $section): array
    {
        $section->loadMissing('resources');
        return [
            'id' => $section->id,
            'module_id' => (int) $section->course_id,
            'slug' => $section->slug,
            'title' => $section->title,
            'content' => $section->content,
            'section_type' => $section->section_type ?: 'paragraph',
            'callout_tone' => $section->callout_tone ?: 'blue',
            'estimated_minutes' => (int) $section->estimated_minutes,
            'sort_order' => (int) $section->sort_order,
            'is_active' => (bool) $section->is_active,
            'resources' => $section->resources->map(fn (TrainingResource $resource): array => $this->serializeResource($resource))->values(),
        ];
    }

    private function serializeResource(TrainingResource $resource): array
    {
        $url = $resource->file_path
            ? (($resource->storage_disk ?: 'public') === 'public' ? '/storage/'.$resource->file_path : null)
            : $resource->url;
        return [
            'id' => $resource->id,
            'module_id' => (int) $resource->course_id,
            'section_id' => $resource->subsection_id ? (int) $resource->subsection_id : null,
            'type' => $resource->type,
            'source' => $resource->source ?: ($resource->file_path ? 'upload' : 'url'),
            'title' => $resource->title,
            'url' => $url,
            'public_url' => $resource->file_path ? $resource->public_url : $resource->url,
            'file_path' => $resource->file_path,
            'storage_disk' => $resource->storage_disk ?: 'public',
            'mime_type' => $resource->mime_type,
            'duration_minutes' => $resource->duration_minutes,
            'transcript_text' => $resource->transcript_text,
            'has_transcript' => trim((string) $resource->transcript_text) !== '',
            'sort_order' => (int) $resource->sort_order,
        ];
    }

    private function serializeTest(TrainingTest $test, bool $includeAnswers): array
    {
        return [
            'id' => $test->id,
            'module_id' => (int) $test->course_id,
            'title' => $test->title,
            'description' => $test->description,
            'pass_percentage' => (int) $test->pass_percentage,
            'is_published' => (bool) $test->is_published,
            'has_unpublished_changes' => $test->hasUnpublishedChanges(),
            'max_attempts' => $test->max_attempts,
            'show_answers_after_submit' => (bool) $test->show_answers_after_submit,
            'questions' => $test->questions->map(fn (TrainingQuestion $question): array => $this->serializeQuestion($question, $includeAnswers))->values(),
        ];
    }

    private function serializeQuestion(TrainingQuestion $question, bool $includeAnswer): array
    {
        $item = [
            'id' => $question->id,
            'training_test_id' => (int) $question->training_test_id,
            'question' => $question->question,
            'question_type' => $question->question_type,
            'options' => $question->options,
            'points' => (int) $question->points,
            'sort_order' => (int) $question->sort_order,
        ];
        if ($includeAnswer) $item['correct_answer'] = $question->correct_answer;
        return $item;
    }

    private function sectionForModule(TrainingCourse $module, mixed $sectionId): ?TrainingSubsection
    {
        if ($sectionId === null || $sectionId === '') return null;
        $section = TrainingSubsection::findOrFail((int) $sectionId);
        abort_unless((int) $section->course_id === (int) $module->id, 422, 'The section does not belong to this module.');
        return $section;
    }

    private function resourceQuery(int $moduleId, ?int $sectionId)
    {
        $query = TrainingResource::query()->where('course_id', $moduleId);
        return $sectionId === null ? $query->whereNull('subsection_id') : $query->where('subsection_id', $sectionId);
    }

    private function questionData(Request $request, ?TrainingQuestion $existing = null): array
    {
        $partial = $existing !== null;
        $data = $request->validate([
            'question' => [$partial ? 'sometimes' : 'required', 'string', 'max:2000'],
            'question_type' => [$partial ? 'sometimes' : 'required', 'in:'.implode(',', self::QUESTION_TYPES)],
            'options' => ['sometimes', 'nullable', 'array', 'min:2', 'max:10'],
            'options.*' => ['required', 'string', 'max:500'],
            'correct_answer' => [$partial ? 'sometimes' : 'required', 'string', 'max:2000'],
            'points' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
        ]);
        $merged = array_merge($existing?->only(['question', 'question_type', 'options', 'correct_answer', 'points', 'sort_order']) ?? [], $data);
        $type = $merged['question_type'] ?? 'multiple_choice';

        if ($type === 'multiple_choice') {
            $options = array_values(array_filter(array_map(fn ($value) => trim((string) $value), $merged['options'] ?? []), fn ($value) => $value !== ''));
            if (count($options) < 2) throw ValidationException::withMessages(['options' => ['Multiple-choice questions need at least two non-empty options.']]);
            $answer = trim((string) ($merged['correct_answer'] ?? ''));
            $matches = array_filter($options, fn ($option) => mb_strtolower($option) === mb_strtolower($answer));
            if ($answer === '' || $matches === []) throw ValidationException::withMessages(['correct_answer' => ['Choose one of the listed options as the correct answer.']]);
            $merged['options'] = $options;
            $merged['correct_answer'] = (string) array_values($matches)[0];
        } elseif ($type === 'true_false') {
            $answer = mb_strtolower(trim((string) ($merged['correct_answer'] ?? '')));
            if (!in_array($answer, ['true', 'false'], true)) throw ValidationException::withMessages(['correct_answer' => ['For true/false questions, the correct answer must be True or False.']]);
            $merged['options'] = ['True', 'False'];
            $merged['correct_answer'] = $answer === 'true' ? 'True' : 'False';
        } else {
            $answer = trim((string) ($merged['correct_answer'] ?? ''));
            if ($answer === '') throw ValidationException::withMessages(['correct_answer' => ['Add the expected short answer.']]);
            $merged['options'] = null;
            $merged['correct_answer'] = $answer;
        }

        $merged['question'] = trim((string) ($merged['question'] ?? ''));
        if ($merged['question'] === '') throw ValidationException::withMessages(['question' => ['Enter the question text.']]);
        $merged['points'] = (int) ($merged['points'] ?? 1);
        unset($merged['training_test_id']);
        return $merged;
    }
}
