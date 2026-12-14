<?php
declare(strict_types=1);

require_once __DIR__ . '/reader.php';

/**
 * Read the prescription in an image. The chosen web reader is tried first;
 * the local Tesseract reader is the default and the fallback.
 */
function ocr_image(string $imagePath): array
{
    $choice = reader_choice();
    $note = '';

    if ($choice !== 'local') {
        if (!reader_ready()) {
            $note = 'No key is set for ' . reader_label($choice) . '.';
        } else {
            try {
                $raw = reader_text($imagePath);
                $parsed = parse_prescription($raw);
                if (!empty($parsed['readable'])) {
                    return ocr_result($raw, $parsed, false, $choice, '');
                }
                $note = reader_label($choice) . ' did not read a clear prescription.';
            } catch (RuntimeException $e) {
                $note = $e->getMessage();
            }
        }
    }

    $local = tesseract_read($imagePath);
    return ocr_result($local['raw'], $local['parsed'], $local['cleaned'], 'tesseract', $note);
}

/** Attach the read details that the kiosk page shows. */
function ocr_result(string $raw, array $parsed, bool $cleaned, string $engine, string $note): array
{
    // Keep the line breaks of the real read text.
    $parsed['raw_text'] = $raw;
    $parsed['cleaned'] = $cleaned;
    $parsed['engine'] = $engine;
    $parsed['engine_label'] = $engine === 'tesseract' ? 'the local reader' : reader_label($engine);
    $parsed['engine_note'] = $note;

    return ['raw_text' => $raw, 'parsed' => $parsed];
}

/** Run the local Tesseract reader, twice if the first read is weak. */
function tesseract_read(string $imagePath): array
{
    $tesseract = cfg()['tesseract'];
    if (!is_file($tesseract)) {
        throw new RuntimeException('Tesseract was not found at ' . $tesseract . '. Change the path in kiosk/config.php.');
    }

    // Try the photo as it is. A camera photo is often too dim or soft to read.
    $raw = run_tesseract($tesseract, $imagePath);
    $parsed = parse_prescription($raw);
    $best = ['raw' => $raw, 'parsed' => $parsed, 'cleaned' => false];
    $bestScore = read_score($parsed);

    // If the text is not clear, clean the image and read it again.
    if ($bestScore < 10) {
        $cleanedPath = clean_image($imagePath);
        if ($cleanedPath !== null) {
            $rawClean = run_tesseract($tesseract, $cleanedPath);
            $parsedClean = parse_prescription($rawClean);
            @unlink($cleanedPath);
            $cleanScore = read_score($parsedClean);
            if ($cleanScore > $bestScore
                || ($cleanScore === $bestScore && strlen($rawClean) > strlen($best['raw']))) {
                $best = ['raw' => $rawClean, 'parsed' => $parsedClean, 'cleaned' => true];
            }
        }
    }

    return $best;
}

/** Run Tesseract on one image and return its text. */
function run_tesseract(string $tesseract, string $imagePath): string
{
    $cmd = escapeshellarg($tesseract)
        . ' ' . escapeshellarg($imagePath)
        . ' stdout -l eng --psm 6 2>&1';

    $output = [];
    $code = 1;
    exec($cmd, $output, $code);
    $raw = trim(implode("\n", $output));

    if ($code !== 0) {
        throw new RuntimeException('Tesseract failed: ' . $raw);
    }

    return $raw;
}

/** Clean a camera photo with Python and return the new file, or null. */
function clean_image(string $imagePath): ?string
{
    $python = (string)(cfg()['python'] ?? '');
    $script = __DIR__ . DIRECTORY_SEPARATOR . 'clean_image.py';
    if ($python === '' || !is_file($python) || !is_file($script)) {
        return null;
    }

    $out = preg_replace('/\.[a-z]+$/i', '', $imagePath) . '-clean.png';
    $cmd = escapeshellarg($python)
        . ' ' . escapeshellarg($script)
        . ' ' . escapeshellarg($imagePath)
        . ' ' . escapeshellarg($out)
        . ' 2>&1';

    $output = [];
    $code = 1;
    exec($cmd, $output, $code);

    if ($code !== 0 || !is_file($out)) {
        return null;
    }

    return $out;
}

/** How much useful data a read has. 10 means "clear enough to dispense". */
function read_score(array $parsed): int
{
    $score = 0;
    if (!empty($parsed['readable'])) {
        $score += 10;
    }
    if (!empty($parsed['drug'])) {
        $score += 2;
    }
    if (!empty($parsed['dose'])) {
        $score += 3;
    }
    if (!empty($parsed['frequency'])) {
        $score += 1;
    }
    if (!empty($parsed['prescriber'])) {
        $score += 2;
    }

    return $score;
}

/**
 * Best-effort extraction of drug, dose, quantity, frequency and prescriber.
 */
function parse_prescription(string $text): array
{
    // Keep the line breaks for the item list, then read the rest as one line.
    $lines = (string)$text;
    $text = trim((string)preg_replace('/\s+/', ' ', $text));

    // Drug, step 1: a name that matches a drug loaded in this machine is the
    // most reliable answer, so check those first.
    $drug = null;
    if (function_exists('drug_terms')) {
        foreach (drug_terms() as $term) {
            if (preg_match('/\b' . preg_quote($term['word'], '/') . '\b/i', $text)) {
                $drug = $term['name'];
                break;
            }
        }
    }

    // Drug, step 2: the first capitalised word that is not a heading, a
    // patient name or the prescriber.
    if ($drug === null) {
        $noise = [
            'the', 'and', 'or', 'of', 'to', 'in', 'a', 'an', 'rx',
            'prescription', 'name', 'patient', 'date', 'clinic', 'doctor',
            'age', 'address', 'signature', 'pharmacy', 'frequency', 'dose',
            'quantity', 'qty', 'dispense', 'take', 'tablet', 'tablets',
            'capsule', 'capsules', 'prescriber', 'drug', 'medicine',
        ];
        $people = preg_replace(
            '/\b(Patient|Name|Prescriber|Doctor|Dr\.?)\s*:?\s*[A-Z][a-z]+(?:\s+[A-Z][a-z]+)*/',
            ' ',
            $text
        );
        if (preg_match_all('/[A-Z][a-z]+(?:\s+[A-Z][a-z]+)*/', (string)$people, $matches)) {
            foreach ($matches[0] as $candidate) {
                $words = [];
                foreach (preg_split('/\s+/', $candidate) as $word) {
                    if (!in_array(strtolower(trim($word, '.:,')), $noise, true)) {
                        $words[] = $word;
                    }
                }
                if ($words !== []) {
                    $drug = trim(implode(' ', $words));
                    break;
                }
            }
        }
    }

    // Dose: number plus unit.
    $dose = null;
    if (preg_match('/(\d+(?:\.\d+)?)\s*(mg|g|ml|units?|mcg)\b/i', $text, $m)) {
        $dose = $m[1] . strtolower($m[2]);
    }

    // Quantity: tablets, capsules, pills, "x2", "dispense 2".
    $qty = 1;
    $patterns = [
        '/\bx\s*(\d+)\b/i',
        '/\b(\d+)\s*tablet/i',
        '/\b(\d+)\s*cap(sule)?s?\b/i',
        '/\b(\d+)\s*pill/i',
        '/dispense\s+(\d+)/i',
        '/(\d+)\s*x\s*\d+/i',
        '/(\d+)\s*sachet/i',
        '/(\d+)\s*bottle/i',
        '/(\d+)\s*spray/i',
        '/(\d+)\s*pack/i',
        '/(\d+)\s*(?:piece|pc)\b/i',
    ];
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $text, $m)) {
            $qty = (int)$m[1];
            break;
        }
    }

    // Frequency: "every 6 hours", else bid/tid/qid/qd.
    $frequency = null;
    if (preg_match('/every\s+(\d+)\s*(hour|hours)\b/i', $text, $m)) {
        $frequency = 'every ' . $m[1] . ' ' . strtolower($m[2]);
    } elseif (preg_match('/\b(bid|tid|qid|qd)\b/i', $text, $m)) {
        $frequency = strtoupper($m[1]);
    }

    // Prescriber: "Dr. Reyes".
    $prescriber = null;
    if (preg_match('/Dr\.?\s*([A-Z][a-z]+(?:\s+[A-Z][a-z]+)*)/', $text, $m)) {
        $prescriber = 'Dr. ' . trim($m[1]);
    }

    // A scan is clear only if it has a drug this machine knows, or a drug
    // with a dose or a prescriber next to it. Junk text fails this test.
    $known = false;
    if (function_exists('cfg') && $drug !== null) {
        foreach (array_keys(cfg()['slots']) as $name) {
            if (strcasecmp($name, $drug) === 0) {
                $known = true;
                break;
            }
        }
    }
    // A script can hold more than one medicine. Every known medicine that
    // appears on its own line is one item to dispense.
    $items = prescription_items($lines);
    if ($items !== []) {
        $drug = $items[0]['drug'];
        $dose = $items[0]['dose'] ?? $dose;
        $qty = $items[0]['qty'];
    }

    $readable = $items !== [] || $known || ($drug !== null && ($dose !== null || $prescriber !== null));
    if (!$readable) {
        $drug = null;
    }

    return [
        'drug' => $drug,
        'dose' => $dose,
        'qty' => $qty,
        'frequency' => $frequency,
        'prescriber' => $prescriber,
        'readable' => $readable,
        'items' => $items,
        'raw_text' => $text,
    ];
}

/**
 * Find every medicine of this kiosk in the text. One line can name one
 * medicine. The count is taken from that line, or from the next two lines.
 * Returns a list of ['drug', 'slot', 'dose', 'qty'] with one entry per channel.
 */
function prescription_items(string $text): array
{
    $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
    $items = [];

    foreach ($lines as $i => $line) {
        if (!preg_match('/[A-Za-z]{4,}/', $line)) {
            continue;
        }
        $slot = slot_for_drug($line);
        if ($slot === null || isset($items[$slot])) {
            continue;
        }

        $qty = item_count($line);
        if ($qty === null) {
            for ($j = $i + 1; $j <= min($i + 2, count($lines) - 1); $j++) {
                $qty = item_count($lines[$j]);
                if ($qty !== null) {
                    break;
                }
            }
        }

        $items[$slot] = [
            'drug' => drug_for_slot($slot),
            'slot' => $slot,
            'dose' => item_dose($line),
            'qty' => $qty ?? 1,
        ];
    }

    return array_values($items);
}

/** How many units one line of the script asks for, or null. */
function item_count(string $line): ?int
{
    $patterns = [
        '/#\s*(\d+)\b/',
        '/\bx\s*(\d+)\b/i',
        '/(\d+)\s*(?:tablets?|tabs?|capsules?|caps?|bottles?|bot\b|sachets?|sprays?|packs?|pcs?)\b/i',
        '/dispense\s+(\d+)/i',
    ];
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $line, $m)) {
            $count = (int)$m[1];
            if ($count >= 1 && $count <= 20) {
                return $count;
            }
        }
    }
    return null;
}

/** The strength on one line, such as 10mg or 27.5mcg. */
function item_dose(string $line): ?string
{
    if (preg_match('/(\d+(?:\.\d+)?)\s*(mg|g|ml|mcg|units?)\b/i', $line, $m)) {
        return $m[1] . strtolower($m[2]);
    }
    return null;
}
