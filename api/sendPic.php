<?php

/** @var array $config */

require_once '../lib/boot.php';

use Photobooth\Service\DatabaseManagerService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\MailService;
use Photobooth\Service\OutboxService;
use PHPMailer\PHPMailer\PHPMailer;

header('Content-Type: application/json');

$logger = LoggerService::getInstance()->getLogger('main');
$logger->debug(basename($_SERVER['PHP_SELF']));

checkCsrfOrFail($_POST);

// Simple per-session rate limiting to curb abuse (unauthenticated use)
$windowSeconds = 60; // 1 minute
$maxPerWindow  = 10; // max 10 requests per window
$now           = time();
if (!isset($_SESSION['sendpic']) || !is_array($_SESSION['sendpic'])) {
    $_SESSION['sendpic'] = ['count' => 0, 'window' => $now];
}
if (($now - ($_SESSION['sendpic']['window'] ?? 0)) > $windowSeconds) {
    $_SESSION['sendpic'] = ['count' => 0, 'window' => $now];
}
if (($_SESSION['sendpic']['count'] ?? 0) >= $maxPerWindow) {
    $data = [
        'success' => false,
        'error'   => 'Rate limit exceeded. Please wait a few minutes and try again.',
    ];
    $logger->info('message', $data);
    echo json_encode($data);
    exit();
}

if (!$config['mail']['enabled']) {
    echo json_encode(['success' => false, 'error' => LanguageService::getInstance()->translate('mailError')]);
    exit();
}

// Validate email addresses (comma-separated)
if (empty($_POST['recipient'])) {
    $data = [
        'success' => false,
        'error' => 'E-Mail address is required',
    ];
    $logger->info('message', $data);
    echo json_encode($data);
    exit();
}

// Split the comma-separated email addresses
$recipients = array_filter(array_map('trim', explode(',', $_POST['recipient'])));
// enforce reasonable recipient cap
$recipients = array_slice($recipients, 0, 10);
$invalidEmails = [];

// Check each email address
foreach ($recipients as $recipient) {
    if (!PHPMailer::validateAddress($recipient)) {
        $invalidEmails[] = $recipient;
    }
}

if (!empty($invalidEmails)) {
    $data = [
        'success' => false,
        'error' => 'Invalid email addresses: ' . implode(', ', $invalidEmails),
    ];
    // Keep guest addresses out of the log
    $logger->info('Invalid email addresses entered.', ['count' => count($invalidEmails)]);
    echo json_encode($data);
    exit();
}

if ($config['mail']['send_all_later']) {
    $mailService = MailService::getInstance();
    // Save each recipient to the database
    foreach ($recipients as $recipient) {
        $mailService->addRecipientToDatabase($recipient);
    }
    echo json_encode(['success' => true, 'saved' => true]);
    exit();
}

if (empty($_POST['image'])) {
    $data = [
        'success' => false,
        'error' => 'Image not defined',
    ];
    $logger->debug('message', $data);
    echo json_encode($data);
    exit();
}

$postImage = basename($_POST['image']);
if ($postImage === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $postImage)) {
    $data = [
        'success' => false,
        'error'   => 'Invalid image name',
    ];
    $logger->debug('message', $data);
    echo json_encode($data);
    exit();
}
$database = DatabaseManagerService::getInstance();
if (!$database->isInDB($postImage)) {
    $data = [
        'success' => false,
        'error' => 'Image not found in database',
    ];
    $logger->info('message', $data);
    echo json_encode($data);
    exit();
}

// The outbox sends the e-mails in the background and tries again while the internet is down
$outbox = OutboxService::getInstance();
foreach (array_unique($recipients) as $recipient) {
    if (!$outbox->addMail($recipient, $postImage)) {
        echo json_encode([
            'success' => false,
            'error' => LanguageService::getInstance()->translate('mailError'),
        ]);
        exit();
    }
}

$_SESSION['sendpic']['count']++;
echo json_encode(['success' => true, 'queued' => true]);
exit();
