<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingActivityEvent;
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

    public function show(Request $request, string $slug): JsonResponse
    {
        $course = TrainingCourse::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->with('publishedTrainingTest')
            ->firstOrFail();
        if (!$this->trainingController->isUnlocked($request->user(), $course)) {
            return response()->json(['message' => 'This training is locked.'], 403);
        }
        $test = $course->publishedTrainingTest;
        $inProgress = $request->user()->role === 'admin' ? null : TrainingTestAttempt::query()
            ->where('user_id', $request->user()->id)
            ->where('course_id', $course->id)
            ->where('status', 'in_progress')
            ->latest('id')
            ->first();
        if (!$test && !$inProgress) return response()->json(['message' => 'This module does not have a published test.'], 404);

        $snapshot = $inProgress?->question_snapshot ?? $test->publishedSnapshot();
        $snapshot['id'] = $inProgress?->training_test_id ?? $test?->id;
        $attemptsUsed = $request->user()->role === 'admin' ? 0 : TrainingTestAttempt::query()
            ->where('user_id', $request->user()->id)
            ->where('course_id', $course->id)
            ->count();

        return response()->json([
            'test' => $this->learnerTest($snapshot, $attemptsUsed, $inProgress !== null),
        ]);
    }

    public function start(Request $request, string $slug): JsonResponse
    {
        $course = TrainingCourse::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->with('publishedTrainingTest')
            ->firstOrFail();
        if (!$this->trainingController->isUnlocked($request->user(), $course)) {
            return response()->json(['message' => 'This training is locked.'], 403);
        }
        $test = $course->publishedTrainingTest;
        /** @var User $user */
        $user = $request->user();
        $existing = $user->role === 'admin' ? null : TrainingTestAttempt::query()
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->where('status', 'in_progress')
            ->latest('id')
            ->first();
        if (!$test && !$existing) return response()->json(['message' => 'This module does not have a published test.'], 404);

        $snapshot = $existing?->question_snapshot ?? $test->publishedSnapshot();
        $snapshot['id'] = $existing?->training_test_id ?? $test?->id;
        if (empty($snapshot['questions'])) return response()->json(['message' => 'This test has no questions yet. Contact an administrator.'], 409);

        if ($user->role === 'admin') {
            return response()->json([
                'attemptId' => null,
                'attemptNumber' => null,
                'test' => $this->learnerTest($snapshot, 0),
            ]);
        }

        if ($existing) {
            return response()->json([
                'attemptId' => $existing->id,
                'attemptNumber' => (int) $existing->attempt_number,
                'test' => $this->learnerTest($existing->question_snapshot, (int) $existing->attempt_number, true),
            ]);
        }

        $attempt = DB::transaction(function () use ($user, $course, $test, $snapshot): TrainingTestAttempt|JsonResponse {
            $lockedTest = TrainingTest::query()->whereKey($test->id)->lockForUpdate()->firstOrFail();
            $existing = TrainingTestAttempt::query()
                ->where('user_id', $user->id)
                ->where('training_test_id', $lockedTest->id)
                ->where('status', 'in_progress')
                ->latest('id')
                ->first();
            if ($existing) return $existing;

            $used = TrainingTestAttempt::query()
                ->where('user_id', $user->id)
                ->where('training_test_id', $lockedTest->id)
                ->count();
            $maxAttempts = isset($snapshot['max_attempts']) ? (int) $snapshot['max_attempts'] : null;
            if ($maxAttempts !== null && $used >= $maxAttempts) {
                return response()->json(['message' => 'You have used all attempts allowed for this test.'], 409);
            }

            $created = TrainingTestAttempt::create([
                'user_id' => $user->id,
                'training_test_id' => $lockedTest->id,
                'course_id' => $course->id,
                'test_title' => (string) ($snapshot['title'] ?? $lockedTest->title),
                'attempt_number' => $used + 1,
                'status' => 'in_progress',
                'question_snapshot' => $snapshot,
                'started_at' => now(),
            ]);
            TrainingActivityEvent::create([
                'user_id' => $user->id,
                'course_id' => $course->id,
                'event_type' => 'test_started',
                'seconds_credited' => 0,
            ]);

            return $created;
        });

        if ($attempt instanceof JsonResponse) return $attempt;
        return response()->json([
            'attemptId' => $attempt->id,
            'attemptNumber' => (int) $attempt->attempt_number,
            'test' => $this->learnerTest($attempt->question_snapshot, (int) $attempt->attempt_number, true),
        ]);
    }

    public function submit(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate([
            'attempt_id' => ['sometimes', 'nullable', 'integer'],
            'answers' => ['required', 'array', 'min:1'],
        ]);
        $course = TrainingCourse::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->with('publishedTrainingTest')
            ->firstOrFail();
        if (!$this->trainingController->isUnlocked($request->user(), $course)) {
            return response()->json(['message' => 'This training is locked.'], 403);
        }
        $test = $course->publishedTrainingTest;

        /** @var User $user */
        $user = $request->user();
        $attempt = null;
        if ($user->role !== 'admin' && !empty($data['attempt_id'])) {
            $attempt = TrainingTestAttempt::query()
                ->where('user_id', $user->id)
                ->where('course_id', $course->id)
                ->whereKey($data['attempt_id'])
                ->where('status', 'in_progress')
                ->first();
            if (!$attempt) return response()->json(['message' => 'This test attempt is unavailable or belongs to another account.'], 404);
        }
        if (!$test && !$attempt) return response()->json(['message' => 'This module does not have a published test.'], 404);

        $snapshot = $attempt?->question_snapshot ?? $test->publishedSnapshot();
        $questions = $snapshot['questions'] ?? [];
        if (!$questions) return response()->json(['message' => 'This test has no questions yet. Contact an administrator.'], 409);

        $expectedIds = array_map(static fn (array $question): string => (string) ($question['id'] ?? ''), $questions);
        $providedIds = array_map('strval', array_keys($data['answers']));
        $missingIds = array_diff($expectedIds, $providedIds);
        $unexpectedIds = array_diff($providedIds, $expectedIds);
        if ($missingIds || $unexpectedIds) {
            throw ValidationException::withMessages(['answers' => ['Submit exactly one answer for every question in this test.']]);
        }

        $totalPoints = 0;
        $earnedPoints = 0;
        $results = [];
        $answers = [];
        foreach ($questions as $question) {
            $questionId = (string) ($question['id'] ?? '');
            $answer = $data['answers'][$questionId] ?? $data['answers'][(int) $questionId] ?? null;
            $submitted = is_scalar($answer) ? trim((string) $answer) : '';
            if ($submitted === '') throw ValidationException::withMessages(['answers' => ['Answer every question before submitting the test.']]);

            $correctAnswer = trim((string) ($question['correct_answer'] ?? ''));
            $questionType = (string) ($question['question_type'] ?? 'multiple_choice');
            $isCorrect = $questionType === 'short_answer'
                ? $this->normalizeShortAnswer($submitted) === $this->normalizeShortAnswer($correctAnswer)
                : mb_strtolower($submitted) === mb_strtolower($correctAnswer);
            $points = max(1, (int) ($question['points'] ?? 1));
            $totalPoints += $points;
            if ($isCorrect) $earnedPoints += $points;
            $answerRecord = [
                'id' => $question['id'] ?? null,
                'question' => (string) ($question['question'] ?? ''),
                'questionType' => $questionType,
                'answer' => $submitted,
                'isCorrect' => $isCorrect,
                'points' => $points,
                'earnedPoints' => $isCorrect ? $points : 0,
                'correctAnswer' => $correctAnswer,
            ];
            $results[] = $answerRecord;
            $answers[$questionId] = $submitted;
        }

        $score = $totalPoints > 0 ? (int) round(($earnedPoints / $totalPoints) * 100) : 0;
        $passPercentage = (int) ($snapshot['pass_percentage'] ?? $test?->pass_percentage ?? 70);
        $passed = $score >= $passPercentage;
        $showAnswers = (bool) ($snapshot['show_answers_after_submit'] ?? true);
        $learnerResults = array_map(static function (array $item) use ($showAnswers): array {
            if (!$showAnswers) unset($item['correctAnswer']);
            elseif (!$item['isCorrect']) $item['correctAnswer'] = $item['correctAnswer'];
            else unset($item['correctAnswer']);
            return $item;
        }, $results);

        if ($user->role !== 'admin') {
            if (!$attempt) {
                // Compatibility for deployed clients that submit answers without calling /start.
                // Timeless tests still count every submission and respect the configured limit.
                $attempt = DB::transaction(function () use ($user, $course, $test, $snapshot): TrainingTestAttempt|JsonResponse {
                    $lockedTest = TrainingTest::query()->whereKey($test->id)->lockForUpdate()->firstOrFail();
                    $used = TrainingTestAttempt::query()
                        ->where('user_id', $user->id)
                        ->where('training_test_id', $lockedTest->id)
                        ->count();
                    $maxAttempts = isset($snapshot['max_attempts']) ? (int) $snapshot['max_attempts'] : null;
                    if ($maxAttempts !== null && $used >= $maxAttempts) {
                        return response()->json(['message' => 'You have used all attempts allowed for this test.'], 409);
                    }
                    $created = TrainingTestAttempt::create([
                        'user_id' => $user->id,
                        'training_test_id' => $lockedTest->id,
                        'course_id' => $course->id,
                        'test_title' => (string) ($snapshot['title'] ?? $lockedTest->title),
                        'attempt_number' => $used + 1,
                        'status' => 'in_progress',
                        'question_snapshot' => $snapshot,
                        'started_at' => now(),
                    ]);
                    TrainingActivityEvent::create([
                        'user_id' => $user->id,
                        'course_id' => $course->id,
                        'event_type' => 'test_started',
                        'seconds_credited' => 0,
                    ]);
                    return $created;
                });
                if ($attempt instanceof JsonResponse) return $attempt;
            }

            DB::transaction(function () use ($attempt, $user, $course, $test, $snapshot, $score, $passed, $earnedPoints, $totalPoints, $answers, $results): void {
                $lockedAttempt = TrainingTestAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
                if ($lockedAttempt->status !== 'in_progress') abort(409, 'This test attempt has already been submitted.');
                $lockedAttempt->forceFill([
                    'status' => 'submitted',
                    'score' => $score,
                    'points_earned' => $earnedPoints,
                    'points_total' => $totalPoints,
                    'passed' => $passed,
                    'answers' => $answers,
                    'result_snapshot' => $results,
                    'submitted_at' => now(),
                ])->save();

                $progress = TrainingProgress::query()->firstOrCreate(
                    ['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => 'course'],
                    ['subsection_id' => null, 'resource_id' => null, 'seconds_spent' => 0, 'test_passed' => false],
                );
                $progress->test_score = $score;
                if ($passed) $progress->test_passed = true;
                $progress->save();

                TrainingActivityEvent::create([
                    'user_id' => $user->id,
                    'course_id' => $course->id,
                    'event_type' => 'test_submitted',
                    'seconds_credited' => 0,
                ]);
            });
        }

        $courseSeconds = $this->trainingController->courseSeconds($user, $course);
        $testPassed = $user->role === 'admin'
            ? false
            : (bool) TrainingProgress::query()
                ->where('user_id', $user->id)->where('course_id', $course->id)->where('scope_key', 'course')->value('test_passed');
        $courseCompleted = $user->role === 'admin'
            ? true
            : $this->trainingController->isCompletedForUser($user, $course);
        if ($user->role !== 'admin') {
            $progress = TrainingProgress::query()->firstOrCreate(
                ['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => 'course'],
                ['subsection_id' => null, 'resource_id' => null, 'seconds_spent' => 0],
            );
            $progress->forceFill(['completed_at' => $courseCompleted ? ($progress->completed_at ?: now()) : null])->save();
        }

        return response()->json([
            'result' => [
                'score' => $score,
                'earnedPoints' => $earnedPoints,
                'totalPoints' => $totalPoints,
                'passPercentage' => $passPercentage,
                'passed' => $passed,
                'attemptNumber' => $attempt?->attempt_number,
                'attemptsUsed' => $user->role === 'admin' ? 0 : TrainingTestAttempt::query()->where('user_id', $user->id)->where('course_id', $course->id)->count(),
                'maxAttempts' => isset($snapshot['max_attempts']) ? (int) $snapshot['max_attempts'] : null,
                'attemptsRemaining' => $user->role === 'admin' || !isset($snapshot['max_attempts']) ? null : max(0, (int) $snapshot['max_attempts'] - TrainingTestAttempt::query()->where('user_id', $user->id)->where('course_id', $course->id)->count()),
                'testPassed' => $testPassed,
                'timeCompleted' => $courseSeconds >= (int) $course->estimated_minutes * 60,
                'courseCompleted' => $courseCompleted,
                'questions' => $learnerResults,
            ],
        ]);
    }

    private function learnerTest(array $snapshot, int $attemptsUsed, bool $hasInProgressAttempt = false): array
    {
        $maxAttempts = isset($snapshot['max_attempts']) ? (int) $snapshot['max_attempts'] : null;
        return [
            'id' => $snapshot['id'] ?? null,
            'title' => $snapshot['title'] ?? 'Training test',
            'description' => $snapshot['description'] ?? null,
            'passPercentage' => (int) ($snapshot['pass_percentage'] ?? 70),
            'maxAttempts' => $maxAttempts,
            'attemptsUsed' => $attemptsUsed,
            'attemptsRemaining' => $maxAttempts === null ? null : max(0, $maxAttempts - $attemptsUsed),
            'hasInProgressAttempt' => $hasInProgressAttempt,
            'questions' => collect($snapshot['questions'] ?? [])->map(static fn (array $question): array => [
                'id' => (int) ($question['id'] ?? 0),
                'question' => (string) ($question['question'] ?? ''),
                'questionType' => (string) ($question['question_type'] ?? 'multiple_choice'),
                'options' => $question['options'] ?? null,
                'points' => (int) ($question['points'] ?? 1),
                'sortOrder' => (int) ($question['sort_order'] ?? 0),
            ])->values(),
        ];
    }

    private function normalizeShortAnswer(string $value): string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);
        return mb_strtolower($normalized);
    }
}
