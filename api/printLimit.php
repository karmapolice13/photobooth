<?php

/** @var array $config */
require_once '../lib/boot.php';

use Photobooth\Service\ActivityLogService;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\EventService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\PrintManagerService;
use Photobooth\Service\UnfinishedStripService;

header('Content-Type: application/json');

// Only the server of the remote buttons calls it, which runs on the booth. It has no login, so nobody else may.
if (!UnfinishedStripService::isBooth($_SERVER)) {
    http_response_code(403);
    die(json_encode(['error' => 'Only the booth can raise the print limit.']));
}

$loggerService = LoggerService::getInstance();
$configurationService = ConfigurationService::getInstance();
$printManager = PrintManagerService::getInstance();

$logger = $loggerService->getLogger('main');
$logger->debug(basename($_SERVER['PHP_SELF']));

$increaseCount = $_GET['increaseCount'] ?? null;

if ($increaseCount === null || !filter_var($increaseCount, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]])) {
    $LogData = [
        'error' => 'Invalid count. It must be a non-negative integer.',
    ];
    http_response_code(400);
    die(json_encode($LogData));
}

$increaseCount = (int) $increaseCount;

$logger->debug('Saving Photobooth configuration with new print limit');

try {
    $event = EventService::getInstance()->getRunning();
    if ($event !== null) {
        EventService::getInstance()->addToPrintLimit($event['id'], $increaseCount);
        ActivityLogService::add(ActivityLogService::EVENT_CHANGED, ['event' => $event['id']]);
    } else {
        $data = $configurationService->getProcessedConfiguration();
        $data['print']['limit'] = ($data['print']['limit'] ?? 0) + $increaseCount;
        $configurationService->update($data);
    }
    if ($printManager->unlockPrint()) {
        ActivityLogService::add(ActivityLogService::PRINT_UNLOCKED);
    }
    $logger->debug('New config saved.');
    echo json_encode([
        'status' => 'success',

        'message' => 'New config saved.',
    ]);
} catch (\Exception $exception) {
    $logger->error('ERROR: Config can not be saved!');
    echo json_encode([
        'status' => 'error',
            'message' => $exception->getMessage(),
    ]);
}

exit();
