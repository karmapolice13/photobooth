<?php

/** @var array $config */

use Photobooth\Utility\QrCodeUtility;
use Photobooth\Utility\QrLinkUtility;

require_once '../lib/boot.php';

// Drawing a long code takes a moment, and printing must not wait for it.
session_write_close();

$filename = (isset($_GET['filename']) && $_GET['filename']) != '' ? $_GET['filename'] : false;
if ($filename) {
    $filename = basename((string)$filename);
    if ($filename === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $filename)) {
        http_response_code(400);
        echo 'Invalid filename.';
        exit();
    }
    $link = QrLinkUtility::forGuest($config, $filename);
    // The code changes when the strip gets a link or is deleted.
    header('Cache-Control: no-store');
    if ($link === null) {
        http_response_code(404);
        echo 'This picture was deleted.';
        exit();
    }
    $text = $link['url'];
} elseif (($_GET['type'] ?? '') === 'wifi' && $config['webserver']['wifi_qr'] && trim((string) $config['webserver']['ssid']) !== '') {
    $text = QrLinkUtility::wifi((string) $config['webserver']['ssid'], (string) $config['webserver']['wifi_password']);
    header('Cache-Control: no-store');
} else {
    http_response_code(400);
    echo 'No filename defined.';
    exit();
}

try {
    $result = ($link['online'] ?? false) ? QrCodeUtility::createForLongLink($text) : QrCodeUtility::create($text);
    header('Content-Type: ' . $result->getMimeType());
    echo $result->getString();
} catch (\Exception $e) {
    http_response_code(500);
    echo 'Error generating QR Code.';
    if ($config['dev']['loglevel'] > 1) {
        echo $e->getMessage();
    }
}
exit();
