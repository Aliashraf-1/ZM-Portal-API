<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PortalApplication;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Services\QuizGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
        if ($data['test_option'] === 'take') {
            $quiz = $this->quizGenerator->ensureQuiz($course);
            $response['quiz'] = $this->serializeQuiz($quiz, false);
        }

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
        if ($application->test_option !== 'take' || $application->test_status === 'skipped') {
            return response()->json(['message' => 'A test was not selected for this application.'], 409);
        }
        if ($application->test_status === 'completed') {
            return response()->json(['message' => 'This test has already been submitted.'], 409);
        }
        $data = $request->validate(['answers' => ['required', 'array', 'min:1']]);
        $quiz = $this->quizGenerator->ensureQuiz($application->course);
        $questions = $quiz->questions;
        if ($questions->isEmpty()) return response()->json(['message' => 'This test has no questions yet. Contact an administrator.'], 409);

        $correct = 0;
        $answers = [];
        foreach ($questions as $question) {
            $answer = $data['answers'][(string) $question->id] ?? $data['answers'][$question->id] ?? null;
            if (!is_numeric($answer) || (int) $answer < 0 || (int) $answer >= count($question->options)) {
                return response()->json(['message' => 'Please answer every question before submitting.'], 422);
            }
            $answers[(string) $question->id] = (int) $answer;
            if ((int) $answer === (int) $question->correct_option_index) $correct++;
        }

        $score = (int) round(($correct / $questions->count()) * 100);
        $totalSeconds = (int) TrainingProgress::where('user_id', $request->user()->id)->sum('seconds_spent');
        $application->update([
            'test_status' => 'completed',
            'test_score' => $score,
            'test_total' => $questions->count(),
            'test_answers' => $answers,
            'total_training_seconds' => $totalSeconds,
            'test_completed_at' => now(),
        ]);

        return response()->json([
            'application' => $this->serializeApplication($application->fresh('course')),
            'correctAnswers' => $correct,
            'questionCount' => $questions->count(),
            'passed' => $score >= (int) $quiz->passing_percentage,
            'passingPercentage' => (int) $quiz->passing_percentage,
        ]);
    }

    private function authorizeApplication(Request $request, PortalApplication $application): void
    {
        abort_unless($application->user_id === $request->user()->id, 404);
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
