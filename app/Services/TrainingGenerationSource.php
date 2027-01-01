<?php

namespace App\Services;

use App\Models\TrainingCourse;
use App\Models\TrainingResource;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Reads only the PDF/video resources explicitly selected by an administrator. */
class TrainingGenerationSource
{
    public function __construct(private readonly PdfTextExtractor $pdfExtractor)
    {
    }

    /**
     * @param list<int> $resourceIds
     * @param list<array{resource_id:int,text:string}> $videoTranscripts
     * @return list<array{resource_id:int,type:string,title:string,text:string}>
     */
    public function collect(TrainingCourse $module, array $resourceIds, array $videoTranscripts = [], ?int $characterLimit = null, bool $useSavedTranscripts = false): array
    {
        $resources = $module->allResources()->whereIn('id', $resourceIds)->get()->keyBy('id');
        if ($resourceIds === [] || $resources->count() !== count($resourceIds)) {
            $this->invalid('source_resource_ids', 'Choose PDF or video resources that belong to this module.');
        }

        $transcripts = [];
        foreach ($videoTranscripts as $index => $transcript) {
            $resourceId = (int) $transcript['resource_id'];
            $resource = $resources->get($resourceId);
            if (! $resource || $resource->type !== 'video' || isset($transcripts[$resourceId])) {
                $this->invalid('video_transcripts.'.$index.'.resource_id', 'Each transcript must belong to a different selected video.');
            }
            $transcripts[$resourceId] = $this->captionText($transcript['text']);
        }

        $sources = [];
        $totalCharacters = 0;
        $maxCharacters = $characterLimit ?? max(1000, min(120000, (int) config('services.openai.max_source_characters', 60000)));

        // Retain the administrator's order. Never append module text, titles, or old questions.
        foreach ($resourceIds as $resourceId) {
            /** @var TrainingResource $resource */
            $resource = $resources->get($resourceId);
            if (! in_array($resource->type, ['pdf', 'video'], true)) {
                $this->invalid('source_resource_ids', 'Only PDFs and videos can be used to generate a test.');
            }

            $analysis = null;
            if ($resource->type === 'pdf') {
                $text = $this->pdfText($resource, $useSavedTranscripts);
            } else {
                // An explicit manual transcript overrides the analysed source.
                // Otherwise prefer completed analysis, including lesson objectives,
                // even when an earlier transcript is already attached to the video.
                $text = $transcripts[$resourceId] ?? '';
                if ($text === '' && $useSavedTranscripts) {
                    $saved = $this->savedVideoSource($resource);
                    $analysis = $saved['analysis'] ?? null;
                    $text = $saved['text'] ?? '';
                }
                if ($text === '') {
                    if ($useSavedTranscripts && $resource->file_path) {
                        if (!app(VideoAnalysisService::class)->ready()) {
                            $this->invalid('video_transcripts', 'Video analysis storage is not prepared on this server. Apply the existing video-analysis migration after verifying a backup.');
                        }
                        $this->invalid('video_transcripts', 'Video analysis for “'.$resource->title.'” is not ready. Generate again using the updated assessment interface to analyze the uploaded video automatically, or resume its saved analysis. No manual transcript is required for supported uploaded videos.');
                    }
                    $this->invalid('video_transcripts', 'Add the actual transcript or captions for “'.$resource->title.'”. A video URL or title does not contain the lesson content.');
                }
            }

            $text = $this->normalizeText($text);
            if (! $this->hasReadableLessonText($text)) {
                $this->invalid('source_resource_ids', '“'.$resource->title.'” does not contain enough readable lesson text. For a scanned PDF, upload a searchable PDF after OCR; for a video, provide its transcript.');
            }

            $totalCharacters += mb_strlen($text);
            if ($totalCharacters > $maxCharacters) {
                $this->invalid('source_resource_ids', 'The selected source text is too long for one generation. Choose fewer resources or upload a shorter PDF/transcript (maximum '.$maxCharacters.' characters).');
            }

            $sources[] = [
                'resource_id' => (int) $resource->id,
                'type' => $resource->type,
                'title' => (string) $resource->title,
                'text' => $text,
            ] + ($analysis ? ['analysis' => $analysis['analysis']] : []);
        }

        return $sources;
    }

    /**
     * Use precisely the same source-readiness rule for both the generation
     * endpoint and the video-analysis status endpoint. An incomplete analysis,
     * URL, title, or empty caption is never treated as completed lesson evidence.
     */
    public function savedVideoSource(TrainingResource $resource): ?array
    {
        if ($resource->type !== 'video') return null;
        $cached = app(VideoAnalysisService::class)->cached($resource);
        if ($cached && $this->hasReadableLessonText((string) $cached['transcript'])) {
            return ['text' => (string) $cached['transcript'], 'analysis' => $cached, 'kind' => 'analysis'];
        }
        $text = $this->captionText((string) $resource->transcript_text);
        if ($this->hasReadableLessonText($text)) return ['text' => $text, 'kind' => 'transcript'];
        return null;
    }

    private function hasReadableLessonText(string $text): bool
    {
        if (!mb_check_encoding($text, 'UTF-8')) return false;
        // Do not mistake URLs, provenance labels, or timestamps for evidence.
        $readable = preg_replace('~https?://\S+|\[\d{1,3}:\d{2}(?::\d{2})?\]|\[AI-observed visual evidence; verify against the original video\]~iu', '', $text) ?? '';
        $readable = trim(preg_replace('/\s+/u', ' ', $readable) ?? '');
        preg_match_all('/[\p{L}\p{N}]+/u', $readable, $words);
        return mb_strlen($readable) >= 60 && count($words[0] ?? []) >= 8;
    }

    private function pdfText(TrainingResource $resource, bool $allowOcr = false): string
    {
        $path = (string) $resource->file_path;
        // file_path is read from the owned DB record, never supplied by this request.
        // Support both current training/{id}/ and legacy training/{slug}/ uploads.
        if ($path === '') {
            $this->invalid('source_resource_ids', 'Upload “'.$resource->title.'” as a PDF resource first. External PDF links are not downloaded for AI generation.');
        }
        if (! str_starts_with($path, 'training/') || preg_match('~(?:^|/)\.\.(?:/|$)|[\\\\\x00]|://~', $path)) {
            $this->invalid('source_resource_ids', 'The selected PDF has an invalid storage path. Upload the document again.');
        }
        $diskName = $resource->storage_disk ?: 'public';
        if (!in_array($diskName, ['local', 'public'], true)) {
            $this->invalid('source_resource_ids', 'The selected PDF storage location is unavailable.');
        }

        $maxBytes = max(1024, min(PdfTextExtractor::MAX_FILE_BYTES, (int) config('services.openai.max_pdf_bytes', PdfTextExtractor::MAX_FILE_BYTES)));
        $stream = null;
        try {
            $disk = Storage::disk($diskName);
            if (! $disk->exists($path)) {
                $this->invalid('source_resource_ids', 'The file for “'.$resource->title.'” is missing. Upload the PDF again.');
            }
            if ($disk->size($path) > $maxBytes) {
                $this->invalid('source_resource_ids', '“'.$resource->title.'” is too large for text extraction. Use a PDF smaller than '.round($maxBytes / 1048576, 1).' MB.');
            }
            $stream = $disk->readStream($path);
            if (! is_resource($stream)) {
                $this->invalid('source_resource_ids', 'The selected PDF could not be read from storage.');
            }
            $bytes = stream_get_contents($stream, $maxBytes + 1);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $this->invalid('source_resource_ids', 'The selected PDF could not be read from storage. Check that the file is still available.');
        } finally {
            if (is_resource($stream)) fclose($stream);
        }

        if (! is_string($bytes) || strlen($bytes) > $maxBytes || ! str_starts_with($bytes, '%PDF-')) {
            $this->invalid('source_resource_ids', 'The selected file is not a readable PDF within the extraction size limit.');
        }

        try {
            return $this->pdfExtractor->extractOrFail($bytes);
        } catch (\RuntimeException $exception) {
            if ($allowOcr && config('services.openai.ocr_enabled',false) && str_contains($exception->getMessage(), 'Scanned/image-only PDFs need OCR')) {
                try { return app(AiPdfOcr::class)->extract($bytes); }
                catch (\RuntimeException $ocrError) { $this->invalid('source_resource_ids', $ocrError->getMessage()); }
            }
            $this->invalid('source_resource_ids', '“'.$resource->title.'”: '.$exception->getMessage());
        }
    }

    /** Accept plain text, WebVTT, or SRT; discard caption markup, timing, and cue IDs. */
    private function captionText(string $text): string
    {
        $text = ltrim(str_replace(["\r\n", "\r"], "\n", $text), "\xEF\xBB\xBF");
        if (! str_contains($text, '-->') && ! str_starts_with($text, 'WEBVTT')) {
            return $this->normalizeText($text);
        }

        $lines = [];
        foreach (preg_split('/\n\s*\n/u', $text) ?: [] as $block) {
            $block = trim($block);
            if ($block === '' || preg_match('/^(WEBVTT|NOTE|STYLE|REGION)(?:\s|$)/u', $block)) continue;
            $cue = preg_split('/\n/u', $block) ?: [];
            $timeIndex = null;
            foreach ($cue as $index => $line) {
                if (str_contains($line, '-->')) {
                    $timeIndex = $index;
                    break;
                }
            }
            if ($timeIndex === null) continue;
            $caption = $this->normalizeText(implode(' ', array_slice($cue, $timeIndex + 1)), true);
            if ($caption !== '' && end($lines) !== $caption) $lines[] = $caption;
        }

        return implode(' ', $lines);
    }

    private function normalizeText(string $text, bool $captionMarkup = false): string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            $this->invalid('source_resource_ids', 'The source text could not be decoded. Use a searchable PDF or a UTF-8 transcript.');
        }
        if ($captionMarkup) $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
