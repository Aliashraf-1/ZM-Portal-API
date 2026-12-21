<?php

namespace App\Services;

use App\Models\Quiz;
use App\Models\TrainingCourse;
use Illuminate\Support\Str;

class QuizGenerator
{
    private const STOP_WORDS = [
        'about', 'after', 'again', 'also', 'before', 'being', 'clear', 'client', 'clients', 'each',
        'from', 'have', 'into', 'learn', 'more', 'only', 'other', 'should', 'their', 'there', 'these',
        'this', 'those', 'through', 'under', 'using', 'which', 'while', 'with', 'your', 'where',
        'every', 'rather', 'professional', 'training', 'property', 'properties', 'information',
    ];

    public function ensureQuiz(TrainingCourse $course): Quiz
    {
        $quiz = $course->quiz()->firstOrCreate([], [
            'title' => $course->title.' Knowledge Check',
            'passing_percentage' => 70,
            'is_active' => true,
        ]);

        if (!$quiz->questions()->exists()) {
            $this->replaceWithGeneratedQuestions($course, $quiz);
        }

        return $quiz->load('questions');
    }

    public function regenerate(TrainingCourse $course): Quiz
    {
        $quiz = $course->quiz()->firstOrCreate([], [
            'title' => $course->title.' Knowledge Check',
            'passing_percentage' => 70,
            'is_active' => true,
        ]);

        return $this->replaceWithGeneratedQuestions($course, $quiz);
    }

    private function replaceWithGeneratedQuestions(TrainingCourse $course, Quiz $quiz): Quiz
    {
        $quiz->questions()->delete();
        $sentences = $this->collectSentences($course);
        $allKeywords = [];
        foreach ($sentences as $sentence) {
            $allKeywords = array_merge($allKeywords, $this->keywords($sentence));
        }
        $allKeywords = array_values(array_unique($allKeywords));

        $generated = [];
        foreach ($sentences as $sentence) {
            $candidates = $this->keywords($sentence);
            if (!$candidates) continue;
            $answer = $candidates[array_key_last($candidates)];
            $masked = preg_replace('/'.preg_quote($answer, '/').'/iu', '________', $sentence, 1) ?: $sentence;
            $distractors = array_values(array_filter($allKeywords, fn (string $word): bool => Str::lower($word) !== Str::lower($answer)));
            $options = [$answer];
            foreach ($distractors as $distractor) {
                if (!in_array(Str::lower($distractor), array_map(fn (string $item): string => Str::lower($item), $options), true)) {
                    $options[] = $distractor;
                }
                if (count($options) >= 4) break;
            }
            foreach (['client records', 'due diligence', 'follow-up'] as $fallback) {
                if (count($options) >= 4) break;
                if (!in_array(Str::lower($fallback), array_map(Str::lower(...), $options), true)) $options[] = $fallback;
            }
            $options = array_slice($options, 0, 4);
            shuffle($options);
            $correctIndex = array_search($answer, $options, true);
            if ($correctIndex === false) $correctIndex = 0;
            $generated[] = [
                'question_text' => 'Complete this key point from the training: “'.$masked.'”',
                'options' => $options,
                'correct_option_index' => $correctIndex,
                'explanation' => $sentence,
                'sort_order' => count($generated) + 1,
            ];
            if (count($generated) >= 8) break;
        }

        if (!$generated) {
            $generated[] = [
                'question_text' => 'What should you do when a property or transaction detail is not verified?',
                'options' => ['Confirm it with the responsible source', 'Guess so the client gets an immediate answer', 'Remove the detail from the record', 'Promise it will be available later'],
                'correct_option_index' => 0,
                'explanation' => 'Verify property information and escalate questions rather than guessing.',
                'sort_order' => 1,
            ];
        }

        foreach ($generated as $question) $quiz->questions()->create($question);
        $quiz->update(['generated_at' => now()]);
        return $quiz->fresh('questions');
    }

    private function collectSentences(TrainingCourse $course): array
    {
        $source = array_filter([
            $course->hero_heading,
            $course->hero_description,
            $course->overview,
        ]);
        foreach ($course->subsections()->where('is_active', true)->orderBy('sort_order')->get() as $section) {
            $source[] = $section->title.'. '.$section->content;
        }

        $sentences = [];
        foreach ($source as $text) {
            $clean = trim(preg_replace('/\s+/', ' ', strip_tags((string) $text)) ?? '');
            $parts = preg_split('/(?<=[.!?])\s+/u', $clean) ?: [];
            foreach ($parts as $part) {
                $part = trim($part);
                if (count($this->keywords($part)) >= 3) $sentences[] = $part;
            }
        }

        if (!$sentences) {
            $sentences[] = 'Verify current property details and keep client records accurate.';
        }

        return array_values(array_unique($sentences));
    }

    private function keywords(string $sentence): array
    {
        preg_match_all('/[\pL][\pL0-9\'-]{4,}/u', $sentence, $matches);
        $words = array_map(fn (string $word): string => trim($word, ".,!?;:()[]{}\"'“”"), $matches[0] ?? []);
        return array_values(array_filter($words, function (string $word): bool {
            return mb_strlen($word) >= 5 && !in_array(Str::lower($word), self::STOP_WORDS, true);
        }));
    }
}
