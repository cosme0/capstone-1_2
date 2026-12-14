<?php
declare(strict_types=1);
require __DIR__ . '/../lib/store.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/ocr.php';

require_login_api();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_response(['error' => 'Use POST with an image file.'], 405);
}

if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
    json_response(['error' => 'No image was uploaded.'], 400);
}

$file = $_FILES['image'];
if ($file['size'] > cfg()['max_upload_bytes']) {
    json_response(['error' => 'The image is too large.'], 400);
}

$info = @getimagesize($file['tmp_name']);
if ($info === false) {
    json_response(['error' => 'The uploaded file is not an image.'], 400);
}

$id = new_id('scan');
$ext = $info[2] === IMAGETYPE_PNG ? 'png' : 'jpg';
$imagePath = data_dir('uploads') . DIRECTORY_SEPARATOR . $id . '.' . $ext;
if (!move_uploaded_file($file['tmp_name'], $imagePath)) {
    json_response(['error' => 'Could not save the image.'], 500);
}

try {
    $ocr = ocr_image($imagePath);
} catch (Throwable $e) {
    audit('ocr_failed', ['scan_id' => $id, 'error' => $e->getMessage()]);
    json_response(['error' => $e->getMessage()], 500);
}

$slot = slot_for_drug($ocr['parsed']['drug']);
$scan = [
    'id' => $id,
    'status' => 'parsed',
    'image' => $imagePath,
    'parsed' => $ocr['parsed'],
    'slot' => $slot,
    'created' => date('c'),
];
insert_scan($scan);
audit('scan_created', [
    'scan_id' => $id,
    'drug' => $ocr['parsed']['drug'],
    'slot' => $slot,
]);

json_response([
    'scan_id' => $id,
    'parsed' => $ocr['parsed'],
    'slot' => $slot,
    'status' => 'parsed',
]);
