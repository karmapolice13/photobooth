<?php

require_once __DIR__ . '/../admin/admin_boot.php';

use Photobooth\Service\ApplicationService;
use Photobooth\Service\LoggerService;

header('Content-Type: application/json');

$logger = LoggerService::getInstance()->getLogger('main');
$logger->debug(basename($_SERVER['PHP_SELF']));

// The answer can take some seconds. Other admin requests must not wait for it.
session_write_close();

$applicationService = ApplicationService::getInstance();
$data = [
    'updateAvailable' => false,
    'currentVersion' => $applicationService->getVersion(),
    'availableVersion' => '',
    // false: GitHub gave no answer, for example without internet
    'checked' => false,
    // The updater only exists for Windows.
    'canUpdate' => PHP_OS_FAMILY === 'Windows',
];
try {
    $data['availableVersion'] = $applicationService->getLatestRelease();
    $data['updateAvailable'] = $applicationService->checkUpdate();
    $data['checked'] = true;
} catch (\RuntimeException $e) {
    $logger->debug('Update check: ' . $e->getMessage());
}

echo json_encode($data);
exit();
