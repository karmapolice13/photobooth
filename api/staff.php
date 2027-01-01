<?php

/** @var array $config */

require_once '../lib/boot.php';

use Photobooth\Enum\FolderEnum;
use Photobooth\Service\ActivityLogService;
use Photobooth\Service\BackupService;
use Photobooth\Service\DatabaseManagerService;
use Photobooth\Service\DownloadService;
use Photobooth\Service\EventService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\OutboxService;
use Photobooth\Service\StaffAccessService;
use Photobooth\Utility\DiskSpace;

header('Content-Type: application/json');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    die(json_encode(['error' => 'Method not allowed.']));
}

checkCsrfOrFail($_POST);

$staff = new StaffAccessService($config['login']);
$action = $_POST['action'] ?? '';

try {
    if ($action === 'unlock') {
        $pin = $_POST['pin'] ?? '';
        $staff->unlock(is_string($pin) ? $pin : '', $_SERVER['REMOTE_ADDR'] ?? 'unknown');
        ActivityLogService::add(ActivityLogService::STAFF_UNLOCKED);
    } elseif ($action === 'lock') {
        $staff->lock();
        die(json_encode(['success' => true]));
    } elseif (!$staff->isUnlocked()) {
        throw new \DomainException('staff_panel_locked', 403);
    }

    $outbox = OutboxService::getInstance();
    $result = ['success' => true];
    if ($action === 'retry') {
        // Only makes the items due. The page sends them with api/outbox.php afterwards.
        $result['busy'] = !$outbox->makeDue();
    } elseif (!in_array($action, ['unlock', 'status'], true)) {
        throw new \DomainException('Invalid action.', 400);
    }

    // Only for staff, because of the name. "problem" is set if an event was started and the shop setup counts instead.
    $events = EventService::getInstance();
    $event = $events->getRunning();
    $result['event'] = $event === null ? null : ['id' => $event['id'], 'name' => $event['name'], 'date' => $event['date'], 'since' => $event['since']];
    $result['event_problem'] = $events->getRunningProblem();
    // The paper that the printer should have, if it has the other one
    $result['paper'] = $events->getPaperToSwitchTo();
    $online = DownloadService::getInstance()->getSummary();
    $result['outbox'] = [
        'enabled' => $config['ftp']['enabled'] || $online['ready'] || ($event['download'] ?? false) || $online['pending'] > 0,
        'pending' => $outbox->countPending(),
        // Why the last upload for the QR download did not work, and how many came too late this month
        'reason' => $online['error']['reason'] ?? null,
        'dropped' => $online['month']['dropped'],
    ];
    // Free space for new photos, or null if the drive does not answer
    $result['disk'] = DiskSpace::getStatus();
    // Only with the automatic backup, if the last one is too long ago
    $result['backup_old'] = BackupService::getInstance()->isOld();
    $result['photos'] = array_map(static function (array $photo): array {
        $folder = is_file(FolderEnum::THUMBS->absolute() . DIRECTORY_SEPARATOR . $photo['name']) ? FolderEnum::THUMBS : FolderEnum::IMAGES;

        return $photo + ['thumb' => $folder->value . '/' . rawurlencode($photo['name'])];
    }, DatabaseManagerService::getInstance()->getLatestPhotos(8, (bool) $config['database']['enabled']));

    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (\DomainException $e) {
    if ($e->getMessage() === 'print_unlock_pin_invalid') {
        ActivityLogService::add(ActivityLogService::WRONG_PIN, ['count' => 1]);
    }
    http_response_code($e->getCode());
    echo json_encode(['error' => $e->getMessage()]);
} catch (\Throwable $e) {
    LoggerService::getInstance()->getLogger('main')->error('Staff panel request failed.', ['error' => $e->getMessage()]);
    http_response_code(500);
    echo json_encode(['error' => 'Internal server error.']);
}
exit();
