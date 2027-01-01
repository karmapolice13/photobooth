<?php

require_once '../lib/boot.php';

use Photobooth\Service\ActivityLogService;
use Photobooth\Service\BackupService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\OutboxService;
use Photobooth\Service\PhotoCleanupService;

header('Content-Type: application/json');

checkCsrfOrFail($_POST);

// Close the session without saving it: other requests must not wait, and a page
// that calls this all day must not keep an admin logged in.
session_abort();
// Guests move on to the next page while this is still sending.
ignore_user_abort(true);
set_time_limit(0);

// First, while "waiting" is still true: the start page waits for the next guest.
$isWaiting = ($_POST['waiting'] ?? '') === '1';
$cleanup = (new PhotoCleanupService())->run($isWaiting);
ActivityLogService::removeOld();

$outbox = OutboxService::getInstance();
$outbox->process();

$answer = ['pending' => $outbox->countPending()];
if ($cleanup['more'] || $cleanup['deleted'] !== []) {
    $answer['cleanup'] = $cleanup;
}
// Last, because the first backup can take hours. It looks for guests by itself.
if ($isWaiting && !$cleanup['more']) {
    try {
        $backup = BackupService::getInstance()->step();
        if ($backup['more'] && $backup['waiting'] === null) {
            $answer['backup'] = true;
        }
    } catch (\Throwable $e) {
        LoggerService::getInstance()->getLogger('main')->error('The automatic backup failed.', ['error' => $e::class, 'line' => $e->getLine()]);
    }
}
echo json_encode($answer);
exit();
