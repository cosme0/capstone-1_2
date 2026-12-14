<?php
// MedScan Kiosk settings. Change the token before a real demo.
return [
    // Full path to tesseract.exe on Windows.
    'tesseract' => 'C:\\Program Files\\Tesseract-OCR\\tesseract.exe',

    // Python used to clean a photo before OCR. Set to '' to turn cleaning off.
    'python' => 'C:\\Users\\kenke\\AppData\\Local\\Python\\bin\\python.exe',

    // Shared token for the Arduino. Must match the firmware and the bridge.
    'arduino_token' => 'medscan-demo-token',

    // Folder for uploaded photos. Scans, commands, members and the audit
    // log are kept in the medscan_kiosk database (see kiosk/db/settings.php).
    'data_dir' => __DIR__ . '/data',

    // Drug name => dispenser channel (1..5). Channel N drives PCA9685
    // servo channel N-1 through the "DN" serial command.
    'slots' => [
        'Cefixime' => 1,
        'Fluticasone Nasal Spray' => 2,
        'Butamirate Citrate' => 3,
        'Cetirizine' => 4,
        'ORS' => 5,
    ],

    // Other words a scan may use for the same item. Brand names go here.
    'aliases' => [
        'Cefixime' => ['Tergecef', 'Terges', 'Cefixine', 'Cepixine', 'Cefixim'],
        'Fluticasone Nasal Spray' => ['Fluticasone'],
        'Butamirate Citrate' => ['Butamirate'],
        'Cetirizine' => ['Zyrtec'],
        'ORS' => ['Oral Rehydration Salts', 'Rehydration Salts'],
    ],

    // Largest allowed upload, in bytes.
    'max_upload_bytes' => 8 * 1024 * 1024,

    // A channel is "low" when it has this many units or fewer. Zero units
    // is shown as empty. Change this number to match your stock level.
    'low_stock_units' => 5,

    // Default price of one unit in each channel, in pesos. The admin
    // dashboard can change each price; its saved price wins over this one.
    // Payment is required before dispensing unless the admin turns it off.
    // Cash is recorded. GCash is a real payment through PayMongo: the
    // dashboard saves the secret key (settings table); test keys start
    // with sk_test_, live keys with sk_live_. Card is not offered: its
    // fee is too big for small medicine prices.
    'prices_pesos' => [
        1 => 180.00,
        2 => 450.00,
        3 => 220.00,
        4 => 35.00,
        5 => 45.00,
    ],

    // The scan reader: 'local' (Tesseract on this PC), 'ocrspace' (free key,
    // no card) or 'google' (Cloud Vision, needs billing). The dashboard can
    // change it; its choice wins over this value.
    'ocr' => [
        'reader' => 'local',
        'space_url' => 'https://api.ocr.space/parse/image',
    ],

    // Google Cloud Vision reads the scans when a key is set. Without a key,
    // the kiosk reads with Tesseract on this PC. The dashboard can save the
    // key in the database, which wins over this value.
    'vision' => [
        'api_key' => (string)(getenv('GOOGLE_VISION_KEY') ?: ''),
        'url' => 'https://vision.googleapis.com/v1/images:annotate',
    ],

    // AI consult for members. The dashboard saves the provider, the key and
    // the model. All three providers speak the same chat API. Groq and
    // OpenRouter give free keys without a card.
    'ai_providers' => [
        'ark' => 'https://ark.ap-southeast.bytepluses.com/api/v3/chat/completions',
        'groq' => 'https://api.groq.com/openai/v1/chat/completions',
        'openrouter' => 'https://openrouter.ai/api/v1/chat/completions',
    ],
    'ai' => [
        'provider' => 'ark',
        'api_key' => (string)(getenv('ARK_API_KEY') ?: ''),
        'model' => (string)(getenv('ARK_MODEL') ?: ''),
        'url' => 'https://ark.ap-southeast.bytepluses.com/api/v3/chat/completions',
    ],
];
