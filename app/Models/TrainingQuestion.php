<?php

namespace App\Models;

use App\Casts\JsonArray;
use Illuminate\Database\Eloquent\Model;

class TrainingQuestion extends Model
{
    protected $fillable = [
        'training_test_id', 'question', 'question_type', 'options', 'correct_answer', 'points', 'sort_order',
    ];

    protected function casts(): array
    {
        return ['options' => JsonArray::class, 'points' => 'integer', 'sort_order' => 'integer'];
    }

    public function displayOptions(): array
    {
        if ($this->question_type === 'true_false') {
            return ['True', 'False'];
        }

        return is_array($this->options)
            ? array_values(array_filter($this->options, static fn ($option): bool => is_string($option)))
            : [];
    }

    public function normalizeAnswer(string $answer): string
    {
        $answer = trim(mb_convert_encoding($answer, 'UTF-8', 'UTF-8'));
        if ($this->question_type === 'short_answer') {
            $answer = preg_replace('/\s+/u', ' ', $answer) ?? $answer;
        }

        return mb_strtolower($answer, 'UTF-8');
    }

    /** Return the actual choice text, never a guessed option index or letter. */
    public function canonicalChoice(string $answer): ?string
    {
        $normalized = $this->normalizeAnswer($answer);
        foreach ($this->displayOptions() as $option) {
            if ($this->normalizeAnswer($option) === $normalized) {
                return $option;
            }
        }

        return null;
    }

    public function test()
    {
        return $this->belongsTo(TrainingTest::class, 'training_test_id');
    }
}
