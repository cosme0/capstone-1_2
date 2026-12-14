<?php
declare(strict_types=1);

require_once __DIR__ . '/store.php';

/*
 * Real GCash (and card, if enabled) through PayMongo Checkout Sessions.
 * The secret key lives in the settings table and is set from the admin
 * dashboard — never in this file. Without a key, GCash stays off and cash
 * recording still works.
 *
 * Flow: create_checkout_session() -> customer pays on the PayMongo page
 * -> PayMongo sends the browser back to pay_return.php?checkout_session_id=...
 * -> confirm_checkout_session() reads the session back from PayMongo and,
 * only when PayMongo says the payment intent succeeded, saves the paid
 * record. A browser return alone never marks an order paid.
 */

/** The payment methods on the kiosk page: key => label. Cash only records. */
function gateway_methods(): array
{
    return [
        'cash' => 'Cash',
        'gcash' => 'GCash',
    ];
}

function paymongo_key(): string
{
    return trim((string)(setting_get('paymongo_secret_key') ?? ''));
}

function paymongo_ready(): bool
{
    return paymongo_key() !== '';
}

function paymongo_mode(): string
{
    $key = paymongo_key();
    if (str_starts_with($key, 'sk_test_')) {
        return 'test';
    }
    if (str_starts_with($key, 'sk_live_')) {
        return 'live';
    }
    return $key === '' ? 'none' : 'set';
}

/** Short last-4 hint for the dashboard. Never show the whole key. */
function paymongo_key_hint(): string
{
    $key = paymongo_key();
    return $key === '' ? '' : '…' . substr($key, -4);
}

/** One JSON call to PayMongo with the secret key. Returns the data part. */
function paymongo_call(string $method, string $path, ?array $body = null): array
{
    $key = paymongo_key();
    if ($key === '') {
        throw new RuntimeException('No PayMongo key is set. Add it in the admin dashboard.');
    }
    $url = 'https://api.paymongo.com' . $path;
    $ch = curl_init($url);
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_HTTPHEADER => [
            'Authorization: Basic ' . base64_encode($key . ':'),
            'Accept: application/json',
        ],
    ];
    if ($method === 'POST') {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = json_encode($body ?? [], JSON_UNESCAPED_SLASHES);
        $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, $options);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($raw === false || $curlError !== '') {
        throw new RuntimeException('PayMongo could not be reached. Check the internet, then try again.');
    }
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) {
        throw new RuntimeException('PayMongo sent an answer we could not read (HTTP ' . $code . ').');
    }
    if ($code < 200 || $code >= 300) {
        $message = $data['errors'][0]['detail'] ?? $data['errors'][0]['code'] ?? ('HTTP ' . $code);
        throw new RuntimeException('PayMongo said no: ' . mb_substr((string)$message, 0, 180));
    }
    if (!isset($data['data']) || !is_array($data['data'])) {
        throw new RuntimeException('PayMongo sent an answer we could not read.');
    }
    return $data['data'];
}

/**
 * Start one GCash checkout on PayMongo for an order.
 * $items is a list of ['slot' => int, 'qty' => int, 'drug' => string].
 * $returnBase is this kiosk's own web address (no trailing path), used to
 * build the success and cancel pages. Returns the checkout session data.
 */
function create_checkout_session(string $member, string $scanId, array $items, string $returnBase): array
{
    if (!paymongo_ready()) {
        throw new RuntimeException('GCash is not set up yet. The admin must save the PayMongo key in the dashboard.');
    }
    $amount = order_total($items);
    if ($amount <= 0) {
        throw new RuntimeException('A GCash payment needs a price above 0 pesos. Ask the admin to set the price.');
    }

    $reference = 'kiosk-' . $scanId;
    $lineItems = [];
    foreach ($items as $item) {
        $lineItems[] = [
            'name' => (string)$item['drug'],
            'amount' => (int)round(price_for_slot((int)$item['slot']) * 100),
            'currency' => 'PHP',
            'quantity' => (int)$item['qty'],
        ];
    }

    $base = rtrim($returnBase, '/');
    $body = [
        'data' => [
            'attributes' => [
                'line_items' => $lineItems,
                'payment_method_types' => ['gcash'],
                'description' => 'MedScan kiosk order ' . $scanId,
                'reference_number' => $reference,
                'success_url' => $base . '/pay_return.php?checkout_session_id={checkout_session_id}&scan_id=' . urlencode($scanId),
                'cancel_url' => $base . '/pay_return.php?cancelled=1&scan_id=' . urlencode($scanId),
                'send_email_receipt' => false,
                'metadata' => [
                    'scan_id' => $scanId,
                    'member' => $member,
                ],
            ],
        ],
    ];

    $session = paymongo_call('POST', '/v1/checkout_sessions', $body);
    $attrs = $session['attributes'] ?? [];
    if (empty($session['id']) || empty($attrs['checkout_url'])) {
        throw new RuntimeException('PayMongo did not start the GCash checkout. Nothing was charged.');
    }
    return $session;
}

/**
 * Read one checkout session back from PayMongo.
 * Returns ['status' => string, 'paid' => bool, 'reference' => string, 'amount_pesos' => float].
 * Status values: paid, active, expired, failed (from the payment intent),
 * or unknown when PayMongo has no payment intent yet.
 */
function checkout_session_state(string $sessionId): array
{
    $session = paymongo_call('GET', '/v1/checkout_sessions/' . urlencode($sessionId));
    $attrs = $session['attributes'] ?? [];

    $intent = $attrs['payment_intent'] ?? [];
    $intentStatus = (string)($intent['status'] ?? '');
    $paid = $intentStatus === 'succeeded';

    if ($paid) {
        $status = 'paid';
    } elseif (($attrs['status'] ?? '') === 'expired' || $intentStatus === 'cancelled') {
        $status = 'expired';
    } elseif ($intentStatus !== '') {
        $status = $intentStatus;
    } else {
        $status = 'active';
    }

    $amount = 0.0;
    $intentAmount = $intent['amount'] ?? null;
    if ($intentAmount !== null && is_numeric($intentAmount)) {
        $amount = (float)$intentAmount / 100;
    }

    return [
        'status' => $status,
        'paid' => $paid,
        'reference' => (string)($attrs['reference_number'] ?? ''),
        'amount_pesos' => round($amount, 2),
    ];
}

/** This kiosk's own web address, for PayMongo return pages. */
function kiosk_base_url(): string
{
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '') {
        $host = '127.0.0.1:8000';
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $script = (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php');
    $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');
    if ($dir === '.' || $dir === '') {
        $dir = '';
    }
    return $scheme . '://' . $host . $dir;
}
