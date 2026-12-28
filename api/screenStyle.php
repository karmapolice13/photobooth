<?php

declare(strict_types=1);

require_once '../lib/boot.php';

use Photobooth\Service\ScreenDesignService;

// GET look: the styles of an own booth screen, as in SeasonLookService::describe(). Without them, guests see the
// normal screens.

session_write_close();
$look = $_GET['look'] ?? null;
$style = is_string($look) ? ScreenDesignService::getInstance()->getStyle($look) : null;

header('Content-Type: text/css; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if ($style === null) {
    http_response_code(404);
    exit();
}
echo $style;
