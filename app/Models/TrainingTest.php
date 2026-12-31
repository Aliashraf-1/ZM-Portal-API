<?php

namespace App\Models;

use App\Casts\JsonArray;
use Illuminate\Database\Eloquent\Model;

class TrainingTest extends Model
{
    protected $fillable = [
        'course_id', 'placement_type', 'resource_id', 'title', 'description', 'pass_percentage',
        'sort_order', 'answer_lock_mode', 'is_published', 'max_attempts',
        'show_answers_after_submit', 'published_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'pass_percentage' => 'integer',
            'sort_order' => 'integer',
            'is_published' => 'boolean',
            'max_attempts' => 'integer',
            'show_answers_after_submit' => 'boolean',
            'published_snapshot' => JsonArray::class,
        ];
    }

    /**
     * Answers are frozen after the first submitted attempt, not after the first click.
     */
    public function locksAnswers(): bool
    {
        return $this->answer_lock_mode === 'lock';
    }

    public function isPublished(): bool
    {
        return $this->is_published !== false;
    }

    public function showsAnswers(): bool
    {
        return $this->show_answers_after_submit !== false;
    }

    public function attemptLimit(): ?int
    {
        return $this->max_attempts > 0 ? (int) $this->max_attempts : null;
    }

    /** Invalid legacy content is reported without modifying questions or past results. */
    public function configurationError(): ?string
    {
        if ($this->questions->isEmpty()) {
            return 'This test has no questions yet. Please contact an administrator.';
        }
        if ($this->pass_percentage < 1 || $this->pass_percentage > 100) {
            return 'This test has an invalid pass mark. Please contact an administrator.';
        }

        $totalPoints = 0;
        foreach ($this->questions as $question) {
            if (!$question->answerConfigurationValid()) {
                return 'Question '.$question->id.' has incomplete or invalid settings. Please contact an administrator.';
            }
            $totalPoints += (int) $question->points;
        }

        return $totalPoints > 65535
            ? 'The total points for this test exceed the supported limit. Please contact an administrator.'
            : null;
    }

    public function aiSettings(): array
    {
        return ($this->published_snapshot['format']??null)==='zd-ai-test-v1' ? $this->published_snapshot : [];
    }

    public function manualSettings(): array
    {
        $settings = $this->published_snapshot['zd_manual_settings'] ?? [];
        return is_array($settings) ? $settings : [];
    }

    public function sectionId(): ?int
    {
        $value = ($this->aiSettings() ?: $this->manualSettings())['section_id'] ?? null;
        return $value === null ? null : (int) $value;
    }

    public function durationMinutes(): ?int
    {
        $value = ($this->aiSettings() ?: $this->manualSettings())['duration_minutes'] ?? null;
        return $value === null ? null : (int) $value;
    }

    /** A single learner response contract is used by module, resource and final tests. */
    public function learnerData(bool $available = true, bool $timedStarted = false): array
    {
        $data = [
            'id' => $this->id,
            'courseId' => (int) $this->course_id,
            'placementType' => $this->placement_type,
            'resourceId' => $this->resource_id,
            'sectionId' => $this->sectionId(),
            'durationMinutes' => $this->durationMinutes(),
            'requiresStart' => $available && $this->durationMinutes() && !$timedStarted ? true : false,
            'title' => $this->title,
            'description' => $this->description,
            'passPercentage' => (int) $this->pass_percentage,
            'answerLockMode' => $this->locksAnswers() ? 'lock' : 'changeable',
            'maxAttempts' => $this->attemptLimit(),
            'showAnswersAfterSubmit' => $this->showsAnswers(),
            'isAvailable' => $available,
            'configurationError' => $available ? $this->configurationError() : null,
            'questions' => $available && (!$this->durationMinutes() || $timedStarted) ? $this->questions->map(fn (TrainingQuestion $question): array => [
                'id' => $question->id,
                'question' => $question->question,
                'questionType' => $question->question_type,
                'options' => $question->displayOptions(),
                'points' => (int) $question->points,
                'sortOrder' => (int) $question->sort_order,
            ])->values()->all() : [],
        ];
        if ($available) {
            $translations=app(\App\Services\AssessmentTranslationService::class)->learner($this, !$this->durationMinutes() || $timedStarted);
            if ($translations) $data['translations']=$translations;
        }
        return $data;
    }

    public function course()
    {
        return $this->belongsTo(TrainingCourse::class, 'course_id');
    }

    public function resource()
    {
        return $this->belongsTo(TrainingResource::class, 'resource_id');
    }

    public function questions()
    {
        return $this->hasMany(TrainingQuestion::class, 'training_test_id')->orderBy('sort_order')->orderBy('id');
    }

    public function isFinal(): bool
    {
        return $this->placement_type === 'final';
    }

    public function isResourcePlaced(): bool
    {
        return $this->placement_type === 'resource';
    }
}
