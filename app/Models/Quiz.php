<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Quiz extends Model
{
    use HasFactory;

    protected $fillable = ['course_id', 'title', 'passing_percentage', 'is_active', 'generated_at', 'published_snapshot'];

    protected function casts(): array
    {
        return [
            'passing_percentage' => 'integer',
            'is_active' => 'boolean',
            'generated_at' => 'datetime',
            'published_snapshot' => 'array',
        ];
    }

    public function course()
    {
        return $this->belongsTo(TrainingCourse::class, 'course_id');
    }

    public function questions()
    {
        return $this->hasMany(QuizQuestion::class, 'quiz_id')->orderBy('sort_order')->orderBy('id');
    }

    public function draftSnapshot(): array
    {
        return [
            'title' => $this->title,
            'passing_percentage' => (int) $this->passing_percentage,
            'questions' => $this->questions->map(static fn (QuizQuestion $question): array => [
                'id' => (int) $question->id,
                'question_text' => $question->question_text,
                'options' => $question->options,
                'correct_option_index' => (int) $question->correct_option_index,
                'explanation' => $question->explanation,
                'sort_order' => (int) $question->sort_order,
            ])->values()->all(),
        ];
    }

    public function publishedSnapshot(): array
    {
        if (is_array($this->published_snapshot) && isset($this->published_snapshot['questions'])) {
            return $this->published_snapshot;
        }

        return $this->draftSnapshot();
    }

    public function hasUnpublishedChanges(): bool
    {
        if (!is_array($this->published_snapshot)) return true;

        return json_encode($this->draftSnapshot(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            !== json_encode($this->publishedSnapshot(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
