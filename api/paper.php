<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Service\LoggerService;
use Photobooth\Service\PaperCounterService;
use Photobooth\Service\StaffAccessService;

/*
 * The paper counter, for an open staff panel or the admin. Each request keeps the staff panel open.
 *
 * GET  reads the counter
 * POST with csrf: action=sheets (sheets), action=warning (warning), action=off
 *
 * All of them answer with state (off, ok, low, empty), sheets (null if off), warning, and damaged. Errors have
 * "error" for the log and "reason" for the page: locked, csrf, method, action, number, damaged, or server.
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');

$fail = static function (int $status, string $reason, string $message): never {
    http_response_code($status);
    echo json_encode(['error' => $message, 'reason' => $reason], JSON_THROW_ON_ERROR);
    exit();
};

// The same rule for the admin as in admin/admin_boot.php.
$isAdmin = !$config['login']['enabled'] || ($_SESSION['auth'] ?? false) === true;
if (!(new StaffAccessService($config['login']))->isUnlocked() && !$isAdmin) {
    $fail(403, 'locked', 'The staff panel is locked.');
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    $fail(405, 'method', 'Method not allowed.');
}
if ($method === 'POST') {
    $token = $_POST['csrf'] ?? null;
    if (!is_string($token) || !hash_equals((string) ($_SESSION['csrf'] ?? ''), $token)) {
        $fail(403, 'csrf', 'Invalid CSRF token');
    }
}
session_write_close();

$number = static function (string $field) use ($fail): int {
    $value = filter_var($_POST[$field] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => PaperCounterService::MAX_SHEETS]]);
    if (!is_int($value)) {
        $fail(400, 'number', $field . ' must be a whole number from 0 to ' . PaperCounterService::MAX_SHEETS . '.');
    }

    return $value;
};

try {
    $paper = new PaperCounterService();
    $status = $method === 'GET' ? $paper->getStatus() : match ($_POST['action'] ?? null) {
        'sheets' => $paper->setSheets($number('sheets')),
        'warning' => $paper->setWarning($number('warning')),
        'off' => $paper->turnOff(),
        default => $fail(400, 'action', 'Invalid action.'),
    };
    echo json_encode($status, JSON_THROW_ON_ERROR);
} catch (\DomainException $e) {
    $fail(409, 'damaged', $e->getMessage());
} catch (\Throwable $e) {
    LoggerService::getInstance()->getLogger('main')->error('Paper counter request failed.', ['error' => $e->getMessage()]);
    $fail(500, 'server', 'Internal server error.');
}
