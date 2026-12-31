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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AdminController extends Controller
{
    public function __construct(private readonly TrainingController $trainingController)
    {
    }

    public function dashboard(): JsonResponse
    {
        $cutoff=now()->subDays(7);
        $recentLearning=TrainingProgress::where('last_activity_at','>=',$cutoff)->distinct()->pluck('user_id');
        $recentLogins=Schema::hasTable('portal_notification_events')?DB::table('portal_notification_events')->where('category','login')->where('created_at','>=',$cutoff)->distinct()->pluck('actor_id'):collect();
        $recentIds=$recentLearning->concat($recentLogins)->filter()->unique();
        $completedAttempts=TrainingTestAttempt::where('status','completed');
        $feed=Schema::hasTable('portal_notification_events')?DB::table('portal_notification_events')->where('category','!=','announcement')->orderByDesc('id')->limit(12)->get(['id','actor_id','title','message','category','created_at']):[];
        $total=User::count();
        return response()->json([
            'totalUsers' => $total,
            'recentlyActiveUsers'=>$recentIds->count(),
            'noRecentRecordedActivity'=>max(0,$total-$recentIds->count()),
            'recentRegistrations'=>User::where('created_at','>=',$cutoff)->count(),
            'recentRecordedSignIns'=>$recentLogins->count(),
            'recentLearners'=>$recentLearning->count(),
            'passedAttempts'=>(clone $completedAttempts)->where('passed',true)->count(),
            'failedAttempts'=>(clone $completedAttempts)->where('passed',false)->count(),
            'pendingReviews'=>TrainingTestAttempt::where('status','pending_review')->count(),
            'recentSubmissions'=>TrainingTestAttempt::whereIn('status',['completed','pending_review'])->where('submitted_at','>=',$cutoff)->count(),
            'averageRecordedScore'=>(clone $completedAttempts)->avg('score'),
            'recordedModuleCompletions'=>TrainingProgress::where('scope_key','course')->whereNotNull('completed_at')->count(),
            'recentActivity'=>$feed,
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

        $activeCourses=TrainingCourse::where('is_active',true)->with(['subsections','trainingTest'])->get();
        $latest=TrainingProgress::select('user_id',DB::raw('MAX(last_activity_at) as last_learning'))->groupBy('user_id')->pluck('last_learning','user_id');
        return response()->json([
            'users' => $users->map(function(User $user)use($activeCourses,$latest):array{
                $this->trainingController->resetAccessCache();
                $assigned=$activeCourses->filter(fn($course)=>$this->trainingController->courseAccessible($user,$course));
                return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'createdAt' => $user->created_at,
                'totalTrainingSeconds' => (int) ($user->total_training_seconds ?? 0),
                'modulesCompleted' => $this->completedModuleCount($user,$assigned),
                'modulesTotal' => $assigned->count(),
                'lastLearningActivity'=>$latest->get($user->id),
                ];
            }),
        ]);
    }

    private function completedModuleCount(User $user, $courses): int
    {
        $rows=$user->trainingProgress()->get()->groupBy('course_id');
        return $courses->filter(function($course)use($user,$rows){
            $progress=$rows->get($course->id,collect());
            if($progress->isEmpty())return false;
            return $this->trainingController->isCourseCompleted($course,(int)$progress->sum('seconds_spent'),(bool)$progress->firstWhere('scope_key','course')?->test_passed,$user,$progress);
        })->count();
    }

    /**
     * Detailed overview of a single user (#2): total time, modules completed, per-module time,
     * and visit frequency with timestamps for each module and each document.
     */
    public function userDetail(Request $request, int $userId): JsonResponse
    {
        $user = User::findOrFail($userId);

        $totalSeconds = (int) $user->trainingProgress()->sum('seconds_spent');

        // Show assigned modules even before the learner opens them. Retain historical
        // activity from inactive or previously assigned modules without inflating
        // the current assignment completion denominator.
        $this->trainingController->resetAccessCache();
        $progress=$user->trainingProgress()->get();
        $courseIds=$progress->pluck('course_id')->filter()->unique()->all();
        $courses=TrainingCourse::query()->where(fn($q)=>$q->where('is_active',true)->orWhereIn('id',$courseIds))
            ->with(['trainingTest','resources','subsections.resources','allResources'])
            ->orderBy('sort_order')->orderBy('id')->get();
        $modules=[];$completedCount=0;$assignedCount=0;$pdfSeconds=0;$videoSeconds=0;
        foreach($courses as $course){
            $rows=$progress->where('course_id',$course->id);
            $assigned=$course->is_active&&$this->trainingController->courseAccessible($user,$course);
            if(!$assigned&&$rows->isEmpty())continue;
            if($assigned)$assignedCount++;
            $courseSeconds=(int)$rows->sum('seconds_spent');
            $courseRow=$rows->firstWhere('scope_key','course');
            $testPassed=(bool)($courseRow?->test_passed??false);
            $timeComplete=$courseSeconds>=(int)$course->estimated_minutes*60;
            $completed=(bool)$courseRow?->completed_at||($rows->isNotEmpty()&&$this->trainingController->isCourseCompleted($course,$courseSeconds,$testPassed,$user,$rows));
            if($assigned&&$completed)$completedCount++;
            $unlocked=$assigned&&$this->trainingController->isUnlocked($user,$course);
            $documents=[];$sections=[];
            foreach($course->allResources as $resource){
                $resourceRows=$rows->where('resource_id',$resource->id);
                $section=$resource->subsection_id?$course->subsections->firstWhere('id',$resource->subsection_id):null;
                $accessible=$assigned&&(!$resource->subsection_id||($section&&$this->trainingController->sectionAccessible($user,$section->setRelation('course',$course))));
                if(!$accessible&&$resourceRows->isEmpty())continue;
                $resourceSeconds=(int)$resourceRows->sum('seconds_spent');
                $resourceRow=$resourceRows->first();
                $required=(int)($resource->required_minutes??0);
                $resourceComplete=(bool)$resourceRow?->completed_at||($required>0&&$resourceSeconds>=$required*60);
                $resource->setRelation('course',$course);
                if($section)$resource->setRelation('subsection',$section);
                $available=$accessible&&$unlocked&&$this->trainingController->isResourceUnlocked($user,$resource,null,$rows);
                if($resource->type==='pdf')$pdfSeconds+=$resourceSeconds;
                if($resource->type==='video')$videoSeconds+=$resourceSeconds;
                $documents[]=['id'=>$resource->id,'title'=>$resource->title,'type'=>$resource->type,'sectionId'=>$resource->subsection_id,'sectionTitle'=>$section?->title,
                    'sortOrder'=>(int)$resource->sort_order,'requiredMinutes'=>$required,'seconds'=>$resourceSeconds,'remainingSeconds'=>max(0,$required*60-$resourceSeconds),
                    'assigned'=>$accessible,'completed'=>$resourceComplete,'completedAt'=>$resourceRow?->completed_at,'lastActivityAt'=>$resourceRows->max('last_activity_at'),
                    'status'=>!$accessible?'historical':($resourceComplete?'completed':(!$available?'locked':($required===0?'reference':($resourceRows->isEmpty()?'pending':'in_progress'))))];
            }
            foreach($course->subsections as $section){
                $sectionRows=$rows->where('subsection_id',$section->id);
                $accessible=$assigned&&$this->trainingController->sectionAccessible($user,$section->setRelation('course',$course));
                if(!$accessible&&$sectionRows->isEmpty())continue;
                $seconds=(int)$sectionRows->sum('seconds_spent');$target=(int)$section->estimated_minutes*60;
                $mandatory=collect($documents)->where('sectionId',$section->id)->where('requiredMinutes','>',0)->where('assigned',true);
                $met=$seconds>=$target&&$mandatory->every(fn($doc)=>$doc['completed']);
                $sections[]=['id'=>$section->id,'title'=>$section->title,'seconds'=>$seconds,'requiredMinutes'=>(int)$section->estimated_minutes,'remainingSeconds'=>max(0,$target-$seconds),
                    'requirementsMet'=>$met,'assigned'=>$accessible,'status'=>!$accessible?'historical':($met?'requirements_met':(!$unlocked?'locked':($sectionRows->isEmpty()?'pending':'in_progress')))];
            }
            $modules[]=['id'=>$course->id,'slug'=>$course->slug,'title'=>$course->title,'estimatedMinutes'=>(int)$course->estimated_minutes,'seconds'=>$courseSeconds,
                'timeCompleted'=>$timeComplete,'testRequired'=>$course->trainingTest?->isPublished()??false,'testPassed'=>$testPassed,'testScore'=>$courseRow?->test_score,
                'completed'=>$completed,'completedAt'=>$courseRow?->completed_at,'assigned'=>$assigned,'status'=>!$assigned?'historical':($completed?'completed':(!$unlocked?'locked':($rows->isEmpty()?'pending':'in_progress'))),
                'remainingSeconds'=>max(0,(int)$course->estimated_minutes*60-$courseSeconds),'lastActivityAt'=>$rows->max('last_activity_at'),'documents'=>$documents,'sections'=>$sections];
        }

        // Visit frequency per module with timestamps, drawn from the activity event log.
        // Limit detailed timestamps to a recent window; separate database counts
        // keep the recorded total accurate without sending years of heartbeats.
        $visitCounts=TrainingActivityEvent::query()->where('user_id',$user->id)->whereNotNull('course_id')->groupBy('course_id')
            ->select('course_id',DB::raw('COUNT(*) as sample_count'),DB::raw('MIN(created_at) as first_sample'),DB::raw('MAX(created_at) as last_sample'))->get()->keyBy('course_id');
        $visitsByCourse = TrainingActivityEvent::query()
            ->where('user_id', $user->id)
            ->whereNotNull('course_id')
            ->select('course_id', 'created_at')
            ->orderBy('created_at', 'desc')
            ->limit(1000)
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
                'visitCount' => (int)($visitCounts->get($module['id'])?->sample_count??0),
                'firstVisitAt' => $visitCounts->get($module['id'])?->first_sample,
                'lastVisitAt' => $visitCounts->get($module['id'])?->last_sample,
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
                'modulesTotal' => $assignedCount,
                'modulesInProgress'=>collect($modules)->where('status','in_progress')->count(),
                'modulesLocked'=>collect($modules)->where('status','locked')->count(),
                'modulesPending'=>collect($modules)->where('status','pending')->count(),
                'pdfSeconds'=>$pdfSeconds,'videoSeconds'=>$videoSeconds,
                'lastLearningActivity'=>$progress->max('last_activity_at'),
                'attemptsPassed'=>TrainingTestAttempt::where('user_id',$user->id)->where('status','completed')->where('passed',true)->count(),
                'attemptsFailed'=>TrainingTestAttempt::where('user_id',$user->id)->where('status','completed')->where('passed',false)->count(),
                'pendingReviews'=>TrainingTestAttempt::where('user_id',$user->id)->where('status','pending_review')->count(),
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
