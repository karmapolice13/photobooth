<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Service\SeasonLookService;
use Photobooth\Service\StripDesignService;
use Photobooth\Service\StripFolderService;
use Photobooth\Utility\MotionUtility;
use Photobooth\Utility\StartPageUtility;

// GET: the strip designs of today and their folders, as in api/settings.php, and the seasonal look of today and the animations,
// with the choice for each moment, and what the start page shows, for a page that stayed open.
// With waiting=1, nobody uses the start page, so the next screen of a random theme may come.

header('Cache-Control: no-store');
header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Method not allowed.']);
    exit();
}
session_write_close();

if (($_GET['waiting'] ?? '') === '1') {
    SeasonLookService::getInstance()->moveOn($config, $_SERVER);
}
$service = StripDesignService::getInstance();
$designs = empty($config['collage']['enabled']) ? [] : $service->getMenu();
echo json_encode([
    'designs' => $designs,
    'folders' => StripFolderService::getInstance()->getMenuFolders($designs),
    'seconds' => $service->getSecondsUntilTomorrow(),
    'season' => SeasonLookService::getInstance()->describe($config),
    'animations' => $config['ui']['animations'],
    'motion' => MotionUtility::getActive($config),
    'start' => StartPageUtility::getVersion($config),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
