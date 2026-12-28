<?php

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Service\PrintManagerService;
use Photobooth\Service\UnfinishedStripService;

// POST: the strip that guests can continue after a crash. "strip" is null without one, and always for phones.
// status: how many photos it has. continue: what the page needs to go on. discard: deletes its photos.
// end: guests left it.

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['error' => 'Method not allowed.']);
    exit();
}

checkBoothAccessOrFail($config);
checkCsrfOrFail($_POST);
$session = PrintManagerService::getSessionKey();
// The strip may still be made, and other requests of the booth must not wait for that.
session_write_close();

$action = $_POST['action'] ?? '';
$file = is_string($_POST['file'] ?? null) ? $_POST['file'] : '';
$strips = UnfinishedStripService::forBooth($config, $_SERVER);
$strip = null;
switch ($action) {
    case 'status':
        $strip = $strips?->getOffer();
        break;
    case 'continue':
        $strip = $strips?->continue($file, $session);
        break;
    case 'discard':
        $strips?->discard($file);
        break;
    case 'end':
        $strips?->forget();
        break;
    default:
        http_response_code(400);
        echo json_encode(['error' => 'Invalid action.']);
        exit();
}

echo json_encode(['strip' => $strip], JSON_THROW_ON_ERROR);
