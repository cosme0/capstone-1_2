<?php
declare(strict_types=1);

// Quick check of the AI answer filter: php tests/ai_parse_test.php
// It does not call the AI. It feeds sample answers to ai_parse_answer().

require __DIR__ . '/../lib/ai.php';

$medicines = array_keys(cfg()['slots']);
$fail = 0;

$check = function (string $label, bool $ok): void {
    global $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $fail++;
    }
};

$plain = ai_parse_answer(
    '{"urgent": false, "advice": "Rest and drink water.", "medicine": "Cetirizine", "note": "Ask us if you feel worse."}',
    $medicines
);
$check('plain answer keeps the medicine', $plain['medicine'] === 'Cetirizine' && $plain['urgent'] === false);

$fenced = ai_parse_answer(
    "```json\n{\"urgent\": false, \"advice\": \"Drink water.\", \"medicine\": \"ORS\", \"note\": \"\"}\n```",
    $medicines
);
$check('code fence is removed', $fenced['medicine'] === 'ORS');

$urgent = ai_parse_answer(
    '{"urgent": true, "advice": "Go to a doctor now.", "medicine": "Cetirizine", "note": "Chest pain is serious."}',
    $medicines
);
$check('urgent answer gets no medicine', $urgent['urgent'] === true && $urgent['medicine'] === null);

$unknown = ai_parse_answer(
    '{"urgent": false, "advice": "Try something.", "medicine": "Ibuprofen", "note": ""}',
    $medicines
);
$check('medicine not on the kiosk is dropped', $unknown['medicine'] === null);

$empty = null;
try {
    ai_parse_answer('{"urgent": false, "advice": "", "medicine": "", "note": ""}', $medicines);
} catch (RuntimeException $e) {
    $empty = $e->getMessage();
}
$check('empty advice is refused', $empty !== null);

$junk = null;
try {
    ai_parse_answer('Sorry, I cannot help.', $medicines);
} catch (RuntimeException $e) {
    $junk = $e->getMessage();
}
$check('text that is not JSON is refused', $junk !== null);

$case = ai_parse_answer(
    '{"urgent": false, "advice": "Use the spray.", "medicine": "fluticasone nasal spray", "note": ""}',
    $medicines
);
$check('name match ignores case', $case['medicine'] === 'Fluticasone Nasal Spray');

echo $fail === 0 ? "All checks passed.\n" : $fail . " check(s) failed.\n";
exit($fail === 0 ? 0 : 1);
