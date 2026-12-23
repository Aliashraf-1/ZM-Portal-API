<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Quiz;
use App\Models\QuizQuestion;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingResource;
use App\Models\TrainingSubsection;
use App\Services\QuizGenerator;
use App\Services\TrainingMediaStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AdminTrainingController extends Controller
{
    public function index(): JsonResponse
    {
        $courses = TrainingCourse::with(['resources', 'subsections.resources'])->orderBy('sort_order')->get();
        return response()->json(['courses' => $courses->map(fn (TrainingCourse $course): array => $this->serializeCourse($course))]);
    }

    public function show(string $slug): JsonResponse
    {
        $course = $this->findCourse($slug);
        return response()->json(['course' => $this->serializeCourse($course)]);
    }

    public function update(Request $request, string $slug): JsonResponse
    {
        $course = $this->findCourse($slug);
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'icon' => ['nullable', 'string', 'max:32'],
            'short_description' => ['nullable', 'string', 'max:500'],
            'hero_heading' => ['nullable', 'string', 'max:255'],
            'hero_description' => ['nullable', 'string', 'max:4000'],
            'overview' => ['nullable', 'string', 'max:10000'],
            'estimated_minutes' => ['sometimes', 'required', 'integer', 'min:1', 'max:600'],
            'is_active' => ['sometimes', 'boolean'],
            'subsections' => ['sometimes', 'array'],
            'subsections.*.slug' => ['required_with:subsections', 'string', 'alpha_dash', 'max:120'],
            'subsections.*.title' => ['required_with:subsections', 'string', 'max:255'],
            'subsections.*.content' => ['nullable', 'string', 'max:12000'],
            'subsections.*.estimated_minutes' => ['sometimes', 'integer', 'min:1', 'max:600'],
            'subsections.*.is_active' => ['sometimes', 'boolean'],
            'subsections.*.sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);

        DB::transaction(function () use ($course, $data): void {
            $sections = $data['subsections'] ?? null;
            unset($data['subsections']);
            $course->fill($data)->save();
            if ($sections !== null) {
                foreach ($sections as $index => $section) {
                    $course->subsections()->updateOrCreate(
                        ['slug' => $section['slug']],
                        [
                            'title' => $section['title'],
                            'content' => $section['content'] ?? null,
                            'estimated_minutes' => $section['estimated_minutes'] ?? 10,
                            'sort_order' => $section['sort_order'] ?? ($index + 1),
                            'is_active' => $section['is_active'] ?? true,
                        ],
                    );
                }
            }
        });

        return response()->json(['course' => $this->serializeCourse($this->findCourse($slug))]);
    }

    public function uploadResource(Request $request, string $slug, TrainingMediaStorage $media): JsonResponse
    {
        $course = $this->findCourse($slug);
        $data = $request->validate([
            'type' => ['required', 'in:video,pdf,image'],
            'title' => ['required', 'string', 'max:255'],
            'url' => ['required_if:type,video', 'nullable', 'url', 'max:2048'],
            'file' => ['required_if:type,pdf,image', 'nullable', 'file', 'max:10240'],
            'subsection_slug' => ['nullable', 'string', 'exists:training_subsections,slug'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'transcript_text' => ['nullable', 'string', 'max:100000'],
        ]);

        $section = null;
        if (!empty($data['subsection_slug'])) {
            $section = $course->subsections()->where('slug', $data['subsection_slug'])->firstOrFail();
        }

        $file = $request->file('file');
        if ($data['type'] === 'pdf' && $file && strtolower($file->getClientOriginalExtension()) !== 'pdf') {
            return response()->json(['message' => 'SOP documents must be PDF files.'], 422);
        }
        if ($data['type'] === 'image' && $file && !str_starts_with((string) $file->getMimeType(), 'image/')) {
            return response()->json(['message' => 'Choose a valid image file.'], 422);
        }

        $fileData = $file ? $media->storeUploaded($file, $course->id, $data['type']) : null;
        $scope = TrainingResource::where('course_id', $course->id);
        $section ? $scope->where('subsection_id', $section->id) : $scope->whereNull('subsection_id');
        $resource = TrainingResource::create([
            'course_id' => $course->id,
            'subsection_id' => $section?->id,
            'type' => $data['type'],
            'source' => $fileData ? 'upload' : 'url',
            'title' => $data['title'],
            'url' => $data['type'] === 'video' ? $data['url'] : null,
            'file_path' => $fileData['path'] ?? null,
            'storage_disk' => $fileData['storage_disk'] ?? 'public',
            'mime_type' => $fileData['mime_type'] ?? null,
            'duration_minutes' => $data['duration_minutes'] ?? (in_array($data['type'], ['pdf', 'video'], true) ? 1 : null),
            'transcript_text' => $data['transcript_text'] ?? null,
            'sort_order' => (int) $scope->max('sort_order') + 1,
        ]);

        return response()->json(['resource' => $this->serializeResource($resource)], 201);
    }

    public function reorderResources(Request $request, string $slug): JsonResponse
    {
        $course = $this->findCourse($slug);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['required', 'integer'],
            'subsection_slug' => ['nullable', 'string'],
        ]);
        $section = null;
        if (!empty($data['subsection_slug'])) $section = $course->subsections()->where('slug', $data['subsection_slug'])->firstOrFail();
        $query = TrainingResource::where('course_id', $course->id);
        $section ? $query->where('subsection_id', $section->id) : $query->whereNull('subsection_id');
        $actualIds = $query->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $requestedIds = array_map('intval', $data['ids']);
        $sortedRequested = $requestedIds;
        sort($sortedRequested);
        if ($actualIds !== $sortedRequested) return response()->json(['message' => 'The resource order does not match this course section.'], 422);

        DB::transaction(function () use ($requestedIds): void {
            foreach ($requestedIds as $index => $id) TrainingResource::whereKey($id)->update(['sort_order' => $index + 1]);
        });
        return response()->json(['resources' => $query->orderBy('sort_order')->get()->map(fn (TrainingResource $resource): array => $this->serializeResource($resource))]);
    }

    public function destroyResource(TrainingResource $resource): JsonResponse
    {
        if ($resource->file_path) Storage::disk($resource->storage_disk ?: 'public')->delete($resource->file_path);
        $resource->delete();
        return response()->json(['message' => 'Training resource deleted.']);
    }

    public function quiz(string $slug, QuizGenerator $generator): JsonResponse
    {
        $course = $this->findCourse($slug);
        $quiz = $generator->ensureQuiz($course);
        return response()->json(['quiz' => $this->serializeQuiz($quiz, true)]);
    }

    public function generateQuiz(Request $request, string $slug, QuizGenerator $generator): JsonResponse
    {
        $data = $request->validate([
            'resource_ids' => ['required', 'array', 'min:1', 'max:20'],
            'resource_ids.*' => ['required', 'integer', 'distinct'],
            'question_count' => ['sometimes', 'integer', 'min:1', 'max:20'],
        ]);
        $course = $this->findCourse($slug);
        $quiz = $generator->regenerate($course, array_map('intval', $data['resource_ids']), (int) ($data['question_count'] ?? 5));
        return response()->json(['quiz' => $this->serializeQuiz($quiz, true), 'message' => 'New source-based questions were appended without replacing existing questions.']);
    }

    public function saveQuiz(Request $request, string $slug, QuizGenerator $generator): JsonResponse
    {
        $course = $this->findCourse($slug);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'passingPercentage' => ['required', 'integer', 'min:1', 'max:100'],
            'questions' => ['required', 'array', 'min:1', 'max:100'],
            'questions.*.id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'questions.*.questionText' => ['required', 'string', 'max:2000'],
            'questions.*.options' => ['required', 'array', 'min:2', 'max:6'],
            'questions.*.options.*' => ['required', 'string', 'max:300'],
            'questions.*.correctOptionIndex' => ['required', 'integer', 'min:0', 'max:5'],
            'questions.*.explanation' => ['nullable', 'string', 'max:2000'],
        ]);

        foreach ($data['questions'] as $question) {
            if ($question['correctOptionIndex'] >= count($question['options'])) {
                return response()->json(['message' => 'A question’s correct answer must point to one of its options.'], 422);
            }
        }

        $quiz = $generator->ensureQuiz($course);
        foreach ($data['questions'] as $question) {
            if (!empty($question['id']) && !$quiz->questions()->whereKey($question['id'])->exists()) {
                return response()->json(['message' => 'A question ID does not belong to this application quiz.'], 422);
            }
        }
        DB::transaction(function () use ($quiz, $data): void {
            $quiz->update([
                'title' => $data['title'],
                'passing_percentage' => $data['passingPercentage'],
            ]);
            foreach ($data['questions'] as $index => $question) {
                $attributes = [
                    'question_text' => $question['questionText'],
                    'options' => array_values($question['options']),
                    'correct_option_index' => $question['correctOptionIndex'],
                    'explanation' => $question['explanation'] ?? null,
                    'sort_order' => $index + 1,
                ];
                if (!empty($question['id'])) {
                    $quiz->questions()->whereKey($question['id'])->update($attributes);
                } else {
                    $quiz->questions()->create($attributes);
                }
            }
        });

        return response()->json(['quiz' => $this->serializeQuiz($quiz->fresh('questions'), true)]);
    }

    public function destroyQuizQuestion(string $slug, int $questionId): JsonResponse
    {
        $quiz = Quiz::query()->whereHas('course', fn ($query) => $query->where('slug', $slug))->firstOrFail();
        $question = QuizQuestion::query()->where('quiz_id', $quiz->id)->whereKey($questionId)->firstOrFail();
        $question->delete();

        return response()->json([
            'quiz' => $this->serializeQuiz($quiz->fresh('questions'), true),
            'message' => 'The question was removed from the draft. Published and in-progress application snapshots are unchanged until a new version is published.',
        ]);
    }

    public function publishQuiz(string $slug, QuizGenerator $generator): JsonResponse
    {
        $quiz = $generator->ensureQuiz($this->findCourse($slug));
        if ($quiz->questions->isEmpty()) return response()->json(['message' => 'Add at least one question before publishing this application test.'], 422);
        $quiz->forceFill(['is_active' => true, 'published_snapshot' => $quiz->draftSnapshot()])->save();

        return response()->json(['quiz' => $this->serializeQuiz($quiz->fresh('questions'), true)]);
    }

    public function unpublishQuiz(string $slug, QuizGenerator $generator): JsonResponse
    {
        $quiz = $generator->ensureQuiz($this->findCourse($slug));
        $quiz->forceFill(['is_active' => false])->save();

        return response()->json(['quiz' => $this->serializeQuiz($quiz->fresh('questions'), true)]);
    }

    private function findCourse(string $slug): TrainingCourse
    {
        return TrainingCourse::with(['resources', 'subsections.resources', 'quiz.questions'])->where('slug', $slug)->firstOrFail();
    }

    private function serializeCourse(TrainingCourse $course): array
    {
        return [
            'id' => $course->id,
            'slug' => $course->slug,
            'title' => $course->title,
            'icon' => $course->icon,
            'shortDesc' => $course->short_description,
            'heroHeading' => $course->hero_heading,
            'heroDescription' => $course->hero_description,
            'overview' => $course->overview,
            'estimatedMinutes' => (int) $course->estimated_minutes,
            'sortOrder' => (int) $course->sort_order,
            'isActive' => $course->is_active,
            'resources' => $course->resources->map(fn (TrainingResource $resource): array => $this->serializeResource($resource))->values(),
            'subsections' => $course->subsections->map(fn (TrainingSubsection $section): array => [
                'id' => $section->id,
                'slug' => $section->slug,
                'title' => $section->title,
                'content' => $section->content,
                'estimatedMinutes' => (int) $section->estimated_minutes,
                'isActive' => $section->is_active,
                'resources' => $section->resources->map(fn (TrainingResource $resource): array => $this->serializeResource($resource))->values(),
            ])->values(),
        ];
    }

    private function serializeResource(TrainingResource $resource): array
    {
        return [
            'id' => $resource->id,
            'type' => $resource->type,
            'source' => $resource->source ?: ($resource->file_path ? 'upload' : 'url'),
            'title' => $resource->title,
            'url' => $resource->file_path
                ? (($resource->storage_disk ?: 'public') === 'public' ? '/storage/'.$resource->file_path : null)
                : $resource->url,
            'durationMinutes' => $resource->duration_minutes,
            'hasTranscript' => trim((string) $resource->transcript_text) !== '',
            'sortOrder' => (int) $resource->sort_order,
            'mimeType' => $resource->mime_type,
        ];
    }

    private function serializeQuiz(Quiz $quiz, bool $includeAnswers): array
    {
        return [
            'id' => $quiz->id,
            'title' => $quiz->title,
            'passingPercentage' => (int) $quiz->passing_percentage,
            'isActive' => (bool) $quiz->is_active,
            'hasUnpublishedChanges' => $quiz->hasUnpublishedChanges(),
            'questions' => $quiz->questions->map(function ($question) use ($includeAnswers): array {
                $item = [
                    'id' => $question->id,
                    'questionText' => $question->question_text,
                    'options' => $question->options,
                    'explanation' => $question->explanation,
                    'sortOrder' => (int) $question->sort_order,
                ];
                if ($includeAnswers) $item['correctOptionIndex'] = (int) $question->correct_option_index;
                return $item;
            })->values(),
        ];
    }
}
