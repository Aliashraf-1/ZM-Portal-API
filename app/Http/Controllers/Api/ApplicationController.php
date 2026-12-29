<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PortalApplication;
use App\Models\Quiz;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Services\QuizGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ApplicationController extends Controller
{
    public function __construct(private readonly QuizGenerator $quizGenerator)
    {
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'phone' => ['required', 'string', 'max:40'],
            'field' => ['required', 'string', 'exists:training_courses,slug'],
            'message' => ['nullable', 'string', 'max:4000'],
            'test_option' => ['required', 'in:take,skip'],
        ]);

        $user = $request->user();
        $course = TrainingCourse::where('slug', $data['field'])->where('is_active', true)->firstOrFail();
        // Resolve the optional existing assessment before saving an application.
        // A missing/unprepared quiz must not leave a hidden pending application.
        $quizPayload = null;
        if ($data['test_option'] === 'take') {
            $quiz = $this->quizGenerator->ensureQuiz($course);
            $this->assertPreparedQuiz($quiz);
            $quizPayload = $this->serializeQuiz($quiz, false);
        }
        $totalSeconds = (int) TrainingProgress::where('user_id', $user->id)->sum('seconds_spent');
        $application = PortalApplication::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'phone' => $data['phone'],
            'message' => $data['message'] ?? null,
            'test_option' => $data['test_option'],
            'test_status' => $data['test_option'] === 'skip' ? 'skipped' : 'pending',
            'total_training_seconds' => $totalSeconds,
            'submitted_at' => now(),
        ]);

        $response = ['application' => $this->serializeApplication($application->load('course'))];
        if ($quizPayload !== null) $response['quiz'] = $quizPayload;

        return response()->json($response, 201);
    }

    public function quiz(Request $request, PortalApplication $application): JsonResponse
    {
        $this->authorizeApplication($request, $application);
        if ($application->test_option !== 'take' || $application->test_status === 'skipped') {
            return response()->json(['message' => 'This application does not have a test.'], 409);
        }
        $quiz = $this->quizGenerator->ensureQuiz($application->course);
        return response()->json(['quiz' => $this->serializeQuiz($quiz, false)]);
    }

    public function submitTest(Request $request, PortalApplication $application): JsonResponse
    {
        $this->authorizeApplication($request, $application);

        return DB::transaction(function () use ($request, $application): JsonResponse {
            // A second submission waits here, then sees the first completed result.
            $current = PortalApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
            $this->authorizeApplication($request, $current);
            if ($current->test_option !== 'take' || $current->test_status === 'skipped') {
                return response()->json(['message' => 'A test was not selected for this application.'], 409);
            }
            if ($current->test_status === 'completed') {
                return response()->json(['message' => 'This test has already been submitted.'], 409);
            }

            $data = $request->validate(['answers' => ['required', 'array', 'min:1']]);
            $quiz = $this->quizGenerator->ensureQuiz($current->course);
            $this->assertPreparedQuiz($quiz);
            $questions = $quiz->questions;
            $correct = 0;
            $answers = [];
            foreach ($questions as $question) {
                $answer = $data['answers'][(string) $question->id] ?? null;
                // Numeric fractions, booleans, and exponent strings must not be
                // truncated/coerced into a different selected option.
                $integerInput = is_int($answer)
                    || (is_string($answer) && preg_match('/^(0|[1-9][0-9]*)$/D', $answer));
                $answerIndex = $integerInput ? filter_var($answer, FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 0, 'max_range' => count($question->options) - 1],
                ]) : false;
                if ($answerIndex === false) {
                    return response()->json(['message' => 'Please select a valid option for every question before submitting.'], 422);
                }
                $answers[(string) $question->id] = $answerIndex;
                if ($answerIndex === (int) $question->correct_option_index) $correct++;
            }

            $questionCount = $questions->count();
            $score = intdiv($correct * 100, $questionCount);
            $passingPercentage = (int) $quiz->passing_percentage;
            $passed = $correct * 100 >= $passingPercentage * $questionCount;
            $totalSeconds = (int) TrainingProgress::where('user_id', $request->user()->id)->sum('seconds_spent');
            $current->update([
                'test_status' => 'completed',
                'test_score' => $score,
                'test_total' => $questionCount,
                'test_answers' => $answers,
                'total_training_seconds' => $totalSeconds,
                'test_completed_at' => now(),
            ]);

            return response()->json([
                'application' => $this->serializeApplication($current->fresh('course')),
                'correctAnswers' => $correct,
                'questionCount' => $questionCount,
                'passed' => $passed,
                'passingPercentage' => $passingPercentage,
            ]);
        });
    }

    private function authorizeApplication(Request $request, PortalApplication $application): void
    {
        abort_unless($application->user_id === $request->user()->id, 404);
    }

    private function assertPreparedQuiz(Quiz $quiz): void
    {
        $valid = $quiz->is_active && $quiz->passing_percentage >= 1 && $quiz->passing_percentage <= 100
            && is_string($quiz->title) && trim($quiz->title) !== '' && mb_check_encoding($quiz->title, 'UTF-8')
            && $quiz->questions->isNotEmpty();

        foreach ($quiz->questions as $question) {
            $options = $question->options;
            $valid = $valid && is_string($question->question_text) && trim($question->question_text) !== ''
                && mb_check_encoding($question->question_text, 'UTF-8')
                && is_array($options) && array_is_list($options) && count($options) >= 2
                && is_int($question->correct_option_index) && $question->correct_option_index >= 0
                && $question->correct_option_index < count($options);
            if (! $valid) break;
            foreach ($options as $option) {
                if (! is_string($option) || trim($option) === '' || ! mb_check_encoding($option, 'UTF-8')) {
                    $valid = false;
                    break 2;
                }
            }
        }

        abort_unless($valid, 409, 'The application test is not ready for this training. You can apply without a test or ask an administrator to review the existing quiz.');
    }

    private function serializeApplication(PortalApplication $application): array
    {
        return [
            'id' => $application->id,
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
        ];
    }

    private function serializeQuiz($quiz, bool $includeAnswers): array
    {
        return [
            'id' => $quiz->id,
            'title' => $quiz->title,
            'passingPercentage' => (int) $quiz->passing_percentage,
            'questions' => $quiz->questions->map(function ($question) use ($includeAnswers): array {
                $item = [
                    'id' => $question->id,
                    'questionText' => $question->question_text,
                    'options' => $question->options,
                    'sortOrder' => (int) $question->sort_order,
                ];
                if ($includeAnswers) {
                    $item['correctOptionIndex'] = (int) $question->correct_option_index;
                    $item['explanation'] = $question->explanation;
                }
                return $item;
            })->values(),
        ];
    }
}
