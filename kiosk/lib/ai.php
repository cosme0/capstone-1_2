<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

/**
 * AI settings. The dashboard saves the key and model in the settings table.
 * When those are empty, config.php and the ARK_API_KEY variable are used.
 */
function ai_settings(): array
{
    $ai = cfg()['ai'] ?? [];
    $providers = cfg()['ai_providers'] ?? [];

    $key = trim((string)(setting_get('ai_api_key') ?? ''));
    if ($key === '') {
        $key = trim((string)($ai['api_key'] ?? ''));
    }

    $model = trim((string)(setting_get('ai_model') ?? ''));
    if ($model === '') {
        $model = trim((string)($ai['model'] ?? ''));
    }

    $provider = trim((string)(setting_get('ai_provider') ?? ''));
    if ($provider === '') {
        $provider = (string)($ai['provider'] ?? 'ark');
    }
    if (!isset($providers[$provider])) {
        $provider = 'ark';
    }

    return [
        'provider' => $provider,
        'url' => (string)($providers[$provider] ?? $ai['url'] ?? ''),
        'model' => $model,
        'key' => $key,
    ];
}

/** Provider names for the dashboard. */
function ai_provider_labels(): array
{
    return [
        'ark' => 'BytePlus ModelArk (turn on a model first)',
        'groq' => 'Groq (free key, no card)',
        'openrouter' => 'OpenRouter (free key, no card)',
    ];
}

function ai_provider_label(string $provider): string
{
    return ai_provider_labels()[$provider] ?? $provider;
}

/** True when a key and a model are set. */
function ai_ready(): bool
{
    $s = ai_settings();
    return $s['key'] !== '' && $s['model'] !== '';
}

/** The instruction for the model, and the medicines it may pick from. */
function ai_prompt(): array
{
    $medicines = array_keys(cfg()['slots']);

    $system = 'You help a medicine dispenser kiosk in the Philippines. You are not a doctor. '
        . 'Do not diagnose. Use simple English and short sentences. Talk only about minor illnesses. '
        . 'You may suggest at most one medicine from this list: ' . implode(', ', $medicines) . '. '
        . 'If the problem is not minor, or no medicine on the list fits, use an empty medicine. '
        . 'Set urgent to true for any of these: chest pain, trouble breathing, fainting, severe bleeding, '
        . 'stiff neck with fever, blood in stool or vomit, a child under 2 years old, pregnancy, '
        . 'fever above 39 C, or symptoms that last more than 7 days. '
        . 'Never give a dose, a schedule, or a diagnosis. '
        . 'Reply with JSON only, in this shape: '
        . '{"urgent": true or false, "advice": "two or three short sentences", '
        . '"medicine": "one name from the list, or an empty string", '
        . '"note": "one short safety sentence"}';

    return [$system, $medicines];
}

/**
 * Ask the AI about the symptoms.
 * Returns ['urgent' => bool, 'advice' => string, 'medicine' => ?string, 'note' => string].
 * Throws RuntimeException with a short, plain message on any problem.
 */
function ai_advice(string $symptoms): array
{
    $settings = ai_settings();
    if ($settings['key'] === '' || $settings['model'] === '') {
        throw new RuntimeException('The AI is not set up yet. Add a key and a model in kiosk/config.php.');
    }

    [$system, $medicines] = ai_prompt();

    $body = [
        'model' => $settings['model'],
        'messages' => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => 'Symptoms: ' . $symptoms],
        ],
        'temperature' => 0.2,
        'max_tokens' => 400,
        'stream' => false,
    ];

    $ch = curl_init($settings['url']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_SLASHES),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $settings['key'],
        ],
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($raw === false || $curlError !== '') {
        throw new RuntimeException('The AI service could not be reached. Try again.');
    }
    if ($code !== 200) {
        // Show the service's own short reason, so the admin can fix the
        // exact thing: wrong model name, model not turned on, or bad key.
        $why = '';
        $err = json_decode((string)$raw, true);
        if (is_array($err)) {
            $detail = trim((string)($err['error']['message'] ?? $err['error']['code'] ?? ''));
            if ($detail !== '') {
                $why = ' ' . mb_substr($detail, 0, 220);
            }
        }
        throw new RuntimeException('The AI service said no (HTTP ' . $code . ').' . $why);
    }

    $data = json_decode((string)$raw, true);
    $text = $data['choices'][0]['message']['content'] ?? '';
    if (!is_string($text) || trim($text) === '') {
        throw new RuntimeException('The AI gave an empty answer. Try again.');
    }

    return ai_parse_answer($text, $medicines);
}

/**
 * Check the model's text and keep only a safe answer. Only a medicine that
 * the kiosk has may pass, and an urgent answer gets no medicine at all.
 */
function ai_parse_answer(string $text, array $medicines): array
{
    $text = trim($text);
    if (str_starts_with($text, '```')) {
        $text = preg_replace('/^```[a-zA-Z]*\s*|\s*```$/', '', $text) ?? $text;
    }
    $start = strpos($text, '{');
    $end = strrpos($text, '}');
    if ($start !== false && $end !== false && $end > $start) {
        $text = substr($text, $start, $end - $start + 1);
    }

    $answer = json_decode($text, true);
    if (!is_array($answer)) {
        throw new RuntimeException('The AI gave an answer we could not read. Try again.');
    }

    $urgent = (bool)($answer['urgent'] ?? false);
    $advice = trim((string)($answer['advice'] ?? ''));
    $note = trim((string)($answer['note'] ?? ''));
    $medicine = trim((string)($answer['medicine'] ?? ''));

    if ($advice === '') {
        throw new RuntimeException('The AI gave an empty answer. Try again.');
    }

    $match = null;
    foreach ($medicines as $name) {
        if (strcasecmp($name, $medicine) === 0) {
            $match = $name;
            break;
        }
    }
    if ($urgent) {
        $match = null;
    }

    return [
        'urgent' => $urgent,
        'advice' => mb_substr($advice, 0, 800),
        'medicine' => $match,
        'note' => mb_substr($note, 0, 200),
    ];
}
