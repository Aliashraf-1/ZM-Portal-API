<?php

namespace Tests\Unit;

use App\Services\PdfTextExtractor;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class PdfTextExtractorTest extends TestCase
{
    public function test_real_compressed_pdf_returns_page_text_and_excludes_metadata(): void
    {
        $bytes = file_get_contents(__DIR__.'/../Fixtures/generation-source.pdf');
        $text = (new PdfTextExtractor())->extractOrFail($bytes);
        $this->assertStringContainsString('A buyer must verify land ownership before making a payment.', $text);
        $this->assertStringContainsString('Follow up with the buyer within two working days.', $text);
        $this->assertStringNotContainsString('METADATA_ONLY_NOT_A_SOURCE', $text);
    }

    public function test_a_pdf_without_page_text_does_not_fall_back_to_metadata(): void
    {
        $bytes = file_get_contents(__DIR__.'/../Fixtures/generation-no-text.pdf');
        $this->assertSame('', (new PdfTextExtractor())->extract($bytes));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OCR');
        (new PdfTextExtractor())->extractOrFail($bytes);
    }

    public function test_invalid_pdf_bytes_are_reported_cleanly(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('valid PDF');
        (new PdfTextExtractor())->extractOrFail('<html>not a PDF</html>');
    }

    public function test_oversize_pdf_is_rejected_before_parsing(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('20 MB');
        (new PdfTextExtractor())->extractOrFail('%PDF-'.str_repeat(' ', PdfTextExtractor::MAX_FILE_BYTES));
    }
}
