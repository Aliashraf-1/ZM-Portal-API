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
        return $this->hasMany(TrainingSubsection::class, 'course_id')->orderBy('sort_order');
    }

    public function resources()
    {
        return $this->hasMany(TrainingResource::class, 'course_id')->whereNull('subsection_id')->orderBy('sort_order');
    }

    public function allResources()
    {
        return $this->hasMany(TrainingResource::class, 'course_id')->orderBy('sort_order');
    }

    public function quiz()
    {
        return $this->hasOne(Quiz::class, 'course_id');
    }

    /**
     * All tests attached to this module, regardless of placement.
     */
    public function trainingTests()
    {
        return $this->hasMany(TrainingTest::class, 'course_id')->orderBy('placement_type')->orderBy('sort_order');
    }

    /**
     * The latest published module test is active. Publishing a replacement does not delete
     * older tests or attempts; an unpublished draft never masks the current assessment.
     */
    public function trainingTest()
    {
        return $this->hasOne(TrainingTest::class, 'course_id')
            ->where('placement_type', 'module')
            ->where('is_published', true)
            ->orderByDesc('id');
    }

    /**
     * A capstone test shown after every module in the sequence is complete (placement_type = final).
     */
    public function finalTest()
    {
        return $this->hasOne(TrainingTest::class, 'course_id')
            ->where('placement_type', 'final')
            ->where('is_published', true)
            ->orderByDesc('id');
    }
}
