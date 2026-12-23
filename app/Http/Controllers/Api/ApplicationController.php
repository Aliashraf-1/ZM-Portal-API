<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PortalApplication;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\User;
use App\Services\QuizGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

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

        /** @var User $user */
        $user = $request->user();
        $course = TrainingCourse::where('slug', $data['field'])->where('is_active', true)->firstOrFail();
        $quizSnapshot = null;
        if ($data['test_option'] === 'take') {
            $quiz = $this->quizGenerator->ensureQuiz($course);
            $quizSnapshot = $quiz->publishedSnapshot();
            if (!$quiz->is_active || empty($quizSnapshot['questions'])) {
                return response()->json(['message' => 'No approved application-test questions are available for this training yet. Ask an administrator to prepare and publish a test or choose to apply without one.'], 409);
            }
        }

        $totalSeconds = $this->totalTrainingSeconds($user);
        $application = PortalApplication::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'phone' => $data['phone'],
            'message' => $data['message'] ?? null,
            'test_option' => $data['test_option'],
            'test_status' => $data['test_option'] === 'skip' ? 'skipped' : 'pending',
            'quiz_snapshot' => $quizSnapshot,
            'total_training_seconds' => $totalSeconds,
            'submitted_at' => now(),
        ]);

        $response = ['application' => $this->serializeApplication($application->load('course'))];
        if ($quizSnapshot) $response['quiz'] = $this->serializeQuizSnapshot($quizSnapshot);

        return response()->json($response, 201);
    }

    public function quiz(Request $request, PortalApplication $application): JsonResponse
    {
        $this->authorizeApplication($request, $application);
        if ($application->test_option !== 'take' || $application->test_status === 'skipped') {
            return response()->json(['message' => 'This application does not have a test.'], 409);
        }

        $snapshot = $application->quiz_snapshot;
        if (!$snapshot) $snapshot = $this->quizGenerator->ensureQuiz($application->course)->publishedSnapshot();
        if (empty($snapshot['questions'])) return response()->json(['message' => 'No approved test questions are available. Contact an administrator.'], 409);

        return response()->json(['quiz' => $this->serializeQuizSnapshot($snapshot)]);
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
        $snapshot = $application->quiz_snapshot;
        if (!$snapshot) $snapshot = $this->quizGenerator->ensureQuiz($application->course)->publishedSnapshot();
        $questions = $snapshot['questions'] ?? [];
        if (!$questions) return response()->json(['message' => 'This test has no published questions. Contact an administrator.'], 409);
        $expectedIds = array_map(static fn (array $question): string => (string) ($question['id'] ?? ''), $questions);
        $providedIds = array_map('strval', array_keys($data['answers']));
        if (array_diff($expectedIds, $providedIds) || array_diff($providedIds, $expectedIds)) {
            throw ValidationException::withMessages(['answers' => ['Submit exactly one answer for every question in this test.']]);
        }

        $correct = 0;
        $answers = [];
        foreach ($questions as $question) {
            $id = (string) ($question['id'] ?? '');
            $answer = $data['answers'][$id] ?? $data['answers'][(int) $id] ?? null;
            if (!is_numeric($answer) || (int) $answer < 0 || (int) $answer >= count($question['options'] ?? [])) {
                return response()->json(['message' => 'Please answer every question before submitting the test.'], 422);
            }
            $answers[$id] = (int) $answer;
            if ((int) $answer === (int) $question['correct_option_index']) $correct++;
        }

        $score = (int) round(($correct / count($questions)) * 100);
        $totalSeconds = $this->totalTrainingSeconds($request->user());
        $application->update([
            'test_status' => 'completed',
            'test_score' => $score,
            'test_total' => count($questions),
            'test_answers' => $answers,
            'total_training_seconds' => $totalSeconds,
            'test_completed_at' => now(),
        ]);

        $passingPercentage = (int) ($snapshot['passing_percentage'] ?? 70);
        return response()->json([
            'application' => $this->serializeApplication($application->fresh('course')),
            'correctAnswers' => $correct,
            'questionCount' => count($questions),
            'passed' => $score >= $passingPercentage,
            'passingPercentage' => $passingPercentage,
        ]);
    }

    private function totalTrainingSeconds(User $user): int
    {
        return (int) TrainingProgress::query()
            ->where('user_id', $user->id)
            ->where(function ($query): void {
                $query->where('scope_key', 'course')->orWhere('scope_key', 'like', 'section:%');
            })
            ->sum('seconds_spent');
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

    private function serializeQuizSnapshot(array $snapshot): array
    {
        return [
            'id' => $snapshot['id'] ?? null,
            'title' => (string) ($snapshot['title'] ?? 'Knowledge Check'),
            'passingPercentage' => (int) ($snapshot['passing_percentage'] ?? 70),
            'questions' => collect($snapshot['questions'] ?? [])->map(static fn (array $question): array => [
                'id' => (int) ($question['id'] ?? 0),
                'questionText' => (string) ($question['question_text'] ?? ''),
                'options' => $question['options'] ?? [],
                'sortOrder' => (int) ($question['sort_order'] ?? 0),
            ])->values(),
        ];
    }
}
