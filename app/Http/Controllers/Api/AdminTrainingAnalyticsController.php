<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingActivityEvent;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingTestAttempt;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class AdminTrainingAnalyticsController extends Controller
{
    public function index(): JsonResponse
    {
        $progressByCourse = TrainingProgress::query()
            ->where(function ($query): void {
                $query->where('scope_key', 'course')->orWhere('scope_key', 'like', 'section:%');
            })
            ->whereHas('user', fn ($query) => $query->where('role', '!=', 'admin'))
            ->select([
                'course_id',
                DB::raw('COUNT(DISTINCT user_id) AS learner_count'),
                DB::raw('SUM(seconds_spent) AS total_seconds'),
                DB::raw('SUM(CASE WHEN scope_key = \'course\' AND completed_at IS NOT NULL THEN 1 ELSE 0 END) AS completion_count'),
            ])
            ->groupBy('course_id')
            ->get()
            ->keyBy('course_id');

        $attemptsByCourse = TrainingTestAttempt::query()
            ->where('status', 'submitted')
            ->whereHas('user', fn ($query) => $query->where('role', '!=', 'admin'))
            ->select([
                'course_id',
                DB::raw('COUNT(*) AS attempt_count'),
                DB::raw('AVG(score) AS average_score'),
                DB::raw('SUM(CASE WHEN passed = 1 THEN 1 ELSE 0 END) AS passed_count'),
            ])
            ->groupBy('course_id')
            ->get()
            ->keyBy('course_id');

        $courses = TrainingCourse::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(function (TrainingCourse $course) use ($progressByCourse, $attemptsByCourse): array {
                $progress = $progressByCourse->get($course->id);
                $attempts = $attemptsByCourse->get($course->id);
                return [
                    'id' => $course->id,
                    'slug' => $course->slug,
                    'title' => $course->title,
                    'isActive' => (bool) $course->is_active,
                    'learnerCount' => (int) ($progress->learner_count ?? 0),
                    'totalSeconds' => (int) ($progress->total_seconds ?? 0),
                    'completionCount' => (int) ($progress->completion_count ?? 0),
                    'attemptCount' => (int) ($attempts->attempt_count ?? 0),
                    'averageScore' => $attempts?->average_score === null ? null : (int) round((float) $attempts->average_score),
                    'passedAttempts' => (int) ($attempts->passed_count ?? 0),
                ];
            })
            ->values();

        $users = User::query()
            ->where('role', '!=', 'admin')
            ->withSum(['trainingProgress as total_training_seconds' => fn ($query) => $query
                ->where(function ($scope): void {
                    $scope->where('scope_key', 'course')->orWhere('scope_key', 'like', 'section:%');
                })], 'seconds_spent')
            ->withCount(['trainingProgress as completed_modules' => fn ($query) => $query
                ->where('scope_key', 'course')->whereNotNull('completed_at')])
            ->orderByDesc('created_at')
            ->limit(500)
            ->get(['id', 'name', 'email', 'role', 'created_at']);
        $lastActivity = TrainingActivityEvent::query()
            ->select('user_id', DB::raw('MAX(created_at) AS last_activity_at'))
            ->groupBy('user_id')
            ->pluck('last_activity_at', 'user_id');

        $attemptSummary = TrainingTestAttempt::query()
            ->where('status', 'submitted')
            ->whereHas('user', fn ($query) => $query->where('role', '!=', 'admin'));
        $attemptCount = (clone $attemptSummary)->count();
        $averageScore = (clone $attemptSummary)->avg('score');
        $passCount = (clone $attemptSummary)->where('passed', true)->count();

        $learnersWithRecentActivity = TrainingActivityEvent::query()
            ->where('created_at', '>=', now()->subDays(30))
            ->whereHas('user', fn ($query) => $query->where('role', '!=', 'admin'))
            ->distinct('user_id')
            ->count('user_id');

        $recentActivity = TrainingActivityEvent::query()
            ->with(['user:id,name,email', 'course:id,slug,title', 'resource:id,title,type', 'subsection:id,title'])
            ->whereHas('user', fn ($query) => $query->where('role', '!=', 'admin'))
            ->orderByDesc('created_at')
            ->limit(100)
            ->get()
            ->map(static fn (TrainingActivityEvent $event): array => [
                'id' => $event->id,
                'type' => $event->event_type,
                'user' => $event->user ? ['id' => $event->user->id, 'name' => $event->user->name, 'email' => $event->user->email] : null,
                'course' => $event->course ? ['slug' => $event->course->slug, 'title' => $event->course->title] : null,
                'resource' => $event->resource ? ['title' => $event->resource->title, 'type' => $event->resource->type] : null,
                'section' => $event->subsection?->title,
                'secondsCredited' => (int) $event->seconds_credited,
                'clientSeconds' => $event->client_seconds,
                'createdAt' => $event->created_at,
            ])
            ->values();

        $totalTrainingSeconds = TrainingProgress::query()
            ->where(function ($query): void {
                $query->where('scope_key', 'course')->orWhere('scope_key', 'like', 'section:%');
            })
            ->whereHas('user', fn ($query) => $query->where('role', '!=', 'admin'))
            ->sum('seconds_spent');

        return response()->json([
            'summary' => [
                'learnerCount' => User::query()->where('role', '!=', 'admin')->count(),
                'activeLearners30d' => $learnersWithRecentActivity,
                'totalTrainingSeconds' => (int) $totalTrainingSeconds,
                'completedModules' => TrainingProgress::query()->where('scope_key', 'course')->whereNotNull('completed_at')
                    ->whereHas('user', fn ($query) => $query->where('role', '!=', 'admin'))->count(),
                'testAttempts' => $attemptCount,
                'averageTestScore' => $averageScore === null ? null : (int) round((float) $averageScore),
                'testPassRate' => $attemptCount ? (int) round(($passCount / $attemptCount) * 100) : null,
            ],
            'courses' => $courses,
            'learners' => $users->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'createdAt' => $user->created_at,
                'totalTrainingSeconds' => (int) ($user->total_training_seconds ?? 0),
                'completedModules' => (int) ($user->completed_modules ?? 0),
                'lastActivityAt' => $lastActivity->get($user->id),
            ])->values(),
            'recentActivity' => $recentActivity,
        ]);
    }
}
