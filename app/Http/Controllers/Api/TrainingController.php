<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingResource;
use App\Models\TrainingSubsection;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class TrainingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $courses = TrainingCourse::query()
            ->where('is_active', true)
            ->with(['resources', 'subsections.resources', 'trainingTest.questions'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $progress = $this->progressRows($user, $courses);
        $unlocked = true;
        $serialized = [];
        foreach ($courses as $course) {
            $rows = $progress->get($course->id, collect());
            $seconds = (int) $rows->sum('seconds_spent');
            $testPassed = (bool) ($rows->firstWhere('scope_key', 'course')?->test_passed ?? false);
            $completed = $this->isCourseCompleted($course, $seconds, $testPassed);
            $serialized[] = $this->serializeCourse($course, $user, false, $unlocked, $seconds, $testPassed);
            $unlocked = $completed;
        }

        return response()->json(['courses' => $serialized]);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $user = $request->user();
        $course = TrainingCourse::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->with(['resources', 'subsections.resources', 'trainingTest.questions'])
            ->firstOrFail();

        if (!$this->isUnlocked($user, $course)) {
            return response()->json(['message' => 'Complete the previous training time requirement and test to unlock this module.'], 403);
        }

        // Record a server-side activity baseline so heartbeat time can be capped to real elapsed
        // time rather than letting a client unlock modules by replaying large `seconds` values.
        $activity = TrainingProgress::query()->firstOrCreate(
            ['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => 'course'],
            ['subsection_id' => null, 'seconds_spent' => 0, 'last_activity_at' => now()],
        );
        if (!$activity->last_activity_at || now()->timestamp - $activity->last_activity_at->timestamp > 120) {
            $activity->forceFill(['last_activity_at' => now()])->save();
        }

        $rows = $user->trainingProgress()->where('course_id', $course->id)->get();
        $seconds = (int) $rows->sum('seconds_spent');
        $testPassed = (bool) ($rows->firstWhere('scope_key', 'course')?->test_passed ?? false);

        return response()->json([
            'course' => $this->serializeCourse($course, $user, true, true, $seconds, $testPassed, $rows),
        ]);
    }

    public function progress(Request $request): JsonResponse
    {
        $user = $request->user();
        $courses = TrainingCourse::query()
            ->where('is_active', true)
            ->with('trainingTest:id,course_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $progress = $this->progressRows($user, $courses);
        $result = [];
        $totalSeconds = 0;

        foreach ($courses as $course) {
            $rows = $progress->get($course->id, collect());
            $seconds = (int) $rows->sum('seconds_spent');
            $totalSeconds += $seconds;
            $courseRow = $rows->firstWhere('scope_key', 'course');
            $testPassed = (bool) ($courseRow?->test_passed ?? false);
            $sectionTimes = [];
            foreach ($rows->whereNotNull('subsection_id') as $row) {
                if ($row->subsection) $sectionTimes[$row->subsection->slug] = (int) $row->seconds_spent;
            }

            $result[$course->slug] = [
                'seconds' => $seconds,
                'estimatedSeconds' => (int) $course->estimated_minutes * 60,
                'timeCompleted' => $seconds >= (int) $course->estimated_minutes * 60,
                'testRequired' => $course->trainingTest !== null,
                'testPassed' => $testPassed,
                'testScore' => $courseRow?->test_score,
                'completed' => $this->isCourseCompleted($course, $seconds, $testPassed),
                'sections' => $sectionTimes,
            ];
        }

        // Preserve the existing total counter, including time on inactive courses.
        $totalSeconds = (int) $user->trainingProgress()->sum('seconds_spent');
        return response()->json(['courses' => $result, 'totalTrainingSeconds' => $totalSeconds]);
    }

    public function isUnlocked(User $user, TrainingCourse $course): bool
    {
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
            ->first();

        if (!$previous) return true;
        $seconds = $this->courseSeconds($user, $previous);
        $testPassed = (bool) TrainingProgress::query()
            ->where('user_id', $user->id)
            ->where('course_id', $previous->id)
            ->where('scope_key', 'course')
            ->value('test_passed');

        return $this->isCourseCompleted($previous, $seconds, $testPassed);
    }

    public function courseSeconds(User $user, TrainingCourse $course): int
    {
        return (int) TrainingProgress::query()
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->sum('seconds_spent');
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

    private function isCourseCompleted(TrainingCourse $course, int $seconds, bool $testPassed): bool
    {
        $timeComplete = $seconds >= (int) $course->estimated_minutes * 60;
        return $timeComplete && ($course->trainingTest === null || $testPassed);
    }

    private function serializeCourse(
        TrainingCourse $course,
        User $user,
        bool $withSections,
        bool $unlocked,
        int $seconds,
        bool $testPassed,
        ?Collection $progressRows = null,
    ): array {
        $test = $course->trainingTest;
        $completed = $this->isCourseCompleted($course, $seconds, $testPassed);
        $resources = $unlocked
            ? $course->resources->map(fn (TrainingResource $resource): array => $this->serializeResource($resource))->values()
            : collect();
        $sections = collect();

        if ($withSections && $unlocked) {
            $sectionProgress = $progressRows ?? $user->trainingProgress()->where('course_id', $course->id)->get();
            $sections = $course->subsections
                ->where('is_active', true)
                ->values()
                ->map(function (TrainingSubsection $section) use ($sectionProgress): array {
                    $secondsInSection = (int) $sectionProgress
                        ->where('subsection_id', $section->id)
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
                        'resources' => $section->resources->map(fn (TrainingResource $resource): array => $this->serializeResource($resource))->values(),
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
            $data['test'] = [
                'id' => $test->id,
                'title' => $test->title,
                'description' => $test->description,
                'passPercentage' => (int) $test->pass_percentage,
                'questions' => $test->questions->map(fn ($question): array => [
                    'id' => $question->id,
                    'question' => $question->question,
                    'questionType' => $question->question_type,
                    'options' => $question->options,
                    'points' => (int) $question->points,
                    'sortOrder' => (int) $question->sort_order,
                ])->values(),
            ];
        }

        return $data;
    }

    private function serializeResource(TrainingResource $resource): array
    {
        $url = $resource->file_path ? '/storage/'.$resource->file_path : $resource->url;
        return [
            'id' => $resource->id,
            'type' => $resource->type,
            'source' => $resource->source ?: ($resource->file_path ? 'upload' : 'url'),
            'title' => $resource->title,
            'url' => $url,
            'publicUrl' => $resource->file_path ? $resource->public_url : $resource->url,
            'file_path' => $resource->file_path,
            'durationMinutes' => $resource->duration_minutes,
            'sortOrder' => (int) $resource->sort_order,
            'mimeType' => $resource->mime_type,
            'metadata' => $resource->metadata,
        ];
    }
}
