<?php

namespace App\Models;

use App\Casts\JsonArray;
use Illuminate\Database\Eloquent\Model;

class TrainingTestAttempt extends Model
{
    protected $fillable = [
        'user_id', 'training_test_id', 'course_id', 'test_title', 'attempt_number',
        'status', 'score', 'points_earned', 'points_total', 'passed',
        'question_snapshot', 'answers', 'result_snapshot', 'started_at', 'submitted_at',
    ];

    protected function casts(): array
    {
        return [
            'question_snapshot' => JsonArray::class,
            'answers' => JsonArray::class,
            'result_snapshot' => JsonArray::class,
            'attempt_number' => 'integer',
            'score' => 'integer',
            'points_earned' => 'integer',
            'points_total' => 'integer',
            'passed' => 'boolean',
            'started_at' => 'datetime',
            'submitted_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function test()
    {
        return $this->belongsTo(TrainingTest::class, 'training_test_id');
    }

    public function course()
    {
        return $this->belongsTo(TrainingCourse::class, 'course_id');
    }
}
