<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingQuestion;
use App\Models\TrainingTest;
use App\Models\TrainingTestAttempt;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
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
        $test = $this->moduleTest($slug);
        $this->requireAccess($request->user(), $test);

        return $this->json(['test' => $this->learnerTest($request->user(), $test)]);
    }

    public function showById(Request $request, int $testId): JsonResponse
    {
        $test = TrainingTest::with('questions')->findOrFail($testId);
        $this->requireAccess($request->user(), $test);

        return $this->json(['test' => $this->learnerTest($request->user(), $test)]);
    }

    public function submit(Request $request, string $slug): JsonResponse
    {
        $test = $this->moduleTest($slug);
        $this->requireAccess($request->user(), $test);

        return $this->gradeTest($request->user(), $test, $this->validatedAnswers($request));
    }

    public function submitById(Request $request, int $testId): JsonResponse
    {
        $test = TrainingTest::with('questions')->findOrFail($testId);
        $this->requireAccess($request->user(), $test);

        return $this->gradeTest($request->user(), $test, $this->validatedAnswers($request));
    }

    private function moduleTest(string $slug): TrainingTest
    {
        $course = TrainingCourse::query()->where('slug', $slug)->where('is_active', true)
            ->with('trainingTest.questions')->firstOrFail();
        if (!$course->trainingTest) {
            throw new HttpResponseException($this->json(['message' => 'This module does not have a test.'], 404));
        }

        return $course->trainingTest;
    }

    private function requireAccess(User $user, TrainingTest $test): void
    {
        if (!$this->trainingController->canAccessTest($user, $test)) {
            throw new HttpResponseException($this->json(['message' => 'This test is not available yet for your account.'], 403));
        }
    }

    private function validatedAnswers(Request $request): array
    {
        $data = $request->validate([
            'answers' => ['required', 'array', 'min:1'],
            'answers.*' => ['required', 'string', 'max:4000'],
        ]);

        return $data['answers'];
    }

    /**
     * Keep numbering, answer locks and attempt limits in one transaction. Locking the user's
     * existing row also serializes the first attempt, when there is no attempt row to lock yet.
     * No past attempts, answers, questions or grades are changed here.
     */
    private function gradeTest(User $user, TrainingTest $test, array $answers): JsonResponse
    {
        $result = DB::transaction(function () use ($user, $test, $answers): array {
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $test = TrainingTest::query()->whereKey($test->id)->lockForUpdate()
                ->with(['questions', 'course'])->firstOrFail();
            $this->trainingController->resetAccessCache();
            $this->requireAccess($user, $test);
            if ($message = $test->configurationError()) {
                throw new HttpResponseException($this->json(['message' => $message], 409));
            }

            $attemptsUsed = $this->completedAttempts($user, $test)->count();
            if ($test->attemptLimit() !== null && $attemptsUsed >= $test->attemptLimit()) {
                throw new HttpResponseException($this->json(['message' => 'You have used all the attempts allowed for this test.'], 409));
            }
            $number = (int) TrainingTestAttempt::query()->where('user_id', $user->id)
                ->where('training_test_id', $test->id)->max('attempt_number') + 1;
            if ($number > 65535) {
                throw new HttpResponseException($this->json(['message' => 'The attempt limit for this test has been reached. Contact an administrator.'], 409));
            }

            $questionIds = $test->questions->modelKeys();
            $unknownIds = array_diff(array_map('strval', array_keys($answers)), array_map('strval', $questionIds));
            if ($unknownIds) {
                throw ValidationException::withMessages(['answers' => ['The questions have changed. Reload this test before submitting.']]);
            }

            $frozen = $this->frozenAnswers($user, $test);
            $effective = [];
            $results = [];
            $earnedPoints = 0;
            $totalPoints = (int) $test->questions->sum('points');

            foreach ($test->questions as $question) {
                $qid = (string) $question->id;
                $submitted = isset($answers[$qid]) ? trim($answers[$qid]) : '';
                if (array_key_exists($qid, $frozen)) {
                    if ($submitted !== '' && $question->normalizeAnswer($submitted) !== $question->normalizeAnswer($frozen[$qid])) {
                        throw ValidationException::withMessages([
                            'answers.'.$qid => ['This answer was locked after your first submitted attempt and cannot be changed.'],
                        ]);
                    }
                    // Direct assignment preserves numeric question IDs. array_merge renumbers them.
                    $submitted = trim($frozen[$qid]);
                }
                if ($submitted === '') {
                    throw ValidationException::withMessages(['answers.'.$qid => ['Answer every question before submitting the test.']]);
                }
                if ($question->question_type !== 'short_answer') {
                    $choice = $question->canonicalChoice($submitted);
                    if ($choice === null) {
                        throw ValidationException::withMessages(['answers.'.$qid => ['Choose one of the available answers for this question.']]);
                    }
                    $submitted = $choice;
                }
                $effective[$qid] = $submitted;
                $correctAnswer = $question->question_type === 'short_answer'
                    ? trim($question->correct_answer)
                    : $question->canonicalChoice($question->correct_answer);
                $correct = $question->normalizeAnswer($submitted) === $question->normalizeAnswer($correctAnswer);
                if ($correct) $earnedPoints += (int) $question->points;
                $results[] = [
                    'id' => $question->id,
                    'question' => $question->question,
                    'questionType' => $question->question_type,
                    'answer' => $submitted,
                    'correctAnswer' => $correctAnswer,
                    'isCorrect' => $correct,
                    'points' => (int) $question->points,
                    'earnedPoints' => $correct ? (int) $question->points : 0,
                ];
            }

            $percentage = ($earnedPoints * 100) / $totalPoints;
            $score = round($percentage, 2);
            // Passing uses exact points, never a rounded percentage that can award a false pass.
            $passed = $earnedPoints * 100 >= (int) $test->pass_percentage * $totalPoints;
            // Legacy score columns are integers; precise percentages live in the result snapshot.
            $storedScore = (int) floor($percentage);
            $snapshot = $test->questions->map(fn (TrainingQuestion $question): array => [
                'id' => $question->id,
                'question' => $question->question,
                'question_type' => $question->question_type,
                'options' => $question->displayOptions(),
                'correct_answer' => $question->correct_answer,
                'points' => (int) $question->points,
            ])->values()->all();
            $result = [
                'score' => $score,
                'earnedPoints' => $earnedPoints,
                'totalPoints' => $totalPoints,
                'passPercentage' => (int) $test->pass_percentage,
                'passed' => $passed,
                'testId' => $test->id,
                'placementType' => $test->placement_type,
                'questions' => $results,
            ];
            $attempt = TrainingTestAttempt::create([
                'user_id' => $user->id,
                'training_test_id' => $test->id,
                'course_id' => $test->course_id,
                'test_title' => mb_convert_encoding((string) $test->title, 'UTF-8', 'UTF-8'),
                'attempt_number' => $number,
                'status' => 'completed',
                'score' => $storedScore,
                'points_earned' => $earnedPoints,
                'points_total' => $totalPoints,
                'passed' => $passed,
                'question_snapshot' => $snapshot,
                'answers' => $effective,
                'result_snapshot' => $result,
                'started_at' => now(),
                'submitted_at' => now(),
            ]);

            $course = $test->course;
            if ($course && $test->placement_type === 'module') {
                $row = TrainingProgress::query()->firstOrCreate(
                    ['user_id' => $user->id, 'course_id' => $course->id, 'scope_key' => 'course'],
                    ['subsection_id' => null, 'seconds_spent' => 0, 'test_passed' => false],
                );
                $row->test_score = $storedScore;
                // A later unsuccessful attempt never revokes an already-earned completion.
                if ($passed) $row->test_passed = true;
                if ($this->trainingController->isCourseCompleted($course, $this->trainingController->courseSeconds($user, $course), (bool) $row->test_passed)) {
                    $row->completed_at = $row->completed_at ?: now();
                }
                $row->save();
            }

            $result = $this->attemptResult($attempt, $test);
            $result += $this->completionState($user, $test);
            $result['attemptsUsed'] = $attemptsUsed + 1;
            $result['attemptsRemaining'] = $test->attemptLimit() === null ? null : max(0, $test->attemptLimit() - $attemptsUsed - 1);
            $result['answerLockMode'] = $test->locksAnswers() ? 'lock' : 'changeable';
            $result['lockedAnswers'] = (object) ($test->locksAnswers() ? $effective : []);

            return $result;
        }, 3);

        return $this->json(['result' => $result]);
    }

    private function completedAttempts(User $user, TrainingTest $test)
    {
        return TrainingTestAttempt::query()->where('user_id', $user->id)
            ->where('training_test_id', $test->id)->where('status', 'completed');
    }

    /** First submitted values stay frozen, including old double-encoded attempt JSON. */
    private function frozenAnswers(User $user, TrainingTest $test): array
    {
        if (!$test->locksAnswers()) return [];
        $frozen = [];
        $attempts = $this->completedAttempts($user, $test)->orderBy('attempt_number')->orderBy('id')->get();
        foreach ($attempts as $attempt) {
            if (!is_array($attempt->answers)) {
                throw new HttpResponseException($this->json(['message' => 'The saved answer history for this test could not be read. Contact an administrator.'], 409));
            }
            $snapshotIds = is_array($attempt->question_snapshot)
                ? array_map('strval', array_column(array_filter($attempt->question_snapshot, fn ($item): bool => is_array($item) && is_scalar($item['id'] ?? null)), 'id'))
                : [];
            foreach ($test->questions as $question) {
                $qid = (string) $question->id;
                // A later question must not inherit an unrelated numeric key from an old
                // malformed attempt. Use the attempt's own question IDs when available.
                if ($snapshotIds && !in_array($qid, $snapshotIds, true)) continue;
                $value = $attempt->answers[$qid] ?? null;
                if (!array_key_exists($qid, $frozen) && in_array($qid, $snapshotIds, true)
                    && (!is_scalar($value) || trim((string) $value) === '')) {
                    throw new HttpResponseException($this->json(['message' => 'The saved answer history for this test is incomplete. Contact an administrator.'], 409));
                }
                if (!array_key_exists($qid, $frozen) && is_scalar($value) && trim((string) $value) !== '') {
                    $frozen[$qid] = (string) $value;
                }
            }
            if (count($frozen) === $test->questions->count()) break;
        }

        return $frozen;
    }

    private function learnerTest(User $user, TrainingTest $test): array
    {
        $used = $this->completedAttempts($user, $test)->count();
        $latest = $this->completedAttempts($user, $test)->orderByDesc('attempt_number')->orderByDesc('id')->first();
        $remaining = $test->attemptLimit() === null ? null : max(0, $test->attemptLimit() - $used);
        $lastResult = $latest ? $this->attemptResult($latest, $test) + $this->completionState($user, $test) : null;

        return $test->learnerData() + [
            'attemptsUsed' => $used,
            'attemptsRemaining' => $remaining,
            'canSubmit' => $test->configurationError() === null && ($remaining === null || $remaining > 0),
            'lockedAnswers' => (object) $this->frozenAnswers($user, $test),
            'lastResult' => $lastResult,
        ];
    }

    /** Review a stored attempt, without regrading it against today's edited questions. */
    private function attemptResult(TrainingTestAttempt $attempt, TrainingTest $test): array
    {
        $snapshot = $attempt->result_snapshot;
        $questions = is_array($snapshot) && is_array($snapshot['questions'] ?? null) ? $snapshot['questions'] : [];
        $questionSnapshot = is_array($attempt->question_snapshot) ? collect($attempt->question_snapshot)
            ->filter(fn ($item): bool => is_array($item) && is_scalar($item['id'] ?? null))->keyBy('id') : collect();
        $review = [];
        foreach ($questions as $item) {
            if (!is_array($item) || !is_scalar($item['id'] ?? null)) continue;
            $storedQuestion = $questionSnapshot->get($item['id'], []);
            $row = [
                'id' => $item['id'],
                'question' => is_string($item['question'] ?? null) ? $item['question'] : '',
                'questionType' => is_string($item['questionType'] ?? null) ? $item['questionType'] : null,
                'answer' => is_scalar($item['answer'] ?? null) ? (string) $item['answer'] : '',
                'isCorrect' => isset($item['isCorrect']) ? (bool) $item['isCorrect'] : null,
                'points' => (int) ($item['points'] ?? 0),
                'earnedPoints' => (int) ($item['earnedPoints'] ?? 0),
            ];
            if ($test->showsAnswers()) {
                $correct = $item['correctAnswer'] ?? $storedQuestion['correct_answer'] ?? null;
                if (is_scalar($correct)) $row['correctAnswer'] = (string) $correct;
            }
            $review[] = $row;
        }

        return [
            'attemptId' => $attempt->id,
            'attemptNumber' => (int) $attempt->attempt_number,
            'score' => is_numeric($snapshot['score'] ?? null) ? (float) $snapshot['score'] : (int) $attempt->score,
            'earnedPoints' => (int) $attempt->points_earned,
            'totalPoints' => (int) $attempt->points_total,
            'passPercentage' => (int) ($snapshot['passPercentage'] ?? $test->pass_percentage),
            'passed' => (bool) $attempt->passed,
            'testId' => $test->id,
            'placementType' => $snapshot['placementType'] ?? $test->placement_type,
            'questions' => $review,
            'reviewUnavailable' => empty($review),
        ];
    }

    private function completionState(User $user, TrainingTest $test): array
    {
        $course = $test->course;
        $seconds = $course ? $this->trainingController->courseSeconds($user, $course) : 0;
        $passed = $course && (bool) TrainingProgress::query()->where('user_id', $user->id)
            ->where('course_id', $course->id)->where('scope_key', 'course')->value('test_passed');

        return [
            'testPassed' => (bool) $passed,
            'timeCompleted' => $course ? $this->trainingController->isModuleTimeComplete($course, $seconds) : false,
            'courseCompleted' => $course ? $this->trainingController->isCourseCompleted($course, $seconds, (bool) $passed) : false,
        ];
    }

    public function lockedAnswers(Request $request, int $testId): JsonResponse
    {
        $test = TrainingTest::with('questions')->findOrFail($testId);
        $this->requireAccess($request->user(), $test);
        $answers = $this->frozenAnswers($request->user(), $test);

        return $this->json([
            'locked' => !empty($answers),
            'answerLockMode' => $test->locksAnswers() ? 'lock' : 'changeable',
            'lockedAnswers' => (object) $answers,
        ]);
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    }
}
