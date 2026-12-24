<?php

namespace App\Services;

use App\Models\Quiz;
use App\Models\TrainingCourse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QuizGenerator
{
    public function __construct(private readonly TrainingTestQuestionGenerator $questionGenerator)
    {
    }

    public function ensureQuiz(TrainingCourse $course): Quiz
    {
        // This legacy application quiz remains a separate schema, but it no longer fabricates
        // questions when no source material or AI integration is available.
        return $course->quiz()->firstOrCreate([], [
            'title' => $course->title.' Knowledge Check',
            'passing_percentage' => 70,
            'is_active' => false,
        ])->load('questions');
    }

    public function regenerate(TrainingCourse $course, array $resourceIds, int $count = 5): Quiz
    {
        if (!$resourceIds) {
            throw ValidationException::withMessages(['resource_ids' => ['Select the PDF/video sources or transcripts to use.']]);
        }

        $questions = $this->questionGenerator->generate($course, $resourceIds, $count);
        $quiz = $this->ensureQuiz($course);
        $nextOrder = (int) $quiz->questions()->max('sort_order');

        DB::transaction(function () use ($quiz, $questions, $nextOrder): void {
            foreach ($questions as $index => $question) {
                $options = array_values($question['options']);
                $correctIndex = array_search($question['correct_answer'], $options, true);
                if ($correctIndex === false) continue;
                $quiz->questions()->create([
                    'question_text' => $question['question'],
                    'options' => $options,
                    'correct_option_index' => $correctIndex,
                    'explanation' => null,
                    'sort_order' => $nextOrder + $index + 1,
                ]);
            }
            $quiz->forceFill(['generated_at' => now()])->save();
        });

        return $quiz->fresh('questions');
    }
}
