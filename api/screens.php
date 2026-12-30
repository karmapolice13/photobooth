<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Collage;
use Photobooth\Exception\DesignPackageException;
use Photobooth\Exception\ScreenDesignException;
use Photobooth\Service\ActivityLogService;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\ProcessService;
use Photobooth\Service\ScreenDesignService;
use Photobooth\Service\SeasonLookService;
use Photobooth\Utility\MotionUtility;
use Photobooth\Utility\StartPageUtility;

/*
 * The look of the guest screens, their animations, and what the start page shows, for the Booth Screens page (admin/screens).
 *
 * GET
 * GET  action=download, id, and app ("1" for a look of the app): the design file (ZIP)
 * POST with csrf, name (one of SeasonLookService::SETTINGS), and value: saves one setting
 * POST with csrf, name (motion_<moment>), and value, both as in MotionUtility: saves one animation
 * POST with csrf, name=motion_set, and value (one of MotionUtility::SETS): saves the animations of a set
 * POST with csrf, name (start_<switch>, one of StartPageUtility::SWITCHES), and value: saves what the start page shows
 * POST with csrf, action, and:
 *      picture  file, layer ("1" for a layer): {"picture": {"name", "url"}} for save
 *      package  file: {"package": ...} as ScreenDesignService::readPackage(), for save
 *      save     data (JSON), token (empty for a new screen)
 *      copy     id, app, name (or empty)
 *      delete   id, token
 *
 * Animations, season_random, and the start page have the values "on" and "off". An own screen has the value "own:<id>".
 *
 * GET, a setting, save, copy, and delete answer with:
 * {"season": "auto", "looks": {"christmas": "christmas-b", ...}, "today": "christmas-b" | "own:party" | "off",
 *  "dates": {"christmas": [{"from": "11-16", "to": "01-06"}], ...}, "isCameraBehind": false,
 *  "random": {"on": true, "theme": "christmas" | null, "screens": {"christmas": ["christmas-a", "own:party"], ...}}, the
 *  theme of now and the screens of each theme that can take part,
 *  "animations": true, "motion": {"start": "fade", ...}, "own": [own screens as ScreenDesignService::list()],
 *  "start": {...} as StartPageUtility::describe(), "view": {"data", "urls"} of the look of the app today or null, "saved": "party"}
 * "saved" is the ID after save and copy.
 *
 * Errors have "error" for the log and "reason" for the page: a constant of ScreenDesignException,
 * StripDesignException (for pictures), or DesignPackageException, or login, csrf, method, value, changed,
 * upload_limit, upload_failed, start_empty (guests could not start), or server. "detail" is the file, the field, or the contrast that is the problem.
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');
// The page shows and saves the setup of the shop, also while an event runs.
$config = ConfigurationService::getInstance()->getShopConfiguration();

$fail = static function (int $status, string $reason, string $message, string $detail = ''): never {
    http_response_code($status);
    echo json_encode(['error' => $message, 'reason' => $reason] + ($detail === '' ? [] : ['detail' => $detail]), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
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
    // PHP drops everything if the request is larger than post_max_size, also the token.
    if ($_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $fail(413, 'upload_limit', 'The request is larger than PHP allows.');
    }
    $token = $_POST['csrf'] ?? null;
    if (!is_string($token) || !hash_equals((string) ($_SESSION['csrf'] ?? ''), $token)) {
        $fail(403, 'csrf', 'Invalid CSRF token');
    }
}
// Large pictures take a while, and other requests must not wait for them.
session_write_close();

$input = $method === 'POST' ? $_POST : $_GET;
$text = static fn (string $field): string => is_string($input[$field] ?? null) ? $input[$field] : '';
$getUpload = static function () use ($fail): string {
    $upload = $_FILES['file'] ?? null;
    $error = is_array($upload) && is_int($upload['error'] ?? null) ? $upload['error'] : UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        $fail(413, 'upload_limit', 'The file is larger than PHP allows.');
    }
    if ($error !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
        LoggerService::getInstance()->getLogger('main')->error('Upload of a booth screen failed.', ['code' => $error]);
        $fail(400, 'upload_failed', 'The file did not arrive.');
    }

    return $upload['tmp_name'];
};
/** @param array<string, bool|int|string> $values */
$saveSettings = static function (array $values, string $section = 'ui') use (&$config, $fail): void {
    $configuration = ConfigurationService::getInstance();
    $data = $configuration->getProcessedConfiguration();
    $data[$section] = array_replace($data[$section], $values);
    if (!$configuration->update($data, $configuration->getConfigurationRevision())) {
        $fail(409, 'changed', 'The settings changed at the same time.');
    }
    $config[$section] = array_replace($config[$section], $values);
};
$saveStartPage = static function (string $switch, bool $isOn) use (&$config, $saveSettings, $fail): void {
    [$section, $name] = StartPageUtility::SWITCHES[$switch];
    $values = [$name => $isOn];
    // A booth that only takes videos can still change the rest.
    if (!$isOn && in_array($switch, ['strip', 'photo'], true) && !StartPageUtility::canStart(array_replace_recursive($config, [$section => $values]))) {
        $fail(422, 'start_empty', 'Guests need a strip or a single photo to start.');
    }
    if ($switch === 'strip' && $isOn) {
        // As in api/admin.php, because the layout may have changed while strips were off
        $limit = Collage::calculateLimit($config['collage']);
        $values += ['limit' => $limit['limit'], 'placeholder' => $limit['placeholderEnabled']];
    }
    $saveSettings($values, $section);
    if ($section !== 'ui') {
        // The server of the remote buttons only reads the settings when it starts, which the start page does.
        ProcessService::getInstance()->shutdown();
    }
};
/** An own screen that is gone, or that belongs to another season now, leaves its place in the settings. */
$releaseScreen = static function (string $id, bool $isDeleted, ?string $season) use (&$config, $saveSettings): void {
    $values = [];
    foreach (['season', ...array_map(static fn (string $name): string => 'season_' . $name, array_keys(SeasonLookService::LOOKS))] as $name) {
        if (($config['ui'][$name] ?? null) === ScreenDesignService::PREFIX . $id && ($isDeleted || ($name !== 'season' && $name !== 'season_' . $season))) {
            $values[$name] = SeasonLookService::getValues($name)[0];
        }
    }
    if ($values !== []) {
        $saveSettings($values);
    }
};
$saved = [];

try {
    $screens = ScreenDesignService::getInstance();
    $action = $text('action');
    if ($method === 'GET') {
        if ($action === 'download') {
            $file = $screens->export($text('id'), $text('app') === '1');
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $file['name'] . '"');
            header('Content-Length: ' . strlen($file['content']));
            header('X-Content-Type-Options: nosniff');
            echo $file['content'];
            exit();
        }
    } elseif ($action === '') {
        $name = $_POST['name'] ?? null;
        $value = $_POST['value'] ?? null;
        $motions = $name === 'motion_set' && is_string($value) ? MotionUtility::getSetSettings($value) : null;
        if ($motions === null && is_string($name) && MotionUtility::isValue($name, $value)) {
            $motions = [$name => $value];
        }
        $switch = is_string($name) && str_starts_with($name, 'start_') ? substr($name, strlen('start_')) : '';
        $isSwitch = isset(StartPageUtility::SWITCHES[$switch]) && in_array($value, ['on', 'off'], true);
        $isValue = is_string($name) && is_string($value) && SeasonLookService::isValue($name, $value);
        $id = ScreenDesignService::getOwnId($value);
        if ($isValue && $id !== null) {
            // A season only takes the screens that were made for it.
            $screen = $screens->find($id)['screen'] ?? null;
            $isValue = $screen !== null && ($name === 'season' || $name === 'season_' . $screen['season']);
        }
        if (!$isValue && !$isSwitch && $motions === null) {
            $fail(400, 'value', 'Unknown look.');
        }
        if ($isSwitch) {
            $saveStartPage($switch, $value === 'on');
        } else {
            $saveSettings($motions ?? [$name => SeasonLookService::isSwitch($name) ? $value === 'on' : $value]);
            if ($name === 'season_random') {
                SeasonLookService::getInstance()->restartRandom();
            }
        }
    } elseif ($action === 'picture') {
        echo json_encode(['picture' => $screens->importPicture($getUpload(), $text('layer') === '1')], JSON_THROW_ON_ERROR);
        exit();
    } elseif ($action === 'package') {
        echo json_encode(['package' => $screens->readPackage($getUpload())], JSON_THROW_ON_ERROR);
        exit();
    } elseif ($action === 'save') {
        $entry = $screens->save(json_decode($text('data'), true, 8), $text('token') === '' ? null : $text('token'));
        $releaseScreen($entry['id'], false, $entry['season']);
        $saved = ['saved' => $entry['id']];
    } elseif ($action === 'copy') {
        $saved = ['saved' => $screens->duplicate($text('id'), $text('app') === '1', $text('name'))['id']];
    } elseif ($action === 'delete') {
        $screens->delete($text('id'), $text('token'));
        $releaseScreen($text('id'), true, null);
        ActivityLogService::add(ActivityLogService::SCREEN_DELETED, ['design' => $text('id')]);
    } else {
        $fail(400, 'value', 'Unknown action.');
    }
    if ($saved !== []) {
        ActivityLogService::add(ActivityLogService::SCREEN_SAVED, ['design' => $saved['saved']]);
    }
    echo json_encode(SeasonLookService::getInstance()->getOverview($config) + $saved, JSON_THROW_ON_ERROR);
} catch (DesignPackageException $e) {
    $fail(422, $e->reason, $e->getMessage(), $e->detail);
} catch (ScreenDesignException $e) {
    $status = match ($e->reason) {
        ScreenDesignException::NOT_FOUND => 404,
        ScreenDesignException::STALE, ScreenDesignException::EXISTS => 409,
        ScreenDesignException::STORAGE => 500,
        default => 422,
    };
    if ($status === 500) {
        LoggerService::getInstance()->getLogger('main')->error('A booth screen could not be saved.', ['error' => (string) ($e->getPrevious() ?? $e)]);
    }
    $fail($status, $e->reason, $e->getMessage(), $e->detail);
} catch (\Throwable $e) {
    LoggerService::getInstance()->getLogger('main')->error('Booth screens request failed.', ['error' => (string) $e]);
    $fail(500, 'server', 'Internal server error.');
}
