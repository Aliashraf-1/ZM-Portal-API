<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingQuestion;
use App\Models\TrainingResource;
use App\Models\TrainingSubsection;
use App\Models\TrainingTest;
use App\Models\TrainingTestAttempt;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;

class TrainingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $courses = TrainingCourse::query()
            ->where('is_active', true)
            ->with(['resources', 'subsections.resources', 'publishedTrainingTest.questions'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $progress = $this->progressRows($user, $courses);
        $isAdmin = $user->role === 'admin';
        $unlocked = true;
        $serialized = [];
        foreach ($courses as $course) {
            $rows = $progress->get($course->id, collect());
            $seconds = $this->courseSecondsFromRows($rows);
            $testPassed = (bool) ($rows->firstWhere('scope_key', 'course')?->test_passed ?? false);
            $resourceStates = $this->resourceStateMap($course, $user, $rows);
            $completed = $this->isCourseCompleted($course, $user, $seconds, $testPassed, $rows);
            $serialized[] = $this->serializeCourse($course, $user, false, $unlocked, $seconds, $testPassed, $rows, $resourceStates);
            $unlocked = $isAdmin || $completed;
        }

        return response()->json(['courses' => $serialized]);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $user = $request->user();
        $course = TrainingCourse::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->with(['resources', 'subsections.resources', 'publishedTrainingTest.questions'])
            ->firstOrFail();

        if (!$this->isUnlocked($user, $course)) {
            return response()->json(['message' => 'Complete the previous training time requirement, required learning resources, and test to unlock this module.'], 403);
        }

        // A server-side baseline bounds every heartbeat by real elapsed time. Admins bypass
        // learner progression and are not included in learner activity totals.
        if ($user->role !== 'admin') {
            $activity = TrainingProgress::query()->firstOrCreate(
                ['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => 'course'],
                ['subsection_id' => null, 'resource_id' => null, 'seconds_spent' => 0, 'last_activity_at' => now()],
            );
            if (!$activity->last_activity_at || now()->timestamp - $activity->last_activity_at->timestamp > 120) {
                $activity->forceFill(['last_activity_at' => now()])->save();
            }
        }

        $rows = $user->trainingProgress()->where('course_id', $course->id)->get();
        $seconds = $this->courseSecondsFromRows($rows);
        $testPassed = (bool) ($rows->firstWhere('scope_key', 'course')?->test_passed ?? false);
        $resourceStates = $this->resourceStateMap($course, $user, $rows);

        return response()->json([
            'course' => $this->serializeCourse($course, $user, true, true, $seconds, $testPassed, $rows, $resourceStates),
        ]);
    }

    public function progress(Request $request): JsonResponse
    {
        $user = $request->user();
        $courses = TrainingCourse::query()
            ->where('is_active', true)
            ->with(['resources', 'subsections.resources', 'publishedTrainingTest:id,course_id'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $progress = $this->progressRows($user, $courses);
        $result = [];

        foreach ($courses as $course) {
            $rows = $progress->get($course->id, collect());
            $seconds = $this->courseSecondsFromRows($rows);
            $courseRow = $rows->firstWhere('scope_key', 'course');
            $testPassed = (bool) ($courseRow?->test_passed ?? false);
            $sectionTimes = [];
            foreach ($rows->whereNotNull('subsection_id') as $row) {
                if ($row->scope_key !== 'course' && $row->subsection) {
                    $sectionTimes[$row->subsection->slug] = (int) $row->seconds_spent;
                }
            }

            $result[$course->slug] = [
                'seconds' => $seconds,
                'estimatedSeconds' => (int) $course->estimated_minutes * 60,
                'timeCompleted' => $seconds >= (int) $course->estimated_minutes * 60,
                'testRequired' => $course->publishedTrainingTest !== null,
                'testPassed' => $testPassed,
                'testScore' => $courseRow?->test_score,
                'completed' => $this->isCourseCompleted($course, $user, $seconds, $testPassed, $rows),
                'sections' => $sectionTimes,
            ];
        }

        // Resource-scoped seconds are detail for sequence enforcement, not additional course time.
        // Keep the established total counter, including time on inactive courses.
        $totalSeconds = $this->totalTrainingSeconds($user);
        return response()->json(['courses' => $result, 'totalTrainingSeconds' => $totalSeconds]);
    }

    public function isCompletedForUser(User $user, TrainingCourse $course): bool
    {
        $course->loadMissing(['resources', 'subsections.resources', 'publishedTrainingTest']);
        $rows = $user->trainingProgress()->where('course_id', $course->id)->get();
        $seconds = $this->courseSecondsFromRows($rows);
        $testPassed = (bool) ($rows->firstWhere('scope_key', 'course')?->test_passed ?? false);

        return $this->isCourseCompleted($course, $user, $seconds, $testPassed, $rows);
    }

    public function isUnlocked(User $user, TrainingCourse $course): bool
    {
        if ($user->role === 'admin') return true;

        $previous = TrainingCourse::query()
            ->where('is_active', true)
            ->where(function ($query) use ($course): void {
                $query->where('sort_order', '<', $course->sort_order)
                    ->orWhere(function ($tie) use ($course): void {
                        $tie->where('sort_order', $course->sort_order)->where('id', '<', $course->id);
                    });
            })
            ->orderByDesc('sort_order')
            ->orderByDesc('id')
            ->with(['resources', 'subsections.resources', 'publishedTrainingTest'])
            ->first();

        if (!$previous) return true;
        $rows = TrainingProgress::query()
            ->where('user_id', $user->id)
            ->where('course_id', $previous->id)
            ->get();
        $seconds = $this->courseSecondsFromRows($rows);
        $testPassed = (bool) ($rows->firstWhere('scope_key', 'course')?->test_passed ?? false);

        return $this->isCourseCompleted($previous, $user, $seconds, $testPassed, $rows);
    }

    public function courseSeconds(User $user, TrainingCourse $course): int
    {
        $rows = TrainingProgress::query()
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->get(['scope_key', 'seconds_spent']);

        return $this->courseSecondsFromRows($rows);
    }

    public function isResourceUnlocked(User $user, TrainingCourse $course, TrainingResource $resource): bool
    {
        if ($user->role === 'admin') return true;
        if ((int) $resource->course_id !== (int) $course->id) return false;
        $rows = $user->trainingProgress()->where('course_id', $course->id)->get();
        $state = $this->resourceStateMap($course, $user, $rows)[$resource->id] ?? null;
        return (bool) ($state['isUnlocked'] ?? false);
    }

    public function currentResource(User $user, TrainingCourse $course): ?TrainingResource
    {
        $rows = $user->trainingProgress()->where('course_id', $course->id)->get();
        $states = $this->resourceStateMap($course, $user, $rows);
        foreach ($this->resourceSequence($course) as $resource) {
            $state = $states[$resource->id] ?? null;
            if (($state['isUnlocked'] ?? false) && !($state['isCompleted'] ?? false)) return $resource;
        }

        return null;
    }

    public function hasLearningResources(TrainingCourse $course): bool
    {
        return $this->resourceSequence($course)->isNotEmpty();
    }

    private function progressRows(User $user, EloquentCollection $courses): Collection
    {
        if ($courses->isEmpty()) return collect();

        return TrainingProgress::query()
            ->where('user_id', $user->id)
            ->whereIn('course_id', $courses->modelKeys())
            ->with('subsection:id,slug')
            ->get()
            ->groupBy('course_id');
    }

    private function courseSecondsFromRows(Collection $rows): int
    {
        return (int) $rows
            ->filter(fn (TrainingProgress $row): bool => $row->scope_key === 'course' || str_starts_with((string) $row->scope_key, 'section:'))
            ->sum('seconds_spent');
    }

    private function totalTrainingSeconds(User $user): int
    {
        return (int) $user->trainingProgress()
            ->where(function ($query): void {
                $query->where('scope_key', 'course')->orWhere('scope_key', 'like', 'section:%');
            })
            ->sum('seconds_spent');
    }

    private function isCourseCompleted(TrainingCourse $course, User $user, int $seconds, bool $testPassed, Collection $rows): bool
    {
        $timeComplete = $seconds >= (int) $course->estimated_minutes * 60;
        $testComplete = $course->publishedTrainingTest === null || $testPassed;
        return $timeComplete && $testComplete && $this->resourceSequenceComplete($course, $user, $rows);
    }

    private function resourceSequenceComplete(TrainingCourse $course, User $user, Collection $rows): bool
    {
        $states = $this->resourceStateMap($course, $user, $rows);
        foreach ($this->resourceSequence($course) as $resource) {
            if (!($states[$resource->id]['isCompleted'] ?? false)) return false;
        }

        return true;
    }

    /** @return Collection<int, TrainingResource> */
    private function resourceSequence(TrainingCourse $course): Collection
    {
        $ordered = collect();
        foreach ($course->subsections->where('is_active', true)->values() as $section) {
            foreach ($section->resources as $resource) {
                if (in_array($resource->type, ['pdf', 'video'], true)) $ordered->push($resource);
            }
        }
        foreach ($course->resources as $resource) {
            if (in_array($resource->type, ['pdf', 'video'], true)) $ordered->push($resource);
        }

        return $ordered;
    }

    /** @return array<int, array{isUnlocked:bool,isCompleted:bool,progressSeconds:int,requiredSeconds:int}> */
    private function resourceStateMap(TrainingCourse $course, User $user, Collection $rows): array
    {
        $states = [];
        foreach ($course->subsections->where('is_active', true)->values() as $section) {
            foreach ($section->resources as $resource) {
                $states[$resource->id] = ['isUnlocked' => true, 'isCompleted' => true, 'progressSeconds' => 0, 'requiredSeconds' => 0];
            }
        }
        foreach ($course->resources as $resource) {
            $states[$resource->id] = ['isUnlocked' => true, 'isCompleted' => true, 'progressSeconds' => 0, 'requiredSeconds' => 0];
        }

        $sequenceOpen = true;
        $isAdmin = $user->role === 'admin';
        foreach ($this->resourceSequence($course) as $resource) {
            $row = $rows->first(fn (TrainingProgress $candidate): bool =>
                (int) $candidate->resource_id === (int) $resource->id
                || $candidate->scope_key === 'resource:'.$resource->id
            );
            $seconds = (int) ($row?->seconds_spent ?? 0);
            $required = max(60, (int) ($resource->duration_minutes ?: 1) * 60);
            $completed = $seconds >= $required;
            $unlocked = $isAdmin || $sequenceOpen;
            $states[$resource->id] = [
                'isUnlocked' => $unlocked,
                'isCompleted' => $completed,
                'progressSeconds' => $seconds,
                'requiredSeconds' => $required,
            ];
            $sequenceOpen = $sequenceOpen && $completed;
        }

        return $states;
    }

    private function serializeCourse(
        TrainingCourse $course,
        User $user,
        bool $withSections,
        bool $unlocked,
        int $seconds,
        bool $testPassed,
        Collection $progressRows,
        array $resourceStates,
    ): array {
        /** @var TrainingTest|null $test */
        $test = $course->publishedTrainingTest;
        $completed = $this->isCourseCompleted($course, $user, $seconds, $testPassed, $progressRows);
        $resources = $unlocked
            ? $course->resources->map(fn (TrainingResource $resource): array => $this->serializeResource($resource, $resourceStates[$resource->id] ?? null))->values()
            : collect();
        $sections = collect();

        if ($withSections && $unlocked) {
            $sections = $course->subsections
                ->where('is_active', true)
                ->values()
                ->map(function (TrainingSubsection $section) use ($progressRows, $resourceStates): array {
                    $secondsInSection = (int) $progressRows
                        ->filter(fn (TrainingProgress $row): bool => (int) $row->subsection_id === (int) $section->id
                            && $row->scope_key !== 'course'
                            && !str_starts_with((string) $row->scope_key, 'resource:'))
                        ->sum('seconds_spent');
                    return [
                        'id' => $section->id,
                        'slug' => $section->slug,
                        'title' => $section->title,
                        'content' => $section->content,
                        'sectionType' => $section->section_type ?: 'paragraph',
                        'calloutTone' => $section->callout_tone ?: 'blue',
                        'estimatedMinutes' => (int) $section->estimated_minutes,
                        'progressSeconds' => $secondsInSection,
                        'isCompleted' => $secondsInSection >= (int) $section->estimated_minutes * 60,
                        'resources' => $section->resources->map(fn (TrainingResource $resource): array => $this->serializeResource($resource, $resourceStates[$resource->id] ?? null))->values(),
                    ];
                });
        }

        $data = [
            'id' => $course->id,
            'slug' => $course->slug,
            'title' => $course->title,
            'icon' => $course->icon,
            'shortDesc' => $course->short_description,
            'heroHeading' => $course->hero_heading ?: $course->title,
            'heroDescription' => $course->hero_description ?: $course->overview,
            'overview' => $course->overview,
            'estimatedMinutes' => (int) $course->estimated_minutes,
            'sortOrder' => (int) $course->sort_order,
            'progressSeconds' => $seconds,
            'timeCompleted' => $seconds >= (int) $course->estimated_minutes * 60,
            'testRequired' => $test !== null,
            'testPassed' => $testPassed,
            'isUnlocked' => $unlocked,
            'isCompleted' => $completed,
            'resources' => $resources,
            // Keep this alias until older deployed clients have moved to `sections`.
            'subsections' => $sections,
            'sections' => $sections,
        ];

        if ($withSections && $unlocked && $test) {
            $snapshot = $test->publishedSnapshot();
            $questions = collect($snapshot['questions'] ?? []);
            $attemptsUsed = $user->role === 'admin'
                ? 0
                : TrainingTestAttempt::query()->where('user_id', $user->id)->where('training_test_id', $test->id)->count();
            $hasInProgressAttempt = $user->role !== 'admin' && TrainingTestAttempt::query()
                ->where('user_id', $user->id)->where('training_test_id', $test->id)->where('status', 'in_progress')->exists();
            $maxAttempts = isset($snapshot['max_attempts']) ? (int) $snapshot['max_attempts'] : null;
            $data['test'] = [
                'id' => $test->id,
                'title' => $snapshot['title'] ?? $test->title,
                'description' => $snapshot['description'] ?? $test->description,
                'passPercentage' => (int) ($snapshot['pass_percentage'] ?? $test->pass_percentage),
                'maxAttempts' => $maxAttempts,
                'attemptsUsed' => $attemptsUsed,
                'attemptsRemaining' => $maxAttempts === null ? null : max(0, $maxAttempts - $attemptsUsed),
                'hasInProgressAttempt' => $hasInProgressAttempt,
                'questions' => $questions->map(fn (array $question): array => $this->serializeSnapshotQuestion($question))->values(),
            ];
        }

        return $data;
    }

    private function serializeResource(TrainingResource $resource, ?array $state): array
    {
        $isLearningResource = in_array($resource->type, ['pdf', 'video'], true);
        $unlocked = (bool) ($state['isUnlocked'] ?? true);
        $url = null;
        if ($unlocked) {
            $url = $resource->file_path
                ? URL::temporarySignedRoute(
                    'training.resources.content',
                    now()->addHours(12),
                    ['resourceId' => $resource->id],
                    false,
                )
                : $resource->url;
        }

        return [
            'id' => $resource->id,
            'type' => $resource->type,
            'source' => $resource->source ?: ($resource->file_path ? 'upload' : 'url'),
            'title' => $resource->title,
            'url' => $url,
            'publicUrl' => $url,
            // Keep response keys stable while withholding the physical storage path and transcripts.
            'file_path' => null,
            'durationMinutes' => $resource->duration_minutes,
            'requiredMinutes' => $isLearningResource ? max(1, (int) ($resource->duration_minutes ?: 1)) : 0,
            'progressSeconds' => (int) ($state['progressSeconds'] ?? 0),
            'requiredSeconds' => (int) ($state['requiredSeconds'] ?? 0),
            'isUnlocked' => $unlocked,
            'isCompleted' => (bool) ($state['isCompleted'] ?? true),
            'sortOrder' => (int) $resource->sort_order,
            'mimeType' => $resource->mime_type,
            'metadata' => null,
        ];
    }

    private function serializeSnapshotQuestion(array $question): array
    {
        return [
            'id' => (int) ($question['id'] ?? 0),
            'question' => (string) ($question['question'] ?? ''),
            'questionType' => (string) ($question['question_type'] ?? 'multiple_choice'),
            'options' => $question['options'] ?? null,
            'points' => (int) ($question['points'] ?? 1),
            'sortOrder' => (int) ($question['sort_order'] ?? 0),
        ];
    }
}
