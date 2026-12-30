<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class TrainingResource extends Model
{
    use HasFactory;

    protected $fillable = ['course_id', 'subsection_id', 'type', 'source', 'title', 'url', 'file_path', 'mime_type', 'duration_minutes', 'required_minutes', 'sort_order', 'metadata'];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'sort_order' => 'integer',
            'duration_minutes' => 'integer',
            'required_minutes' => 'integer',
        ];
    }

    protected $appends = ['public_url'];

    public function isPrivatePdf(): bool
    {
        return $this->type === 'pdf' && (bool) $this->file_path && ($this->storage_disk ?: 'public') !== 'public';
    }

    public function contentUrl(): ?string
    {
        if ($this->isPrivatePdf()) return '/api/training/resources/'.$this->id.'/content';
        return $this->file_path ? '/storage/'.$this->file_path : $this->url;
    }

    public function getPublicUrlAttribute(): ?string
    {
        if ($this->isPrivatePdf()) return null;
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
