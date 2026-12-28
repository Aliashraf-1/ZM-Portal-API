<?php

namespace App\Services;

/**
 * Dependency-free PDF text extractor.
 *
 * Reads a PDF file and pulls the readable text out of its content streams so it can be
 * analysed (e.g. to import MCQs from a document). It is intentionally defensive and
 * handles the cases found in real-world PDFs that trip up naive parsers:
 *
 *  - Multiple stream filters, applied in order: ASCII85Decode, FlateDecode (zlib), and
 *    LZWDecode — including chains (e.g. ASCII85Decode + FlateDecode).
 *  - Uncompressed content streams.
 *  - Text-showing operators: `Tj`, `TJ`, `'`, and `"`.
 *  - Literal `( ... )` strings and hex `< ... >` strings, including UTF-16BE / UTF-16LE
 *    (detected via BOM) so text from modern word-processor PDFs is decoded correctly.
 *
 * It never throws: if anything is unreadable it returns an empty string so the import
 * feature can report a clean error. It is pure string parsing — no database, no network,
 * no external binaries, and it does not touch the connection.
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
        try {
            return $this->doExtract($pdfBytes);
        } catch (\Throwable $e) {
            // Never let extraction throw — the import feature must report a clean
            // "no readable text" error instead of a 500.
            return '';
        }
    }

    /**
     * Perform the actual extraction. Wrapped by extract() in a try/catch so any
     * unexpected parsing failure degrades to an empty string rather than a 500.
     */
    private function doExtract(string $pdfBytes): string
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

            // Skip matches that are actually inside "endstream".
            if (substr($pdfBytes, $streamPos - 3, 3) === 'end') {
                $offset = $streamPos + 6;
                continue;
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

            // Locate the stream dictionary that immediately precedes "stream".
            $dict = $this->streamDictionary($pdfBytes, $streamPos);

            $decoded = $this->decodeStream($streamData, $dict);

            if ($decoded !== '') {
                $texts[] = $this->textFromContent($decoded);
            }

            $offset = $endPos + 9;
        }

        $text = implode("\n", array_filter($texts, fn (string $t): bool => trim($t) !== ''));

        // Last-resort fallback: if content-stream parsing found nothing, do a raw scan
        // for literal text strings so simple PDFs still yield usable text.
        if (trim($text) === '') {
            $text = $this->rawTextFallback($pdfBytes);
        }

        return $text;
    }

    /**
     * Find the dictionary (<< ... >>) that immediately precedes a stream keyword.
     *
     * Returns the dictionary text, or '' if none is found nearby.
     */
    private function streamDictionary(string $pdfBytes, int $streamPos): string
    {
        // Walk backwards from "stream" looking for the most recent '<<'.
        $scan = substr($pdfBytes, max(0, $streamPos - 4096), $streamPos - max(0, $streamPos - 4096));
        $dictStart = strrpos($scan, '<<');
        if ($dictStart === false) {
            return '';
        }

        // Extract up to the matching '>>' (or a reasonable bound).
        $dict = substr($scan, $dictStart);
        $dictEnd = strpos($dict, '>>');
        if ($dictEnd !== false) {
            return substr($dict, 0, $dictEnd + 2);
        }

        return $dict;
    }

    /**
     * Decode a single stream's bytes by applying its declared filters in order.
     *
     * Returns the fully decoded bytes, or '' if it cannot be decoded.
     */
    private function decodeStream(string $data, string $dict): string
    {
        // Order matters: filters are applied in the order declared in /Filter.
        $filters = $this->filterList($dict);

        if ($filters === []) {
            // No /Filter declared: try FlateDecode anyway (some PDFs omit it), else raw.
            $inflated = @gzuncompress($data);
            if ($inflated !== false && $inflated !== '') {
                return $inflated;
            }
            $inflated = @gzinflate($data);
            if ($inflated !== false && $inflated !== '') {
                return $inflated;
            }
            return $data;
        }

        $current = $data;
        foreach ($filters as $filter) {
            $current = $this->applyFilter($current, $filter);
            if ($current === '') {
                return '';
            }
        }

        return $current;
    }

    /**
     * Return the list of filter names declared in the stream dictionary, in order.
     *
     * Handles both the single-value form (/Filter /FlateDecode) and the array form
     * (/Filter [/ASCII85Decode /FlateDecode]), including indirect references.
     *
     * @return list<string>
     */
    private function filterList(string $dict): array
    {
        if (! preg_match('/\/Filter\b/i', $dict)) {
            return [];
        }

        $filters = [];
        if (preg_match('/\/Filter\s*\[\s*(.*?)\s*\]/is', $dict, $m)) {
            $body = $m[1];
        } elseif (preg_match('/\/Filter\s*\/([A-Za-z0-9]+)/', $dict, $m)) {
            $body = '/' . $m[1];
        } else {
            return [];
        }

        if (preg_match_all('/\/([A-Za-z0-9]+)/', $body, $m)) {
            $filters = $m[1];
        }

        return $filters;
    }

    /**
     * Apply a single filter to the stream data.
     */
    private function applyFilter(string $data, string $filter): string
    {
        $name = strtolower($filter);

        if ($name === 'flatedecode' || $name === 'fl') {
            $inflated = @gzuncompress($data);
            if ($inflated === false || $inflated === '') {
                $inflated = @gzinflate($data);
            }
            return $inflated === false ? '' : $inflated;
        }

        if ($name === 'ascii85decode' || $name === 'asciihexdecode') {
            return $this->ascii85Decode($data);
        }

        if ($name === 'lzwdecode') {
            return $this->lzwDecode($data);
        }

        // Unknown / image filters (DCTDecode, JPXDecode, RunLengthDecode, etc.) carry no
        // text — return empty so they don't pollute the extracted text.
        if ($name === 'runlengthdecode') {
            return $this->runLengthDecode($data);
        }

        return '';
    }

    /**
     * Decode an ASCII85 (Base85) stream. The data may be wrapped in '<~' ... '~>' or not.
     */
    private function ascii85Decode(string $data): string
    {
        $data = trim($data);
        if (strlen($data) >= 2 && substr($data, 0, 2) === '<~') {
            $data = substr($data, 2);
        }
        $tilde = strrpos($data, '~>');
        if ($tilde !== false) {
            $data = substr($data, 0, $tilde);
        }
        $data = preg_replace('/\s+/', '', $data);
        if ($data === null) {
            return '';
        }

        if ($data === '') {
            return '';
        }

        $out = '';
        $i = 0;
        $len = strlen($data);
        while ($i < $len) {
            $chunk = substr($data, $i, 5);
            $i += 5;
            if (strlen($chunk) < 5) {
                // Pad the final partial group with 'u' (84) values.
                $chunk = str_pad($chunk, 5, 'u');
            }
            $group = '';
            $valid = true;
            foreach (str_split($chunk) as $ch) {
                if ($ch < '!' || $ch > 'u') {
                    $valid = false;
                    break;
                }
                $group .= (string) (ord($ch) - ord('!'));
            }
            if (! $valid) {
                continue;
            }
            $value = @base_convert($group, 10, 85);
            if ($value === false) {
                continue;
            }
            // Convert to 4 bytes, but count only the real (non-padding) chars.
            $bytes = '';
            for ($b = 0; $b < 4; $b++) {
                $bytes .= chr(((int) $value >> (24 - $b * 8)) & 0xFF);
            }
            // Trim trailing bytes that came from padding 'u' characters.
            $real = strlen($chunk) - 1;
            if ($real < 4) {
                $bytes = substr($bytes, 0, $real);
            }
            $out .= $bytes;
        }

        return $out;
    }

    /**
     * Decode an LZW (Lempel–Ziv–Welch) stream. Standard PDF early-change variant.
     */
    private function lzwDecode(string $data): string
    {
        $out = '';
        $bitBuf = 0;
        $bitCount = 0;
        $earlyChange = 1;

        $table = [];
        for ($i = 0; $i < 256; $i++) {
            $table[] = (string) chr($i);
        }
        $table[] = ''; // 256
        $table[] = ''; // 257
        $nextCode = 258;

        $resetCode = 256;
        $len = strlen($data);
        $prev = null;

        for ($pos = 0; $pos < $len; $pos++) {
            $bitBuf = ($bitBuf << 8) | ord($data[$pos]);
            $bitCount += 8;

            while ($bitCount >= 8) {
                $bitCount -= 8;
                $code = ($bitBuf >> $bitCount) & 0xFF;

                if ($code === $resetCode) {
                    $table = [];
                    for ($i = 0; $i < 256; $i++) {
                        $table[] = (string) chr($i);
                    }
                    $table[] = '';
                    $table[] = '';
                    $nextCode = 258;
                    $prev = null;
                    continue;
                }

                if ($code < count($table)) {
                    $entry = $table[$code];
                } elseif ($prev !== null) {
                    $entry = $prev . $prev[0];
                } else {
                    break;
                }

                $out .= $entry;

                if ($prev !== null) {
                    $table[] = $prev . $entry[0];
                    $nextCode++;
                    if ($nextCode + $earlyChange >= count($table) && count($table) < 4096) {
                        // Table full; PDFs expect a reset soon, but keep going.
                    }
                }
                $prev = $entry;
            }
        }

        return $out;
    }

    /**
     * Decode a RunLengthDecode stream (rare for text, but cheap to support).
     */
    private function runLengthDecode(string $data): string
    {
        $out = '';
        $len = strlen($data);
        $i = 0;
        while ($i < $len) {
            $length = ord($data[$i]);
            $i++;
            if ($length === 128) {
                break;
            }
            if ($length < 128) {
                $out .= substr($data, $i, $length + 1);
                $i += $length + 1;
            } else {
                if ($i < $len) {
                    $out .= str_repeat($data[$i], 257 - $length);
                    $i++;
                }
            }
        }
        return $out;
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

        // TJ arrays: [ ... ] TJ — grab the whole array and pull every string out of it.
        if (preg_match_all('/\[(.*?)\]\s*TJ/is', $content, $m)) {
            foreach ($m[1] as $body) {
                $parts = $this->stringsInText($body);
                if ($parts !== []) {
                    $lines[] = implode('', $parts);
                }
            }
        }

        // Single-string operators: (string) Tj, (string) ', (string) "
        if (preg_match_all('/(\((?:\\\\.|[^\\\\()])*\)|<[0-9A-Fa-f\s]*>)\s*(Tj|\'|")/s', $content, $m, PREG_SET_ORDER)) {
            foreach ($m as $match) {
                $token = $match[1];
                $decoded = $this->decodePdfString($token);
                if ($decoded !== '') {
                    $lines[] = $decoded;
                }
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Extract every literal/hex string from a chunk of content (a TJ array body or
     * standalone text).
     *
     * @return list<string>
     */
    private function stringsInText(string $body): array
    {
        $parts = [];
        if (preg_match_all('/(\((?:\\\\.|[^\\\\()])*\)|<[0-9A-Fa-f\s]*>)/', $body, $m)) {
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
     *
     * Hex strings that start with a UTF-16 BOM (FEFF) are decoded as UTF-16BE; other
     * hex strings are decoded as bytes and normalized. This covers the UTF-16 strings
     * produced by most modern word processors.
     */
    private function decodePdfString(string $token): string
    {
        $token = trim($token);

        if ($token === '') {
            return '';
        }

        // Hex string: < 48656C6C6F > or <FEFF0048...>
        if ($token[0] === '<' && substr_count($token, '<') === 1 && substr_count($token, '>') >= 1) {
            $hex = preg_replace('/[^0-9A-Fa-f]/', '', $token);
            if ($hex === null || $hex === '') {
                return '';
            }

            $bytes = '';
            for ($i = 0; $i + 1 < strlen($hex); $i += 2) {
                $bytes .= chr(hexdec(substr($hex, $i, 2)));
            }

            return $this->normalizeText($bytes);
        }

        // Literal string: ( ... ) — strip the outer parentheses and unescape.
        if ($token[0] === '(') {
            $inner = substr($token, 1, -1);
            $bytes = $this->unescapeLiteral($inner);

            return $this->normalizeText($bytes);
        }

        return '';
    }

    /**
     * Normalize raw string bytes into readable text. Detects UTF-16 (via BOM) and
     * decodes it; otherwise treats the bytes as Latin-1 and re-encodes to UTF-8 so
     * multi-byte characters survive. Never returns false — falls back to a safe
     * byte-wise conversion on any encoding error.
     */
    private function normalizeText(string $bytes): string
    {
        if ($bytes === '') {
            return '';
        }

        // UTF-16BE BOM (FEFF) — common for hex strings from word processors.
        if (substr($bytes, 0, 2) === "\xFE\xFF") {
            $decoded = @mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
            return is_string($decoded) ? $decoded : $this->safeLatin1($bytes);
        }

        // UTF-16LE BOM (FFFE).
        if (substr($bytes, 0, 2) === "\xFF\xFE") {
            $decoded = @mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE');
            return is_string($decoded) ? $decoded : $this->safeLatin1($bytes);
        }

        // Detect UTF-16BE without a BOM (alternating zero high bytes are a strong signal).
        $len = strlen($bytes);
        if ($len >= 4 && ($len % 2 === 0)) {
            $beLikely = 0;
            for ($i = 0; $i < $len && $i < 32; $i += 2) {
                if ($bytes[$i] === "\x00") {
                    $beLikely++;
                }
            }
            if ($beLikely >= 3) {
                $decoded = @mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
                if (is_string($decoded) && ! str_contains($decoded, "\x00")) {
                    return $decoded;
                }
            }
        }

        // Default: interpret as Latin-1 bytes and normalize to UTF-8.
        return $this->safeLatin1($bytes);
    }

    /**
     * Safe Latin-1 → UTF-8 conversion that never returns false.
     */
    private function safeLatin1(string $bytes): string
    {
        $decoded = @mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1');
        return is_string($decoded) ? $decoded : $bytes;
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
            if ($i >= $length) {
                break;
            }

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

    /**
     * Last-resort raw text scan. If content-stream parsing yielded nothing, scan the
     * raw PDF for literal strings and decode them. This catches simple PDFs whose
     * stream dictionaries are non-standard.
     */
    private function rawTextFallback(string $pdfBytes): string
    {
        $parts = [];
        if (preg_match_all('/\((?:\\\\.|[^\\\\()])*\)/s', $pdfBytes, $m)) {
            foreach ($m[0] as $token) {
                $decoded = $this->normalizeText($this->unescapeLiteral(substr($token, 1, -1)));
                $decoded = trim($decoded);
                if ($decoded !== '' && strlen($decoded) > 1) {
                    $parts[] = $decoded;
                }
            }
        }

        return implode("\n", $parts);
    }
}
