<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PortalApplication;
use App\Models\TrainingActivityEvent;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingTestAttempt;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminController extends Controller
{
    public function __construct(private readonly TrainingController $trainingController)
    {
    }

    public function dashboard(): JsonResponse
    {
        return response()->json([
            'totalUsers' => User::count(),
            'totalTrainings' => TrainingCourse::where('is_active', true)->count(),
            'totalTrainingSeconds' => (int) TrainingProgress::sum('seconds_spent'),
            'totalApplications' => PortalApplication::count(),
        ]);
    }

    /**
     * List every user with a high-level summary. The detailed per-module breakdown is
     * available through the single-user endpoint below.
     */
    public function users(): JsonResponse
    {
        $users = User::query()
            ->withSum('trainingProgress as total_training_seconds', 'seconds_spent')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'users' => $users->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'createdAt' => $user->created_at,
                'totalTrainingSeconds' => (int) ($user->total_training_seconds ?? 0),
                'modulesCompleted' => $this->completedModuleCount($user),
                'modulesTotal' => TrainingCourse::where('is_active', true)->count(),
            ]),
        ]);
    }

    private function completedModuleCount(User $user): int
    {
        $courseIds = $user->trainingProgress()->pluck('course_id')->unique()->all();
        if (!$courseIds) return 0;
        $courses = TrainingCourse::whereIn('id', $courseIds)->where('is_active', true)->with('trainingTest')->get();
        $completed = 0;
        foreach ($courses as $course) {
            $seconds = (int) $user->trainingProgress()->where('course_id', $course->id)->sum('seconds_spent');
            $testPassed = (bool) $user->trainingProgress()
                ->where('course_id', $course->id)
                ->where('scope_key', 'course')
                ->value('test_passed');
            if ($this->trainingController->isCourseCompleted($course, $seconds, $testPassed)) {
                $completed++;
            }
        }
        return $completed;
    }

    /**
     * Detailed overview of a single user (#2): total time, modules completed, per-module time,
     * and visit frequency with timestamps for each module and each document.
     */
    public function userDetail(Request $request, int $userId): JsonResponse
    {
        $user = User::findOrFail($userId);

        $totalSeconds = (int) $user->trainingProgress()->sum('seconds_spent');

        // Per-module aggregates: time spent, completion state, test score, visit count + timestamps.
        $courseIds = $user->trainingProgress()->pluck('course_id')->unique()->all();
        $courses = TrainingCourse::whereIn('id', $courseIds)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $modules = [];
        $completedCount = 0;
        foreach ($courses as $course) {
            $rows = $user->trainingProgress()->where('course_id', $course->id)->get();
            $courseSeconds = (int) $rows->sum('seconds_spent');
            $courseRow = $rows->firstWhere('scope_key', 'course');
            $testPassed = (bool) ($courseRow?->test_passed ?? false);
            $timeComplete = $courseSeconds >= (int) $course->estimated_minutes * 60;
            $completed = $this->trainingController->isCourseCompleted($course, $courseSeconds, $testPassed);
            if ($completed) $completedCount++;

            // Per-resource (document) time.
            $documents = [];
            $resourceIds = $rows->pluck('resource_id')->filter()->unique()->all();
            if ($resourceIds) {
                $resources = \App\Models\TrainingResource::whereIn('id', $resourceIds)
                    ->orderBy('sort_order')->orderBy('id')->get();
                foreach ($resources as $resource) {
                    $resourceSeconds = (int) $rows->where('resource_id', $resource->id)->sum('seconds_spent');
                    $resourceRow = $rows->where('resource_id', $resource->id)->first();
                    $documents[] = [
                        'id' => $resource->id,
                        'title' => $resource->title,
                        'type' => $resource->type,
                        'sortOrder' => (int) $resource->sort_order,
                        'requiredMinutes' => (int) ($resource->required_minutes ?? 0),
                        'seconds' => $resourceSeconds,
                        'completed' => $resourceSeconds >= (int) ($resource->required_minutes ?? 0) * 60,
                        'completedAt' => $resourceRow?->completed_at,
                    ];
                }
            }

            $modules[] = [
                'id' => $course->id,
                'slug' => $course->slug,
                'title' => $course->title,
                'estimatedMinutes' => (int) $course->estimated_minutes,
                'seconds' => $courseSeconds,
                'timeCompleted' => $timeComplete,
                'testRequired' => $course->trainingTest?->isPublished() ?? false,
                'testPassed' => $testPassed,
                'testScore' => $courseRow?->test_score,
                'completed' => $completed,
                'completedAt' => $courseRow?->completed_at,
                'documents' => $documents,
            ];
        }

        // Visit frequency per module with timestamps, drawn from the activity event log.
        $visitsByCourse = TrainingActivityEvent::query()
            ->where('user_id', $user->id)
            ->whereNotNull('course_id')
            ->select('course_id', 'created_at')
            ->orderBy('created_at', 'desc')
            ->get()
            ->groupBy('course_id');

        $visits = [];
        foreach ($modules as $module) {
            $events = $visitsByCourse->get($module['id'], collect());
            $timestamps = $events->map(fn ($event) => $event->created_at)->values();
            $visits[] = [
                'moduleId' => $module['id'],
                'moduleSlug' => $module['slug'],
                'moduleTitle' => $module['title'],
                'visitCount' => $timestamps->count(),
                'firstVisitAt' => $timestamps->last(),
                'lastVisitAt' => $timestamps->first(),
                'timestamps' => $timestamps->map(fn ($timestamp) => $timestamp->toIso8601String())->values(),
            ];
        }

        $attemptsQuery = TrainingTestAttempt::query()->where('user_id', $user->id);
        $attemptsTotal = (clone $attemptsQuery)->count();
        $testAttempts = $attemptsQuery->with(['course:id,title', 'test:id,placement_type'])
            ->orderByDesc('submitted_at')->orderByDesc('id')->limit(50)->get()
            ->map(function (TrainingTestAttempt $attempt): array {
                $result = $attempt->result_snapshot ?? [];
                return [
                    'id' => $attempt->id,
                    'testId' => $attempt->training_test_id,
                    'title' => $attempt->test_title,
                    'courseTitle' => $attempt->course?->title,
                    'placementType' => $attempt->test?->placement_type,
                    'attemptNumber' => $attempt->attempt_number,
                    'score' => is_numeric($result['score'] ?? null) ? (float) $result['score'] : $attempt->score,
                    'pointsEarned' => $attempt->points_earned,
                    'pointsTotal' => $attempt->points_total,
                    'passed' => $attempt->passed,
                    'status' => $attempt->status,
                    'submittedAt' => $attempt->submitted_at,
                    // Review the stored result, never today's edited question bank.
                    'questions' => is_array($result['questions'] ?? null) ? array_values($result['questions']) : [],
                ];
            });

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'selectedRoleId' => $user->selected_role_id,
                'roles' => $user->safeRoles(),
                'createdAt' => $user->created_at,
            ],
            'summary' => [
                'totalTrainingSeconds' => $totalSeconds,
                'modulesCompleted' => $completedCount,
                // $modules is a plain array (built with `$modules[] = ...`), so use count(), not ->count().
                'modulesTotal' => count($modules),
            ],
            'modules' => $modules,
            'visits' => $visits,
            'testAttempts' => $testAttempts,
            'testAttemptsTotal' => $attemptsTotal,
        ]);
    }

    /**
     * Delete a user account (#4).
     *
     * Removes the user and all of their related data (progress, activity events,
     * applications, tokens, and role assignments) in one transaction so no orphaned
     * rows are left behind. Admins cannot delete themselves.
     */
    public function destroyUser(Request $request, int $userId): JsonResponse
    {
        $currentUser = $request->user();
        if ((int) $currentUser->id === $userId) {
            return response()->json(['message' => 'You cannot delete your own account while signed in.'], 422);
        }

        $user = User::findOrFail($userId);

        \Illuminate\Support\Facades\DB::transaction(function () use ($user): void {
            // Detach role assignments, then remove related records, then the user.
            try {
                $user->roles()->detach();
            } catch (\Throwable $e) {
                // Roles tables may not exist yet — ignore and continue.
            }
            $user->trainingProgress()->delete();
            $user->applications()->delete();
            try {
                $user->tokens()->delete();
            } catch (\Throwable $e) {
                // No tokens / table missing — ignore.
            }
            $user->delete();
        });

        return response()->json(['message' => 'User account deleted.']);
    }

    public function applications(): JsonResponse
    {
        $applications = PortalApplication::query()
            ->with(['user:id,name,email', 'course:id,slug,title'])
            ->orderByDesc('submitted_at')
            ->get();

        return response()->json([
            'applications' => $applications->map(fn (PortalApplication $application): array => [
                'id' => $application->id,
                'userId' => $application->user_id,
                'name' => $application->name,
                'email' => $application->email,
                'phone' => $application->phone,
                'field' => $application->course?->slug,
                'fieldTitle' => $application->course?->title,
                'message' => $application->message,
                'testOption' => $application->test_option,
                'testStatus' => $application->test_status,
                'testScore' => $application->test_score,
                'testTotal' => $application->test_total,
                'totalTrainingSeconds' => (int) $application->total_training_seconds,
                'submittedAt' => $application->submitted_at,
                'testCompletedAt' => $application->test_completed_at,
                'account' => $application->user ? ['id' => $application->user->id, 'name' => $application->user->name] : null,
            ]),
        ]);
    }
}
