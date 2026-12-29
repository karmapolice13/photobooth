<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Exception\EventException;
use Photobooth\Service\EventService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\ProcessService;

/*
 * Events with their own designs, screen, limits, and photos, for the Events page (admin/events).
 *
 * GET
 * POST with csrf, action, and:
 *      save           data (JSON as in EventService::save()), id and token (both empty for a new event)
 *      copy           id
 *      delete         id
 *      problems       id: {"problems": [...]} as EventService::getProblems()
 *      start          id, confirmed ("1" after the question)
 *      end
 *      photos         id: {"photos": {"strips": [...], "photos": [...]}} as EventService::getPhotos()
 *      summary        id: {"summary": {...}} as EventService::getSummary()
 *      delete_photos  id, confirmed ("1" after the question)
 *
 * GET and all actions that change something answer with:
 * {"events": [EventService::list()], "running": {"id", "since"} or null, "problem": EventService::getRunningProblem(),
 *  "defaults": {...} as EventService::getDefaults(), "saved": "<id>" after save and copy,
 *  "deleted": {"deleted", "waiting", "left"} after delete_photos}
 *
 * Errors have "error" for the log, "reason", "field", and "data" for the page. "reason" is a constant of EventException,
 * or login_off, login, csrf, method, request, or server. With "confirm", ask staff and send the request again with
 * confirmed=1. "data" has "problems" for start, or "photos" and "copied" for delete_photos, as in the summary.
 *
 * The answers have the names of the hosts, so this always needs the login. Never log the request.
 */

header('Cache-Control: no-store');

$respond = static function (array $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_THROW_ON_ERROR);
    exit();
};
$fail = static fn (int $status, string $reason, string $message, string $field = '', array $data = []): never => $respond(['error' => $message, 'reason' => $reason, 'field' => $field, 'data' => (object) $data], $status);

if (!$config['login']['enabled']) {
    $fail(403, 'login_off', 'Turn on the admin login first.');
}
if (($_SESSION['auth'] ?? false) !== true) {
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
// Many photos take a while, and other requests must not wait for them.
session_write_close();

$text = static fn (string $field): string => is_string($_POST[$field] ?? null) ? $_POST[$field] : '';
$isConfirmed = $text('confirmed') === '1';
$id = $text('id');
$events = EventService::getInstance();
$result = [];

try {
    if ($method === 'POST') {
        switch ($text('action')) {
            case 'save':
                $data = json_decode($text('data'), true, 8);
                if (!is_array($data)) {
                    $fail(400, 'request', 'data is not valid.');
                }
                $result['saved'] = $events->save($data, $id === '' ? null : $id, $id === '' ? null : $text('token'))['id'];
                break;
            case 'copy':
                $result['saved'] = $events->copy($id)['id'];
                break;
            case 'delete':
                $events->delete($id);
                break;
            case 'problems':
                $respond(['problems' => $events->getProblems($id)]);
                // no break
            case 'start':
                $events->start($id, $isConfirmed);
                break;
            case 'end':
                $events->end();
                break;
            case 'photos':
                $respond(['photos' => $events->getPhotos($id)]);
                // no break
            case 'summary':
                $respond(['summary' => $events->getSummary($id)]);
                // no break
            case 'delete_photos':
                set_time_limit(0);
                $result['deleted'] = $events->deletePhotos($id, $isConfirmed);
                break;
            default:
                $fail(400, 'request', 'Unknown action.');
        }
        if (in_array($text('action'), ['save', 'start', 'end'], true)) {
            // The server of the remote buttons only reads the settings when it starts, which the start page does.
            ProcessService::getInstance()->shutdown();
        }
    }
    $running = $events->getRunning();
    $respond($result + [
        // An empty list is no object in JSON, and the page adds keys to it.
        'events' => array_map(static fn (array $event): array => isset($event['animations']) ? ['animations' => (object) $event['animations']] + $event : $event, $events->list()),
        'running' => $running === null ? null : ['id' => $running['id'], 'since' => $running['since']],
        'problem' => $events->getRunningProblem(),
        'paper' => $events->getPaperToSwitchTo(),
        'defaults' => ['animations' => new stdClass()] + $events->getDefaults(),
    ]);
} catch (EventException $e) {
    $status = match ($e->reason) {
        EventException::NOT_FOUND => 404,
        EventException::STALE, EventException::RUNNING, EventException::OTHER_RUNNING, EventException::CONFIRM,
        EventException::VISIT, EventException::PRINTING, EventException::PHOTOS => 409,
        EventException::STORAGE => 500,
        default => 422,
    };
    if ($status === 500) {
        LoggerService::getInstance()->getLogger('main')->error('An event could not be changed.', ['error' => $e->getMessage(), 'cause' => $e->getPrevious()?->getMessage()]);
    }
    $fail($status, $e->reason, $e->getMessage(), $e->field, $e->data);
} catch (\Throwable $e) {
    // Only the message, because the arguments in a stack trace may have the names of the hosts.
    LoggerService::getInstance()->getLogger('main')->error('Events request failed.', ['error' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()]);
    $fail(500, 'server', 'Internal server error.');
}
