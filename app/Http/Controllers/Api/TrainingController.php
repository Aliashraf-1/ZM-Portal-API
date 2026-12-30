<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingActivityEvent;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingResource;
use App\Models\TrainingSubsection;
use App\Models\TrainingTest;
use App\Models\TrainingVideoProgress;
use Illuminate\Support\Facades\Schema;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class TrainingController extends Controller
{
    private ?Request $accessRequest = null;
    private array $sectionAccess = [];
    private array $courseAccess = [];
    private array $courseUnlocks = [];

    public function resetAccessCache(): void
    {
        $this->accessRequest = request();
        $this->sectionAccess = [];
        $this->courseAccess = [];
        $this->courseUnlocks = [];
    }

    private function accessKey(User $user): string
    {
        // Controllers may be retained by a long-running worker or a test application.
        // Cache read-only policy decisions only for the current HTTP request.
        if ($this->accessRequest !== request()) $this->resetAccessCache();

        return $user->id.':'.$user->role.':'.($user->selected_role_id ?? 'all');
    }

    private function isAdmin(User $user): bool
    {
        return $user->role === 'admin';
    }

    /**
     * IDs of sections the learner may see, filtered by their selected role (#3/#4).
     *
     * A selected role filters assigned roles. Clearing it shows the union of the learner's
     * assigned roles, never every restricted section. Unassigned sections remain public.
     */
    private function accessibleSectionIds(User $user): ?array
    {
        if ($this->isAdmin($user)) return null;
        $key = $this->accessKey($user);
        if (array_key_exists($key, $this->sectionAccess)) return $this->sectionAccess[$key];
        $roleIds = $user->roles()->pluck('training_roles.id')->map(fn ($id): int => (int) $id)->all();
        if ($user->selected_role_id) {
            $selected = (int) $user->selected_role_id;
            $roleIds = in_array($selected, $roleIds, true) ? [$selected] : [];
        }

        return $this->sectionAccess[$key] = TrainingSubsection::query()
            ->leftJoin('training_role_sections', 'training_role_sections.subsection_id', '=', 'training_subsections.id')
            ->where(function ($query) use ($roleIds): void {
                $query->whereNull('training_role_sections.id')
                    ->orWhereIn('training_role_sections.role_id', $roleIds);
            })
            ->where('training_subsections.is_active', true)
            ->distinct()
            ->pluck('training_subsections.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Whether the learner may open this course. A course is visible if it has at least one
     * accessible section, or it has no sections at all (module-level resources only).
     */
    public function courseAccessible(User $user, TrainingCourse $course): bool
    {
        if ($this->isAdmin($user)) return true;
        if (!$course->is_active) return false;
        $key = $this->accessKey($user).':'.$course->id;
        if (array_key_exists($key, $this->courseAccess)) return $this->courseAccess[$key];
        $filter = $this->accessibleSectionIds($user);
        if ($filter === null) return true;

        $sections = $course->subsections->where('is_active', true);
        if ($sections->isEmpty()) return $this->courseAccess[$key] = true;

        return $this->courseAccess[$key] = $sections->contains(
            fn (TrainingSubsection $section): bool => in_array((int) $section->id, $filter, true)
        );
    }

    public function sectionAccessible(User $user, TrainingSubsection $section): bool
    {
        if ($this->isAdmin($user)) return true;
        if (!$section->is_active || !$section->course?->is_active) return false;

        return in_array((int) $section->id, $this->accessibleSectionIds($user) ?? [], true);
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
            $serialized[] = $this->serializeCourse($course, $user, false, $unlocked, $seconds, $testPassed, $isAdmin, $rows);
            $previousTimeComplete = $previousTimeComplete && $this->moduleRequirementsComplete($user, $course, $rows);
        }

        return response()->json(['courses' => $serialized], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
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
            return response()->json(['message' => 'Complete the required time in the earlier modules available to you to unlock this training.'], 403);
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
        ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function progress(Request $request): JsonResponse
    {
        $user = $request->user();
        $courses = TrainingCourse::query()
            ->where('is_active', true)
            ->with(['trainingTest:id,course_id,is_published', 'subsections'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->filter(fn (TrainingCourse $course): bool => $this->courseAccessible($user, $course))
            ->values();
        $progress = $this->progressRows($user, $courses);
        $accessible = $this->accessibleSectionIds($user);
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
                if ($row->subsection && ($accessible === null || in_array((int) $row->subsection_id, $accessible, true))) {
                    $slug = $row->subsection->slug;
                    $sectionTimes[$slug] = ($sectionTimes[$slug] ?? 0) + (int) $row->seconds_spent;
                }
            }

            $result[$course->slug] = [
                'seconds' => $seconds,
                'estimatedSeconds' => (int) $course->estimated_minutes * 60,
                'timeCompleted' => $seconds >= (int) $course->estimated_minutes * 60,
                'testRequired' => $course->trainingTest?->isPublished() ?? false,
                'testPassed' => $testPassed,
                'testScore' => $courseRow?->test_score,
                'completed' => $this->isCourseCompleted($course, $seconds, $testPassed, $user, $rows),
                'sections' => $sectionTimes,
            ];
        }

        // Preserve the existing total counter, including time on inactive courses.
        $totalSeconds = (int) $user->trainingProgress()->sum('seconds_spent');
        return response()->json(['courses' => $result, 'totalTrainingSeconds' => $totalSeconds]);
    }

    /**
     * Read the user's own existing progress and activity. No heartbeat or
     * synthetic completion record is created by opening this history page.
     */
    public function history(Request $request): JsonResponse
    {
        $user = $request->user();
        $admin = $this->isAdmin($user);
        $courses = TrainingCourse::query()->where('is_active', true)
            ->with(['resources', 'subsections.resources'])
            ->orderBy('sort_order')->orderBy('id')->get()
            ->filter(fn (TrainingCourse $course): bool => $this->courseAccessible($user, $course))->values();
        $rowsByCourse = $this->progressRows($user, $courses);
        $courseNames = $courses->pluck('title', 'id')->all();
        $sectionNames = [];
        $resourceNames = [];
        $documents = [];
        $videos = [];
        $videoStates = Schema::hasTable('training_video_progress') ? TrainingVideoProgress::where('user_id', $user->id)->get()->keyBy('resource_id') : collect();
        $previousTimeComplete = true;

        foreach ($courses as $course) {
            $rows = $rowsByCourse->get($course->id, collect());
            $unlocked = $admin || $previousTimeComplete;
            $previousTimeComplete = $previousTimeComplete && $this->moduleRequirementsComplete($user, $course, $rows);
            if (!$unlocked) continue;
            $resources = $course->resources;
            foreach ($course->subsections as $section) {
                if (!$section->is_active || (!$admin && !$this->sectionAccessible($user, $section->setRelation('course', $course)))) continue;
                $sectionNames[$section->id] = $section->title;
                $resources = $resources->concat($section->resources);
            }
            $byResource = $rows->whereNotNull('resource_id')->groupBy('resource_id');
            foreach ($resources as $resource) {
                $resourceNames[$resource->id] = $resource->title;
                if (!in_array($resource->type, ['pdf', 'video'], true)) continue;
                $resourceRows = $byResource->get($resource->id, collect());
                $seconds = (int) $resourceRows->sum('seconds_spent');
                $required = max(0, (int) $resource->required_minutes * 60);
                $complete = $required > 0 && $seconds >= $required;
                $recordedCompletion = $complete ? $resourceRows->pluck('completed_at')->filter()->sort()->first() : null;
                $lastActivity = $resourceRows->pluck('last_activity_at')->filter()->sortDesc()->first();
                $item = [
                    'id' => $resource->id,
                    'title' => $resource->title,
                    'courseSlug' => $course->slug,
                    'courseTitle' => $course->title,
                    'sectionTitle' => $sectionNames[$resource->subsection_id] ?? null,
                    'seconds' => $seconds,
                    'requiredSeconds' => $required,
                    'status' => $required === 0 ? 'reference' : ($complete ? 'completed' : ($seconds > 0 ? 'in_progress' : 'pending')),
                    'recordedCompletionAt' => $recordedCompletion?->toIso8601String(),
                    'lastActivityAt' => $lastActivity?->toIso8601String(),
                    'type' => $resource->type,
                    'isUnlocked' => $this->isResourceUnlocked($user, $resource, null, $rows),
                ];
                if ($resource->type === 'video') {
                    $state = $videoStates->get($resource->id);
                    $item['positionMs'] = $state?->position_ms;
                    $videos[] = $item;
                } else $documents[] = $item;
            }
        }

        // Keep role-hidden section and resource titles out of the result even
        // when the user previously had another role. No historic records change.
        $events = TrainingActivityEvent::query()->where('user_id', $user->id)
            ->whereIn('course_id', array_keys($courseNames))
            ->where(fn ($query) => $query->whereNull('subsection_id')->orWhereIn('subsection_id', array_keys($sectionNames)))
            ->where(fn ($query) => $query->whereNull('resource_id')->orWhereIn('resource_id', array_keys($resourceNames)));
        $recent = (clone $events)->orderByDesc('created_at')->orderByDesc('id')->simplePaginate(30);
        $trend = (clone $events)->where('created_at', '>=', now()->subDays(29)->startOfDay())
            ->selectRaw('DATE(created_at) as activity_date, SUM(seconds_credited) as credited_seconds')
            ->groupByRaw('DATE(created_at)')->orderBy('activity_date')->get()
            ->map(fn ($event) => ['date' => $event->activity_date, 'seconds' => (int) $event->credited_seconds])->values();

        return response()->json([
            'documents' => $documents,
            'videos' => $videos,
            'activity' => collect($recent->items())->map(fn (TrainingActivityEvent $event): array => [
                'id' => $event->id,
                'courseTitle' => $courseNames[$event->course_id] ?? null,
                'sectionTitle' => $sectionNames[$event->subsection_id] ?? null,
                'resourceTitle' => $resourceNames[$event->resource_id] ?? null,
                'eventType' => $event->event_type,
                'seconds' => $event->seconds_credited,
                'at' => $event->created_at?->toIso8601String(),
            ])->values(),
            'page' => $recent->currentPage(),
            'hasMore' => $recent->hasMorePages(),
            'trend' => $trend,
            'trendTimezone' => config('app.timezone', 'UTC'),
        ], 200, ['Cache-Control' => 'private, no-store'], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function isUnlocked(User $user, TrainingCourse $course): bool
    {
        // Admins are never restricted by the sequential time/test unlock.
        if ($this->isAdmin($user)) {
            return true;
        }
        if (!$this->courseAccessible($user, $course)) return false;
        $key = $this->accessKey($user).':'.$course->id;
        if (array_key_exists($key, $this->courseUnlocks)) return $this->courseUnlocks[$key];

        $previousCourses = TrainingCourse::query()
            ->where('is_active', true)
            ->where(function ($query) use ($course): void {
                $query->where('sort_order', '<', $course->sort_order)
                    ->orWhere(function ($tie) use ($course): void {
                        $tie->where('sort_order', $course->sort_order)->where('id', '<', $course->id);
                    });
            })
            ->with('subsections')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        // Required learning time and mandatory accessible resources gate the next
        // module. Preserve the existing policy that the module test is a separate
        // completion step. Courses hidden by role assignments are not prerequisites.
        foreach ($previousCourses as $previous) {
            if ($this->courseAccessible($user, $previous)
                && !$this->moduleRequirementsComplete($user, $previous)) {
                return $this->courseUnlocks[$key] = false;
            }
        }

        return $this->courseUnlocks[$key] = true;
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
            return $resource->subsection->resources->sortBy([['sort_order', 'asc'], ['id', 'asc']])->values();
        }
        return $resource->course
            ? $resource->course->resources->sortBy([['sort_order', 'asc'], ['id', 'asc']])->values()
            : collect([$resource]);
    }

    /**
     * Whether a learner may access a resource, given the admin-set sequence order.
     * The first resource in a group is always unlocked; every later resource is locked until
     * every preceding resource in the same group is completed. A zero-time item must not
     * let a learner skip an earlier required item. Admins always remain unlocked.
     */
    public function isResourceUnlocked(User $user, TrainingResource $resource, ?Collection $sequence = null, ?Collection $progressRows = null): bool
    {
        if ($this->isAdmin($user)) return true;
        if (!$resource->course || !$this->isUnlocked($user, $resource->course)) return false;
        if ($resource->subsection_id
            && (!$resource->subsection || !$this->sectionAccessible($user, $resource->subsection))) {
            return false;
        }
        $sequence = $sequence ?? $this->resourceGroupSequence($resource);
        $index = $sequence->search(fn (TrainingResource $item): bool => (int) $item->id === (int) $resource->id);
        if ($index === false) return false;
        $previous = $sequence->take($index)->filter(fn (TrainingResource $item): bool => (int) $item->required_minutes > 0);
        if ($previous->isEmpty()) return true;
        $rows = $progressRows ?? TrainingProgress::query()->where('user_id', $user->id)
            ->where('course_id', $resource->course_id)->whereIn('resource_id', $previous->pluck('id'))->get();
        $seconds = $rows->groupBy('resource_id')->map(fn (Collection $items): int => (int) $items->sum('seconds_spent'));
        foreach ($previous as $item) {
            if ((int) $seconds->get($item->id, 0) < (int) $item->required_minutes * 60) return false;
        }

        return true;
    }

    /** Required resources are scoped to the learner's accessible, active sections. */
    public function moduleRequirementsComplete(User $user, TrainingCourse $course, ?Collection $rows = null): bool
    {
        if ($this->isAdmin($user)) return true;
        $rows ??= TrainingProgress::query()->where('user_id', $user->id)->where('course_id', $course->id)->get();
        // Preserve an already-earned historical completion; do not regrade or rewrite it.
        if ($rows->firstWhere('scope_key', 'course')?->completed_at) return true;
        if (!$this->isModuleTimeComplete($course, (int) $rows->sum('seconds_spent'))) return false;
        $course->loadMissing(['resources', 'subsections.resources']);
        $resources = $course->resources;
        foreach ($course->subsections as $section) {
            if ($this->sectionAccessible($user, $section->setRelation('course', $course))) {
                $resources = $resources->concat($section->resources);
            }
        }
        $seconds = $rows->whereNotNull('resource_id')->groupBy('resource_id')->map(fn (Collection $items): int => (int) $items->sum('seconds_spent'));
        foreach ($resources as $resource) {
            if ((int) $seconds->get($resource->id, 0) < (int) $resource->required_minutes * 60) return false;
        }
        return true;
    }

    public function canAccessTest(User $user, TrainingTest $test): bool
    {
        if ($this->isAdmin($user)) return true;
        if (!$test->isPublished()) return false;
        $course = $test->course;
        if (!$course || !$course->is_active || !$this->isUnlocked($user, $course)) return false;
        if (!in_array($test->placement_type, ['module', 'resource', 'final', 'section'], true)) return false;
        if ($test->placement_type === 'module' && (int) $course->trainingTest?->id !== (int) $test->id) return false;

        if ($test->placement_type === 'section') {
            $section = $course->subsections()->with('resources')->whereKey($test->sectionId())->first();
            if (!$section || !$this->sectionAccessible($user,$section->setRelation('course',$course))) return false;
            $rows=TrainingProgress::where('user_id',$user->id)->where('course_id',$course->id)->get();
            if ((int)$rows->where('subsection_id',$section->id)->sum('seconds_spent') < (int)$section->estimated_minutes*60) return false;
            foreach($section->resources as $resource) if(!$this->resourceCompleted($user,$resource)) return false;
            return true;
        }

        if ($test->isResourcePlaced()) {
            $resource = $test->resource;
            return $resource && (int) $resource->course_id === (int) $course->id
                && $this->isResourceUnlocked($user, $resource)
                && $this->resourceCompleted($user, $resource);
        }

        if ($test->placement_type === 'module') {
            return $this->moduleRequirementsComplete($user, $course);
        }

        if ($test->isFinal()) {
            $courses = TrainingCourse::query()->where('is_active', true)
                ->with(['subsections', 'trainingTest'])->get();
            foreach ($courses as $item) {
                if (!$this->courseAccessible($user, $item)) continue;
                $passed = (bool) TrainingProgress::query()
                    ->where('user_id', $user->id)->where('course_id', $item->id)
                    ->where('scope_key', 'course')->value('test_passed');
                if (!$this->isCourseCompleted($item, $this->courseSeconds($user, $item), $passed, $user)) return false;
            }
        }

        return true;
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

    public function isCourseCompleted(TrainingCourse $course, int $seconds, bool $testPassed, ?User $user = null, ?Collection $rows = null): bool
    {
        if ($user && !$this->isAdmin($user)) {
            $rows ??= TrainingProgress::query()->where('user_id', $user->id)->where('course_id', $course->id)->get();
            if ($rows->firstWhere('scope_key', 'course')?->completed_at) return true;
            if (!$this->moduleRequirementsComplete($user, $course, $rows)) return false;
        }
        $timeComplete = $seconds >= (int) $course->estimated_minutes * 60;
        return $timeComplete && (!($course->trainingTest?->isPublished() ?? false) || $testPassed);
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
        $progressRows = $progressRows ?? $user->trainingProgress()->where('course_id', $course->id)->get();
        $completed = $this->isCourseCompleted($course, $seconds, $testPassed, $user, $progressRows);
        $placedTests = TrainingTest::query()->where('course_id', $course->id)->where('placement_type', 'resource')
            ->when(!$isAdmin, fn ($query) => $query->where('is_published', true))
            ->with('questions')->orderBy('sort_order')->orderBy('id')->get()->groupBy('resource_id');
        foreach ($course->resources as $resource) $resource->setRelation('course', $course);
        foreach ($course->subsections as $section) {
            $section->setRelation('course', $course);
            foreach ($section->resources as $resource) {
                $resource->setRelation('course', $course)->setRelation('subsection', $section);
            }
        }

        // Module-level resources (top-level, not inside a section).
        $moduleResources = $course->resources;
        $resources = $unlocked
            ? $moduleResources->map(fn (TrainingResource $resource): array => $this->serializeResource($resource, $user, $progressRows, $placedTests->get($resource->id, collect())))->values()
            : collect();

        $sections = collect();

        if ($withSections && $unlocked) {
            $sectionTests = TrainingTest::where('course_id',$course->id)->where('placement_type','section')->when(!$isAdmin,fn($query)=>$query->where('is_published',true))->with('questions')->orderBy('sort_order')->orderBy('id')->get()->groupBy(fn($test)=>$test->sectionId());
            $sectionProgress = $progressRows ?? $user->trainingProgress()->where('course_id', $course->id)->get();
            // Only admins bypass section role assignments.
            $accessible = $this->accessibleSectionIds($user);
            $sections = $course->subsections
                ->where('is_active', true)
                ->when($accessible !== null, fn ($collection) => $collection->filter(
                    fn (TrainingSubsection $section): bool => in_array((int) $section->id, $accessible, true)
                ))
                ->values()
                ->map(function (TrainingSubsection $section) use ($sectionProgress, $user, $progressRows, $placedTests, $sectionTests): array {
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
                        'tests' => $sectionTests->get($section->id,collect())->map(fn($test)=>$this->serializeTest($test,$user))->values(),
                        'calloutTone' => $section->callout_tone ?: 'blue',
                        'estimatedMinutes' => (int) $section->estimated_minutes,
                        'progressSeconds' => $secondsInSection,
                        'isCompleted' => $secondsInSection >= (int) $section->estimated_minutes * 60
                            && $sectionResources->every(fn (TrainingResource $resource): bool => (int) $sectionProgress->where('resource_id', $resource->id)->sum('seconds_spent') >= (int) $resource->required_minutes * 60),
                        'resources' => $sectionResources->map(fn (TrainingResource $resource): array => $this->serializeResource($resource, $user, $progressRows, $placedTests->get($resource->id, collect())))->values(),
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
            'testRequired' => $test?->isPublished() ?? false,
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
            if ($test && ($isAdmin || $test->isPublished())) {
                $data['test'] = $this->serializeTest($test, $user);
            }
            // Capstone test that appears only after every module is complete.
            if ($course->finalTest && ($isAdmin || $course->finalTest->isPublished())) {
                $data['finalTest'] = $this->serializeTest($course->finalTest, $user);
            }
        }

        return $data;
    }

    private function serializeResource(TrainingResource $resource, User $user, Collection $progressRows, Collection $tests): array
    {
        $unlocked = $this->isResourceUnlocked($user, $resource, null, $progressRows);
        $ticket = $resource->type === 'video' && (bool) $resource->file_path;
        $url = $ticket && ($resource->storage_disk ?: 'public') !== 'public' ? null : $resource->contentUrl();
        $videoState = $unlocked && $resource->type === 'video' && Schema::hasTable('training_video_progress')
            ? TrainingVideoProgress::where('user_id', $user->id)->where('resource_id', $resource->id)->first() : null;
        $requiredMinutes = (int) ($resource->required_minutes ?? 0);
        $seconds = (int) $progressRows->where('resource_id', $resource->id)->sum('seconds_spent');
        $completed = $requiredMinutes <= 0 || $seconds >= $requiredMinutes * 60;
        // Resource-level tests placed after this specific resource.
        $placedTests = $tests
            ->map(function (TrainingTest $test) use ($resource, $user): array {
                $test->setRelation('course', $resource->course)->setRelation('resource', $resource);
                return $this->serializeTest($test, $user);
            })
            ->values();

        return [
            'id' => $resource->id,
            'type' => $resource->type,
            'source' => $resource->source ?: ($resource->file_path ? 'upload' : 'url'),
            'title' => $resource->title,
            'url' => $unlocked ? $url : null,
            'publicUrl' => $unlocked && !$ticket ? ($resource->file_path ? $resource->public_url : $resource->url) : null,
            'playbackTicketRequired' => $unlocked && $ticket,
            'videoPositionMs' => $videoState?->position_ms,
            'file_path' => $unlocked && !$ticket ? $resource->file_path : null,
            'durationMinutes' => $resource->duration_minutes,
            'requiredMinutes' => $requiredMinutes,
            'progressSeconds' => $seconds,
            'isCompleted' => $completed,
            // Gating is per-section (and per module-level group): the first item in the group is
            // unlocked; later items unlock only after the previous item in the same group is done.
            'isUnlocked' => $unlocked,
            'sortOrder' => (int) $resource->sort_order,
            'mimeType' => $resource->mime_type,
            'metadata' => $unlocked ? $resource->metadata : null,
            'tests' => $placedTests,
        ];
    }

    private function serializeTest(TrainingTest $test, User $user): array
    {
        return $test->learnerData($this->canAccessTest($user, $test));
    }
}
