<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Quiz extends Model
{
    use HasFactory;

    protected $fillable = ['course_id', 'title', 'passing_percentage', 'is_active', 'generated_at'];

    protected function casts(): array
    {
        return ['passing_percentage' => 'integer', 'is_active' => 'boolean', 'generated_at' => 'datetime'];
    }

    public function course()
    {
        return $this->belongsTo(TrainingCourse::class, 'course_id');
    }

    public function questions()
    {
        return $this->hasMany(QuizQuestion::class, 'quiz_id')->orderBy('sort_order');
    }
}
