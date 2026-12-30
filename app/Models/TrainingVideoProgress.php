<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrainingVideoProgress extends Model
{
    protected $table = 'training_video_progress';
    protected $fillable = ['user_id', 'resource_id', 'watched_ranges', 'position_ms'];
    protected $casts = ['watched_ranges' => 'array', 'position_ms' => 'integer'];
}
