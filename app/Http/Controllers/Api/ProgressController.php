<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PortalApplication;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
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
            'seconds' => ['required', 'integer', 'min:1', 'max:120'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $course = TrainingCourse::where('slug', $data['course_slug'])->where('is_active', true)->firstOrFail();
        if (!$this->trainingController->isUnlocked($user, $course)) {
            return response()->json(['message' => 'This training is locked.'], 403);
        }

        $section = null;
        if (!empty($data['subsection_slug'])) {
            $section = $course->subsections()->where('slug', $data['subsection_slug'])->where('is_active', true)->first();
            if (!$section) return response()->json(['message' => 'Training section not found.'], 404);
        }

        $scopeKey = $section ? 'section:'.$section->slug : 'course';
        $creditedSeconds = 0;
        DB::transaction(function () use ($user, $course, $section, $scopeKey, $data, &$creditedSeconds): void {
            $now = now();
            $lastActivity = TrainingProgress::query()
                ->where('user_id', $user->id)
                ->where('course_id', $course->id)
                ->max('last_activity_at');
            $elapsed = $lastActivity
                ? max(0, min(120, $now->timestamp - strtotime((string) $lastActivity)))
                : 1;
            $creditedSeconds = min((int) $data['seconds'], $elapsed);

            $row = TrainingProgress::query()->firstOrCreate(
                ['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => $scopeKey],
                ['subsection_id' => $section?->id, 'seconds_spent' => 0],
            );
            if ($creditedSeconds > 0) $row->increment('seconds_spent', $creditedSeconds);
            $row->forceFill(['last_activity_at' => $now])->save();

            if ($section) {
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
                ['subsection_id' => null, 'seconds_spent' => 0],
            );
            $hasTest = $course->trainingTest()->exists();
            $isCompleted = $courseSeconds >= (int) $course->estimated_minutes * 60
                && (!$hasTest || (bool) $courseRow->test_passed);
            $courseRow->forceFill([
                'completed_at' => $isCompleted ? ($courseRow->completed_at ?: $now) : null,
                'last_activity_at' => $now,
            ])->save();
        });

        $courseSeconds = $this->trainingController->courseSeconds($user, $course);
        $sectionSeconds = $section
            ? (int) TrainingProgress::query()->where('user_id', $user->id)->where('course_id', $course->id)->where('subsection_id', $section->id)->sum('seconds_spent')
            : null;
        $totalSeconds = (int) TrainingProgress::query()->where('user_id', $user->id)->sum('seconds_spent');
        $testPassed = (bool) TrainingProgress::query()
            ->where('user_id', $user->id)->where('course_id', $course->id)->where('scope_key', 'course')->value('test_passed');
        $hasTest = $course->trainingTest()->exists();
        $courseCompleted = $courseSeconds >= (int) $course->estimated_minutes * 60 && (!$hasTest || $testPassed);
        PortalApplication::where('user_id', $user->id)->update(['total_training_seconds' => $totalSeconds]);

        return response()->json([
            'courseSlug' => $course->slug,
            'courseSeconds' => $courseSeconds,
            'creditedSeconds' => $creditedSeconds,
            'sectionSlug' => $section?->slug,
            'sectionSeconds' => $sectionSeconds,
            'totalTrainingSeconds' => $totalSeconds,
            'timeCompleted' => $courseSeconds >= (int) $course->estimated_minutes * 60,
            'testPassed' => $testPassed,
            'courseCompleted' => $courseCompleted,
        ]);
    }
}
