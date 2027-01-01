<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Service\ActivityLogService;
use Photobooth\Service\CashService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\StaffAccessService;
use Photobooth\Service\UnfinishedStripService;

/*
 * Paying with cash, for the page of the booth and its staff panel. See "paying with cash" in docs/workflow.md.
 *
 * POST with csrf and action:
 *      status  page (one of CashService::PAGES), camera ("1" if it has a picture or is not needed): {"cash": CashService::getStatus()}
 *      give    only with an open staff panel: what is missing for the next print: {"cash", "amount"}
 *      clear   only with an open staff panel: {"cash", "amount"}
 *
 * "cash" is null while guests do not pay. Only the browser of the booth itself may ask, because the money is in front of it.
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');

$answer = static function (array $data, int $status = 200): never {
    http_response_code($status);
    echo json_encode($data, JSON_THROW_ON_ERROR);
    exit();
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    $answer(['error' => 'Method not allowed.'], 405);
}
checkCsrfOrFail($_POST);
$action = $_POST['action'] ?? '';
$isStaff = $action !== 'status' && (new StaffAccessService($config['login']))->isUnlocked();
session_write_close();

if (!UnfinishedStripService::isBooth($_SERVER)) {
    $answer(['error' => 'Only the booth itself takes money.'], 403);
}
if (!in_array($action, ['status', 'give', 'clear'], true)) {
    $answer(['error' => 'Invalid action.'], 400);
}
if ($action !== 'status' && !$isStaff) {
    $answer(['error' => 'staff_panel_locked'], 403);
}
if (!CashService::isOn($config)) {
    $answer(['cash' => null]);
}

try {
    $cash = new CashService($config);
    if ($action === 'status') {
        $page = $_POST['page'] ?? '';
        if (!in_array($page, CashService::PAGES, true)) {
            $answer(['error' => 'Invalid page.'], 400);
        }
        $answer(['cash' => $cash->getStatus(['page' => $page, 'camera' => ($_POST['camera'] ?? '') === '1'])]);
    }
    $amount = $action === 'give' ? $cash->give() : $cash->clearCredit();
    if ($amount > 0) {
        ActivityLogService::add($action === 'give' ? ActivityLogService::CASH_GIVEN : ActivityLogService::CASH_CLEARED, ['count' => $amount]);
    }
    $answer(['cash' => $cash->getStatus(), 'amount' => $amount]);
} catch (\Throwable $e) {
    LoggerService::getInstance()->getLogger('main')->error('Cash request failed.', ['error' => $e->getMessage()]);
    $answer(['error' => 'Internal server error.'], 500);
}
