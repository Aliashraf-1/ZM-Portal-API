<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingTest;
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
        $course = TrainingCourse::query()->where('slug', $slug)->where('is_active', true)->with('trainingTest.questions')->firstOrFail();
        if (!$this->trainingController->isUnlocked($request->user(), $course)) {
            return response()->json(['message' => 'This training is locked.'], 403);
        }
        if (!$course->trainingTest) return response()->json(['message' => 'This module does not have a test.'], 404);
        return response()->json(['test' => $this->learnerTest($course->trainingTest)]);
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
        if ($test->questions->isEmpty()) return response()->json(['message' => 'This test has no questions yet. Contact an administrator.'], 409);

        $questionIds = $test->questions->modelKeys();
        foreach ($questionIds as $id) {
            if (!array_key_exists((string) $id, $data['answers']) && !array_key_exists($id, $data['answers'])) {
                throw ValidationException::withMessages(['answers' => ['Answer every question before submitting the test.']]);
            }
        }

        $totalPoints = (int) $test->questions->sum('points');
        $earnedPoints = 0;
        $results = [];
        foreach ($test->questions as $question) {
            $answer = $data['answers'][(string) $question->id] ?? $data['answers'][$question->id] ?? null;
            $submitted = is_scalar($answer) ? trim((string) $answer) : '';
            if ($submitted === '') throw ValidationException::withMessages(['answers' => ['Answer every question before submitting the test.']]);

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
        /** @var User $user */
        $user = $request->user();
        $courseSeconds = 0;
        $courseCompleted = false;

        DB::transaction(function () use ($user, $course, $score, $passed, &$courseSeconds, &$courseCompleted): void {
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
        });

        return response()->json([
            'result' => [
                'score' => $score,
                'earnedPoints' => $earnedPoints,
                'totalPoints' => $totalPoints,
                'passPercentage' => (int) $test->pass_percentage,
                'passed' => $passed,
                'testPassed' => (bool) TrainingProgress::query()
                    ->where('user_id', $user->id)->where('course_id', $course->id)->where('scope_key', 'course')->value('test_passed'),
                'timeCompleted' => $courseSeconds >= (int) $course->estimated_minutes * 60,
                'courseCompleted' => $courseCompleted,
                'questions' => $results,
            ],
        ]);
    }

    private function learnerTest(TrainingTest $test): array
    {
        return [
            'id' => $test->id,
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
}
