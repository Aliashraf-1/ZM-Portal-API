<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class UploadDiagnostics
{
    public function handle(Request $request, Closure $next): Response
    {
        $provided = $request->header('X-Request-ID');
        $id = is_string($provided) && Str::isUuid($provided) ? strtolower($provided) : (string) Str::uuid();
        $started = microtime(true);
        $context = [
            'request_id' => $id,
            'handler' => $request->route()?->getActionMethod(),
            'module_id' => (int) ($request->route('moduleId') ?? $request->input('module_id', 0)),
        ];
        try {
            $response = $next($request);
            $response->headers->set('X-Request-ID', $id);
            // Only errors and final upload outcomes, not every successful chunk.
            if ($response->getStatusCode() >= 400 || $context['handler'] !== 'uploadChunk') {
                $this->writeDiagnostic('info', 'training_upload_response', $context + [
                    'status' => $response->getStatusCode(),
                    'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
                ]);
            }
            return $response;
        } catch (\Throwable $exception) {
            // Do not log exception messages, uploaded names, headers, body,
            // credentials or document contents in the diagnostic event.
            $this->writeDiagnostic('warning', 'training_upload_exception', $context + [
                'exception_type' => get_class($exception),
                'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
            ]);
            throw $exception;
        }
    }

    private function writeDiagnostic(string $level, string $event, array $context): void
    {
        // Disk/log transport failure must never convert a saved upload into
        // an error response or mask its original failure.
        try {
            Log::log($level, $event, $context);
        } catch (\Throwable) {
            // Diagnostics are best effort; the actual upload result is authoritative.
        }
    }

}
