<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingTest;
use App\Models\TrainingTestAttempt;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TrainingAssessmentController extends Controller
{
    public function __construct(private readonly TrainingController $trainingController)
    {
    }

    /**
     * Module-level test for a course (backward compatible with the deployed client).
     */
    public function show(Request $request, string $slug): JsonResponse
    {
        $course = TrainingCourse::query()->where('slug', $slug)->where('is_active', true)->with('trainingTest.questions')->firstOrFail();
        if (!$this->trainingController->isUnlocked($request->user(), $course)) {
            return response()->json(['message' => 'This training is locked.'], 403);
        }
        if (!$course->trainingTest) return response()->json(['message' => 'This module does not have a test.'], 404);
        return response()->json(['test' => $this->learnerTest($course->trainingTest)]);
    }

    /**
     * A single test by ID (used for resource-placed and final tests).
     */
    public function showById(Request $request, int $testId): JsonResponse
    {
        $test = TrainingTest::query()->with('questions')->findOrFail($testId);
        if (!$this->canAccessTest($request->user(), $test)) {
            return response()->json(['message' => 'This test is not available yet.'], 403);
        }
        return response()->json(['test' => $this->learnerTest($test)]);
    }

    public function submit(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate(['answers' => ['required', 'array', 'min:1']]);
        $course = TrainingCourse::query()->where('slug', $slug)->where('is_active', true)->with('trainingTest.questions')->firstOrFail();
        if (!$this->trainingController->isUnlocked($request->user(), $course)) {
            return response()->json(['message' => 'This training is locked.'], 403);
        }
        $test = $course->trainingTest;
        if (!$test) return response()->json(['message' => 'This module does not have a test.'], 404);
        return $this->gradeTest($request->user(), $test, $data['answers']);
    }

    /**
     * Submit any test by ID (resource-placed or final capstone).
     */
    public function submitById(Request $request, int $testId): JsonResponse
    {
        $data = $request->validate(['answers' => ['required', 'array', 'min:1']]);
        $test = TrainingTest::query()->with('questions')->findOrFail($testId);
        if (!$this->canAccessTest($request->user(), $test)) {
            return response()->json(['message' => 'This test is not available yet.'], 403);
        }
        return $this->gradeTest($request->user(), $test, $data['answers']);
    }

    /**
     * Access rules for non-module tests:
     *  - resource-placed: the learner must have the parent course unlocked and the resource unlocked.
     *  - final: the learner must have completed every active module in the sequence.
     * Admins always pass.
     */
    private function canAccessTest(User $user, TrainingTest $test): bool
    {
        if ($user->role === 'admin') return true;
        $course = $test->course;
        if (!$course || !$course->is_active) return false;
        if (!$this->trainingController->isUnlocked($user, $course)) return false;

        if ($test->isResourcePlaced() && $test->resource_id) {
            // Per-section gating: the resource-placed test opens only once the previous
            // resource in the same group (section or module-level) has been completed.
            return $this->trainingController->isResourceUnlocked($user, $test->resource);
        }

        if ($test->isFinal()) {
            // All active modules must be completed in sequence.
            $courses = TrainingCourse::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
            foreach ($courses as $courseItem) {
                $seconds = $this->trainingController->courseSeconds($user, $courseItem);
                $testPassed = (bool) TrainingProgress::query()
                    ->where('user_id', $user->id)->where('course_id', $courseItem->id)
                    ->where('scope_key', 'course')->value('test_passed');
                if (!$this->trainingController->isCourseCompleted($courseItem, $seconds, $testPassed)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Grade a learner's submission and persist the attempt.
     *
     * The answer-lock rule (#5) is enforced HERE, on the server, so it cannot be
     * bypassed by a crafted request. When the test is configured for one-time
     * selection, any answer that was previously submitted in an earlier attempt
     * is frozen: a re-submission must carry the same value. This is what makes
     * the lock survive reloads and direct API calls, not just the frontend.
     */
    private function gradeTest(User $user, TrainingTest $test, array $answers): JsonResponse
    {
        if ($test->questions->isEmpty()) {
            return response()->json(['message' => 'This test has no questions yet. Contact an administrator.'], 409);
        }

        $questionIds = $test->questions->modelKeys();
        foreach ($questionIds as $id) {
            if (!array_key_exists((string) $id, $answers) && !array_key_exists($id, $answers)) {
                throw ValidationException::withMessages(['answers' => ['Answer every question before submitting the test.']]);
            }
        }

        // Enforce one-time selection: lock answers that were already submitted in
        // a previous attempt. We compare against the stored attempt, so the lock
        // holds even if the learner reloads the page or calls the API directly.
        $lockErrors = [];
        $lockedAnswers = [];
        if ($test->locksAnswers()) {
            $previous = TrainingTestAttempt::query()
                ->where('user_id', $user->id)
                ->where('training_test_id', $test->id)
                ->orderByDesc('attempt_number')
                ->first();
            if ($previous && is_array($previous->answers)) {
                foreach ($test->questions as $question) {
                    $qid = (string) $question->id;
                    $prevVal = $previous->answers[$qid] ?? null;
                    $newVal = $answers[$qid] ?? $answers[(int) $question->id] ?? null;
                    if ($prevVal !== null && is_scalar($prevVal) && $prevVal !== '') {
                        $lockedAnswers[$qid] = $prevVal;
                        if (is_scalar($newVal) && trim((string) $newVal) !== ''
                            && trim((string) $newVal) !== trim((string) $prevVal)) {
                            $lockErrors['answers.' . $qid] = [
                                'Answer to question ' . $qid . ' is locked. One-time selection cannot be changed.',
                            ];
                        }
                    }
                }
            }
        }
        if (!empty($lockErrors)) {
            throw ValidationException::withMessages($lockErrors);
        }
        // When locked, the effective submission must use the frozen answers.
        if (!empty($lockedAnswers)) {
            $answers = array_merge($answers, $lockedAnswers);
        }

        $totalPoints = (int) $test->questions->sum('points');
        $earnedPoints = 0;
        $results = [];
        foreach ($test->questions as $question) {
            $answer = $answers[(string) $question->id] ?? $answers[$question->id] ?? null;
            $submitted = is_scalar($answer) ? trim((string) $answer) : '';
            if ($submitted === '') {
                throw ValidationException::withMessages(['answers' => ['Answer every question before submitting the test.']]);
            }

            $correctAnswer = trim((string) $question->correct_answer);
            $isCorrect = $question->question_type === 'short_answer'
                ? $this->normalizeShortAnswer($submitted) === $this->normalizeShortAnswer($correctAnswer)
                : mb_strtolower($submitted) === mb_strtolower($correctAnswer);
            if ($isCorrect) $earnedPoints += (int) $question->points;
            $result = [
                'id' => $question->id,
                'question' => $question->question,
                'questionType' => $question->question_type,
                'answer' => $submitted,
                'isCorrect' => $isCorrect,
                'points' => (int) $question->points,
                'earnedPoints' => $isCorrect ? (int) $question->points : 0,
            ];
            if (!$isCorrect) $result['correctAnswer'] = $correctAnswer;
            $results[] = $result;
        }

        $score = $totalPoints > 0 ? (int) round(($earnedPoints / $totalPoints) * 100) : 0;
        $passed = $score >= (int) $test->pass_percentage;

        // Safe JSON encoding. json_encode with JSON_THROW_ON_ERROR throws
        // JsonException (→ 500) when the payload contains invalid UTF-8, which
        // is common with PDF-extracted question text. Sanitize instead of throwing.
        $questionSnapshot = $test->questions->map(fn ($q): array => [
            'id' => $q->id, 'question' => $q->question, 'question_type' => $q->question_type,
            'options' => $q->options, 'correct_answer' => $q->correct_answer, 'points' => (int) $q->points,
        ])->values()->all();
        $attemptPayload = [
            'user_id' => $user->id,
            'training_test_id' => $test->id,
            'course_id' => $test->course_id,
            'test_title' => $test->title,
            'attempt_number' => (int) TrainingTestAttempt::query()
                ->where('user_id', $user->id)
                ->where('training_test_id', $test->id)
                ->max('attempt_number') + 1,
            'status' => 'completed',
            'score' => $score,
            'points_earned' => $earnedPoints,
            'points_total' => $totalPoints,
            'passed' => $passed,
            // Model casts these to array; pass native arrays so the cast json_encodes
            // once. Never pass pre-encoded JSON strings (that double-encodes).
            'question_snapshot' => $questionSnapshot,
            'answers' => $answers,
            'result_snapshot' => ['score' => $score, 'passed' => $passed, 'questions' => $results],
            'started_at' => now(),
            'submitted_at' => now(),
        ];

        DB::transaction(function () use ($user, $test, $score, $passed, &$results, $attemptPayload): void {
            TrainingTestAttempt::create($attemptPayload);

            // Only the module-level test gates module completion. Resource/final tests are
            // assessments that are recorded but do not alter the completion flag.
            if ($test->placement_type === 'module') {
                $course = $test->course;
                $row = TrainingProgress::query()->firstOrCreate(
                    ['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => 'course'],
                    ['subsection_id' => null, 'seconds_spent' => 0, 'test_passed' => false],
                );
                $row->test_score = $score;
                if ($passed) $row->test_passed = true;
                $row->save();

                $courseSeconds = (int) TrainingProgress::query()
                    ->where('user_id', $user->id)->where('course_id', $course->id)->sum('seconds_spent');
                $courseCompleted = $courseSeconds >= (int) $course->estimated_minutes * 60 && (bool) $row->test_passed;
                $row->forceFill(['completed_at' => $courseCompleted ? ($row->completed_at ?: now()) : null])->save();
            }
        });

        $course = $test->course;
        $courseSeconds = $course ? (int) TrainingProgress::query()
            ->where('user_id', $user->id)->where('course_id', $course->id)->sum('seconds_spent') : 0;
        $courseCompleted = $course
            ? $courseSeconds >= (int) $course->estimated_minutes * 60
              && ($course->trainingTest === null
                  || (bool) TrainingProgress::query()
                      ->where('user_id', $user->id)->where('course_id', $course->id)
                      ->where('scope_key', 'course')->value('test_passed'))
            : false;

        return response()->json([
            'result' => [
                'score' => $score,
                'earnedPoints' => $earnedPoints,
                'totalPoints' => $totalPoints,
                'passPercentage' => (int) $test->pass_percentage,
                'passed' => $passed,
                'testId' => $test->id,
                'placementType' => $test->placement_type,
                'testPassed' => $test->placement_type === 'module'
                    ? (bool) TrainingProgress::query()
                        ->where('user_id', $user->id)->where('course_id', $test->course_id)
                        ->where('scope_key', 'course')->value('test_passed')
                    : $passed,
                'timeCompleted' => $course ? $courseSeconds >= (int) $course->estimated_minutes * 60 : false,
                'courseCompleted' => $courseCompleted,
                'questions' => $results,
            ],
        ]);
    }

    private function learnerTest(TrainingTest $test): array
    {
        return [
            'id' => $test->id,
            'courseId' => (int) $test->course_id,
            'placementType' => $test->placement_type,
            'resourceId' => $test->resource_id,
            'title' => $test->title,
            'description' => $test->description,
            'passPercentage' => (int) $test->pass_percentage,
            'questions' => $test->questions->map(fn ($question): array => [
                'id' => $question->id,
                'question' => $question->question,
                'questionType' => $question->question_type,
                'options' => $question->options,
                'points' => (int) $question->points,
                'sortOrder' => (int) $question->sort_order,
            ])->values(),
        ];
    }

    private function normalizeShortAnswer(string $value): string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);
        return mb_strtolower($normalized);
    }

    /**
     * Return the learner's locked answers for a test (#5).
     *
     * When the test is configured for one-time selection, a learner who has
     * already submitted an answer to a question cannot change it. The frontend
     * calls this on load so it can render those answers as permanently selected
     * (disabled) and survive a page refresh. The backend enforces the lock on
     * every submission; this endpoint only feeds the UI.
     */
    public function lockedAnswers(Request $request, int $testId): JsonResponse
    {
        $test = TrainingTest::query()->with('questions')->findOrFail($testId);
        if (!$this->canAccessTest($request->user(), $test)) {
            return response()->json(['message' => 'This test is not available yet.'], 403);
        }
        if (!$test->locksAnswers()) {
            return response()->json(['locked' => false, 'lockedAnswers' => []]);
        }
        $previous = TrainingTestAttempt::query()
            ->where('user_id', $request->user()->id)
            ->where('training_test_id', $test->id)
            ->orderByDesc('attempt_number')
            ->first();
        $locked = [];
        if ($previous && is_array($previous->answers)) {
            foreach ($test->questions as $question) {
                $qid = (string) $question->id;
                $val = $previous->answers[$qid] ?? null;
                if (is_scalar($val) && trim((string) $val) !== '') {
                    $locked[$qid] = (string) $val;
                }
            }
        }

        return response()->json(['locked' => !empty($locked), 'lockedAnswers' => $locked]);
    }
}
