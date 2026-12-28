<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Service\DownloadService;

/*
 * State of the online download of a strip, for the result page. It never contacts the internet.
 *
 * GET file
 * {"state": "off" | "queued" | "uploading" | "delayed" | "synced" | "canceled", "ends": 1798000000 | null}
 *
 * "ends" is the time in seconds when the link ends. The code itself comes from api/qrcode.php.
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');

checkBoothAccessOrFail($config);
session_abort();

$file = $_GET['file'] ?? '';
if (!is_string($file) || preg_match('/^[A-Za-z0-9._-]+$/D', $file) !== 1) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid file name.']);
    exit();
}

echo json_encode(DownloadService::getInstance()->getStatus($file));
exit();
