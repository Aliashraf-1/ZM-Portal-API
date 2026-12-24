<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PortalApplication;
use App\Models\TrainingActivityEvent;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingResource;
use App\Models\User;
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

    public function heartbeat(Request $request): JsonResponse
    {
        $data = $request->validate([
            'course_slug' => ['required', 'string', 'exists:training_courses,slug'],
            'subsection_slug' => ['nullable', 'string'],
            'resource_id' => ['nullable', 'integer', 'exists:training_resources,id'],
            'seconds' => ['required', 'integer', 'min:1', 'max:120'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $course = TrainingCourse::query()
            ->where('slug', $data['course_slug'])
            ->where('is_active', true)
            ->with(['resources', 'subsections.resources', 'publishedTrainingTest'])
            ->firstOrFail();

        if (!$this->trainingController->isUnlocked($user, $course)) {
            return response()->json(['message' => 'This training is locked.'], 403);
        }

        if ($user->role === 'admin') {
            return response()->json([
                'courseSlug' => $course->slug,
                'courseSeconds' => $this->trainingController->courseSeconds($user, $course),
                'creditedSeconds' => 0,
                'totalTrainingSeconds' => (int) $user->trainingProgress()->where('scope_key', 'course')->sum('seconds_spent'),
                'timeCompleted' => false,
                'testPassed' => false,
                'courseCompleted' => true,
                'adminBypass' => true,
            ]);
        }

        if (empty($data['resource_id']) && $this->trainingController->hasLearningResources($course)) {
            return response()->json([
                'message' => 'Select the currently unlocked PDF or video to record learning time.',
            ], 422);
        }

        $resource = null;
        $section = null;
        if (!empty($data['resource_id'])) {
            $resource = TrainingResource::query()
                ->where('course_id', $course->id)
                ->whereKey($data['resource_id'])
                ->first();
            if (!$resource) return response()->json(['message' => 'Training resource not found in this module.'], 404);
            if (!in_array($resource->type, ['pdf', 'video'], true)) {
                return response()->json(['message' => 'Time can only be attributed to an ordered PDF or video resource.'], 422);
            }
            $current = $this->trainingController->currentResource($user, $course);
            if (!$current || (int) $current->id !== (int) $resource->id) {
                return response()->json(['message' => 'Complete the current learning resource before recording time on another resource.'], 403);
            }
            $section = $resource->subsection;
        } elseif (!empty($data['subsection_slug'])) {
            $section = $course->subsections()->where('slug', $data['subsection_slug'])->where('is_active', true)->first();
            if (!$section) return response()->json(['message' => 'Training section not found.'], 404);
        }

        $scopeKey = $resource
            ? 'resource:'.$resource->id
            : ($section ? 'section:'.$section->slug : 'course');
        $creditedSeconds = 0;
        $resourceSeconds = null;

        DB::transaction(function () use ($user, $course, $section, $resource, $scopeKey, $data, &$creditedSeconds, &$resourceSeconds): void {
            $courseRow = TrainingProgress::query()->firstOrCreate(
                ['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => 'course'],
                ['subsection_id' => null, 'resource_id' => null, 'seconds_spent' => 0, 'last_activity_at' => now()],
            );
            $courseRow = TrainingProgress::query()
                ->whereKey($courseRow->id)
                ->lockForUpdate()
                ->firstOrFail();

            $now = now();
            $lastActivity = $courseRow->last_activity_at;
            $elapsed = $lastActivity
                ? max(0, min(120, $now->timestamp - $lastActivity->timestamp))
                : 0;
            $creditedSeconds = min((int) $data['seconds'], $elapsed);

            if ($resource) {
                $row = TrainingProgress::query()->firstOrCreate(
                    ['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => $scopeKey],
                    ['subsection_id' => $section?->id, 'resource_id' => $resource->id, 'seconds_spent' => 0],
                );
                $row = TrainingProgress::query()->whereKey($row->id)->lockForUpdate()->firstOrFail();
                if ($creditedSeconds > 0) {
                    $row->increment('seconds_spent', $creditedSeconds);
                    $courseRow->increment('seconds_spent', $creditedSeconds);
                }
                $resourceSeconds = (int) $row->fresh()->seconds_spent;
                $requiredSeconds = max(60, (int) ($resource->duration_minutes ?: 1) * 60);
                $row->forceFill([
                    'last_activity_at' => $now,
                    'completed_at' => $resourceSeconds >= $requiredSeconds ? ($row->completed_at ?: $now) : null,
                ])->save();
            } elseif ($section) {
                $row = TrainingProgress::query()->firstOrCreate(
                    ['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => $scopeKey],
                    ['subsection_id' => $section->id, 'resource_id' => null, 'seconds_spent' => 0],
                );
                $row = TrainingProgress::query()->whereKey($row->id)->lockForUpdate()->firstOrFail();
                if ($creditedSeconds > 0) $row->increment('seconds_spent', $creditedSeconds);
                $row->forceFill(['last_activity_at' => $now])->save();
            } elseif ($creditedSeconds > 0) {
                $courseRow->increment('seconds_spent', $creditedSeconds);
            }

            $courseRow->forceFill(['last_activity_at' => $now])->save();

            if ($creditedSeconds > 0) {
                TrainingActivityEvent::create([
                    'user_id' => $user->id,
                    'course_id' => $course->id,
                    'resource_id' => $resource?->id,
                    'subsection_id' => $section?->id,
                    'event_type' => 'heartbeat',
                    'seconds_credited' => $creditedSeconds,
                    'client_seconds' => (int) $data['seconds'],
                ]);
            }
        });

        $courseSeconds = $this->trainingController->courseSeconds($user, $course);
        $totalSeconds = (int) $user->trainingProgress()
            ->where(function ($query): void {
                $query->where('scope_key', 'course')->orWhere('scope_key', 'like', 'section:%');
            })
            ->sum('seconds_spent');
        $testPassed = (bool) TrainingProgress::query()
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->where('scope_key', 'course')
            ->value('test_passed');
        $courseCompleted = $this->trainingController->isCompletedForUser($user, $course);

        TrainingProgress::query()
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->where('scope_key', 'course')
            ->update(['completed_at' => $courseCompleted ? (TrainingProgress::query()
                ->where('user_id', $user->id)->where('course_id', $course->id)->where('scope_key', 'course')->value('completed_at') ?: now()) : null]);
        PortalApplication::where('user_id', $user->id)->update(['total_training_seconds' => $totalSeconds]);

        $timeCompleted = $courseSeconds >= (int) $course->estimated_minutes * 60;
        $resourceRequiredSeconds = $resource ? max(60, (int) ($resource->duration_minutes ?: 1) * 60) : null;
        $resourceCompleted = $resource ? ((int) $resourceSeconds >= (int) $resourceRequiredSeconds) : null;
        $response = [
            'courseSlug' => $course->slug,
            'courseSeconds' => $courseSeconds,
            'creditedSeconds' => $creditedSeconds,
            'sectionSlug' => $section?->slug,
            'sectionSeconds' => $section ? (int) TrainingProgress::query()
                ->where('user_id', $user->id)->where('course_id', $course->id)->where('subsection_id', $section->id)
                ->where('scope_key', 'like', 'section:%')->sum('seconds_spent') : null,
            'resourceId' => $resource?->id,
            'resourceSeconds' => $resourceSeconds,
            'resourceRequiredSeconds' => $resourceRequiredSeconds,
            'resourceCompleted' => $resourceCompleted,
            'totalTrainingSeconds' => $totalSeconds,
            'timeCompleted' => $timeCompleted,
            'testPassed' => $testPassed,
            'courseCompleted' => $courseCompleted,
        ];

        return response()->json($response);
    }
}
