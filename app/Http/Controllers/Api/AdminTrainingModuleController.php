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
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminTrainingModuleController extends Controller
{
    private const SECTION_TYPES = ['hero', 'paragraph', 'heading', 'callout', 'list'];
    private const QUESTION_TYPES = \App\Services\AiAssessmentSettings::TYPES;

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

    // The receipt belongs to one authenticated uploader and module. It is
    // derivable without a schema change or touching any historical resource.
    private function receiptStem(Request $request, int $moduleId, string $uploadId): string
    {
        return 'training/'.$moduleId.'/receipts/'.hash('sha256', $request->user()->id.':'.strtolower($uploadId));
    }

    private function receiptResource(int $moduleId, string $stem): ?TrainingResource
    {
        return TrainingResource::where('course_id', $moduleId)
            ->where('file_path', 'like', $stem.'.%')->first();
    }

    private function receiptResponse(TrainingResource $resource, int $status = 200): JsonResponse
    {
        if (!Storage::disk('public')->exists($resource->file_path)) {
            return response()->json(['message' => 'The upload record exists but its stored file is unavailable. Contact an administrator; do not upload it again.'], 409);
        }
        return response()->json(['resource' => $this->serializeResource($resource)], $status);
    }

    public function uploadReceipt(Request $request, int $moduleId, string $uploadId): JsonResponse
    {
        abort_unless(Str::isUuid($uploadId), 404);
        TrainingCourse::findOrFail($moduleId);
        $resource = $this->receiptResource($moduleId, $this->receiptStem($request, $moduleId, $uploadId));
        abort_unless($resource, 404, 'No completed upload was found for this reference.');
        return $this->receiptResponse($resource)->header('Cache-Control', 'private, no-store');
    }

    private function assertReceiptMatches(TrainingResource $resource, array $attributes, string $originalName, ?string $incomingPath = null): void
    {
        foreach (['subsection_id', 'type', 'title', 'duration_minutes', 'required_minutes'] as $key) {
            if ((string) ($resource->{$key} ?? '') !== (string) ($attributes[$key] ?? '')) {
                abort(409, 'This upload reference belongs to a different resource. No existing file was changed.');
            }
        }
        if (strtolower(pathinfo($resource->file_path, PATHINFO_EXTENSION)) !== strtolower(pathinfo($originalName, PATHINFO_EXTENSION))) {
            abort(409, 'This upload reference belongs to a different file type.');
        }
        if ($incomingPath !== null) {
            $disk = Storage::disk('public');
            if (!$disk->exists($resource->file_path)) abort(409, 'The existing upload file is unavailable.');
            $saved = hash_file('sha256', $disk->path($resource->file_path));
            $incoming = hash_file('sha256', $incomingPath);
            if (!$saved || !$incoming || !hash_equals($saved, $incoming)) {
                abort(409, 'This upload reference belongs to different file bytes.');
            }
        }
    }

    private function uploadAttributes(array $data, ?TrainingSubsection $section, string $originalName): array
    {
        return [
            'subsection_id' => $section?->id,
            'type' => $data['type'],
            'source' => 'upload',
            'title' => trim((string) ($data['title'] ?? '')) ?: Str::limit(pathinfo($originalName, PATHINFO_FILENAME), 255, ''),
            'url' => null,
            'duration_minutes' => $data['duration_minutes'] ?? null,
            'required_minutes' => $data['required_minutes'] ?? null,
        ];
    }

    public function uploadResource(Request $request, int $moduleId, TrainingMediaStorage $media): JsonResponse
    {
        $module = TrainingCourse::findOrFail($moduleId);
        $data = $request->validate([
            'upload_id' => ['nullable', 'uuid'],
            'type' => ['required', 'in:video,pdf,image'],
            'title' => ['nullable', 'string', 'max:255'],
            'file' => ['required', 'file', 'max:2097152'],
            'file_size' => ['sometimes', 'integer', 'min:1', 'max:2147483648'],
            'section_id' => ['nullable', 'integer', 'exists:training_subsections,id'],
            'duration_minutes' => ['required_if:type,video', 'nullable', 'integer', 'min:1', 'max:120'],
            'required_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:600'],
        ]);
        $section = $this->sectionForModule($module, $data['section_id'] ?? null);
        $file = $data['file'];
        // The direct video policy is independent of the older document and
        // legacy chunk endpoints; never assemble a new direct video.
        if ($data['type'] === 'video' && ((int) $file->getSize() > 1073741824 || (int) ($data['file_size'] ?? 0) > 1073741824)) {
            throw ValidationException::withMessages(['file' => ['Choose a video no larger than 1 GiB (1024 MiB).']]);
        }
        if (isset($data['file_size']) && (int) $data['file_size'] !== (int) $file->getSize()) {
            throw ValidationException::withMessages(['file' => ['The received file size differs from the original file. The video was not saved.']]);
        }
        $attributes = $this->uploadAttributes($data, $section, $file->getClientOriginalName());
        $stem = !empty($data['upload_id']) ? $this->receiptStem($request, $moduleId, $data['upload_id']) : null;
        // Serialize creation and sort allocation for a module; an interrupted DB
        // commit never causes deletion of a published file.
        [$resource, $created] = DB::transaction(function () use ($moduleId, $section, $file, $attributes, $stem, $media): array {
            $module = TrainingCourse::whereKey($moduleId)->lockForUpdate()->firstOrFail();
            if ($stem && ($existing = $this->receiptResource($moduleId, $stem))) {
                $this->assertReceiptMatches($existing, $attributes, $file->getClientOriginalName(), $file->getRealPath());
                return [$existing, false];
            }
            $fileData = $media->storeUploaded($file, $moduleId, $attributes['type'], $stem);
            $resource = $module->allResources()->create($attributes + [
                'file_path' => $fileData['path'],
                'mime_type' => $fileData['mime_type'],
                'sort_order' => (int) $this->resourceQuery($moduleId, $section?->id)->max('sort_order') + 1,
            ]);
            return [$resource, true];
        });
        return $this->receiptResponse($resource, $created ? 201 : 200);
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

    // A bounded set of local lock files serializes chunk writes and assembly
    // for each operation on the configured single-server local storage disk.
    private function withUploadLock(Request $request, string $uploadId, callable $callback): JsonResponse
    {
        $bucket = substr(hash('sha256', $request->user()->id.':'.strtolower($uploadId)), 0, 2);
        $directory = storage_path('framework/cache');
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            abort(503, 'The upload lock directory is unavailable.');
        }
        $path = $directory.'/zd-upload-'.$bucket.'.lock';
        $handle = @fopen($path, 'c');
        if ($handle === false) abort(503, 'The upload lock could not be opened.');
        try {
            if (!flock($handle, LOCK_EX)) abort(503, 'The upload lock could not be acquired.');
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    // Check one acknowledged chunk without sending its bytes again. Only the
    // authenticated uploader's private temporary session is ever inspected.
    public function checkUploadChunk(Request $request, string $uploadId, int $chunkIndex): JsonResponse
    {
        abort_unless(Str::isUuid($uploadId) && $chunkIndex >= 0 && $chunkIndex < 512, 404);
        $data = $request->validate([
            'total_chunks' => ['required', 'integer', 'min:1', 'max:512'],
            'chunk_bytes' => ['required', 'integer', 'min:1', 'max:10485760'],
            'sha256' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
        ]);
        abort_unless($chunkIndex < (int) $data['total_chunks'], 422, 'The chunk index is outside the upload.');
        return $this->withUploadLock($request, $uploadId, function () use ($request, $uploadId, $chunkIndex, $data): JsonResponse {
            $disk = Storage::disk('local');
            $base = 'training-chunks/'.$request->user()->id.'/'.$uploadId;
            $metaPath = $base.'/meta.json';
            $part = $base.'/chunks/'.$chunkIndex.'.part';
            $result = ['upload_id' => $uploadId, 'chunk_index' => $chunkIndex, 'stored' => false];
            if ($disk->exists($metaPath)) {
                $meta = json_decode((string) $disk->get($metaPath), true);
                abort_unless(($meta['total_chunks'] ?? null) === (int) $data['total_chunks'], 409, 'The chunk count changed during this upload. Select the original file.');
                if ($disk->exists($part)) {
                    $hash = hash_file('sha256', $disk->path($part));
                    abort_unless((int) $disk->size($part) === (int) $data['chunk_bytes'] && $hash && hash_equals($hash, $data['sha256']), 409, 'A different chunk is already saved at this index. Select the original file.');
                    $result['stored'] = true;
                }
            }
            return response()->json($result)->header('Cache-Control', 'private, no-store');
        });
    }

    public function uploadChunk(Request $request): JsonResponse
    {
        $data = $request->validate([
            'upload_id' => ['required', 'uuid'],
            'chunk_index' => ['required', 'integer', 'min:0', 'max:511'],
            'total_chunks' => ['required', 'integer', 'min:1', 'max:512'],
            'file' => ['required', 'file', 'max:10240'],
            'chunk_bytes' => ['sometimes', 'integer', 'min:1', 'max:10485760'],
        ]);
        if (isset($data['chunk_bytes']) && (int) $data['chunk_bytes'] !== (int) $data['file']->getSize()) {
            throw ValidationException::withMessages(['file' => ['The video chunk was not received completely. Resume the original upload.']]);
        }
        if ($data['chunk_index'] >= $data['total_chunks']) {
            throw ValidationException::withMessages(['chunk_index' => ['The chunk index must be lower than total_chunks.']]);
        }

        return $this->withUploadLock($request, $data['upload_id'], function () use ($request, $data): JsonResponse {
            $disk = Storage::disk('local');
            $base = 'training-chunks/'.$request->user()->id.'/'.$data['upload_id'];
            $metaPath = $base.'/meta.json';
            if ($disk->exists($metaPath)) {
                $meta = json_decode((string) $disk->get($metaPath), true);
                if (($meta['total_chunks'] ?? null) !== (int) $data['total_chunks']) {
                    return response()->json(['message' => 'The chunk count changed during this upload.'], 409);
                }
            } elseif (!$disk->put($metaPath, json_encode(['total_chunks' => (int) $data['total_chunks']], JSON_THROW_ON_ERROR))) {
                return response()->json(['message' => 'Could not initialize this upload session.'], 503);
            }

            $chunkPath = $base.'/chunks/'.$data['chunk_index'].'.part';
            if ($disk->exists($chunkPath)) {
                $old = hash_file('sha256', $disk->path($chunkPath));
                $new = hash_file('sha256', $data['file']->getRealPath());
                if (!$old || !$new || !hash_equals($old, $new)) {
                    return response()->json(['message' => 'A different chunk is already saved at this index.'], 409);
                }
            } else {
                $temporary = $data['file']->storeAs($base.'/chunks', Str::uuid().'.pending', 'local');
                if (!$temporary) return response()->json(['message' => 'Could not store this upload chunk.'], 503);
                try {
                    if ($disk->size($temporary) !== $data['file']->getSize() || !$disk->move($temporary, $chunkPath)) {
                        return response()->json(['message' => 'Could not store this upload chunk completely.'], 503);
                    }
                } finally {
                    if ($disk->exists($temporary)) $disk->delete($temporary);
                }
            }
            return response()->json(['upload_id' => $data['upload_id'], 'chunk_index' => (int) $data['chunk_index'], 'stored' => true]);
        });
    }

    public function completeUpload(Request $request, TrainingMediaStorage $media): JsonResponse
    {
        $data = $request->validate([
            'upload_id' => ['required', 'uuid'],
            'total_chunks' => ['required', 'integer', 'min:1', 'max:512'],
            'file_name' => ['required', 'string', 'max:255'],
            'file_size' => ['sometimes', 'integer', 'min:1', 'max:2147483648'],
            'module_id' => ['required', 'integer', 'exists:training_courses,id'],
            'type' => ['required', 'in:video,pdf,image'],
            'title' => ['nullable', 'string', 'max:255'],
            'section_id' => ['nullable', 'integer', 'exists:training_subsections,id'],
            'duration_minutes' => ['required_if:type,video', 'nullable', 'integer', 'min:1', 'max:120'],
            'required_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:600'],
        ]);
        $module = TrainingCourse::findOrFail($data['module_id']);
        $section = $this->sectionForModule($module, $data['section_id'] ?? null);
        $attributes = $this->uploadAttributes($data, $section, $data['file_name']);
        $stem = $this->receiptStem($request, $module->id, $data['upload_id']);
        return $this->withUploadLock($request, $data['upload_id'], function () use ($request, $data, $module, $section, $attributes, $stem, $media): JsonResponse {
            $disk = Storage::disk('local');
            $base = 'training-chunks/'.$request->user()->id.'/'.$data['upload_id'];
            // A failed cleanup must never let a retry truncate an inode already
            // published through the atomic-link fast path.
            $assembledRelative = $base.'/'.Str::uuid().'.assembled.tmp';

            // Keep the upload-session lock during assembly, but never hold a
            // database row lock while scanning or concatenating large files.
            $recover = function () use ($data, $module, $attributes, $stem): ?TrainingResource {
                $existing = $this->receiptResource($module->id, $stem);
                if ($existing) {
                    $this->assertReceiptMatches($existing, $attributes, $data['file_name']);
                    if (isset($data['file_size'])) {
                        $public = Storage::disk('public');
                        abort_unless($public->exists($existing->file_path) && (int) $public->size($existing->file_path) === (int) $data['file_size'], 409, 'The saved upload size does not match this file. No existing file was changed.');
                    }
                }
                return $existing;
            };
            $resource = $recover();
            $created = false;
            if (!$resource) {
                $assemblyStarted = microtime(true);
                $metaPath = $base.'/meta.json';
                abort_unless($disk->exists($metaPath), 404, 'This upload session was not found.');
                $meta = json_decode((string) $disk->get($metaPath), true);
                abort_unless(($meta['total_chunks'] ?? null) === (int) $data['total_chunks'], 422, 'The chunk count does not match this upload session.');
                $parts = [];
                $totalBytes = 0;
                for ($i = 0; $i < (int) $data['total_chunks']; $i++) {
                    $part = $base.'/chunks/'.$i.'.part';
                    abort_unless($disk->exists($part), 422, 'Upload is incomplete; one or more chunks are missing.');
                    $size = (int) $disk->size($part);
                    $parts[] = [$part, $size];
                    $totalBytes += $size;
                }
                abort_unless($totalBytes >= 1 && $totalBytes <= 2147483648, 422, 'The file must be larger than zero and no larger than 2048 MB.');
                if (isset($data['file_size']) && (int) $data['file_size'] !== $totalBytes) {
                    throw ValidationException::withMessages(['file' => ['The assembled video is incomplete. Resume the original upload; no resource was created.']]);
                }
                $assembledPath = $disk->path($assembledRelative);
                try {
                    $output = @fopen($assembledPath, 'wb');
                    if ($output === false) abort(503, 'Could not prepare the assembled upload.');
                    try {
                        foreach ($parts as [$part, $size]) {
                            $input = $disk->readStream($part);
                            if ($input === false) throw new \RuntimeException('An upload chunk could not be read.');
                            try {
                                if (stream_copy_to_stream($input, $output) !== $size) {
                                    throw new \RuntimeException('An upload chunk could not be assembled completely.');
                                }
                            } finally {
                                fclose($input);
                            }
                        }
                        if (!fflush($output)) throw new \RuntimeException('The assembled upload could not be flushed.');
                    } finally {
                        fclose($output);
                    }
                    clearstatcache(true, $assembledPath);
                    if (filesize($assembledPath) !== $totalBytes) {
                        throw new \RuntimeException('The assembled file size did not match the received chunks.');
                    }
                    $assemblyMs = (int) round((microtime(true) - $assemblyStarted) * 1000);
                    $publishStarted = microtime(true);
                    [$resource, $created] = DB::transaction(function () use ($data, $module, $section, $attributes, $stem, $media, $assembledPath, $recover): array {
                        $lockedModule = TrainingCourse::whereKey($module->id)->lockForUpdate()->firstOrFail();
                        // A direct upload or finalization may have committed while
                        // we assembled. Recheck inside the same creation lock.
                        if ($existing = $recover()) return [$existing, false];
                        $fileData = $media->storeAssembled($assembledPath, $data['file_name'], $module->id, $data['type'], $stem, true);
                        $resource = $lockedModule->allResources()->create($attributes + [
                            'file_path' => $fileData['path'],
                            'mime_type' => $fileData['mime_type'],
                            'sort_order' => (int) $this->resourceQuery($module->id, $section?->id)->max('sort_order') + 1,
                        ]);
                        return [$resource, true];
                    });
                    // Timing data only, no credentials, user content, or filenames.
                    try {
                        \Illuminate\Support\Facades\Log::info('training_upload_finalization', [
                            'module_id' => $module->id,
                            'bytes' => $totalBytes,
                            'chunks' => count($parts),
                            'assembly_ms' => $assemblyMs,
                            'publish_db_ms' => (int) round((microtime(true) - $publishStarted) * 1000),
                        ]);
                    } catch (\Throwable) { /* Logging must not change the outcome. */ }
                } finally {
                    // Only the derived assembly is disposable. The original
                    // chunks remain available if validation or DB insertion fails.
                    try { $disk->delete($assembledRelative); } catch (\Throwable) { /* Best effort. */ }
                }
            }
            $response = $this->receiptResponse($resource, $created ? 201 : 200);
            // Cleanup only this uploader's temporary session, after committed record
            // and file verification. Cleanup failure must not invalidate success.
            if ($response->isSuccessful()) {
                try {
                    $disk->deleteDirectory($base);
                } catch (\Throwable $exception) {
                    try {
                        \Illuminate\Support\Facades\Log::warning('Upload temporary cleanup failed', ['module_id' => $module->id]);
                    } catch (\Throwable) { /* The saved resource is still authoritative. */ }
                }
            }
            return $response;
        });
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
            'placement_type' => ['sometimes', 'in:module,final,resource,section'],
            'section_id' => ['sometimes', 'nullable', 'integer'],
            'duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:240'],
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

            $sectionId = null;
            if ($placement === 'section') {
                $section = $lockedModule->subsections()->whereKey($data['section_id'] ?? 0)->first();
                if (!$section) throw ValidationException::withMessages(['section_id' => ['Choose a section in this module.']]);
                $sectionId = (int) $section->id;
                if ($data['is_published'] ?? true) throw ValidationException::withMessages(['is_published' => ['Create a draft and save valid questions before publishing a section assessment.']]);
            }
            $metadata = [];
            if ($sectionId !== null || isset($data['duration_minutes'])) {
                $metadata['zd_manual_settings'] = ['section_id' => $sectionId, 'duration_minutes' => $data['duration_minutes'] ?? null];
            }
            return $lockedModule->trainingTests()->create([
                'course_id' => $lockedModule->id,
                'placement_type' => $placement,
                'resource_id' => $resourceId,
                'published_snapshot' => $metadata ?: null,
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
        $sources = $sourceReader->collect($module, $sourceIds, $data['video_transcripts'] ?? [], null, true);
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
            $test = TrainingTest::whereKey($test->id)->lockForUpdate()->with('questions')->firstOrFail();
            $placement = $data['placement_type'] ?? $test->placement_type;
            $settings = $test->aiSettings();
            if ($settings && ($data['is_published'] ?? false) && !$test->isPublished()) {
                $job = \App\Models\TrainingAiGenerationJob::find($settings['generation_job_id'] ?? '');
                if (!$job || $job->status !== 'complete') throw ValidationException::withMessages(['is_published' => ['Finish the requested AI generation before publishing.']]);
            }
            $manual = $test->manualSettings();
            if ($placement === 'section') {
                $sectionId = $data['section_id'] ?? $test->sectionId();
                if (!$module->subsections()->whereKey($sectionId)->exists()) throw ValidationException::withMessages(['section_id' => ['Choose a section in this module.']]);
                if ($settings) $settings['section_id'] = (int) $sectionId;
                else $manual['section_id'] = (int) $sectionId;
            } else {
                if ($settings) $settings['section_id'] = null;
                elseif ($manual) $manual['section_id'] = null;
            }
            if (array_key_exists('duration_minutes', $data)) {
                if ($settings) $settings['duration_minutes'] = $data['duration_minutes'];
                elseif ($data['duration_minutes'] !== null || $manual) $manual['duration_minutes'] = $data['duration_minutes'];
            }
            if ($settings) $data['published_snapshot'] = $settings;
            elseif ($manual) {
                $snapshot = $test->published_snapshot ?? [];
                $snapshot['zd_manual_settings'] = $manual;
                $data['published_snapshot'] = $snapshot;
            }
            unset($data['section_id'], $data['duration_minutes']);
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
            'placement_type' => ['sometimes', 'in:module,final,resource,section'],
            'section_id' => ['sometimes','nullable','integer'],
            'duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:240'],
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

    public function serializeAiDraft(TrainingTest $test): array { return $this->serializeTest($test, true); }

    private function serializeTest(TrainingTest $test, bool $includeAnswers): array
    {
        return [
            'id' => $test->id,
            'module_id' => (int) $test->course_id,
            'placement_type' => $test->placement_type,
            'resource_id' => $test->resource_id,
            'section_id' => $test->sectionId(),
            'duration_minutes' => $test->durationMinutes(),
            'ai_settings' => $includeAnswers ? $test->aiSettings() : null,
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
            'options' => $question->aiDetails() ? $question->displayOptions() : $question->options,
            'points' => (int) $question->points,
            'sort_order' => (int) $question->sort_order,
        ];
        if ($includeAnswer) { $item['correct_answer'] = $question->correct_answer; $item['ai_details'] = $question->aiDetails(); }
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
            'options' => ['sometimes','nullable','array','max:10'],
            'options.*' => ['required','string','max:500'],
            'correct_answer' => [$partial?'sometimes':'required','string','max:6000'],
            'points' => ['sometimes','integer','min:1','max:100'],
            'sort_order' => ['sometimes','integer','min:0','max:10000'],
            'ai_details' => ['sometimes','array'],
            'ai_details.difficulty' => ['sometimes','in:easy,medium,hard'],
            'ai_details.explanation' => ['sometimes','nullable','string','max:2000'],
            'ai_details.rubric' => ['sometimes','nullable','string','max:3000'],
            'ai_details.partial_credit' => ['sometimes','boolean'],
            'ai_details.accepted_answers' => ['sometimes','array','max:5'],
            'ai_details.accepted_answers.*' => ['required','string','max:2000'],
        ]);
        $details=$existing?->aiDetails()??[];
        $merged=array_merge($existing?->only(['question','question_type','correct_answer','points','sort_order'])??[],['options'=>$existing?->displayOptions()],$data);
        $type=$merged['question_type']??'multiple_choice';
        $merged['question']=trim((string)($merged['question']??''));
        $merged['correct_answer']=trim((string)($merged['correct_answer']??''));
        $merged['points']=(int)($merged['points']??1);
        $choices=array_values(array_map(fn($v)=>trim((string)$v),$merged['options']??[]));
        if ($type==='true_false') {
            $choices=['True','False'];
            $answer=mb_strtolower($merged['correct_answer']);
            if(in_array($answer,['true','false'],true))$merged['correct_answer']=$answer==='true'?'True':'False';
        } elseif (!in_array($type,['multiple_choice','multiple_select'],true)) $choices=[];
        if ($type==='multiple_choice'){
            foreach($choices as $choice)if(mb_strtolower($choice)===mb_strtolower($merged['correct_answer']))$merged['correct_answer']=$choice;
        }
        $editable=array_intersect_key($data['ai_details']??[],array_flip(['difficulty','explanation','rubric','partial_credit','accepted_answers']));
        if ($details||$editable||!in_array($type,['multiple_choice','true_false','short_answer'],true)){
            $details=array_replace($details,$editable,['format'=>'zd-ai-v1','choices'=>$choices]);
            if (in_array($type,['short_answer','fill_blank'],true)){
                // Edited answer replaces the old primary key; alternate answers are explicit.
                $alternates=$editable['accepted_answers']??($merged['correct_answer']===($existing?->correct_answer??null)?($details['accepted_answers']??[]):[]);
                $details['accepted_answers']=array_values(array_unique(array_merge([$merged['correct_answer']],$alternates)));
            } elseif($type==='multiple_select') {
                $answers=json_decode($merged['correct_answer'],true);
                $details['accepted_answers']=is_array($answers)?$answers:[];
            } else $details['accepted_answers']=[$merged['correct_answer']];
            if($existing&&($existing->question!==$merged['question']||$existing->correct_answer!==$merged['correct_answer']||$existing->question_type!==$type)) $details['edited_after_generation']=true;
            $merged['options']=$details;
        } else $merged['options']=$choices?:null;
        unset($merged['ai_details']);
        $candidate=new TrainingQuestion($merged);
        if(!$candidate->answerConfigurationValid())throw ValidationException::withMessages(['question'=>['Enter a valid question, distinct options, answer key, marks and (for descriptive formats) marking rubric.']]);
        return $merged;
    }
}
