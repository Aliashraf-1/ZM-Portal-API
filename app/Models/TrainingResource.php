<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class TrainingResource extends Model
{
    use HasFactory;

    protected $fillable = ['course_id', 'subsection_id', 'type', 'title', 'url', 'file_path', 'mime_type', 'sort_order', 'metadata'];

    protected function casts(): array
    {
        return ['metadata' => 'array', 'sort_order' => 'integer'];
    }

    protected $appends = ['public_url'];

    public function getPublicUrlAttribute(): ?string
    {
        if ($this->file_path) return Storage::disk('public')->url($this->file_path);
        return $this->url;
    }

    public function course()
    {
        return $this->belongsTo(TrainingCourse::class, 'course_id');
    }

    public function subsection()
    {
        return $this->belongsTo(TrainingSubsection::class, 'subsection_id');
    }
}
