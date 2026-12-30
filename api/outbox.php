<?php

require_once '../lib/boot.php';

use Photobooth\Service\ActivityLogService;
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
$cleanup = (new PhotoCleanupService())->run(($_POST['waiting'] ?? '') === '1');
ActivityLogService::removeOld();

$outbox = OutboxService::getInstance();
$outbox->process();

$answer = ['pending' => $outbox->countPending()];
if ($cleanup['more'] || $cleanup['deleted'] !== []) {
    $answer['cleanup'] = $cleanup;
}
echo json_encode($answer);
exit();
