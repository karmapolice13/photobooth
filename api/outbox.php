<?php

require_once '../lib/boot.php';

use Photobooth\Service\OutboxService;

header('Content-Type: application/json');

checkCsrfOrFail($_POST);

// Close the session without saving it: other requests must not wait, and a page
// that calls this all day must not keep an admin logged in.
session_abort();
// Guests move on to the next page while this is still sending.
ignore_user_abort(true);
set_time_limit(0);

$outbox = OutboxService::getInstance();
$outbox->process();

echo json_encode(['pending' => $outbox->countPending()]);
exit();
