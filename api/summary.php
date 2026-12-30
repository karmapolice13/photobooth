<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Service\ActivityLogService;
use Photobooth\Service\DailySummaryService;
use Photobooth\Service\LoggerService;

/*
 * The daily summary, for the admin.
 *
 * GET  from, to (days like 2026-12-31, together the last 30 days if left out), format=csv for the export
 * POST with csrf: action=delete, from, to
 *
 * Errors have "error" for the log and "reason" for the page: login, csrf, method, action, range, or server.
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

try {
    $summary = new DailySummaryService();
    $today = $summary->getToday();
    $input = $method === 'POST' ? $_POST : $_GET;
    if ($method === 'GET' && !isset($input['from']) && !isset($input['to'])) {
        $input['from'] = (new \DateTimeImmutable($today))->modify('-29 days')->format('Y-m-d');
        $input['to'] = $today;
    }
    $from = is_string($input['from'] ?? null) ? $input['from'] : '';
    $to = is_string($input['to'] ?? null) ? $input['to'] : '';

    if ($method === 'POST') {
        if (($_POST['action'] ?? null) !== 'delete') {
            $fail(400, 'action', 'Invalid action.');
        }
        $deletedDays = $summary->delete($from, $to);
        if ($deletedDays > 0) {
            ActivityLogService::add(ActivityLogService::SUMMARY_DELETED, ['count' => $deletedDays]);
        }
        echo json_encode(['deletedDays' => $deletedDays], JSON_THROW_ON_ERROR);
        exit();
    }

    $result = $summary->getSummary($from, $to);
    if (($_GET['format'] ?? '') === 'csv') {
        $csv = DailySummaryService::toCsv($result);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="booth-summary-' . $from . '-to-' . $to . '.csv"');
        echo $csv;
        exit();
    }
    echo json_encode(['today' => $today] + $result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (\InvalidArgumentException $e) {
    $fail(400, 'range', $e->getMessage());
} catch (\Throwable $e) {
    LoggerService::getInstance()->getLogger('main')->error('Daily summary request failed.', ['error' => $e->getMessage()]);
    $fail(500, 'server', 'Internal server error.');
}
