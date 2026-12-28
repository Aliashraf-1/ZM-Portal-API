<?php

namespace App\Services;

/**
 * Lightweight, dependency-free PDF text extractor.
 *
 * Reads a PDF file and pulls the readable text out of its content streams so it can be
 * analysed (e.g. to import MCQs from a document). It handles the common cases found in
 * real-world text PDFs:
 *
 *  - FlateDecode (zlib) compressed content streams — the standard for most PDFs.
 *  - Uncompressed content streams.
 *  - Text shown with the `Tj` (single string) and `TJ` (array of strings) operators,
 *    plus the `'` and `"` operators.
 *
 * It is intentionally defensive: if anything is unreadable it returns an empty string
 * rather than throwing, so the import feature can report a clean error instead of a 500.
 * It never writes to the database or touches the connection — it is pure string parsing.
 */
class PdfTextExtractor
{
    /**
     * Extract all readable text from a PDF file's raw bytes.
     *
     * @return string The concatenated text, with one line per text block.
     */
    public function extract(string $pdfBytes): string
    {
        if ($pdfBytes === '' || strlen($pdfBytes) < 8) {
            return '';
        }

        // A PDF must start with the %PDF- marker. Bail early on anything else.
        if (substr($pdfBytes, 0, 5) !== '%PDF-') {
            return '';
        }

        $texts = [];

        // Find every stream...endstream block. Content streams hold the page drawing
        // operations, including the text.
        $offset = 0;
        $length = strlen($pdfBytes);
        while ($offset < $length) {
            $streamPos = strpos($pdfBytes, 'stream', $offset);
            if ($streamPos === false) {
                break;
            }

            // The stream data begins after the "stream" keyword and its EOL marker.
            $dataStart = $streamPos + 6;
            if ($dataStart < $length && $pdfBytes[$dataStart] === "\r") {
                $dataStart++;
            }
            if ($dataStart < $length && $pdfBytes[$dataStart] === "\n") {
                $dataStart++;
            }

            $endPos = strpos($pdfBytes, 'endstream', $dataStart);
            if ($endPos === false) {
                break;
            }

            $streamData = substr($pdfBytes, $dataStart, $endPos - $dataStart);
            $decoded = $this->decodeStream($streamData, $pdfBytes, $streamPos);

            if ($decoded !== '') {
                $texts[] = $this->textFromContent($decoded);
            }

            $offset = $endPos + 9;
        }

        return implode("\n", array_filter($texts, fn (string $t): bool => trim($t) !== ''));
    }

    /**
     * Decode a single stream's bytes. Most content streams are FlateDecode (zlib);
     * some are uncompressed. Returns the raw (possibly decompressed) bytes, or ''.
     */
    private function decodeStream(string $data, string $pdfBytes, int $streamPos): string
    {
        // Look backwards from the stream for the dictionary that declares its filter.
        $dictStart = max(0, $streamPos - 2048);
        $dict = substr($pdfBytes, $dictStart, $streamPos - $dictStart);

        if (preg_match('/FlateDecode/i', $dict)) {
            $inflated = @gzuncompress($data);
            if ($inflated !== false && $inflated !== '') {
                return $inflated;
            }
            // Some PDFs use raw deflate (no zlib header). Try that as a fallback.
            $inflated = @gzinflate($data);
            if ($inflated !== false && $inflated !== '') {
                return $inflated;
            }
        }

        // Uncompressed stream: return as-is.
        return $data;
    }

    /**
     * Pull text out of a single decoded content stream.
     *
     * Handles the text-showing operators:
     *  - `(string) Tj`         show a string
     *  - `[(a) -200 (b)] TJ`   show an array of strings (with optional kerning numbers)
     *  - `(string) '`          show a string + newline
     *  - `(string) "`          show a string + newline (with aw/ac params before it)
     */
    private function textFromContent(string $content): string
    {
        $lines = [];

        // Match text-showing operators. The string may be a literal `( ... )` or a
        // hex string `< ... >`. We capture the operator that follows to know the type.
        $pattern = '/(\((?:\\\\.|[^\\\\()])*\)|<[0-9A-Fa-f\s]*>)\s*(Tj|TJ|\'|\")/s';

        if (! preg_match_all($pattern, $content, $matches, PREG_SET_ORDER)) {
            return '';
        }

        foreach ($matches as $match) {
            $token = $match[1];
            $operator = $match[2];

            if ($operator === 'TJ') {
                // Array form: extract every string inside the [...] array. The match above
                // only captured the first string; instead, scan the full array region.
                $arrayStart = strrpos($content, '[', max(0, strpos($content, $token) - 200));
                if ($arrayStart !== false) {
                    $arrayEnd = strpos($content, ']', $arrayStart);
                    if ($arrayEnd !== false) {
                        $arrayBody = substr($content, $arrayStart, $arrayEnd - $arrayStart + 1);
                        $parts = $this->stringsInArray($arrayBody);
                        if ($parts !== []) {
                            $lines[] = implode('', $parts);
                        }
                    }
                }
            } else {
                $lines[] = $this->decodePdfString($token);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Extract every literal/hex string inside a TJ array body.
     *
     * @return list<string>
     */
    private function stringsInArray(string $arrayBody): array
    {
        $parts = [];
        if (preg_match_all('/(\((?:\\\\.|[^\\\\()])*\)|<[0-9A-Fa-f\s]*>)/', $arrayBody, $m)) {
            foreach ($m[1] as $token) {
                $decoded = $this->decodePdfString($token);
                if ($decoded !== '') {
                    $parts[] = $decoded;
                }
            }
        }
        return $parts;
    }

    /**
     * Decode a PDF string token (literal `( ... )` or hex `< ... >`) into plain text.
     */
    private function decodePdfString(string $token): string
    {
        $token = trim($token);

        if ($token === '' ) {
            return '';
        }

        // Hex string: < 48656C6C6F >
        if ($token[0] === '<' && substr_count($token, '<') === 1) {
            $hex = preg_replace('/[^0-9A-Fa-f]/', '', $token);
            if ($hex !== '') {
                $bytes = '';
                for ($i = 0; $i + 1 < strlen($hex); $i += 2) {
                    $bytes .= chr(hexdec(substr($hex, $i, 2)));
                }
                return $bytes;
            }
            return '';
        }

        // Literal string: ( ... ) — strip the outer parentheses and unescape.
        if ($token[0] === '(') {
            $inner = substr($token, 1, -1);
            return $this->unescapeLiteral($inner);
        }

        return '';
    }

    /**
     * Unescape the special characters inside a PDF literal string.
     */
    private function unescapeLiteral(string $inner): string
    {
        // Handle octal escapes (\ddd), line continuations, and the named escapes.
        $result = '';
        $length = strlen($inner);
        for ($i = 0; $i < $length; $i++) {
            $char = $inner[$i];
            if ($char !== '\\') {
                $result .= $char;
                continue;
            }

            $i++;
            if ($i >= $length) break;

            $next = $inner[$i];
            switch ($next) {
                case 'n': $result .= "\n"; break;
                case 'r': $result .= "\r"; break;
                case 't': $result .= "\t"; break;
                case 'b': $result .= "\b"; break;
                case 'f': $result .= "\f"; break;
                case '(': $result .= '('; break;
                case ')': $result .= ')'; break;
                case '\\': $result .= '\\'; break;
                default:
                    // Octal escape: up to 3 octal digits.
                    if (ctype_digit($next)) {
                        $octal = $next;
                        for ($j = 0; $j < 2 && $i + 1 < $length && ctype_digit($inner[$i + 1]); $j++) {
                            $i++;
                            $octal .= $inner[$i];
                        }
                        $result .= chr(octdec($octal));
                    } else {
                        $result .= $next;
                    }
            }
        }
        return $result;
    }
}
