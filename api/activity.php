<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Service\ActivityLogService;
use Photobooth\Service\LoggerService;

/*
 * The activity log, for the Activity Log page (admin/activity). It can only be read.
 *
 * GET  month (like 2026-12, this month if left out), format=csv for the export
 *
 * Answers with {"month", "months": [...], "entries": [{"at", "kind", "by", "text"}], "broken"}, the newest first.
 *
 * Errors have "error" for the log and "reason" for the page: login, method, month, or server.
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');

$fail = static function (int $status, string $reason, string $message): never {
    http_response_code($status);
    echo json_encode(['error' => $message, 'reason' => $reason], JSON_THROW_ON_ERROR);
    exit();
};

// The same rule as in admin/admin_boot.php, but the page needs an answer instead of the login page.
if ($config['login']['enabled'] && ($_SESSION['auth'] ?? false) !== true) {
    $fail(401, 'login', 'Login required');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    $fail(405, 'method', 'Method not allowed.');
}
session_write_close();

try {
    $month = $_GET['month'] ?? date('Y-m');
    $month = is_string($month) ? $month : '';
    if (($_GET['format'] ?? '') === 'csv') {
        $csv = ActivityLogService::toCsv($month);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="booth-activity-' . $month . '.csv"');
        echo $csv;
        exit();
    }
    echo json_encode(
        ['month' => $month, 'months' => ActivityLogService::getMonths()] + ActivityLogService::getMonth($month),
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
    );
} catch (\InvalidArgumentException $e) {
    $fail(400, 'month', $e->getMessage());
} catch (\Throwable $e) {
    LoggerService::getInstance()->getLogger('main')->error('Activity log request failed.', ['error' => $e->getMessage()]);
    $fail(500, 'server', 'Internal server error.');
}
