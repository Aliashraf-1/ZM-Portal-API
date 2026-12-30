<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\AiGenerationException;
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
use App\Services\TrainingGenerationSource;
use App\Services\TrainingTestGenerator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
            'url' => ['required', 'url:http,https', 'max:2048'],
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
            'upload_id' => ['sometimes', 'required', 'uuid'],
            'type' => ['required', 'in:video,pdf,image'],
            'title' => ['nullable', 'string', 'max:255'],
            'file' => ['required', 'file', 'max:2097152'],
            'section_id' => ['nullable', 'integer', 'exists:training_subsections,id'],
            'duration_minutes' => ['required_if:type,video', 'nullable', 'integer', 'min:1', 'max:120'],
            'required_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:600'],
        ]);
        $section = $this->sectionForModule($module, $data['section_id'] ?? null);
        $data['title'] = trim((string) ($data['title'] ?? '')) ?: pathinfo($data['file']->getClientOriginalName(), PATHINFO_FILENAME);
        $key = isset($data['upload_id']) ? $this->uploadReceiptKey($request, $data['upload_id']) : null;
        $fingerprint = $key === null ? null : $this->uploadFingerprint($data, $section, [
            'name' => $data['file']->getClientOriginalName(),
            'sha256' => hash_file('sha256', $data['file']->getRealPath()),
        ]);

        return $this->persistUpload($module, $section, $data, $key, $fingerprint,
            fn (): array => $media->storeUploaded($data['file'], $module->id, $data['type']));
    }

    /**
     * Admin-only, read-only reconciliation. The UUID is not an authorization credential:
     * receipts are scoped to the authenticated uploader and the requested module.
     * A missing receipt does not imply that an in-flight upload has failed.
     */
    public function uploadReceipt(Request $request, int $moduleId, string $uploadId): JsonResponse
    {
        TrainingCourse::findOrFail($moduleId);
        $resource = $this->findUploadReceipt($moduleId, $this->uploadReceiptKey($request, $uploadId));
        if (!$resource) return response()->json(['message' => 'No completed upload receipt is available yet.'], 404);
        return $this->uploadResponse($resource, 200, $uploadId);
    }

    private function uploadReceiptKey(Request $request, string $uploadId): string
    {
        return hash('sha256', $request->user()->getAuthIdentifier().':'.strtolower($uploadId));
    }

    private function findUploadReceipt(int $moduleId, string $key): ?TrainingResource
    {
        return TrainingResource::query()->where('course_id', $moduleId)
            ->where('metadata->upload_receipt', $key)->first();
    }

    private function uploadFingerprint(array $data, ?TrainingSubsection $section, array $file): string
    {
        return hash('sha256', json_encode([
            'section' => $section?->id,
            'type' => $data['type'],
            'title' => $data['title'],
            'duration' => isset($data['duration_minutes']) ? (int) $data['duration_minutes'] : null,
            'required' => isset($data['required_minutes']) ? (int) $data['required_minutes'] : null,
            'file' => $file,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function uploadResponse(TrainingResource $resource, int $status, ?string $uploadId): JsonResponse
    {
        $payload = ['resource' => $this->serializeResource($resource)];
        if ($uploadId !== null) $payload['upload_id'] = $uploadId;
        return response()->json($payload, $status, ['Cache-Control' => 'private, no-store'], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Persist the resource and receipt in the same database transaction, without a schema
     * migration. A module row lock serializes finalization/replay on production MySQL.
     * Do not delete a newly written file on an ambiguous database commit failure: it
     * might already have a committed record. Report only a sanitized correlation ID.
     */
    private function persistUpload(TrainingCourse $module, ?TrainingSubsection $section, array $data, ?string $key, ?string $fingerprint, callable $store): JsonResponse
    {
        $stored = false;
        try {
            [$resource, $created] = DB::transaction(function () use ($module, $section, $data, $key, $fingerprint, $store, &$stored): array {
                TrainingCourse::query()->whereKey($module->id)->lockForUpdate()->firstOrFail();
                if ($key !== null && ($existing = $this->findUploadReceipt($module->id, $key))) {
                    abort_unless(hash_equals((string) ($existing->metadata['upload_fingerprint'] ?? ''), (string) $fingerprint), 409, 'This upload reference is already associated with another request. Check the saved resource.');
                    return [$existing, false];
                }
                // Recheck section ownership under the transaction before storage.
                if ($section) $this->sectionForModule($module, $section->id);
                $fileData = $store();
                $stored = true;
                $resource = $module->allResources()->create([
                    'subsection_id' => $section?->id,
                    'type' => $data['type'],
                    'source' => 'upload',
                    'title' => $data['title'],
                    'url' => null,
                    'file_path' => $fileData['path'],
                    'mime_type' => $fileData['mime_type'],
                    'duration_minutes' => $data['duration_minutes'] ?? null,
                    'required_minutes' => $data['required_minutes'] ?? null,
                    'sort_order' => (int) $this->resourceQuery($module->id, $section?->id)->max('sort_order') + 1,
                    ...($key !== null ? ['metadata' => ['upload_receipt' => $key, 'upload_fingerprint' => $fingerprint]] : []),
                ]);
                return [$resource, true];
            });
        } catch (\Throwable $exception) {
            if ($stored) Log::warning('Training upload persistence could not be confirmed; reconcile storage and resource record.', [
                'module_id' => $module->id,
                'upload_id' => $data['upload_id'] ?? null,
            ]);
            throw $exception;
        }

        return $this->uploadResponse($resource, $created ? 201 : 200, $data['upload_id'] ?? null);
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
        $isUpload = $resource->file_path || $resource->source === 'upload';
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            // An uploaded resource keeps its stored file. A link edit must leave a
            // usable browser URL, while a title-only edit need not resend the link.
            'url' => $isUpload ? ['exclude'] : ['sometimes', 'required', 'url:http,https', 'max:2048'],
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
        if ($isUpload) unset($data['url']);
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
            'module_id' => ['sometimes', 'required', 'integer', 'exists:training_courses,id'],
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
            if (($meta['total_chunks'] ?? null) !== (int) $data['total_chunks'] || (isset($meta['module_id']) && (int) $meta['module_id'] !== (int) ($data['module_id'] ?? 0))) {
                return response()->json(['message' => 'The upload session does not match this module or chunk count.'], 409);
            }
        } else {
            $savedMeta = $disk->put($metaPath, json_encode(['total_chunks' => (int) $data['total_chunks'], ...isset($data['module_id']) ? ['module_id' => (int) $data['module_id']] : []], JSON_THROW_ON_ERROR));
            abort_unless($savedMeta, 500, 'Could not initialize the upload session.');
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
        $data['title'] = trim((string) ($data['title'] ?? '')) ?: pathinfo($data['file_name'], PATHINFO_FILENAME);
        $key = $this->uploadReceiptKey($request, $data['upload_id']);
        $fingerprint = $this->uploadFingerprint($data, $section, [
            'name' => $data['file_name'], 'chunks' => (int) $data['total_chunks'],
        ]);
        $base = 'training-chunks/'.$request->user()->id.'/'.$data['upload_id'];
        $response = $this->persistUpload($module, $section, $data, $key, $fingerprint,
            function () use ($request, $data, $module, $media): array {
                return $this->assembleUpload($request, $data, $module, $media);
            });
        // Only remove this uploader's temporary chunks after the record is confirmed.
        // Cleanup failure must not turn a successful database commit into a false failure.
        try {
            Storage::disk('local')->deleteDirectory($base);
        } catch (\Throwable) {
            Log::warning('Training upload committed; temporary chunk cleanup failed.', ['upload_id' => $data['upload_id'], 'module_id' => $module->id]);
        }
        return $response;
    }

    private function assembleUpload(Request $request, array $data, TrainingCourse $module, TrainingMediaStorage $media): array
    {
        $disk = Storage::disk('local');
        $base = 'training-chunks/'.$request->user()->id.'/'.$data['upload_id'];
        $metaPath = $base.'/meta.json';
        abort_unless($disk->exists($metaPath), 404, 'This upload session was not found.');
        $meta = json_decode((string) $disk->get($metaPath), true);
        if (($meta['total_chunks'] ?? null) !== (int) $data['total_chunks'] || (isset($meta['module_id']) && (int) $meta['module_id'] !== (int) $module->id)) {
            abort(422, 'The module or chunk count does not match this upload session.');
        }

        $parts = [];
        $totalBytes = 0;
        for ($i = 0; $i < (int) $data['total_chunks']; $i++) {
            $part = $base.'/chunks/'.$i.'.part';
            abort_unless($disk->exists($part), 422, 'Upload is incomplete; one or more chunks are missing.');
            $parts[] = $part;
            $totalBytes += (int) $disk->size($part);
        }
        if ($totalBytes < 1 || $totalBytes > 2147483648) {
            abort(422, 'The file must be larger than zero and no larger than 2048 MB.');
        }

        $assembledRelative = $base.'/assembled.tmp';
        $disk->makeDirectory($base);
        $assembledPath = $disk->path($assembledRelative);
        $output = fopen($assembledPath, 'wb');
        abort_if($output === false, 500, 'Could not prepare the assembled upload.');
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

        return $media->storeAssembled($assembledPath, $data['file_name'], $module->id, $data['type']);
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
            'answer_lock_mode' => ['sometimes', 'in:lock,changeable'],
            'is_published' => ['sometimes', 'boolean'],
            'max_attempts' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'show_answers_after_submit' => ['sometimes', 'boolean'],
        ]);
        $test = DB::transaction(function () use ($module, $data): TrainingTest {
            $lockedModule = TrainingCourse::whereKey($module->id)->lockForUpdate()->firstOrFail();
            $placement = $data['placement_type'] ?? 'module';
            if ($placement === 'module' && ($data['is_published'] ?? true) && $lockedModule->trainingTest()->exists()) {
                abort(409, 'This module already has a module-level test.');
            }
            $resourceId = null;
            if ($placement === 'resource') {
                $resource = $lockedModule->allResources()->whereKey($data['resource_id'] ?? 0)->whereIn('type', ['pdf', 'video'])->first();
                if (! $resource) {
                    throw ValidationException::withMessages(['resource_id' => ['Choose a video or PDF from this module for the test placement.']]);
                }
                $resourceId = $resource->id;
            }

            return $lockedModule->trainingTests()->create([
                'course_id' => $lockedModule->id,
                'placement_type' => $placement,
                'resource_id' => $resourceId,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'pass_percentage' => $data['pass_percentage'] ?? 70,
                'answer_lock_mode' => $data['answer_lock_mode'] ?? 'changeable',
                'is_published' => $data['is_published'] ?? true,
                'max_attempts' => $data['max_attempts'] ?? null,
                'show_answers_after_submit' => $data['show_answers_after_submit'] ?? true,
                'sort_order' => $data['sort_order'] ?? (int) $lockedModule->trainingTests()->max('sort_order') + 1,
            ]);
        });
        return response()->json(['test' => $this->serializeTest($test->load('questions'), true)], 201);
    }

    /**
     * Generate a new draft from explicitly selected PDF page text/video transcripts.
     * Validation and the provider call complete before any database write occurs.
     */
    public function generateTest(Request $request, int $moduleId, TrainingGenerationSource $sourceReader, TrainingTestGenerator $generator): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);
        $data = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'placement_type' => ['sometimes', 'in:module,final,resource'],
            'resource_id' => ['sometimes', 'nullable', 'integer'],
            'source_resource_ids' => ['required', 'array', 'min:1', 'max:10'],
            'source_resource_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'video_transcripts' => ['sometimes', 'array', 'max:10'],
            'video_transcripts.*' => ['required', 'array:resource_id,text'],
            'video_transcripts.*.resource_id' => ['required', 'integer', 'min:1', 'distinct'],
            'video_transcripts.*.text' => ['required', 'string', 'max:60000'],
            'count' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'question_type' => ['sometimes', 'in:multiple_choice,true_false'],
            'pass_percentage' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'answer_lock_mode' => ['sometimes', 'in:lock,changeable'],
        ]);

        $placement = $data['placement_type'] ?? 'module';
        $placementResource = null;
        if ($placement === 'resource') {
            $placementResource = $module->allResources()->whereKey($data['resource_id'] ?? 0)
                ->whereIn('type', ['pdf', 'video'])->first();
            if (! $placementResource) {
                throw ValidationException::withMessages(['resource_id' => ['Choose a video or PDF from this module for the test placement.']]);
            }
        }

        $sourceIds = array_map('intval', $data['source_resource_ids']);
        $sources = $sourceReader->collect($module, $sourceIds, $data['video_transcripts'] ?? []);
        try {
            $questions = $generator->generate($sources, (int) ($data['count'] ?? 5), $data['question_type'] ?? 'multiple_choice');
        } catch (AiGenerationException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'code' => $exception->errorCode], $exception->status);
        }

        $test = DB::transaction(function () use ($module, $data, $placement, $placementResource, $sources, $sourceIds, $questions): TrainingTest {
            // Append a separate draft. Existing published tests and attempts stay intact.
            $lockedModule = TrainingCourse::whereKey($module->id)->lockForUpdate()->firstOrFail();
            if ($lockedModule->allResources()->whereIn('id', $sourceIds)->whereIn('type', ['pdf', 'video'])->count() !== count($sourceIds)
                || ($placementResource && ! $lockedModule->allResources()->whereKey($placementResource->id)->whereIn('type', ['pdf', 'video'])->exists())) {
                abort(422, 'A selected resource changed while the test was generating. Reload the editor and try again.');
            }

            $sourceNames = array_map(static fn (array $source): string => '#'.$source['resource_id'].' '.$source['title'].' ('.$source['type'].')', $sources);
            $created = $lockedModule->trainingTests()->create([
                'course_id' => $lockedModule->id,
                'placement_type' => $placement,
                'resource_id' => $placementResource?->id,
                'title' => trim((string) ($data['title'] ?? '')) ?: ($placement === 'final' ? 'Final assessment' : 'Resource knowledge check'),
                'description' => "AI draft generated from selected PDFs and video transcripts. Review every answer before publishing.\nSources: ".implode('; ', $sourceNames),
                'pass_percentage' => $data['pass_percentage'] ?? 70,
                'answer_lock_mode' => $data['answer_lock_mode'] ?? 'changeable',
                'is_published' => false,
                'sort_order' => (int) $lockedModule->trainingTests()->max('sort_order') + 1,
            ]);
            $created->questions()->createMany($questions);
            return $created->fresh('questions');
        });

        return response()->json(['test' => $this->serializeTest($test, true)], 201);
    }

    /**
     * Import MCQs from a PDF document (#6 manual test creation).
     *
     * Accepts a PDF file upload, extracts its text, parses the multiple-choice questions,
     * and returns them as ready-to-save question objects. The admin reviews the extracted
     * questions and any detected answers in the UI, then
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
        if ($extension !== 'pdf' || $file->getMimeType() !== 'application/pdf') {
            return response()->json(['message' => 'Only PDF documents can be imported.'], 422);
        }
        if ($file->getSize() > PdfTextExtractor::MAX_FILE_BYTES) {
            return response()->json(['message' => 'Use a PDF up to 20 MB for question import.'], 422);
        }

        $pdfBytes = (string) file_get_contents($file->getPathname());
        if ($pdfBytes === '') {
            return response()->json(['message' => 'The PDF file is empty or could not be read.'], 422);
        }

        $extractor = new PdfTextExtractor();
        try {
            $text = $extractor->extractOrFail($pdfBytes);
        } catch (\RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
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
        return $this->saveTestChanges($test, $this->testData($request));
    }

    public function updateTestById(Request $request, int $testId): JsonResponse
    {
        $test = TrainingTest::with('questions')->findOrFail($testId);
        return $this->saveTestChanges($test, $this->testData($request));
    }

    private function saveTestChanges(TrainingTest $test, array $data): JsonResponse
    {
        DB::transaction(function () use ($test, $data): void {
            $module = TrainingCourse::whereKey($test->course_id)->lockForUpdate()->firstOrFail();
            $placement = $data['placement_type'] ?? $test->placement_type;
            if ($placement === 'resource') {
                $resourceId = array_key_exists('resource_id', $data) ? $data['resource_id'] : $test->resource_id;
                $resource = $module->allResources()->whereKey($resourceId ?? 0)->whereIn('type', ['pdf', 'video'])->first();
                if (! $resource) {
                    throw ValidationException::withMessages(['resource_id' => ['Choose a video or PDF from this module for the test placement.']]);
                }
                $data['resource_id'] = $resource->id;
            } else {
                $data['resource_id'] = null;
            }
            if (($data['is_published'] ?? false) && ! $test->isPublished() && $test->configurationError()) {
                throw ValidationException::withMessages(['is_published' => ['Complete and save valid questions and answers before publishing this test.']]);
            }
            $test->fill($data)->save();
        });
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
            'is_published' => ['sometimes', 'boolean'],
            'max_attempts' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'show_answers_after_submit' => ['sometimes', 'boolean'],
        ]);
    }

    public function addQuestion(Request $request, int $moduleId): JsonResponse
    {
        // When a specific test id is supplied, add the question there (used for resource/final tests).
        $request->validate(['test_id' => ['sometimes', 'nullable', 'integer', 'min:1']]);
        $testId = $request->input('test_id');
        if ($testId) {
            $test = TrainingTest::findOrFail((int) $testId);
            if ((int) $test->course_id !== (int) $moduleId) {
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
        $url = $resource->contentUrl();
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
            'answer_lock_mode' => $test->answer_lock_mode ?: 'changeable',
            'is_published' => $test->isPublished(),
            'max_attempts' => $test->attemptLimit(),
            'show_answers_after_submit' => $test->showsAnswers(),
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
