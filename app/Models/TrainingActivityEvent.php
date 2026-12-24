<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrainingActivityEvent extends Model
{
    protected $fillable = [
        'user_id', 'course_id', 'resource_id', 'subsection_id',
        'event_type', 'seconds_credited', 'client_seconds',
    ];

    protected function casts(): array
    {
        return [
            'seconds_credited' => 'integer',
            'client_seconds' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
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

    public function resource()
    {
        return $this->belongsTo(TrainingResource::class, 'resource_id');
    }

    public function subsection()
    {
        return $this->belongsTo(TrainingSubsection::class, 'subsection_id');
    }
}
