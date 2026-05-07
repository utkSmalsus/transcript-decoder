<?php
/*
=========================================================
MICROSOFT TEAMS TRANSCRIPT EXTRACTOR (PHP)
=========================================================
*/

declare(strict_types=1);

function main(): void
{
    try {
        echo PHP_EOL . "==============================" . PHP_EOL;
        echo "TRANSCRIPT EXTRACTION STARTED" . PHP_EOL;
        echo "==============================" . PHP_EOL . PHP_EOL;

        $base64Path = __DIR__ . DIRECTORY_SEPARATOR . "base64.js";
        if (!file_exists($base64Path)) {
            throw new RuntimeException("Missing input file: base64.js");
        }

        $raw = trim((string) file_get_contents($base64Path));
        $raw = preg_replace('/^[\'"`]/', '', $raw) ?? $raw;
        $raw = preg_replace('/[\'"`];?$/', '', $raw) ?? $raw;

        $result = runExtractionFromRaw($raw, true, true);

        if (($result['success'] ?? false) === true) {
            return;
        }

        echo PHP_EOL;
        echo "=================================================" . PHP_EOL;
        echo "FAILED TO EXTRACT TRANSCRIPT" . PHP_EOL;
        echo "=================================================" . PHP_EOL . PHP_EOL;
        echo ($result['message'] ?? 'Unknown format.') . PHP_EOL . PHP_EOL;
        echo "Possible reasons:" . PHP_EOL;
        echo "- encrypted file" . PHP_EOL;
        echo "- unsupported codec" . PHP_EOL;
        echo "- corrupted binary" . PHP_EOL;
        echo "- not transcript-related data" . PHP_EOL . PHP_EOL;
        echo "=================================================" . PHP_EOL;
    } catch (Throwable $err) {
        fwrite(STDERR, PHP_EOL . "ERROR:" . PHP_EOL . $err . PHP_EOL);
    }
}

function runExtractionFromRaw(string $raw, bool $writeDecodedFile = true, bool $writeFinalTranscript = true): array
{
    $buffer = decodeEverything($raw);

    echo PHP_EOL . "Checking file type..." . PHP_EOL . PHP_EOL;
    $type = detectFileType($buffer);

    if ($type !== null) {
        echo "Detected: " . json_encode($type, JSON_UNESCAPED_SLASHES) . PHP_EOL;
    } else {
        echo "Could not detect exact type" . PHP_EOL;
    }

    $extension = $type['ext'] ?? 'bin';
    $detectedFile = "decoded_output." . $extension;
    if ($writeDecodedFile) {
        file_put_contents($detectedFile, $buffer);
        echo PHP_EOL . "Saved decoded file: " . $detectedFile . PHP_EOL;
    }

    $text = $buffer;
    $jsonTranscript = tryExtractJson($text);
    if ($jsonTranscript !== null) {
        if ($writeFinalTranscript) {
            saveTranscript($jsonTranscript);
        }
        return ['success' => true, 'source' => 'json', 'type' => $type, 'transcript' => $jsonTranscript];
    }

    if (strpos($text, "WEBVTT") !== false) {
        echo PHP_EOL . "Detected VTT transcript" . PHP_EOL;
        $transcript = cleanVtt($text);
        if ($writeFinalTranscript) {
            saveTranscript($transcript);
        }
        return ['success' => true, 'source' => 'vtt', 'type' => $type, 'transcript' => $transcript];
    }

    if (($type['mime'] ?? '') === "video/mp4") {
        echo PHP_EOL . "MP4 detected" . PHP_EOL;
        echo "Running Whisper transcription..." . PHP_EOL;

        $venvWhisper = __DIR__ . DIRECTORY_SEPARATOR . ".venv" . DIRECTORY_SEPARATOR . "bin" . DIRECTORY_SEPARATOR . "whisper";
        $whisperCmd = file_exists($venvWhisper) ? escapeshellarg($venvWhisper) : "whisper";
        // Force VTT output so the API can return VTT cues.
        $cmd = $whisperCmd . " decoded_output.mp4 --model base --output_format vtt --output_dir " . escapeshellarg(__DIR__);
        passthru($cmd, $exitCode);

        if ($exitCode !== 0) {
            throw new RuntimeException("Whisper command failed with exit code {$exitCode}.");
        }

        $whisperVtt = __DIR__ . DIRECTORY_SEPARATOR . "decoded_output.vtt";
        $whisperTxt = __DIR__ . DIRECTORY_SEPARATOR . "decoded_output.txt";

        if (!file_exists($whisperVtt) && !file_exists($whisperTxt)) {
            throw new RuntimeException(
                "Whisper did not produce transcript output. The MP4 likely has no audio stream."
            );
        }

        $transcript = '';
        if (file_exists($whisperVtt)) {
            $transcript = trim((string) file_get_contents($whisperVtt));
        } elseif (file_exists($whisperTxt)) {
            $transcript = trim((string) file_get_contents($whisperTxt));
        }

        if ($writeFinalTranscript && $transcript !== '') {
            saveTranscript($transcript);
        }

        echo "Transcript generated!" . PHP_EOL;
        return ['success' => true, 'source' => 'mp4_whisper', 'type' => $type, 'transcript' => $transcript];
    }

    if (looksLikeText($text)) {
        echo PHP_EOL . "Detected plain text" . PHP_EOL;
        $transcript = cleanTranscript($text);
        if ($writeFinalTranscript) {
            saveTranscript($transcript);
        }
        return ['success' => true, 'source' => 'plain_text', 'type' => $type, 'transcript' => $transcript];
    }

    return ['success' => false, 'message' => 'Unknown format.', 'type' => $type];
}

function decodeEverything(string $raw): string
{
    $current = $raw;

    for ($i = 1; $i <= 3; $i++) {
        $normalized = normalizeBase64Candidate($current);
        if ($normalized !== null && isBase64($normalized)) {
            echo "Detected Base64 Level {$i}" . PHP_EOL;
            $decoded = base64_decode($normalized, true);
            if ($decoded === false) {
                return $current;
            }

            if (isset($decoded[0], $decoded[1]) && ord($decoded[0]) === 0x1f && ord($decoded[1]) === 0x8b) {
                echo "Detected GZIP" . PHP_EOL;
                $unzipped = gzdecode($decoded);
                if ($unzipped !== false) {
                    return $unzipped;
                }
                return $decoded;
            }

            $asText = trim($decoded);
            $current = $asText;

            if (!looksLikeText($asText)) {
                return $decoded;
            }
        } else {
            return $current;
        }
    }

    return $current;
}

function normalizeBase64Candidate(string $value): ?string
{
    $v = trim($value);
    if ($v === '') {
        return null;
    }

    // data:*;base64,AAAA...
    $pos = strripos($v, 'base64,');
    if ($pos !== false) {
        $v = substr($v, $pos + strlen('base64,'));
    }

    // If base64 was sent as form-urlencoded, '+' may become spaces.
    if (str_contains($v, ' ') && !str_contains($v, '+')) {
        $v = str_replace(' ', '+', $v);
    }

    // remove whitespace/newlines
    $v = preg_replace('/\s+/', '', $v) ?? $v;

    // base64url -> base64
    $v = strtr($v, '-_', '+/');

    // add padding if needed
    $pad = strlen($v) % 4;
    if ($pad !== 0) {
        $v .= str_repeat('=', 4 - $pad);
    }

    return $v === '' ? null : $v;
}

function isBase64(string $str): bool
{
    if ($str === '') {
        return false;
    }

    if (!preg_match('/^[A-Za-z0-9+\/=\r\n]+$/', $str)) {
        return false;
    }

    $decoded = base64_decode($str, true);
    if ($decoded === false) {
        return false;
    }

    $reencoded = rtrim(base64_encode($decoded), '=');
    $normalized = rtrim(preg_replace('/\s+/', '', $str) ?? $str, '=');

    return $reencoded === $normalized;
}

function detectFileType(string $buffer): ?array
{
    if (substr($buffer, 4, 4) === "ftyp") {
        return ['ext' => 'mp4', 'mime' => 'video/mp4'];
    }

    if (strpos($buffer, "WEBVTT") === 0 || strpos($buffer, "WEBVTT") !== false) {
        return ['ext' => 'vtt', 'mime' => 'text/vtt'];
    }

    $trimmed = ltrim($buffer);
    if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
        json_decode($trimmed, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return ['ext' => 'json', 'mime' => 'application/json'];
        }
    }

    if (looksLikeText($buffer)) {
        return ['ext' => 'txt', 'mime' => 'text/plain'];
    }

    $tmp = tempnam(sys_get_temp_dir(), 'det_');
    if ($tmp === false) {
        return null;
    }

    file_put_contents($tmp, $buffer);
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($tmp) ?: null;
    @unlink($tmp);

    if ($mime === null) {
        return null;
    }

    $extMap = [
        'video/mp4' => 'mp4',
        'application/json' => 'json',
        'text/plain' => 'txt',
        'text/vtt' => 'vtt',
        'application/gzip' => 'gz',
        'application/octet-stream' => 'bin',
    ];

    return [
        'ext' => $extMap[$mime] ?? 'bin',
        'mime' => $mime,
    ];
}

function tryExtractJson(string $text): ?string
{
    $json = json_decode($text, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return null;
    }

    echo PHP_EOL . "Detected JSON transcript" . PHP_EOL;

    $transcript = '';

    if (is_array($json) && array_is_list($json)) {
        $parts = [];
        foreach ($json as $item) {
            if (is_array($item)) {
                $parts[] = (string) ($item['text'] ?? $item['transcript'] ?? '');
            } else {
                $parts[] = '';
            }
        }
        $transcript = implode(PHP_EOL, $parts);
    } elseif (is_array($json) && isset($json['recognizedPhrases']) && is_array($json['recognizedPhrases'])) {
        $parts = [];
        foreach ($json['recognizedPhrases'] as $phrase) {
            if (is_array($phrase) && isset($phrase['nBest'][0]['display'])) {
                $parts[] = (string) $phrase['nBest'][0]['display'];
            } else {
                $parts[] = '';
            }
        }
        $transcript = implode(PHP_EOL, $parts);
    } elseif (is_array($json) && isset($json['transcript'])) {
        $transcript = (string) $json['transcript'];
    } else {
        $transcript = recursiveTextExtract($json);
    }

    return cleanTranscript($transcript);
}

function recursiveTextExtract(mixed $obj): string
{
    $output = [];
    $walk = function (mixed $value) use (&$walk, &$output): void {
        if (is_string($value)) {
            $output[] = $value;
            return;
        }

        if (is_array($value)) {
            foreach ($value as $v) {
                $walk($v);
            }
        }
    };

    $walk($obj);
    return implode(PHP_EOL, $output);
}

function cleanVtt(string $vtt): string
{
    $text = preg_replace('/WEBVTT/', '', $vtt) ?? $vtt;
    $text = preg_replace('/\d{2}:\d{2}:\d{2}\.\d{3} --> .*$/m', '', $text) ?? $text;
    $text = preg_replace('/<[^>]+>/', '', $text) ?? $text;
    $text = preg_replace('/^\d+$/m', '', $text) ?? $text;
    $text = preg_replace('/\n\s*\n/', "\n", $text) ?? $text;
    return trim($text);
}

function cleanTranscript(string $text): string
{
    $clean = preg_replace('/\d{2}:\d{2}:\d{2}\.\d{3}/', '', $text) ?? $text;
    $clean = preg_replace('/\d{2}:\d{2}:\d{2},\d{3}/', '', $clean) ?? $clean;
    $clean = preg_replace('/-->/', '', $clean) ?? $clean;
    $clean = preg_replace('/<[^>]*>/', '', $clean) ?? $clean;
    $clean = preg_replace('/\[.*?\]/', '', $clean) ?? $clean;
    $clean = preg_replace('/\s+/', ' ', $clean) ?? $clean;
    return trim($clean);
}

function looksLikeText(string $str): bool
{
    if ($str === '') {
        return false;
    }

    $printable = preg_match_all('/[\x20-\x7E]/', $str);
    if ($printable === false) {
        return false;
    }

    return ($printable / strlen($str)) > 0.7;
}

function saveTranscript(string $text): void
{
    file_put_contents("final_transcript.txt", $text);

    echo PHP_EOL;
    echo "=================================================" . PHP_EOL;
    echo "TRANSCRIPT EXTRACTED SUCCESSFULLY" . PHP_EOL;
    echo "=================================================" . PHP_EOL . PHP_EOL;
    echo "Saved:" . PHP_EOL;
    echo "final_transcript.txt" . PHP_EOL . PHP_EOL;
    echo "=================================================" . PHP_EOL;
}

// Kept for parity with the original JS script.
function extractSubtitles(string $mp4File): bool
{
    $cmd = "ffmpeg -y -i " . escapeshellarg($mp4File) . " -map 0:s:0 subtitles.vtt 2>/dev/null";
    exec($cmd, $output, $exitCode);
    return $exitCode === 0;
}

// Kept for parity with the original JS script.
function extractAudio(string $mp4File): bool
{
    $cmd = "ffmpeg -y -i " . escapeshellarg($mp4File) . " audio.wav 2>/dev/null";
    exec($cmd, $output, $exitCode);
    return $exitCode === 0;
}

function checkWhisper(): bool
{
    exec("whisper --help >/dev/null 2>&1", $output, $exitCode);
    return $exitCode === 0;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath((string) $argv[0]) === __FILE__) {
    main();
}
