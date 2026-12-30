<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

class TrainingResourceAccessController extends Controller
{
    public function __construct(private readonly TrainingController $trainingController)
    {
    }

    public function content(Request $request, int $resourceId): BinaryFileResponse
    {
        $resource = TrainingResource::with(['course', 'subsection'])->findOrFail($resourceId);
        abort_unless($resource->type === 'pdf' && $resource->file_path, 404, 'This resource has no uploaded PDF.');

        // Authenticate every range/download request and recheck the same access rules
        // as the course view. Knowing a resource ID never grants document access.
        abort_unless(
            $this->trainingController->isResourceUnlocked($request->user(), $resource),
            403,
            'This PDF is not available for your role or current training progress.',
        );

        $diskName = $resource->storage_disk ?: 'public';
        $path = (string) $resource->file_path;
        abort_unless(in_array($diskName, ['local', 'public'], true), 404, 'This PDF storage location is unavailable.');
        abort_unless(
            str_starts_with($path, 'training/') && !preg_match('~(?:^|/)\.\.(?:/|$)|[\\\\\x00]|://~', $path),
            404,
            'This PDF storage location is unavailable.',
        );

        $disk = Storage::disk($diskName);
        $root = realpath($disk->path(''));
        $absolutePath = realpath($disk->path($path));
        abort_unless(
            $root && $absolutePath && str_starts_with($absolutePath, $root.DIRECTORY_SEPARATOR)
                && is_file($absolutePath) && is_readable($absolutePath),
            404,
            'This PDF file could not be found. Contact an administrator to check the original upload.',
        );

        // Never return an HTML/error document under application/pdf based only on its
        // filename or stale database MIME metadata. PDF.js handles deeper PDF parsing.
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($absolutePath);
        abort_unless($mime === 'application/pdf', 422, 'The stored file is not a readable PDF. Contact an administrator to replace the document.');

        $filename = Str::limit(Str::slug(pathinfo((string) $resource->title, PATHINFO_FILENAME)) ?: 'training-document', 120, '').'.pdf';
        $response = new BinaryFileResponse($absolutePath, 200, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Vary' => 'Authorization',
            'X-Content-Type-Options' => 'nosniff',
        ], false);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $filename);

        // Symfony supplies safe GET/HEAD handling and Content-Range/206 support.
        return $response;
    }
}
