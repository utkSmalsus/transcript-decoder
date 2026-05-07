<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'index.php';

@ini_set('max_execution_time', '0');
@set_time_limit(0);

header('Content-Type: text/vtt; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nMethod not allowed. Use POST.\n";
    exit;
}

$rawBody = (string) file_get_contents('php://input');
$payload = json_decode($rawBody, true);

$input = null;

// Prefer JSON { "input": "..." }, but if the body isn't JSON, treat the raw body as input.
if (is_array($payload) && isset($payload['input']) && is_string($payload['input'])) {
    $input = $payload['input'];
} else {
    $maybeRaw = trim($rawBody);
    if ($maybeRaw !== '') {
        $input = $maybeRaw;
        $payload = [];
    }
}

if (!is_string($input) || trim($input) === '') {
    http_response_code(400);
    echo "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nSend JSON {\"input\": \"...\"} or raw base64 in the request body.\n";
    exit;
}

$writeDecodedFile = isset($payload['write_decoded_file']) ? (bool) $payload['write_decoded_file'] : true;
$writeFinalTranscript = isset($payload['write_final_transcript']) ? (bool) $payload['write_final_transcript'] : true;

try {
    ob_start();
    $result = runExtractionFromRaw($input, $writeDecodedFile, $writeFinalTranscript);
    ob_end_clean();

    if (($result['success'] ?? false) !== true) {
        http_response_code(422);
        $error = (string) ($result['message'] ?? 'Failed to extract transcript.');
        echo "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\n{$error}\n";
        exit;
    }

    $source = (string) ($result['source'] ?? '');

    if ($source === 'vtt') {
        $decodedVttPath = __DIR__ . DIRECTORY_SEPARATOR . 'decoded_output.vtt';
        if (file_exists($decodedVttPath)) {
            $vtt = (string) file_get_contents($decodedVttPath);
            if (trim($vtt) !== '') {
                echo $vtt;
                exit;
            }
        }
    }

    echo transcriptToVtt((string) ($result['transcript'] ?? ''));
} catch (Throwable $e) {
    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code(500);
    $safeError = $e->getMessage();
    echo "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\n{$safeError}\n";
}

function transcriptToVtt(string $text): string
{
    $clean = trim($text);
    if ($clean === '') {
        return "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\n\n";
    }

    return "WEBVTT\n\n00:00:00.000 --> 99:59:59.000\n" . $clean . "\n";
}
