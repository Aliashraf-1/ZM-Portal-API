<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminTrainingController;
use App\Http\Controllers\Api\AdminTrainingModuleController;
use App\Http\Controllers\Api\TrainingAssessmentController;
use App\Http\Controllers\Api\TrainingResourceAccessController;
use App\Http\Controllers\Api\ApplicationController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ProgressController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\TrainingController;
use Illuminate\Support\Facades\Route;

Route::get('/health', function (\App\Services\PortalHealthCheck $health): \Illuminate\Http\JsonResponse {
    $report = $health->inspect();
    // Public health output intentionally omits table names, paths and configuration.
    return response()->json([
        'status' => $report['ready'] ? 'ok' : 'unavailable',
        'release' => $report['release'],
    ], $report['ready'] ? 200 : 503)->header('Cache-Control', 'no-store');
})->middleware('throttle:30,1');

Route::prefix('auth')->group(function (): void {
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:8,1');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/select-role', [AuthController::class, 'selectRole']);
        Route::post('/logout', [AuthController::class, 'logout']);
    });
});

Route::get('/training/media/{resourceId}/{tokenId}', [TrainingResourceAccessController::class, 'videoStream'])
    ->whereNumber('resourceId')->whereNumber('tokenId')->middleware('signed:relative')->name('training.video.stream');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/notifications', [\App\Http\Controllers\Api\PortalNotificationController::class,'index'])->middleware('throttle:60,1');
    Route::post('/notifications/read-all', [\App\Http\Controllers\Api\PortalNotificationController::class,'readAll']);
    Route::post('/notifications/{id}/read', [\App\Http\Controllers\Api\PortalNotificationController::class,'read'])->whereNumber('id');
    Route::get('/notifications/preferences', [\App\Http\Controllers\Api\PortalNotificationController::class,'preferences']);
    Route::put('/notifications/preferences', [\App\Http\Controllers\Api\PortalNotificationController::class,'savePreference']);
    Route::get('/training/resources/{resourceId}/playback', [TrainingResourceAccessController::class, 'playback'])->whereNumber('resourceId');
    Route::get('/training/resources/{resourceId}/content', [TrainingResourceAccessController::class, 'content'])
        ->whereNumber('resourceId')->name('training.resources.content');
    Route::get('/training/courses', [TrainingController::class, 'index']);
    Route::get('/training/courses/{slug}', [TrainingController::class, 'show']);
    Route::get('/training/courses/{slug}/test', [TrainingAssessmentController::class, 'show']);
    Route::post('/training/courses/{slug}/test/submit', [TrainingAssessmentController::class, 'submit']);
    Route::get('/training/tests/{testId}', [TrainingAssessmentController::class, 'showById'])->whereNumber('testId');
    Route::get('/training/assessment-history', [TrainingAssessmentController::class, 'history']);
    Route::get('/training/assessment-history/{attemptId}', [TrainingAssessmentController::class, 'attemptReview'])->whereNumber('attemptId');
    Route::get('/training/tests/{testId}/submissions/{submissionId}', [TrainingAssessmentController::class, 'submissionReceipt'])->whereNumber('testId');
    Route::get('/training/tests/{testId}/locked-answers', [TrainingAssessmentController::class, 'lockedAnswers'])->whereNumber('testId');
    Route::post('/training/tests/{testId}/start', [TrainingAssessmentController::class, 'startAttempt'])->whereNumber('testId');
    Route::post('/training/tests/{testId}/submit', [TrainingAssessmentController::class, 'submitById'])->whereNumber('testId');
    Route::get('/training/history', [TrainingController::class, 'history']);
    Route::get('/training/progress', [ProgressController::class, 'index']);
    Route::post('/training/resources/{resourceId}/position', [ProgressController::class, 'videoPosition'])->whereNumber('resourceId')->middleware('throttle:120,1');
    Route::post('/training/progress/heartbeat', [ProgressController::class, 'heartbeat'])->middleware('throttle:120,1');

    Route::post('/applications', [ApplicationController::class, 'store']);
    Route::get('/applications/{application}/quiz', [ApplicationController::class, 'quiz']);
    Route::post('/applications/{application}/quiz/submit', [ApplicationController::class, 'submitTest']);

    Route::prefix('admin')->middleware('admin')->group(function (): void {
        Route::get('/users/{userId}/activity', [\App\Http\Controllers\Api\PortalNotificationController::class,'activity'])->whereNumber('userId');
        Route::get('/users/{userId}/notification-mute', [\App\Http\Controllers\Api\PortalNotificationController::class,'muteState'])->whereNumber('userId');
        Route::put('/users/{userId}/notification-mute', [\App\Http\Controllers\Api\PortalNotificationController::class,'mute'])->whereNumber('userId');
        Route::post('/notifications/preview', [\App\Http\Controllers\Api\PortalNotificationController::class,'preview'])->middleware('throttle:20,1');
        Route::post('/notifications/send', [\App\Http\Controllers\Api\PortalNotificationController::class,'send'])->middleware('throttle:10,1');
        Route::get('/notifications/sent', [\App\Http\Controllers\Api\PortalNotificationController::class,'sent']);
        Route::get('/dashboard', [AdminController::class, 'dashboard']);
        Route::get('/users', [AdminController::class, 'users']);
        Route::get('/users/{userId}', [AdminController::class, 'userDetail'])->whereNumber('userId');
        Route::delete('/users/{userId}', [AdminController::class, 'destroyUser'])->whereNumber('userId');
        Route::post('/users/{userId}/roles', [RoleController::class, 'syncUserRoles'])->whereNumber('userId');
        Route::get('/applications', [AdminController::class, 'applications']);

        // Role management (#3/#4).
        Route::get('/roles', [RoleController::class, 'index']);
        Route::post('/roles', [RoleController::class, 'store']);
        Route::put('/roles/{id}', [RoleController::class, 'update'])->whereNumber('id');
        Route::delete('/roles/{id}', [RoleController::class, 'destroy'])->whereNumber('id');
        Route::post('/roles/{id}/sections', [RoleController::class, 'syncSections'])->whereNumber('id');
        // New editable training modules. Existing /courses and applicant-quiz routes remain as
        // compatibility endpoints for already deployed clients.
        Route::get('/training-modules', [AdminTrainingModuleController::class, 'index']);
        Route::post('/training-modules', [AdminTrainingModuleController::class, 'store']);
        Route::post('/training-modules/reorder', [AdminTrainingModuleController::class, 'reorder']);
        Route::get('/training-modules/{moduleId}', [AdminTrainingModuleController::class, 'show'])->whereNumber('moduleId');
        Route::put('/training-modules/{moduleId}', [AdminTrainingModuleController::class, 'update'])->whereNumber('moduleId');
        Route::delete('/training-modules/{moduleId}', [AdminTrainingModuleController::class, 'destroy'])->whereNumber('moduleId');

        Route::get('/training-modules/{moduleId}/sections', [AdminTrainingModuleController::class, 'sections'])->whereNumber('moduleId');
        Route::post('/training-modules/{moduleId}/sections', [AdminTrainingModuleController::class, 'storeSection'])->whereNumber('moduleId');
        Route::post('/training-modules/{moduleId}/sections/reorder', [AdminTrainingModuleController::class, 'reorderSections'])->whereNumber('moduleId');
        Route::put('/training-sections/{id}', [AdminTrainingModuleController::class, 'updateSection'])->whereNumber('id');
        Route::delete('/training-sections/{id}', [AdminTrainingModuleController::class, 'destroySection'])->whereNumber('id');

        Route::get('/training-modules/{moduleId}/resources', [AdminTrainingModuleController::class, 'resources'])->whereNumber('moduleId');
        Route::post('/training-modules/{moduleId}/resources', [AdminTrainingModuleController::class, 'storeResource'])->whereNumber('moduleId');
        Route::post('/training-modules/{moduleId}/resources/reorder', [AdminTrainingModuleController::class, 'reorderResources'])->whereNumber('moduleId');
        Route::post('/training-modules/{moduleId}/resources/upload', [AdminTrainingModuleController::class, 'uploadResource'])->middleware(\App\Http\Middleware\UploadDiagnostics::class)->whereNumber('moduleId');
        Route::put('/training-resources/{id}', [AdminTrainingModuleController::class, 'updateResource'])->whereNumber('id');
        Route::delete('/training-resources/{id}', [AdminTrainingModuleController::class, 'destroyResource'])->whereNumber('id');

        Route::get('/training-modules/{moduleId}/uploads/{uploadId}', [AdminTrainingModuleController::class, 'uploadReceipt'])->middleware(\App\Http\Middleware\UploadDiagnostics::class)->whereNumber('moduleId');
        Route::get('/uploads/{uploadId}/chunks/{chunkIndex}', [AdminTrainingModuleController::class, 'checkUploadChunk'])->whereNumber('chunkIndex')->middleware(\App\Http\Middleware\UploadDiagnostics::class);
        Route::post('/uploads/chunk', [AdminTrainingModuleController::class, 'uploadChunk'])->middleware(\App\Http\Middleware\UploadDiagnostics::class);
        Route::post('/uploads/complete', [AdminTrainingModuleController::class, 'completeUpload'])->middleware(\App\Http\Middleware\UploadDiagnostics::class);

        Route::get('/training-tests/{testId}/translations/{language}', [\App\Http\Controllers\Api\AssessmentTranslationController::class,'show'])->whereNumber('testId')->whereIn('language',['en','ur']);
        Route::post('/training-tests/{testId}/translations/{language}/step', [\App\Http\Controllers\Api\AssessmentTranslationController::class,'step'])->whereNumber('testId')->whereIn('language',['en','ur'])->middleware('throttle:30,1');
        Route::put('/training-tests/{testId}/translations/{language}', [\App\Http\Controllers\Api\AssessmentTranslationController::class,'save'])->whereNumber('testId')->whereIn('language',['en','ur']);
        Route::post('/training-tests/{testId}/translations/{language}/approve', [\App\Http\Controllers\Api\AssessmentTranslationController::class,'approve'])->whereNumber('testId')->whereIn('language',['en','ur']);
        Route::get('/training-tests/{testId}/results', [\App\Http\Controllers\Api\AiAssessmentReviewController::class, 'results'])->whereNumber('testId');
        Route::get('/training-tests/{testId}/pending-reviews', [\App\Http\Controllers\Api\AiAssessmentReviewController::class, 'index'])->whereNumber('testId');
        Route::post('/assessment-reviews/{attemptId}/suggest', [\App\Http\Controllers\Api\AiAssessmentReviewController::class, 'suggest'])->whereNumber('attemptId')->middleware('throttle:10,1');
        Route::post('/assessment-reviews/{attemptId}/finalize', [\App\Http\Controllers\Api\AiAssessmentReviewController::class, 'finalize'])->whereNumber('attemptId');
        Route::get('/training-resources/{resourceId}/video-analysis', [\App\Http\Controllers\Api\VideoAnalysisController::class, 'show'])->whereNumber('resourceId');
        Route::post('/training-resources/{resourceId}/video-analysis', [\App\Http\Controllers\Api\VideoAnalysisController::class, 'start'])->whereNumber('resourceId')->middleware('throttle:10,1');
        Route::post('/training-resources/{resourceId}/video-analysis/step', [\App\Http\Controllers\Api\VideoAnalysisController::class, 'step'])->whereNumber('resourceId')->middleware('throttle:30,1');
        Route::post('/ai-assessments/probe', [\App\Http\Controllers\Api\AiAssessmentController::class, 'probe'])->middleware('throttle:3,1');
        Route::get('/ai-assessments/configuration', [\App\Http\Controllers\Api\AiAssessmentController::class, 'configuration']);
        Route::get('/training-modules/{moduleId}/ai-jobs', [\App\Http\Controllers\Api\AiAssessmentController::class, 'index'])->whereNumber('moduleId');
        Route::post('/training-modules/{moduleId}/ai-jobs', [\App\Http\Controllers\Api\AiAssessmentController::class, 'start'])->whereNumber('moduleId')->middleware('throttle:10,1');
        Route::get('/ai-jobs/{id}', [\App\Http\Controllers\Api\AiAssessmentController::class, 'show']);
        Route::post('/ai-jobs/{id}/step', [\App\Http\Controllers\Api\AiAssessmentController::class, 'step'])->middleware('throttle:30,1');
        Route::post('/ai-jobs/{id}/extend', [\App\Http\Controllers\Api\AiAssessmentController::class, 'extend'])->middleware('throttle:10,1');
        Route::post('/ai-jobs/{id}/regenerate', [\App\Http\Controllers\Api\AiAssessmentController::class, 'regenerate'])->middleware('throttle:10,1');
        Route::post('/ai-jobs/{id}/cancel', [\App\Http\Controllers\Api\AiAssessmentController::class, 'cancel']);
        Route::get('/training-modules/{moduleId}/test', [AdminTrainingModuleController::class, 'getTest'])->whereNumber('moduleId');
        Route::post('/training-modules/{moduleId}/test', [AdminTrainingModuleController::class, 'createTest'])->whereNumber('moduleId');
        Route::post('/training-modules/{moduleId}/test/generate', [AdminTrainingModuleController::class, 'generateTest'])->whereNumber('moduleId');
        Route::post('/training-modules/{moduleId}/test/import-pdf', [AdminTrainingModuleController::class, 'importPdfQuestions'])->whereNumber('moduleId');
        Route::put('/training-modules/{moduleId}/test', [AdminTrainingModuleController::class, 'updateTest'])->whereNumber('moduleId');
        Route::delete('/training-modules/{moduleId}/test', [AdminTrainingModuleController::class, 'deleteTest'])->whereNumber('moduleId');
        Route::put('/training-tests/{testId}', [AdminTrainingModuleController::class, 'updateTestById'])->whereNumber('testId');
        Route::delete('/training-tests/{testId}', [AdminTrainingModuleController::class, 'deleteTestById'])->whereNumber('testId');
        Route::post('/training-modules/{moduleId}/test/questions', [AdminTrainingModuleController::class, 'addQuestion'])->whereNumber('moduleId');
        Route::post('/training-tests/{testId}/questions/reorder', [AdminTrainingModuleController::class, 'reorderQuestions'])->whereNumber('testId');
        Route::put('/training-questions/{id}', [AdminTrainingModuleController::class, 'updateQuestion'])->whereNumber('id');
        Route::delete('/training-questions/{id}', [AdminTrainingModuleController::class, 'deleteQuestion'])->whereNumber('id');

        Route::get('/courses', [AdminTrainingController::class, 'index']);
        Route::get('/courses/{slug}', [AdminTrainingController::class, 'show']);
        Route::put('/courses/{slug}', [AdminTrainingController::class, 'update']);
        Route::post('/courses/{slug}/resources', [AdminTrainingController::class, 'uploadResource']);
        Route::put('/courses/{slug}/resources/order', [AdminTrainingController::class, 'reorderResources']);
        Route::delete('/resources/{resource}', [AdminTrainingController::class, 'destroyResource']);
        Route::get('/courses/{slug}/quiz', [AdminTrainingController::class, 'quiz']);
        Route::post('/courses/{slug}/quiz/generate', [AdminTrainingController::class, 'generateQuiz']);
        Route::put('/courses/{slug}/quiz', [AdminTrainingController::class, 'saveQuiz']);
    });
});
