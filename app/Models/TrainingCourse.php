<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TrainingCourse extends Model
{
    use HasFactory;

    protected $fillable = [
        'slug', 'title', 'icon', 'short_description', 'hero_heading', 'hero_description',
        'overview', 'estimated_minutes', 'sort_order', 'is_active',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'estimated_minutes' => 'integer', 'sort_order' => 'integer'];
    }

    public function subsections()
    {
        return $this->hasMany(TrainingSubsection::class, 'course_id')->orderBy('sort_order')->orderBy('id');
    }

    public function resources()
    {
        return $this->hasMany(TrainingResource::class, 'course_id')->whereNull('subsection_id')->orderBy('sort_order')->orderBy('id');
    }

    public function allResources()
    {
        return $this->hasMany(TrainingResource::class, 'course_id')->orderBy('sort_order')->orderBy('id');
    }

    public function quiz()
    {
        return $this->hasOne(Quiz::class, 'course_id');
    }

    public function trainingTest()
    {
        return $this->hasOne(TrainingTest::class, 'course_id');
    }

    public function publishedTrainingTest()
    {
        return $this->hasOne(TrainingTest::class, 'course_id')->where('is_published', true);
    }
}
