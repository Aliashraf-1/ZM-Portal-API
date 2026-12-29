<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrainingTest extends Model
{
    protected $fillable = ['course_id', 'placement_type', 'resource_id', 'title', 'description', 'pass_percentage', 'sort_order', 'answer_lock_mode'];

    protected function casts(): array
    {
        return ['pass_percentage' => 'integer', 'sort_order' => 'integer'];
    }

    /**
     * Whether a learner's selected answer becomes permanently locked after selection
     * (one-time selection) or can be changed until submission (changeable selection).
     */
    public function locksAnswers(): bool
    {
        return $this->answer_lock_mode === 'lock';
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
