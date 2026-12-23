<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingResource;
use Illuminate\Http\BinaryFileResponse;
use Illuminate\Support\Facades\Storage;

class TrainingResourceAccessController extends Controller
{
    public function content(int $resourceId): BinaryFileResponse
    {
        $resource = TrainingResource::findOrFail($resourceId);
        abort_if(!$resource->file_path, 404, 'This resource has no uploaded file.');

        $disk = Storage::disk($resource->storage_disk ?: 'public');
        abort_unless($disk->exists($resource->file_path), 404, 'The uploaded resource is unavailable.');
        $path = $disk->path($resource->file_path);
        abort_unless(is_file($path), 404, 'The uploaded resource is unavailable.');

        $filename = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename((string) $resource->title)) ?: 'training-resource';
        $response = response()->file($path, [
            'Content-Type' => $resource->mime_type ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setPrivate();

        return $response;
    }
}
