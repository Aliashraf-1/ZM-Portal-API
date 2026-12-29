<?php

namespace App\Services;

use RuntimeException;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;

/** Extracts page text locally; document metadata and images are never treated as lessons. */
class PdfTextExtractor
{
    public const MAX_FILE_BYTES = 20 * 1024 * 1024;
    private const MAX_PAGES = 200;
    private const MAX_TEXT_CHARACTERS = 200000;

    /** Backward-compatible non-throwing entry point for existing import callers. */
    public function extract(string $pdfBytes): string
    {
        try {
            return $this->extractOrFail($pdfBytes);
        } catch (RuntimeException $exception) {
            return '';
        }
    }

    /** @throws RuntimeException with an actionable, non-sensitive message. */
    public function extractOrFail(string $pdfBytes): string
    {
        if (! str_starts_with($pdfBytes, '%PDF-')) {
            throw new RuntimeException('The file is not a valid PDF.');
        }
        if (strlen($pdfBytes) > self::MAX_FILE_BYTES) {
            throw new RuntimeException('PDF text extraction supports files up to 20 MB. Split this document into smaller PDFs.');
        }

        try {
            $config = new Config();
            $config->setRetainImageContent(false);
            $config->setDecodeMemoryLimit(16 * 1024 * 1024);
            if (method_exists($config, 'setMaxNestingDepth')) $config->setMaxNestingDepth(100);
            $pages = (new Parser([], $config))->parseContent($pdfBytes)->getPages();
        } catch (\Throwable $exception) {
            throw new RuntimeException('The PDF could not be decoded. Upload a valid, unencrypted PDF with selectable text.', 0, $exception);
        }

        if (count($pages) > self::MAX_PAGES) {
            throw new RuntimeException('PDF text extraction supports up to 200 pages. Split this document into smaller PDFs.');
        }
        $text = '';
        foreach ($pages as $page) {
            try {
                $pageText = $page->getText();
            } catch (\Throwable $exception) {
                throw new RuntimeException('A PDF page could not be read. Export the document as a searchable PDF and upload it again.', 0, $exception);
            }
            if (! mb_check_encoding($pageText, 'UTF-8')) {
                throw new RuntimeException('The PDF text encoding is unsupported. Export a searchable UTF-8 PDF and upload it again.');
            }
            $text .= $pageText."\n";
            if (mb_strlen($text) > self::MAX_TEXT_CHARACTERS) {
                throw new RuntimeException('The PDF contains too much text for one import. Split it into shorter documents.');
            }
        }

        $text = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '');
        if ($text === '') {
            throw new RuntimeException('No readable page text was found. Scanned/image-only PDFs need OCR before they can be used.');
        }
        return $text;
    }
}
