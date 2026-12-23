<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PortalApplication extends Model
{
    use HasFactory;

    protected $table = 'applications';

    protected $fillable = [
        'user_id', 'course_id', 'name', 'email', 'phone', 'message', 'test_option', 'test_status',
        'test_score', 'test_total', 'test_answers', 'quiz_snapshot', 'total_training_seconds', 'submitted_at', 'test_completed_at',
    ];

    protected function casts(): array
    {
        return [
            'test_answers' => 'array',
            'quiz_snapshot' => 'array',
            'test_score' => 'integer',
            'test_total' => 'integer',
            'total_training_seconds' => 'integer',
            'submitted_at' => 'datetime',
            'test_completed_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function course()
    {
        return $this->belongsTo(TrainingCourse::class, 'course_id');
    }
}
