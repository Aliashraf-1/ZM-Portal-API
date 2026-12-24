<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class TrainingResource extends Model
{
    use HasFactory;

    protected $fillable = [
        'course_id', 'subsection_id', 'type', 'source', 'title', 'url', 'file_path', 'storage_disk',
        'mime_type', 'duration_minutes', 'transcript_text', 'sort_order', 'metadata',
    ];

    protected function casts(): array
    {
        return ['metadata' => 'array', 'sort_order' => 'integer', 'duration_minutes' => 'integer'];
    }

    protected $appends = ['public_url'];

    public function getPublicUrlAttribute(): ?string
    {
        if ($this->file_path) {
            $disk = $this->storage_disk ?: 'public';
            return $disk === 'public' ? Storage::disk($disk)->url($this->file_path) : null;
        }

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
