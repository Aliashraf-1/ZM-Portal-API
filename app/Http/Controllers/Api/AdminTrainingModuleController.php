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
use App\Services\McqParser;
use App\Services\PdfTextExtractor;
use App\Services\TrainingMediaStorage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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
            'duration_minutes' => ['required_if:type,video', 'nullable', 'integer', 'min:1', 'max:120'],
            'required_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:600'],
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
            'duration_minutes' => $data['duration_minutes'] ?? null,
            'required_minutes' => $data['required_minutes'] ?? null,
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
            'duration_minutes' => ['required_if:type,video', 'nullable', 'integer', 'min:1', 'max:120'],
            'required_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:600'],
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
            'mime_type' => $fileData['mime_type'],
            'duration_minutes' => $data['duration_minutes'] ?? null,
            'required_minutes' => $data['required_minutes'] ?? null,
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
            'duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:120'],
            'required_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:600'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
        ]);
        if ($resource->type === 'video' && array_key_exists('duration_minutes', $data) && !$data['duration_minutes']) {
            throw ValidationException::withMessages(['duration_minutes' => ['Enter the video duration in minutes (1–120).']]);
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
        if ($resource->file_path) Storage::disk('public')->delete($resource->file_path);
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
            'duration_minutes' => ['required_if:type,video', 'nullable', 'integer', 'min:1', 'max:120'],
            'required_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:600'],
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
            'mime_type' => $fileData['mime_type'],
            'duration_minutes' => $data['duration_minutes'] ?? null,
            'required_minutes' => $data['required_minutes'] ?? null,
            'sort_order' => (int) $this->resourceQuery($module->id, $section?->id)->max('sort_order') + 1,
        ]);

        return response()->json(['resource' => $this->serializeResource($resource)], 201);
    }

    public function getTest(int $moduleId): JsonResponse
    {
        $module = TrainingCourse::with('trainingTests.questions')->findOrFail($moduleId);
        $tests = $module->trainingTests->map(fn (TrainingTest $test): array => $this->serializeTest($test, true))->values();
        // Keep the singular `test` key (the module-level gating test) for backward compatibility.
        return response()->json([
            'tests' => $tests,
            'test' => $module->trainingTest ? $this->serializeTest($module->trainingTest, true) : null,
        ]);
    }

    public function createTest(Request $request, int $moduleId): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:4000'],
            'pass_percentage' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'placement_type' => ['sometimes', 'in:module,final,resource'],
            'resource_id' => ['sometimes', 'nullable', 'integer', 'exists:training_resources,id'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
        ]);
        // Only one module-level (gating) test per module.
        if (($data['placement_type'] ?? 'module') === 'module' && $module->trainingTest()->exists()) {
            return response()->json(['message' => 'This module already has a module-level test.'], 409);
        }
        $placement = $data['placement_type'] ?? 'module';
        $resourceId = $data['resource_id'] ?? null;
        if ($placement === 'resource' && !$resourceId) {
            return response()->json(['message' => 'Choose a video or PDF for this test.'], 422);
        }
        if ($resourceId) {
            $resource = TrainingResource::whereKey($resourceId)->where('course_id', $module->id)->first();
            if (!$resource) return response()->json(['message' => 'That resource does not belong to this module.'], 422);
            $resourceId = $resource->id;
        }
        $test = $module->trainingTests()->create([
            'course_id' => $module->id,
            'placement_type' => $placement,
            'resource_id' => $resourceId,
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'pass_percentage' => $data['pass_percentage'] ?? 70,
            'sort_order' => $data['sort_order'] ?? (int) $module->trainingTests()->max('sort_order') + 1,
        ]);
        return response()->json(['test' => $this->serializeTest($test->load('questions'), true)], 201);
    }

    /**
     * Auto-generate a test (and its questions) from the module's content using an
     * OpenAI-compatible chat completions API (#2). The API base URL, key, and model are
     * configured in .env (OPENAI_BASE_URL, OPENAI_API_KEY, OPENAI_MODEL). When no key is
     * configured, the admin is told to create questions manually — manual creation always
     * works and needs no external service.
     *
     * Accepts: title, placement_type (module|final|resource), resource_id, count,
     * question_type (multiple_choice|true_false), pass_percentage.
     */
    public function generateTest(Request $request, int $moduleId): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);
        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'placement_type' => ['sometimes', 'in:module,final,resource'],
            'resource_id' => ['sometimes', 'nullable', 'integer', 'exists:training_resources,id'],
            'count' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'question_type' => ['sometimes', 'in:multiple_choice,true_false'],
            'pass_percentage' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $placement = $data['placement_type'] ?? 'module';
        $count = $data['count'] ?? 5;
        $questionType = $data['question_type'] ?? 'multiple_choice';

        if ($placement === 'module' && $module->trainingTest()->exists()) {
            return response()->json(['message' => 'This module already has a module-level test.'], 409);
        }
        if ($placement === 'resource' && ! $data['resource_id']) {
            return response()->json(['message' => 'Choose a video or PDF to place this test after.'], 422);
        }

        $content = $this->moduleContentForGeneration($module);

        // Use the OpenAI-compatible API when an API key is configured. Otherwise fall back to a
        // free, offline local generator that builds questions straight from the module content —
        // so "Generate with AI" always works, with no API key or cost required.
        $useAi = ! empty(config('services.openai.key'));
        $questions = $useAi ? $this->callOpenAi($this->buildGenerationPrompt($content, $count, $questionType)) : null;
        $generatedByAi = $questions !== null;
        if (! $generatedByAi) {
            $questions = $this->generateQuestionsLocally($content, $count, $questionType);
        }

        $test = $module->trainingTests()->create([
            'course_id' => $module->id,
            'placement_type' => $placement,
            'resource_id' => $placement === 'resource' ? (int) $data['resource_id'] : null,
            'title' => $data['title'] ?: ($placement === 'final' ? 'Final assessment' : 'Module knowledge check'),
            'description' => $generatedByAi
                ? "Auto-generated by AI from this module's content."
                : "Generated from this module's content (offline, no API key needed).",
            'pass_percentage' => $data['pass_percentage'] ?? 70,
            'sort_order' => (int) $module->trainingTests()->max('sort_order') + 1,
        ]);

        foreach ($questions as $index => $question) {
            $test->questions()->create($this->normalizeGeneratedQuestion($question, $questionType, $index));
        }

        return response()->json(['test' => $this->serializeTest($test->fresh('questions'), true)], 201);
    }

    /**
     * Gather the module's textual content (section text + resource titles) for the AI prompt.
     */
    private function moduleContentForGeneration(TrainingCourse $module): string
    {
        $module->loadMissing(['subsections.resources', 'resources']);
        $lines = [];
        if ($module->overview) {
            $lines[] = 'Module overview: '.$module->overview;
        }
        foreach ($module->subsections as $section) {
            $lines[] = '### '.$section->title;
            if ($section->content) $lines[] = $section->content;
            foreach ($section->resources as $resource) {
                $lines[] = '- '.$resource->title.' ('.$resource->type.')';
            }
        }
        foreach ($module->resources as $resource) {
            $lines[] = '- '.$resource->title.' ('.$resource->type.')';
        }
        return implode("\n", $lines);
    }

    private function buildGenerationPrompt(string $content, int $count, string $questionType): string
    {
        $typeInstruction = $questionType === 'true_false'
            ? 'Each question must be true/false with a boolean correct answer.'
            : 'Each question must be multiple-choice with 4 options and exactly one correct option.';

        return 'You are a training assessment author. Based on the module content below, create '.$count.
            ' assessment questions. '.$typeInstruction.' Return ONLY a JSON object with a "questions" array. '.
            'Each item must have: "question" (string), "options" (array of strings; for true/false use ["True","False"]), '.
            'and "correct_answer" (string, one of the options). Do not include any text outside the JSON.\n\n'.
            'MODULE CONTENT:\n'.$content;
    }

    /**
     * Free offline fallback for test generation. Builds questions directly from the module's
     * textual content without any external API or key. Produces a mix of multiple-choice and
     * true/false items so the admin always gets a usable test.
     */
    private function generateQuestionsLocally(string $content, int $count, string $questionType): array
    {
        $content = trim($content);
        if ($content === '') {
            $content = 'This module covers the core concepts and key points of the training.';
        }

        // Split into sentences to use as question stems and options.
        $sentences = array_values(array_filter(array_map(
            fn ($s) => trim($s),
            preg_split('/(?<=[.!?])\s+/', preg_replace('/\s+/', ' ', $content)) ?? []
        ), fn ($s) => $s !== '' && mb_strlen($s) > 25));

        if ($sentences === []) {
            $sentences = [mb_substr($content, 0, 200)];
        }

        // Derive a few short keywords from the content for use as distractor options.
        $keywords = array_values(array_filter(array_map(
            fn ($w) => mb_strtolower(trim($w)),
            preg_split('/[\s,.;:!?()]+/', $content) ?? []
        ), fn ($w) => mb_strlen($w) >= 4 && ! in_array($w, ['this', 'that', 'with', 'from', 'the', 'and', 'for', 'are', 'you', 'will'], true)));
        $keywords = array_values(array_unique($keywords));

        $questions = [];
        $index = 0;

        while (count($questions) < $count && $index < count($sentences)) {
            $stem = $sentences[$index % count($sentences)];
            $index++;

            // Avoid near-duplicate stems.
            $duplicate = false;
            foreach ($questions as $existing) {
                if (mb_substr(mb_strtolower($existing['question']), 0, 40) === mb_substr(mb_strtolower($stem), 0, 40)) {
                    $duplicate = true;
                    break;
                }
            }
            if ($duplicate) {
                continue;
            }

            if ($questionType === 'true_false') {
                // Present the real statement; the correct answer is True (the statement is
                // drawn from the module content).
                $questions[] = [
                    'question' => mb_substr($stem, 0, 240),
                    'options' => ['True', 'False'],
                    'correct_answer' => 'True',
                ];
                continue;
            }

            // Build 4 options: one correct, three plausible distractors from keywords.
            $correct = $stem;
            $distractors = [];
            $kwi = 0;
            while (count($distractors) < 3 && count($keywords) > 0) {
                $word = $keywords[$kwi % count($keywords)];
                $kwi++;
                $candidate = ucfirst($word) . '.';
                if (! in_array($candidate, $distractors, true) && mb_strtolower($candidate) !== mb_strtolower($correct)) {
                    $distractors[] = $candidate;
                }
            }
            while (count($distractors) < 3) {
                $distractors[] = 'Option ' . chr(65 + count($distractors));
            }

            // Shuffle so the correct answer isn't always first.
            $options = array_merge([$correct], $distractors);
            shuffle($options);
            $correctAnswer = '';
            foreach ($options as $opt) {
                if (mb_strtolower($opt) === mb_strtolower($correct)) {
                    $correctAnswer = $opt;
                    break;
                }
            }

            $questions[] = [
                'question' => mb_substr($stem, 0, 240),
                'options' => array_values($options),
                'correct_answer' => $correctAnswer,
            ];
        }

        return $questions;
    }

    /**
     * Call an OpenAI-compatible chat completions endpoint and return the parsed questions,
     * or null on failure.
     *
     * Uses a plain chat-completions payload (no response_format) so any
     * OpenAI-compatible endpoint works — OpenAI, OpenRouter, LM Studio, Ollama, etc.
     * Many of these reject the json_object response_format, so we instead instruct the
     * model to return JSON and parse it defensively, including extracting JSON from
     * markdown code fences.
     */
    private function callOpenAi(string $prompt): ?array
    {
        $baseUrl = rtrim((string) config('services.openai.url', 'https://api.openai.com/v1'), '/');
        $model = (string) config('services.openai.model', 'gpt-4o-mini');
        $key = (string) config('services.openai.key', '');

        $payload = json_encode([
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => 'You return strict JSON only. Output a single JSON object with a "questions" array. Do not wrap the JSON in markdown code fences.'],
                ['role' => 'user', 'content' => $prompt],
            ],
            'temperature' => 0.4,
        ]);

        $response = null;
        try {
            $response = @file_get_contents(
                $baseUrl.'/chat/completions',
                false,
                stream_context_create([
                    'http' => [
                        'method' => 'POST',
                        'header' => "Content-Type: application/json\r\nAuthorization: Bearer ".$key."\r\n",
                        'content' => $payload,
                        'timeout' => 60,
                        'ignore_errors' => true,
                    ],
                ])
            );
        } catch (\Throwable $e) {
            return null;
        }

        if (! is_string($response) || trim($response) === '') return null;

        $decoded = json_decode($response, true);
        if (! is_array($decoded)) return null;

        // Some APIs return error payloads on failure.
        if (isset($decoded['error'])) {
            return null;
        }

        $choices = $decoded['choices'] ?? [];
        if (! is_array($choices) || $choices === []) return null;
        $firstChoice = $choices[0] ?? [];
        if (! is_array($firstChoice)) return null;
        $message = $firstChoice['message'] ?? [];
        if (! is_array($message)) return null;
        $text = $message['content'] ?? '';
        if (! is_string($text) || trim($text) === '') return null;

        // Extract JSON from the response, stripping markdown code fences if present.
        $parsed = $this->extractJsonFromText($text);
        return is_array($parsed) ? ($parsed['questions'] ?? []) : null;
    }

    /**
     * Parse JSON from a model response, tolerating markdown code fences
     * (```json ... ``` or ``` ... ```) and surrounding prose.
     */
    private function extractJsonFromText(string $text): ?array
    {
        $text = trim($text);

        // Try direct JSON parse first.
        $decoded = json_decode($text, true);
        if (is_array($decoded)) return $decoded;

        // Strip markdown code fences and retry.
        if (preg_match('/```(?:json)?\s*(.*?)\s*```/is', $text, $m)) {
            $decoded = json_decode(trim($m[1]), true);
            if (is_array($decoded)) return $decoded;
        }

        // Extract the first {...} block and parse it.
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $decoded = json_decode($m[0], true);
            if (is_array($decoded)) return $decoded;
        }

        return null;
    }

    /**
     * Normalize an AI-generated question into the database shape, validating options/answers.
     */
    private function normalizeGeneratedQuestion(array $question, string $questionType, int $index): array
    {
        $q = trim((string) ($question['question'] ?? ''));
        $options = array_values(array_filter(array_map(
            fn ($value) => trim((string) $value),
            (array) ($question['options'] ?? [])
        ), fn ($value) => $value !== ''));
        $answer = trim((string) ($question['correct_answer'] ?? ''));

        // Fall back to a sensible default so a partially-formed item never breaks the batch.
        if ($q === '') $q = 'Question '.($index + 1);

        if ($questionType === 'true_false') {
            $options = ['True', 'False'];
            $answer = mb_strtolower($answer) === 'false' ? 'False' : 'True';
        } else {
            if (count($options) < 2) {
                $options = ['Option A', 'Option B', 'Option C', 'Option D'];
            }
            if ($answer === '') $answer = $options[0];
            $matches = array_filter($options, fn ($option) => mb_strtolower($option) === mb_strtolower($answer));
            if ($matches === []) $answer = $options[0];
            else $answer = (string) array_values($matches)[0];
        }

        return [
            'question' => $q,
            'question_type' => $questionType,
            'options' => $questionType === 'true_false' ? ['True', 'False'] : $options,
            'correct_answer' => $answer,
            'points' => 1,
            'sort_order' => $index + 1,
        ];
    }

    /**
     * Import MCQs from a PDF document (#6 manual test creation).
     *
     * Accepts a PDF file upload, extracts its text, parses the multiple-choice questions,
     * and returns them as ready-to-save question objects. The admin reviews the extracted
     * questions and the correct answers (which default to the first option) in the UI, then
     * saves them into a test. This never writes to the database — it only reads the uploaded
     * file and returns parsed questions.
     *
     * Accepts: file (PDF), optional title/placement_type/resource_id/pass_percentage to
     * pre-fill the test that will hold the imported questions.
     */
    public function importPdfQuestions(Request $request, int $moduleId): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);

        $file = $request->file('file');
        if (! $file) {
            return response()->json(['message' => 'Choose a PDF file to import.'], 422);
        }
        if (! $file->isValid() || $file->getError() !== UPLOAD_ERR_OK) {
            return response()->json(['message' => 'The PDF file could not be uploaded. Try again.'], 422);
        }
        $extension = strtolower($file->getClientOriginalExtension());
        if ($extension !== 'pdf' && $file->getMimeType() !== 'application/pdf') {
            return response()->json(['message' => 'Only PDF documents can be imported.'], 422);
        }

        $pdfBytes = (string) file_get_contents($file->getPathname());
        if ($pdfBytes === '') {
            return response()->json(['message' => 'The PDF file is empty or could not be read.'], 422);
        }

        $extractor = new PdfTextExtractor();
        $text = $extractor->extract($pdfBytes);
        if (trim($text) === '') {
            return response()->json([
                'message' => 'No readable text was found in this PDF. If it is a scanned image, the text cannot be extracted without OCR.',
            ], 422);
        }

        $parser = new McqParser();
        $questions = $parser->parse($text);

        if ($questions === []) {
            return response()->json([
                'message' => 'No multiple-choice questions were detected in this PDF. Check that the document uses a standard MCQ format (numbered questions with A/B/C/D options).',
                'extractedText' => mb_substr($text, 0, 2000),
            ], 422);
        }

        return response()->json([
            'questions' => $questions,
            'extractedText' => mb_substr($text, 0, 2000),
            'count' => count($questions),
        ]);
    }

    public function updateTest(Request $request, int $moduleId): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);
        $test = $module->trainingTest()->with('questions')->firstOrFail();
        $data = $this->testData($request);
        $test->fill($data)->save();
        return response()->json(['test' => $this->serializeTest($test->fresh('questions'), true)]);
    }

    public function updateTestById(Request $request, int $testId): JsonResponse
    {
        $test = TrainingTest::with('questions')->findOrFail($testId);
        $data = $this->testData($request);
        if (isset($data['resource_id'])) {
            if ($data['resource_id']) {
                $resource = TrainingResource::whereKey($data['resource_id'])->where('course_id', $test->course_id)->first();
                if (!$resource) return response()->json(['message' => 'That resource does not belong to this module.'], 422);
                $data['resource_id'] = $resource->id;
            } else {
                $data['resource_id'] = null;
            }
        }
        $test->fill($data)->save();
        return response()->json(['test' => $this->serializeTest($test->fresh('questions'), true)]);
    }

    public function deleteTest(int $moduleId): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);
        $test = $module->trainingTest()->firstOrFail();
        $test->delete();
        return response()->json(['message' => 'Training test and its questions deleted.']);
    }

    public function deleteTestById(int $testId): JsonResponse
    {
        TrainingTest::findOrFail($testId)->delete();
        return response()->json(['message' => 'Training test and its questions deleted.']);
    }

    private function testData(Request $request): array
    {
        return $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'pass_percentage' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'placement_type' => ['sometimes', 'in:module,final,resource'],
            'resource_id' => ['sometimes', 'nullable', 'integer', 'exists:training_resources,id'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'answer_lock_mode' => ['sometimes', 'in:lock,changeable'],
        ]);
    }

    public function addQuestion(Request $request, int $moduleId): JsonResponse
    {
        // When a specific test id is supplied, add the question there (used for resource/final tests).
        $testId = $request->input('test_id');
        if ($testId) {
            $test = TrainingTest::findOrFail((int) $testId);
            if ($test->course_id !== (int) $moduleId) {
                return response()->json(['message' => 'That test does not belong to this module.'], 422);
            }
        } else {
            $test = TrainingCourse::findOrFail($moduleId)->trainingTest()->firstOrFail();
        }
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
        $url = $resource->file_path ? '/storage/'.$resource->file_path : $resource->url;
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
            'mime_type' => $resource->mime_type,
            'duration_minutes' => $resource->duration_minutes,
            'required_minutes' => $resource->required_minutes,
            'sort_order' => (int) $resource->sort_order,
        ];
    }

    private function serializeTest(TrainingTest $test, bool $includeAnswers): array
    {
        return [
            'id' => $test->id,
            'module_id' => (int) $test->course_id,
            'placement_type' => $test->placement_type,
            'resource_id' => $test->resource_id,
            'sort_order' => (int) $test->sort_order,
            'title' => $test->title,
            'description' => $test->description,
            'pass_percentage' => (int) $test->pass_percentage,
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
