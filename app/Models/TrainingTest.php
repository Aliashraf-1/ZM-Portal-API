<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrainingTest extends Model
{
    protected $fillable = ['course_id', 'title', 'description', 'pass_percentage'];

    protected function casts(): array
    {
        return ['pass_percentage' => 'integer'];
    }

    public function course()
    {
        return $this->belongsTo(TrainingCourse::class, 'course_id');
    }

    public function questions()
    {
        return $this->hasMany(TrainingQuestion::class, 'training_test_id')->orderBy('sort_order')->orderBy('id');
    }
}
