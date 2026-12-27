<?php

/** @var array $config */

require_once '../lib/boot.php';

use Photobooth\Enum\FolderEnum;
use Photobooth\Service\DatabaseManagerService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\OutboxService;
use Photobooth\Service\StaffAccessService;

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

    $jobs = $outbox->getJobs();
    $failed = count(array_filter($jobs, static fn (array $job): bool => $job['failed']));
    $result['outbox'] = [
        'enabled' => $config['ftp']['enabled'] || $config['mail']['enabled'],
        'pending' => count($jobs) - $failed,
        'failed' => $failed,
    ];
    $result['photos'] = array_map(static function (array $photo): array {
        $folder = is_file(FolderEnum::THUMBS->absolute() . DIRECTORY_SEPARATOR . $photo['name']) ? FolderEnum::THUMBS : FolderEnum::IMAGES;

        return $photo + ['thumb' => $folder->value . '/' . rawurlencode($photo['name'])];
    }, DatabaseManagerService::getInstance()->getLatestPhotos(8, (bool) $config['database']['enabled']));

    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (\DomainException $e) {
    http_response_code($e->getCode());
    echo json_encode(['error' => $e->getMessage()]);
} catch (\Throwable $e) {
    LoggerService::getInstance()->getLogger('main')->error('Staff panel request failed.', ['error' => $e->getMessage()]);
    http_response_code(500);
    echo json_encode(['error' => 'Internal server error.']);
}
exit();
