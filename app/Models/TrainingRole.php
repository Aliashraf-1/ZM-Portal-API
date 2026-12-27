<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrainingRole extends Model
{
    protected $fillable = ['name', 'slug', 'description', 'sort_order'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }

    /**
     * Sections (subsections) this role is allowed to access. Sections with no role assignment
     * are visible to every role.
     */
    public function sections()
    {
        return $this->belongsToMany(TrainingSubsection::class, 'training_role_sections', 'role_id', 'subsection_id')
            ->withTimestamps();
    }
}
