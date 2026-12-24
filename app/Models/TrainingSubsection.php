<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TrainingSubsection extends Model
{
    use HasFactory;

    protected $fillable = ['course_id', 'slug', 'title', 'content', 'section_type', 'callout_tone', 'estimated_minutes', 'sort_order', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'estimated_minutes' => 'integer', 'sort_order' => 'integer'];
    }

    public function course()
    {
        return $this->belongsTo(TrainingCourse::class, 'course_id');
    }

    public function resources()
    {
        return $this->hasMany(TrainingResource::class, 'subsection_id')->orderBy('sort_order')->orderBy('id');
    }
}
