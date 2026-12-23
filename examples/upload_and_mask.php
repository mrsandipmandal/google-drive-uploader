<?php
/**
 * Upload an image to Google Drive (private) and generate a masked clean URL
 * like https://example.com/image/543255100246635.jpg
 *
 * Usage: php examples/upload_and_mask.php path/to/image.jpg
 */

if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require __DIR__ . '/../vendor/autoload.php';
} else {
    require __DIR__ . '/../../../vendor/autoload.php';
}

use Open\GoogleDrive\GoogleDriveService;

if (!isset($argv) || count($argv) < 2) {
    echo "Usage: php upload_and_mask.php <image_path>\n";
    exit(1);
}

$filePath = $argv[1];
if (!file_exists($filePath)) {
    die("Error: File not found: {$filePath}\n");
}

$credentialsPath = file_exists(__DIR__ . '/../credentials.json')
    ? __DIR__ . '/../credentials.json'
    : __DIR__ . '/credentials.json';
$tokenPath = file_exists(__DIR__ . '/../token.json')
    ? __DIR__ . '/../token.json'
    : __DIR__ . '/token.json';

if (!file_exists($credentialsPath) || !file_exists($tokenPath)) {
    die("Error: credentials.json or token.json not found.\n");
}

try {
    $drive = new GoogleDriveService($credentialsPath, $tokenPath);

    // Upload as PRIVATE ($makePublic = false) — only your proxy can read it
    $file = $drive->uploadFile($filePath, 'MaskedImages', false);

    // Generate a 15-digit numeric public ID (e.g. 543255100246635)
    $publicId = (string) random_int(100000000000000, 999999999999999);
    $ext = pathinfo($filePath, PATHINFO_EXTENSION) ?: 'jpg';

    $mapPath = __DIR__ . '/image_map.json';
    $map = file_exists($mapPath) ? json_decode(file_get_contents($mapPath), true) : [];
    if (!is_array($map)) {
        $map = [];
    }
    $map[$publicId] = $file->getId();
    file_put_contents($mapPath, json_encode($map, JSON_PRETTY_PRINT));

    $maskedUrl = "https://example.com/image/{$publicId}.{$ext}";

    echo "Uploaded privately to Google Drive!\n";
    echo "Masked Image URL: {$maskedUrl}\n";
    echo "Download URL:     {$maskedUrl}?download=1\n";
    echo "HTML Tag:         <img src=\"{$maskedUrl}\" alt=\"Image\" />\n";
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
    exit(1);
}
