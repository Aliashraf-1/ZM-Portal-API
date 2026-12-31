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

    /** @return array{path:string,mime_type:string} */
    public function storeUploaded(UploadedFile $file, int $moduleId, string $type, ?string $receiptStem = null): array
    {
        $path = $file->getRealPath();
        // PHP has already received a complete multipart file on disk. A real
        // video temp file is unique to this request and can be published by an
        // atomic non-overwriting link on compatible local filesystems, without
        // reading the whole video into memory or copying it again.
        $canLink = $type === 'video' && is_string($path) && is_uploaded_file($path);
        return $this->storeAssembled($path, $file->getClientOriginalName(), $moduleId, $type, $receiptStem, $canLink);
    }

    /** @return array{path:string,mime_type:string} */
    public function storeAssembled(string $temporaryPath, string $originalName, int $moduleId, string $type, ?string $receiptStem = null, bool $derivedAssembly = false): array
    {
        $details = $this->inspect($temporaryPath, $originalName, $type);
        // Existing URLs never change. Only new operations use the receipt namespace.
        $path = ($receiptStem ?? 'training/'.$moduleId.'/'.Str::uuid()).'.'.$details['extension'];
        $disk = Storage::disk('public');
        if ($disk->exists($path)) {
            // A previous DB transaction may have failed after the new file was stored.
            // Reuse only an exact byte match; never replace any existing object.
            $existing = hash_file('sha256', $disk->path($path));
            $incoming = hash_file('sha256', $temporaryPath);
            if (!$existing || !$incoming || !hash_equals($existing, $incoming)) {
                abort(409, 'The upload reference already contains different bytes. No existing file was changed.');
            }
            return ['path' => $path, 'mime_type' => $details['mime_type']];
        }

        // A completed, validated assembly or unique PHP-upload temp file is
        // immutable during publication. On the same local filesystem, an atomic
        // hard link publishes the exact bytes without another full copy. link() never
        // overwrites an existing destination; hosts that disallow it use the
        // original streamed, size-verified staging path below.
        if ($derivedAssembly && function_exists('link') && config('filesystems.disks.public.driver') === 'local') {
            $disk->makeDirectory(dirname($path));
            $target = $disk->path($path);
            $sourceStat = @stat($temporaryPath);
            $targetStat = @stat(dirname($target));
            if ($sourceStat && $targetStat && $sourceStat['dev'] === $targetStat['dev'] && @link($temporaryPath, $target)) {
                return ['path' => $path, 'mime_type' => $details['mime_type']];
            }
            if ($disk->exists($path)) {
                abort(409, 'The upload reference already exists. No existing file was changed.');
            }
        }

        // The configured public disk is local. Stage a unique file, then publish it
        // only after verifying its complete size. All callers with receipt paths
        // hold the module row lock; random legacy paths cannot collide in practice.
        $staged = $path.'.'.Str::uuid().'.pending';
        $stream = fopen($temporaryPath, 'rb');
        if ($stream === false) throw new \RuntimeException('The assembled upload could not be opened.');
        try {
            try {
                $stored = $disk->writeStream($staged, $stream);
            } finally {
                fclose($stream);
            }
            if (!$stored || $disk->size($staged) !== filesize($temporaryPath)) {
                throw new \RuntimeException('The uploaded file could not be stored completely.');
            }
            if ($disk->exists($path) || !$disk->move($staged, $path)) {
                throw new \RuntimeException('The new upload could not be published safely.');
            }
        } finally {
            // Clean only this operation's unique temporary file, not a published file.
            if ($disk->exists($staged)) $disk->delete($staged);
        }

        return ['path' => $path, 'mime_type' => $details['mime_type']];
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
