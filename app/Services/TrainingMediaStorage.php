<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TrainingMediaStorage
{
    /** @var array<string, array<string, array<int, string>>> */
    private const ALLOWED = [
        'video' => [
            'mp4' => ['video/mp4', 'application/mp4'],
            'webm' => ['video/webm'],
            'ogg' => ['video/ogg', 'application/ogg'],
            'ogv' => ['video/ogg', 'application/ogg'],
        ],
        'pdf' => [
            'pdf' => ['application/pdf'],
        ],
        'image' => [
            'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png' => ['image/png'],
            'webp' => ['image/webp'],
            'gif' => ['image/gif'],
            'avif' => ['image/avif'],
        ],
    ];

    /** @return array{path:string,mime_type:string,storage_disk:string} */
    public function storeUploaded(UploadedFile $file, int $moduleId, string $type): array
    {
        $details = $this->inspect($file->getRealPath(), $file->getClientOriginalName(), $type);
        $name = Str::uuid().'.'.$details['extension'];
        $path = $file->storeAs('training/'.$moduleId, $name, 'local');
        if (!$path) throw new \RuntimeException('The uploaded file could not be stored. Check Hostinger storage permissions.');

        return ['path' => $path, 'mime_type' => $details['mime_type'], 'storage_disk' => 'local'];
    }

    /** @return array{path:string,mime_type:string,storage_disk:string} */
    public function storeAssembled(string $temporaryPath, string $originalName, int $moduleId, string $type): array
    {
        $details = $this->inspect($temporaryPath, $originalName, $type);
        $path = 'training/'.$moduleId.'/'.Str::uuid().'.'.$details['extension'];
        $stream = fopen($temporaryPath, 'rb');
        if ($stream === false) throw new \RuntimeException('The assembled upload could not be opened.');
        try {
            $stored = Storage::disk('local')->writeStream($path, $stream);
        } finally {
            fclose($stream);
        }
        if (!$stored) throw new \RuntimeException('The uploaded file could not be stored. Check Hostinger storage permissions.');

        return ['path' => $path, 'mime_type' => $details['mime_type'], 'storage_disk' => 'local'];
    }

    /** @return array{extension:string,mime_type:string} */
    private function inspect(string|false $path, string $originalName, string $type): array
    {
        if (!$path || !is_file($path)) {
            throw ValidationException::withMessages(['file' => ['The uploaded file is not available for inspection.']]);
        }

        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $allowedTypes = self::ALLOWED[$type] ?? [];
        if (!isset($allowedTypes[$extension])) {
            throw ValidationException::withMessages(['file' => ['Choose an MP4, WebM, or Ogg video; a PDF; or a supported image file.']]);
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path) ?: 'application/octet-stream';
        if (!in_array($mime, $allowedTypes[$extension], true)) {
            throw ValidationException::withMessages(['file' => ['The file content does not match its file extension or selected type.']]);
        }

        return ['extension' => $extension, 'mime_type' => $mime];
    }
}
