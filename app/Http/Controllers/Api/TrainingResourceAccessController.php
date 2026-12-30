<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\PersonalAccessToken;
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

        $absolutePath = $this->storedFile($resource);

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

    public function playback(Request $request, int $resourceId): JsonResponse
    {
        $resource = TrainingResource::with(['course', 'subsection'])->findOrFail($resourceId);
        abort_unless($resource->type === 'video' && $resource->file_path, 404);
        abort_unless($this->trainingController->isResourceUnlocked($request->user(), $resource), 403, 'This video is locked.');
        $this->storedFile($resource);
        $token = $request->user()->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken && $token->getKey(), 401, 'Sign in again to open the video.');
        // The URL carries no bearer token. An HttpOnly nonce cookie and the
        // still-active issuing access token must accompany the signed request.
        $nonce = Str::random(64);
        $url = URL::temporarySignedRoute('training.video.stream', now()->addHours(3), [
            'resourceId' => $resource->id,
            'tokenId' => $token->id,
            'nonce_hash' => hash('sha256', $nonce),
        ], absolute: false);
        return response()->json(['url' => $url], 200, ['Cache-Control' => 'private, no-store'])
            ->cookie(cookie('zd_video_'.$resource->id, $nonce, 180, '/api/training/media/', null, true, true, false, 'strict'));
    }

    public function videoStream(Request $request, int $resourceId, int $tokenId): BinaryFileResponse
    {
        $nonce = $request->cookie('zd_video_'.$resourceId);
        $digest = $request->query('nonce_hash');
        abort_unless(is_string($nonce) && is_string($digest) && hash_equals($digest, hash('sha256', $nonce)), 403, 'The playback ticket is unavailable.');
        $token = PersonalAccessToken::find($tokenId);
        $user = $token?->tokenable;
        $expiration = config('sanctum.expiration');
        abort_unless($user instanceof User
            && (!$token->expires_at || $token->expires_at->isFuture())
            && (!$expiration || $token->created_at->gt(now()->subMinutes((int) $expiration))), 401, 'The playback session expired.');
        $resource = TrainingResource::with(['course', 'subsection'])->findOrFail($resourceId);
        abort_unless($resource->type === 'video' && $resource->file_path, 404);
        abort_unless($this->trainingController->isResourceUnlocked($user, $resource), 403, 'This video is locked.');
        $absolutePath = $this->storedFile($resource);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($absolutePath);
        abort_unless(in_array($mime, ['video/mp4', 'application/mp4', 'video/webm', 'video/ogg', 'application/ogg'], true), 422, 'The stored file is not a supported video.');
        return new BinaryFileResponse($absolutePath, 200, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store, max-age=0',
            'Vary' => 'Cookie',
            'X-Content-Type-Options' => 'nosniff',
        ], false);
    }

    private function storedFile(TrainingResource $resource): string
    {
        $diskName = $resource->storage_disk ?: 'public';
        $path = (string) $resource->file_path;
        abort_unless(in_array($diskName, ['local', 'public'], true), 404, 'This resource storage location is unavailable.');
        abort_unless(
            str_starts_with($path, 'training/') && !preg_match('~(?:^|/)\.\.(?:/|$)|[\\\\\x00]|://~', $path),
            404,
            'This resource storage location is unavailable.',
        );

        $disk = Storage::disk($diskName);
        $root = realpath($disk->path(''));
        $absolutePath = realpath($disk->path($path));
        abort_unless(
            $root && $absolutePath && str_starts_with($absolutePath, $root.DIRECTORY_SEPARATOR)
                && is_file($absolutePath) && is_readable($absolutePath),
            404,
            'This resource file could not be found. Contact an administrator to check the original upload.',
        );

        return $absolutePath;
    }

}
