<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Service\SeasonLookService;
use Photobooth\Service\StripDesignService;

// GET: the strip designs of today, as in api/settings.php, and the seasonal look of today and the animations,
// for a page that stayed open.

header('Cache-Control: no-store');
header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Method not allowed.']);
    exit();
}
session_write_close();

$service = StripDesignService::getInstance();
echo json_encode([
    'designs' => empty($config['collage']['enabled']) ? [] : $service->getMenu(),
    'seconds' => $service->getSecondsUntilTomorrow(),
    'season' => SeasonLookService::getInstance()->describe($config),
    'animations' => $config['ui']['animations'],
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
