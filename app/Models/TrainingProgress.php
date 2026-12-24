<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TrainingProgress extends Model
{
    use HasFactory;

    protected $fillable = ['user_id', 'course_id', 'subsection_id', 'resource_id', 'scope_key', 'seconds_spent', 'last_activity_at', 'completed_at', 'test_passed', 'test_score'];

    protected function casts(): array
    {
        return [
            'seconds_spent' => 'integer',
            'last_activity_at' => 'datetime',
            'completed_at' => 'datetime',
            'test_passed' => 'boolean',
            'test_score' => 'integer',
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

    public function subsection()
    {
        return $this->belongsTo(TrainingSubsection::class, 'subsection_id');
    }

    public function resource()
    {
        return $this->belongsTo(TrainingResource::class, 'resource_id');
    }
}
