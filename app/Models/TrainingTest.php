<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrainingTest extends Model
{
    protected $fillable = [
        'course_id', 'title', 'description', 'pass_percentage', 'is_published', 'max_attempts',
        'show_answers_after_submit', 'published_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'pass_percentage' => 'integer',
            'is_published' => 'boolean',
            'max_attempts' => 'integer',
            'show_answers_after_submit' => 'boolean',
            'published_snapshot' => 'array',
        ];
    }

    public function course()
    {
        return $this->belongsTo(TrainingCourse::class, 'course_id');
    }

    public function questions()
    {
        return $this->hasMany(TrainingQuestion::class, 'training_test_id')->orderBy('sort_order')->orderBy('id');
    }

    public function attempts()
    {
        return $this->hasMany(TrainingTestAttempt::class, 'training_test_id');
    }

    public function publishedSnapshot(): array
    {
        if (is_array($this->published_snapshot) && isset($this->published_snapshot['questions'])) {
            return $this->published_snapshot;
        }

        // Compatibility for databases where a snapshot has not yet been backfilled.
        return $this->draftSnapshot();
    }

    public function draftSnapshot(): array
    {
        $questions = $this->questions->map(static fn (TrainingQuestion $question): array => [
            'id' => (int) $question->id,
            'question' => $question->question,
            'question_type' => $question->question_type,
            'options' => $question->options,
            'correct_answer' => $question->correct_answer,
            'points' => (int) $question->points,
            'sort_order' => (int) $question->sort_order,
        ])->values()->all();

        return [
            'title' => $this->title,
            'description' => $this->description,
            'pass_percentage' => (int) $this->pass_percentage,
            'max_attempts' => $this->max_attempts ? (int) $this->max_attempts : null,
            'show_answers_after_submit' => (bool) $this->show_answers_after_submit,
            'questions' => $questions,
        ];
    }

    public function hasUnpublishedChanges(): bool
    {
        if (!is_array($this->published_snapshot)) return true;

        return json_encode($this->draftSnapshot(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            !== json_encode($this->publishedSnapshot(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
