<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingResource;
use App\Models\TrainingSubsection;
use App\Models\TrainingTest;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class TrainingController extends Controller
{
    private function isAdmin(User $user): bool
    {
        return $user->role === 'admin';
    }

    /**
     * IDs of sections the learner may see, filtered by their selected role (#3/#4).
     *
     * Returns null when there is NO restriction: admins, and learners who have not yet picked a
     * role (so existing content keeps working until roles are configured). When a role IS selected,
     * a section is visible if it has no role assignment (visible to every role) or if the selected
     * role is one of its assigned roles.
     */
    private function accessibleSectionIds(User $user): ?array
    {
        if ($this->isAdmin($user)) return null;
        if (! $user->selected_role_id) return null;

        return TrainingSubsection::query()
            ->leftJoin('training_role_sections', 'training_role_sections.subsection_id', '=', 'training_subsections.id')
            ->where(function ($query) use ($user): void {
                $query->whereNull('training_role_sections.id')
                    ->orWhere('training_role_sections.role_id', $user->selected_role_id);
            })
            ->pluck('training_subsections.id')
            ->all();
    }

    /**
     * Whether the learner may open this course. A course is visible if it has at least one
     * accessible section, or it has no sections at all (module-level resources only).
     */
    private function courseAccessible(User $user, TrainingCourse $course): bool
    {
        $filter = $this->accessibleSectionIds($user);
        if ($filter === null) return true;

        if ($course->subsections->isEmpty()) return true;

        return $course->subsections->contains(
            fn (TrainingSubsection $section): bool => in_array($section->id, $filter, true)
        );
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $this->isAdmin($user);
        $courses = TrainingCourse::query()
            ->where('is_active', true)
            ->with(['resources', 'subsections.resources', 'trainingTest.questions', 'finalTest.questions'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            // Only show courses the learner's selected role can access (#3/#4).
            ->filter(fn (TrainingCourse $course): bool => $this->courseAccessible($user, $course))
            ->values();

        $progress = $this->progressRows($user, $courses);
        // The first module is always open. Each later module opens once the previous one's
        // admin-set time is complete. Admins are never restricted.
        $previousTimeComplete = true;
        $serialized = [];
        foreach ($courses as $course) {
            $rows = $progress->get($course->id, collect());
            $seconds = (int) $rows->sum('seconds_spent');
            $testPassed = (bool) ($rows->firstWhere('scope_key', 'course')?->test_passed ?? false);
            $unlocked = $isAdmin ? true : $previousTimeComplete;
            $serialized[] = $this->serializeCourse($course, $user, false, $unlocked, $seconds, $testPassed, $isAdmin);
            $previousTimeComplete = $this->isModuleTimeComplete($course, $seconds);
        }

        return response()->json(['courses' => $serialized]);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $this->isAdmin($user);
        $course = TrainingCourse::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->with(['resources', 'subsections.resources', 'trainingTest.questions', 'finalTest.questions'])
            ->firstOrFail();

        // Admins bypass every lock: they see every module and all of its data regardless of
        // time, sequence, or test state.
        if (!$isAdmin && !$this->isUnlocked($user, $course)) {
            return response()->json(['message' => 'Complete the previous training time requirement and test to unlock this module.'], 403);
        }

        // Role scope (#3/#4): a learner may only open a course their selected role can access.
        if (!$this->courseAccessible($user, $course)) {
            return response()->json(['message' => 'This module is not available for your selected role.'], 403);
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
            'course' => $this->serializeCourse($course, $user, true, true, $seconds, $testPassed, $isAdmin, $rows),
        ]);
    }

    public function progress(Request $request): JsonResponse
    {
        $user = $request->user();
        $courses = TrainingCourse::query()
            ->where('is_active', true)
            ->with(['trainingTest:id,course_id', 'subsections'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->filter(fn (TrainingCourse $course): bool => $this->courseAccessible($user, $course))
            ->values();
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
        // Admins are never restricted by the sequential time/test unlock.
        if ($this->isAdmin($user)) {
            return true;
        }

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

        // Only the admin-set time gates the next module. The module test is a separate
        // completion step and does not block the next module from opening.
        return $this->isModuleTimeComplete($previous, $this->courseSeconds($user, $previous));
    }

    /**
     * Whether a learner has spent the admin-set required time on a module.
     */
    public function isModuleTimeComplete(TrainingCourse $course, int $seconds): bool
    {
        return $seconds >= (int) $course->estimated_minutes * 60;
    }

    public function courseSeconds(User $user, TrainingCourse $course): int
    {
        return (int) TrainingProgress::query()
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->sum('seconds_spent');
    }

    /**
     * Seconds a user has logged against a specific resource (scope_key = resource:{id}).
     */
    public function resourceSeconds(User $user, TrainingResource $resource): int
    {
        return (int) TrainingProgress::query()
            ->where('user_id', $user->id)
            ->where('course_id', $resource->course_id)
            ->where('resource_id', $resource->id)
            ->sum('seconds_spent');
    }

    /**
     * Whether a learner has satisfied a resource's admin-set required time.
     * Resources with no required time are considered instantly complete.
     */
    public function resourceCompleted(User $user, TrainingResource $resource): bool
    {
        $required = (int) ($resource->required_minutes ?? 0);
        if ($required <= 0) return true;
        return $this->resourceSeconds($user, $resource) >= $required * 60;
    }

    /**
     * The ordered list of resources that share a "group" with $resource. Grouping is
     * per-section: resources inside a section gate against each other, and module-level
     * resources (no section) form their own group. This makes the lock logic live *inside*
     * each section — the first item in any group is always unlocked, later items stay locked
     * until the previous item in the same group satisfies its admin-set required time.
     */
    public function resourceGroupSequence(TrainingResource $resource): Collection
    {
        $resource->loadMissing(['subsection.resources', 'course.resources']);
        if ($resource->subsection_id && $resource->subsection) {
            return $resource->subsection->resources->sortBy('sort_order')->values();
        }
        return $resource->course
            ? $resource->course->resources->sortBy('sort_order')->values()
            : collect([$resource]);
    }

    /**
     * Whether a learner may access a resource, given the admin-set sequence order.
     * The first resource in a group is always unlocked; every later resource is locked until
     * the immediately preceding resource in the *same group* is completed. Admins always unlocked.
     */
    public function isResourceUnlocked(User $user, TrainingResource $resource, ?Collection $sequence = null): bool
    {
        if ($this->isAdmin($user)) return true;
        $sequence = $sequence ?? $this->resourceGroupSequence($resource);
        $index = $sequence->search(fn (TrainingResource $item): bool => $item->id === $resource->id);
        if ($index === false || $index <= 0) return true;
        $previous = $sequence[$index - 1];
        return $this->resourceCompleted($user, $previous);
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
        bool $isAdmin,
        ?Collection $progressRows = null,
    ): array {
        $test = $course->trainingTest;
        $completed = $this->isCourseCompleted($course, $seconds, $testPassed);

        // Module-level resources (top-level, not inside a section).
        $moduleResources = $course->resources;
        $resources = $unlocked
            ? $moduleResources->map(fn (TrainingResource $resource): array => $this->serializeResource($resource, $user, $isAdmin))->values()
            : collect();

        $sections = collect();

        if ($withSections && $unlocked) {
            $sectionProgress = $progressRows ?? $user->trainingProgress()->where('course_id', $course->id)->get();
            // Filter sections by the learner's selected role (#3/#4). $accessible is null when there
            // is no restriction (admin / no role picked), so every active section is kept.
            $accessible = $this->accessibleSectionIds($user);
            $sections = $course->subsections
                ->where('is_active', true)
                ->when($accessible !== null, fn ($collection) => $collection->filter(
                    fn (TrainingSubsection $section): bool => in_array($section->id, $accessible, true)
                ))
                ->values()
                ->map(function (TrainingSubsection $section) use ($sectionProgress, $user, $isAdmin): array {
                    $secondsInSection = (int) $sectionProgress
                        ->where('subsection_id', $section->id)
                        ->sum('seconds_spent');
                    $sectionResources = $section->resources;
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
                        'resources' => $sectionResources->map(fn (TrainingResource $resource): array => $this->serializeResource($resource, $user, $isAdmin))->values(),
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
            'isAdmin' => $isAdmin,
            'resources' => $resources,
            // Keep this alias until older deployed clients have moved to `sections`.
            'subsections' => $sections,
            'sections' => $sections,
        ];

        if ($withSections && $unlocked) {
            // Module-level knowledge check (gates completion) — shown for learners and admins.
            if ($test) {
                $data['test'] = $this->serializeTest($test);
            }
            // Capstone test that appears only after every module is complete.
            if ($course->finalTest) {
                $data['finalTest'] = $this->serializeTest($course->finalTest);
            }
        }

        return $data;
    }

    private function serializeResource(TrainingResource $resource, User $user, bool $isAdmin): array
    {
        $url = $resource->file_path ? '/storage/'.$resource->file_path : $resource->url;
        $requiredMinutes = (int) ($resource->required_minutes ?? 0);
        $seconds = $this->resourceSeconds($user, $resource);
        $completed = $requiredMinutes <= 0 || $seconds >= $requiredMinutes * 60;
        // Resource-level tests placed after this specific resource.
        $placedTests = TrainingTest::query()
            ->where('resource_id', $resource->id)
            ->where('placement_type', 'resource')
            ->with('questions')
            ->orderBy('sort_order')
            ->get()
            ->map(fn (TrainingTest $test): array => $this->serializeTest($test))
            ->values();

        return [
            'id' => $resource->id,
            'type' => $resource->type,
            'source' => $resource->source ?: ($resource->file_path ? 'upload' : 'url'),
            'title' => $resource->title,
            'url' => $url,
            'publicUrl' => $resource->file_path ? $resource->public_url : $resource->url,
            'file_path' => $resource->file_path,
            'durationMinutes' => $resource->duration_minutes,
            'requiredMinutes' => $requiredMinutes,
            'progressSeconds' => $seconds,
            'isCompleted' => $completed,
            // Gating is per-section (and per module-level group): the first item in the group is
            // unlocked; later items unlock only after the previous item in the same group is done.
            'isUnlocked' => $this->isResourceUnlocked($user, $resource),
            'sortOrder' => (int) $resource->sort_order,
            'mimeType' => $resource->mime_type,
            'metadata' => $resource->metadata,
            'tests' => $placedTests,
        ];
    }

    private function serializeTest(TrainingTest $test): array
    {
        return [
            'id' => $test->id,
            'courseId' => (int) $test->course_id,
            'placementType' => $test->placement_type,
            'resourceId' => $test->resource_id,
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
}
