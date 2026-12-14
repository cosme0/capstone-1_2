<?php
declare(strict_types=1);

require_once __DIR__ . '/store.php';

/** The readers the kiosk can use: key => label. */
function reader_choices(): array
{
    return [
        'local' => 'Local reader (Tesseract, free, no key)',
        'ocrspace' => 'OCR.space (free key, no card)',
        'google' => 'Google Cloud Vision (needs billing)',
    ];
}

/** Which reader to use. Defaults to the config value, else local. */
function reader_choice(): string
{
    $choice = trim((string)(setting_get('ocr_reader') ?? ''));
    if ($choice === '') {
        $choice = (string)(cfg()['ocr']['reader'] ?? 'local');
    }
    return array_key_exists($choice, reader_choices()) ? $choice : 'local';
}

/** The key for the chosen reader. Google also reads the config key. */
function reader_key(): string
{
    $key = trim((string)(setting_get('ocr_key') ?? ''));
    if ($key === '' && reader_choice() === 'google') {
        $key = trim((string)(cfg()['vision']['api_key'] ?? ''));
    }
    return $key;
}

/** True when the chosen reader can run. The local reader needs no key. */
function reader_ready(): bool
{
    return reader_choice() === 'local' || reader_key() !== '';
}

/** The name to show on the pages. */
function reader_label(string $choice): string
{
    return match ($choice) {
        'google' => 'Google Vision',
        'ocrspace' => 'OCR.space',
        default => 'the local reader',
    };
}

/**
 * Read the text in one image with the chosen reader.
 * Throws RuntimeException with a short message on any problem.
 */
function reader_text(string $imagePath): string
{
    $choice = reader_choice();
    $key = reader_key();

    if ($choice === 'local') {
        throw new RuntimeException('The local reader needs Tesseract, not a web service.');
    }
    if ($key === '') {
        throw new RuntimeException('No key is set for ' . reader_label($choice) . '.');
    }

    if ($choice === 'google') {
        return google_text($imagePath, $key);
    }
    return space_text($imagePath, $key);
}

/** Read the text in one image with Google Cloud Vision. */
function google_text(string $imagePath, string $key): string
{
    $url = (string)(cfg()['vision']['url'] ?? 'https://vision.googleapis.com/v1/images:annotate');

    $answer = http_json(
        $url . '?key=' . urlencode($key),
        ['requests' => [[
            'image' => ['content' => base64_encode((string)file_get_contents($imagePath))],
            'features' => [['type' => 'TEXT_DETECTION']],
        ]]],
        'Google Vision'
    );

    $text = $answer['responses'][0]['fullTextAnnotation']['text']
        ?? $answer['responses'][0]['textAnnotations'][0]['description']
        ?? '';

    if (!is_string($text) || trim($text) === '') {
        throw new RuntimeException('Google Vision found no text in the photo.');
    }
    return trim($text);
}

/** Read the text in one image with OCR.space. */
function space_text(string $imagePath, string $key): string
{
    $url = (string)(cfg()['ocr']['space_url'] ?? 'https://api.ocr.space/parse/image');

    $answer = http_json($url, [
        'apikey' => $key,
        'language' => 'eng',
        'isOverlayRequired' => 'false',
        'OCREngine' => '2',
        'scale' => 'true',
        'file' => new CURLFile($imagePath),
    ], 'OCR.space', true);

    if (!empty($answer['IsErroredOnProcessing'])) {
        $message = $answer['ErrorMessage'] ?? 'the service reported an error';
        if (is_array($message)) {
            $message = implode(' ', $message);
        }
        throw new RuntimeException('OCR.space said no: ' . mb_substr((string)$message, 0, 160));
    }

    $text = '';
    foreach (($answer['ParsedResults'] ?? []) as $result) {
        $text .= (string)($result['ParsedText'] ?? '') . "\n";
    }
    $text = trim($text);

    if ($text === '') {
        throw new RuntimeException('OCR.space found no text in the photo.');
    }
    return $text;
}

/**
 * Send one POST and return the JSON body. $name is the service name, for
 * the error text. Throws RuntimeException when the call fails.
 */
function http_json(string $url, array $body, string $name, bool $multipart = false): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $multipart ? $body : json_encode($body, JSON_UNESCAPED_SLASHES),
        CURLOPT_HTTPHEADER => $multipart ? [] : ['Content-Type: application/json'],
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 45,
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($raw === false || $curlError !== '') {
        throw new RuntimeException($name . ' could not be reached.');
    }

    $data = json_decode((string)$raw, true);
    if (!is_array($data)) {
        throw new RuntimeException($name . ' sent an answer we could not read (HTTP ' . $code . ').');
    }
    if ($code !== 200) {
        $message = $data['error']['message'] ?? ('HTTP ' . $code);
        throw new RuntimeException($name . ' said no: ' . mb_substr((string)$message, 0, 160));
    }

    return $data;
}
