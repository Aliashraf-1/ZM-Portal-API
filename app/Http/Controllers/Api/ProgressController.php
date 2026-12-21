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
        DB::transaction(function () use ($user, $course, $section, $scopeKey, $data): void {
            $row = TrainingProgress::query()->firstOrCreate(
                ['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => $scopeKey],
                ['subsection_id' => $section?->id, 'seconds_spent' => 0],
            );
            $row->increment('seconds_spent', (int) $data['seconds']);
            $row->forceFill(['last_activity_at' => now()])->save();

            if ($section) {
                $sectionSeconds = TrainingProgress::where('user_id', $user->id)
                    ->where('course_id', $course->id)
                    ->where('subsection_id', $section->id)
                    ->sum('seconds_spent');
                if ((int) $sectionSeconds >= (int) $section->estimated_minutes * 60) {
                    $row->forceFill(['completed_at' => $row->completed_at ?: now()])->save();
                }
            }

            $courseSeconds = TrainingProgress::where('user_id', $user->id)->where('course_id', $course->id)->sum('seconds_spent');
            if ((int) $courseSeconds >= (int) $course->estimated_minutes * 60) {
                $courseRow = TrainingProgress::query()->firstOrCreate(
                    ['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => 'course'],
                    ['subsection_id' => null, 'seconds_spent' => 0],
                );
                $courseRow->forceFill(['completed_at' => $courseRow->completed_at ?: now(), 'last_activity_at' => now()])->save();
            }
        });

        $courseSeconds = $this->trainingController->courseSeconds($user, $course);
        $sectionSeconds = $section
            ? (int) TrainingProgress::where('user_id', $user->id)->where('course_id', $course->id)->where('subsection_id', $section->id)->sum('seconds_spent')
            : null;
        $totalSeconds = (int) TrainingProgress::where('user_id', $user->id)->sum('seconds_spent');
        PortalApplication::where('user_id', $user->id)->update(['total_training_seconds' => $totalSeconds]);

        return response()->json([
            'courseSlug' => $course->slug,
            'courseSeconds' => $courseSeconds,
            'sectionSlug' => $section?->slug,
            'sectionSeconds' => $sectionSeconds,
            'totalTrainingSeconds' => $totalSeconds,
            'courseCompleted' => $courseSeconds >= (int) $course->estimated_minutes * 60,
        ]);
    }
}
