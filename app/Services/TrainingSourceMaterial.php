<?php

namespace App\Services;

use App\Models\TrainingCourse;
use App\Models\TrainingResource;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class TrainingSourceMaterial
{
    /** @return array<int, array{resource_id:int,title:string,type:string,text:string}> */
    public function collect(TrainingCourse $course, array $resourceIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $resourceIds)));
        if (!$ids) {
            throw ValidationException::withMessages(['resource_ids' => ['Select at least one PDF, video, or transcript source.']]);
        }

        $resources = TrainingResource::query()
            ->where('course_id', $course->id)
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');
        if ($resources->count() !== count($ids)) {
            throw ValidationException::withMessages(['resource_ids' => ['Every selected source must belong to this training module.']]);
        }

        $sources = [];
        $totalLength = 0;
        foreach ($ids as $id) {
            /** @var TrainingResource $resource */
            $resource = $resources->get($id);
            if (!in_array($resource->type, ['pdf', 'video'], true)) {
                throw ValidationException::withMessages(['resource_ids' => ['Only PDF and video resources can be used as question sources.']]);
            }

            $text = trim((string) $resource->transcript_text);
            if ($text === '' && $resource->type === 'pdf' && $resource->file_path) {
                $text = $this->extractPdfText($resource);
            }
            if ($text === '') {
                $kind = $resource->type === 'video' ? 'a transcript' : 'extractable PDF text or a transcript';
                throw ValidationException::withMessages([
                    'resource_ids' => ["“{$resource->title}” has no usable source text. Add {$kind} in the Admin editor and try again."],
                ]);
            }

            $text = mb_substr($text, 0, 40000);
            $textLength = mb_strlen($text);
            if ($totalLength + $textLength > 100000) {
                throw ValidationException::withMessages(['resource_ids' => ['The selected sources exceed the 100,000-character generation limit. Select fewer sources or shorten their transcripts.']]);
            }
            $totalLength += $textLength;
            $sources[] = [
                'resource_id' => (int) $resource->id,
                'title' => (string) $resource->title,
                'type' => (string) $resource->type,
                'text' => $text,
            ];
        }

        if ($totalLength < 80) {
            throw ValidationException::withMessages(['resource_ids' => ['The selected sources contain too little readable text. Add a fuller transcript or select another source.']]);
        }

        return $sources;
    }

    private function extractPdfText(TrainingResource $resource): string
    {
        $diskName = $resource->storage_disk ?: 'public';
        $disk = Storage::disk($diskName);
        if (!$disk->exists($resource->file_path)) return '';

        $binary = trim((string) config('services.training_pdf.pdftotext_binary')) ?: 'pdftotext';
        $executable = (new ExecutableFinder())->find($binary);
        if (!$executable) {
            throw ValidationException::withMessages([
                'resource_ids' => ['PDF text extraction is not available on this server. Install Poppler pdftotext or add transcript text to the resource.'],
            ]);
        }

        try {
            $process = new Process([$executable, '-layout', $disk->path($resource->file_path), '-']);
            $process->setTimeout(45);
            $process->run();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['resource_ids' => ['The selected PDF could not be processed. Add its transcript text in the Admin editor and try again.']]);
        }

        if (!$process->isSuccessful()) {
            throw ValidationException::withMessages(['resource_ids' => ['The selected PDF could not be read. Add its transcript text in the Admin editor and try again.']]);
        }

        return trim($process->getOutput());
    }
}
