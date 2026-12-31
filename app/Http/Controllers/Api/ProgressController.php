<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PortalApplication;
use App\Models\TrainingActivityEvent;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingResource;
use App\Models\User;
use App\Models\TrainingVideoProgress;
use App\Services\VideoIntervalCredit;
use App\Services\VideoProgressSchema;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProgressController extends Controller
{
    public function __construct(private readonly TrainingController $trainingController)
    {
    }

    public function index(Request $request): JsonResponse
    {
        return $this->trainingController->progress($request);
    }

    /** Save position only, without awarding learning time or changing older progress. */
    public function videoPosition(Request $request, int $resourceId): JsonResponse
    {
        $data = $request->validate(['position_ms' => ['required', 'integer', 'min:0', 'max:7200000']]);
        $resource = TrainingResource::with(['course', 'subsection'])->findOrFail($resourceId);
        abort_unless($resource->type === 'video', 404);
        abort_unless($this->trainingController->isResourceUnlocked($request->user(), $resource), 403, 'This video is locked.');
        abort_unless(app(VideoProgressSchema::class)->tryPrepare(), 503, 'Video tracking is not ready.');
        DB::transaction(function () use ($request, $resource, $data): void {
            $user = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $this->trainingController->resetAccessCache();
            abort_unless($this->trainingController->isResourceUnlocked($user, $resource), 403, 'This video is locked.');
            app(VideoIntervalCredit::class)->credit($user, $resource, [], (int) $data['position_ms'], 0);
        }, 3);
        return response()->json(['saved' => true], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $data = $request->validate([
            'course_slug' => ['required', 'string', 'exists:training_courses,slug'],
            'subsection_slug' => ['nullable', 'string'],
            'resource_id' => ['nullable', 'integer', 'exists:training_resources,id'],
            'seconds' => ['required', 'integer', 'min:1', 'max:120'],
            'video_intervals' => ['sometimes', 'array', 'max:120'],
            'video_intervals.*.start' => ['required', 'integer', 'min:0', 'max:7200000'],
            'video_intervals.*.end' => ['required', 'integer', 'min:1', 'max:7200000'],
            'video_position_ms' => ['sometimes', 'integer', 'min:0', 'max:7200000'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $isAdmin = $user->role === 'admin';
        $course = TrainingCourse::where('slug', $data['course_slug'])->where('is_active', true)->firstOrFail();
        if (!$isAdmin && (!$this->trainingController->courseAccessible($user, $course)
            || !$this->trainingController->isUnlocked($user, $course))) {
            return response()->json(['message' => 'This training is locked.'], 403);
        }

        $section = null;
        if (!empty($data['subsection_slug'])) {
            $section = $course->subsections()->where('slug', $data['subsection_slug'])->where('is_active', true)->first();
            if (!$section) return response()->json(['message' => 'Training section not found.'], 404);
            if (!$isAdmin && !$this->trainingController->sectionAccessible($user, $section)) {
                return response()->json(['message' => 'This section is not available for your role.'], 403);
            }
        }

        $resource = null;
        if (!empty($data['resource_id'])) {
            $resource = TrainingResource::where('id', $data['resource_id'])->where('course_id', $course->id)->first();
            if (!$resource) return response()->json(['message' => 'Training resource not found.'], 404);
            if ($section && (int) $resource->subsection_id !== (int) $section->id) {
                return response()->json(['message' => 'This resource does not belong to the selected section.'], 422);
            }
            if ($resource->subsection_id) {
                $section = $course->subsections()->whereKey($resource->subsection_id)->where('is_active', true)->first();
                if (!$section) return response()->json(['message' => 'Training section not found.'], 404);
                if (!$isAdmin && !$this->trainingController->sectionAccessible($user, $section)) {
                    return response()->json(['message' => 'This section is not available for your role.'], 403);
                }
            }
            // Enforce the per-resource sequence for learners (admins bypass).
            if (!$isAdmin) {
                // Per-section gating: a resource unlocks only after the previous one in its
                // own group (its section, or the module-level group) satisfies its required time.
                if (!$this->trainingController->isResourceUnlocked($user, $resource)) {
                    return response()->json(['message' => 'Complete the previous resource to unlock this one.'], 403);
                }
            }
        }

        if ($resource?->type === 'video') {
            if (!isset($data['video_intervals'], $data['video_position_ms'])) {
                throw ValidationException::withMessages(['video_intervals' => ['Refresh the learning page to use the current video progress protocol.']]);
            }
            abort_unless(app(VideoProgressSchema::class)->tryPrepare(), 503, 'Video tracking is not ready on this server. Contact an administrator.');
        } elseif (isset($data['video_intervals']) || isset($data['video_position_ms'])) {
            throw ValidationException::withMessages(['video_intervals' => ['Video playback data must belong to a video resource.']]);
        }

        // Scope keys: course, section:{slug}, resource:{id}
        $scopeKey = $resource
            ? 'resource:'.$resource->id
            : ($section ? 'section:'.$section->slug : 'course');
        $creditedSeconds = 0;
        $now = now();
        $newResourceCompletion = false;
        $newModuleCompletion = false;
        $newScope = false;

        DB::transaction(function () use ($user, $course, $section, $resource, $scopeKey, $data, &$now, &$creditedSeconds, &$newResourceCompletion, &$newModuleCompletion, &$newScope): void {
            // Serialize credits for one learner across tabs, resources, and modules.
            // A second overlapping request cannot credit the same elapsed interval.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            // Recheck after the learner lock; a role/eligibility change must not credit a stale scope.
            $freshUser = User::query()->findOrFail($user->id);
            $this->trainingController->resetAccessCache();
            if ($freshUser->role !== 'admin') {
                abort_unless($this->trainingController->isUnlocked($freshUser, $course), 403, 'This training is locked.');
                if ($section) abort_unless($this->trainingController->sectionAccessible($freshUser, $section), 403, 'This section is not available.');
                if ($resource) abort_unless($this->trainingController->isResourceUnlocked($freshUser, $resource), 403, 'This resource is locked.');
            }
            $now = now();
            $lastActivity = TrainingProgress::query()
                ->where('user_id', $user->id)
                ->max('last_activity_at');
            $elapsed = $lastActivity
                ? max(0, min(120, $now->timestamp - strtotime((string) $lastActivity)))
                : 1;
            $creditedSeconds = min((int) $data['seconds'], $elapsed);
            if ($resource?->type === 'video') {
                $creditedSeconds = app(VideoIntervalCredit::class)->credit($freshUser, $resource, $data['video_intervals'], (int) $data['video_position_ms'], $creditedSeconds);
            }

            $row = TrainingProgress::query()->firstOrCreate(
                ['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => $scopeKey],
                ['subsection_id' => $section?->id, 'resource_id' => $resource?->id, 'seconds_spent' => 0],
            );
            $newScope = $row->wasRecentlyCreated;
            if ($creditedSeconds > 0) $row->increment('seconds_spent', $creditedSeconds);
            $activity = ['last_activity_at' => $now];
            // Older PDF heartbeats stored the resource without its section. Associate
            // that existing row only when this authenticated resource is used again;
            // keep its earned seconds and completion timestamp intact.
            if ($resource && $section && $row->subsection_id === null) {
                $activity['subsection_id'] = $section->id;
            }
            $row->forceFill($activity)->save();

            // Mark the resource complete once its required time is met.
            if ($resource) {
                $resourceSeconds = (int) $row->seconds_spent;
                $required = (int) ($resource->required_minutes ?? 0);
                if ($required > 0 && $resourceSeconds >= $required * 60) {
                    $newResourceCompletion = !$row->completed_at;
                    $row->forceFill(['completed_at' => $row->completed_at ?: $now])->save();
                }
            }

            if ($section && !$resource) {
                $sectionSeconds = TrainingProgress::query()
                    ->where('user_id', $user->id)
                    ->where('course_id', $course->id)
                    ->where('subsection_id', $section->id)
                    ->sum('seconds_spent');
                if ((int) $sectionSeconds >= (int) $section->estimated_minutes * 60) {
                    $row->forceFill(['completed_at' => $row->completed_at ?: $now])->save();
                }
            }

            $courseSeconds = (int) TrainingProgress::query()
                ->where('user_id', $user->id)
                ->where('course_id', $course->id)
                ->sum('seconds_spent');
            $courseRow = TrainingProgress::query()->firstOrCreate(
                ['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => 'course'],
                ['subsection_id' => null, 'resource_id' => null, 'seconds_spent' => 0],
            );
            $isCompleted = $this->trainingController->isCourseCompleted($course, $courseSeconds, (bool) $courseRow->test_passed, $user);
            $newModuleCompletion = $isCompleted && !$courseRow->completed_at;
            $courseRow->forceFill([
                'completed_at' => $isCompleted ? ($courseRow->completed_at ?: $now) : $courseRow->completed_at,
                'last_activity_at' => $now,
            ])->save();

            // Activity log for the admin analytics overview (#2).
            TrainingActivityEvent::create([
                'user_id' => $user->id,
                'course_id' => $course->id,
                'resource_id' => $resource?->id,
                'subsection_id' => $section?->id,
                'event_type' => 'heartbeat',
                'seconds_credited' => $creditedSeconds,
                'client_seconds' => (int) $data['seconds'],
            ]);
        });

        $courseSeconds = $this->trainingController->courseSeconds($user, $course);
        $sectionSeconds = $section
            ? (int) TrainingProgress::query()->where('user_id', $user->id)->where('course_id', $course->id)->where('subsection_id', $section->id)->sum('seconds_spent')
            : null;
        $resourceSeconds = $resource
            ? $this->trainingController->resourceSeconds($user, $resource)
            : null;
        $sectionCompleted = null;
        if ($section) {
            $sectionCompleted = $sectionSeconds >= (int) $section->estimated_minutes * 60;
            foreach ($section->resources as $item) {
                if (!$this->trainingController->resourceCompleted($user, $item)) { $sectionCompleted = false; break; }
            }
        }
        $totalSeconds = (int) TrainingProgress::query()->where('user_id', $user->id)->sum('seconds_spent');
        $testPassed = (bool) TrainingProgress::query()
            ->where('user_id', $user->id)->where('course_id', $course->id)->where('scope_key', 'course')->value('test_passed');
        $courseCompleted = $this->trainingController->isCourseCompleted($course, $courseSeconds, $testPassed, $user);
        PortalApplication::where('user_id', $user->id)->update(['total_training_seconds' => $totalSeconds]);

        // Only persisted progress and completion transitions create events.
        $notifications=app(\App\Services\PortalNotificationService::class);
        if ($newScope && $resource) {
            $notifications->record($user,'resource_started','resource-started:'.$user->id.':'.$resource->id,'Learning resource started',$user->name.' opened '.$resource->title.'.');
        } elseif ($newScope && !$section) {
            $notifications->record($user,'training_started','training-started:'.$user->id.':'.$course->id,'Training started',$user->name.' started '.$course->title.'.');
        }
        if ($newResourceCompletion && $resource) {
            $notifications->record($user,'resource_completed','resource-completed:'.$user->id.':'.$resource->id,'Learning resource completed',$user->name.' completed '.$resource->title.'.','/history');
        }
        if ($section && $sectionCompleted && ($newResourceCompletion || $newScope || !$resource)) {
            $notifications->record($user,'section_completed','section-completed:'.$user->id.':'.$section->id,'Section learning requirements met',$user->name.' completed the learning requirements for '.$section->title.'.','/history');
        }
        if ($newModuleCompletion && $courseCompleted) {
            $notifications->record($user,'module_completed','module-completed:'.$user->id.':'.$course->id,'Module completed',$user->name.' completed '.$course->title.'.','/history');
        }

        return response()->json([
            'courseSlug' => $course->slug,
            'courseSeconds' => $courseSeconds,
            'creditedSeconds' => $creditedSeconds,
            'sectionSlug' => $section?->slug,
            'sectionSeconds' => $sectionSeconds,
            'sectionCompleted' => $sectionCompleted,
            'resourceId' => $resource?->id,
            'resourceSeconds' => $resourceSeconds,
            'resourceCompleted' => $resource ? $this->trainingController->resourceCompleted($user, $resource) : null,
            'totalTrainingSeconds' => $totalSeconds,
            'timeCompleted' => $courseSeconds >= (int) $course->estimated_minutes * 60,
            'testPassed' => $testPassed,
            'courseCompleted' => $courseCompleted,
        ]);
    }
}
