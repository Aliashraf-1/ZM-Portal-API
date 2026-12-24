<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PortalApplication;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminController extends Controller
{
    public function dashboard(): JsonResponse
    {
        return response()->json([
            'totalUsers' => User::count(),
            'totalTrainings' => TrainingCourse::where('is_active', true)->count(),
            'totalTrainingSeconds' => (int) TrainingProgress::query()->where(function ($query): void {
                $query->where('scope_key', 'course')->orWhere('scope_key', 'like', 'section:%');
            })->sum('seconds_spent'),
            'totalApplications' => PortalApplication::count(),
        ]);
    }

    public function users(): JsonResponse
    {
        $users = User::query()
            ->withSum(['trainingProgress as total_training_seconds' => fn ($query) => $query->where(function ($scope): void {
                $scope->where('scope_key', 'course')->orWhere('scope_key', 'like', 'section:%');
            })], 'seconds_spent')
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
            ]),
        ]);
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
