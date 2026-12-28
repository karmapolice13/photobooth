<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Service\ConfigurationService;
use Photobooth\Service\DailySummaryService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\PaperCounterService;
use Photobooth\Utility\PrintAlignmentUtility;
use Photobooth\Utility\PrintSheetUtility;

/*
 * Print alignment for the admin panel: how the prints of this printer are moved and scaled.
 *
 * GET                                    {"values": {...}, "defaults": {...}, "limits": {...}}
 * GET  action=sheet                      the test sheet (PNG), always without a correction
 * GET  action=sheet, and values          the same sheet with these values, to check them before they are saved
 * POST action=measure, left, right, top, bottom, cut, whiteBorder
 *                                        {"values": {...}}: a proposal for save. Nothing is saved.
 * POST action=save, and values           {"values": {...}, ...} as GET. Values that are left out stay as they are.
 * POST action=reset                      as save, with the defaults
 * POST action=printed                    counts one test sheet that was sent to the printer: {"counted": true}
 *
 * Values: offsetX and offsetY in pixels (300 for an inch), bleedScale in percent, edgeFill ("1" or "0"), and pageSize
 * ("paper" or "4x6"). Positive offsets move the print to the right and down.
 *
 * The answers for measure are millimeters from the test sheet with a point. "cut" is empty or a number, negative on the
 * left. "whiteBorder" is "1" if an edge of the paper is white.
 *
 * Errors have "error" for the log and "reason" for the page: a constant of PrintAlignmentUtility, or login, csrf,
 * method, request, changed, or server.
 */

header('Cache-Control: no-store');

$respond = static function (array $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_THROW_ON_ERROR);
    exit();
};
$fail = static fn (int $status, string $reason, string $message): never => $respond(['error' => $message, 'reason' => $reason], $status);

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

$input = $method === 'POST' ? $_POST : $_GET;
$settings = ['offsetX' => 'offset_x', 'offsetY' => 'offset_y', 'bleedScale' => 'bleed_scale', 'edgeFill' => 'edge_fill', 'pageSize' => 'page_size'];
$getNumber = static function (string $field, bool $isWhole = false) use ($input, $fail): float|int|null {
    $value = $input[$field] ?? '';
    if ($value === '') {
        return null;
    }
    $number = filter_var($value, $isWhole ? FILTER_VALIDATE_INT : FILTER_VALIDATE_FLOAT);
    if ($number === false) {
        $fail(422, PrintAlignmentUtility::INVALID, $field . ' is not a number.');
    }

    return $number;
};
/** @return array<string, bool|float|int|string> The settings that were sent */
$getValues = static function () use ($input, $getNumber, $fail): array {
    $values = [];
    foreach (['offsetX' => 'offset_x', 'offsetY' => 'offset_y'] as $field => $setting) {
        $value = $getNumber($field, true);
        if ($value !== null) {
            if (abs($value) > PrintSheetUtility::MAX_OFFSET) {
                $fail(422, PrintAlignmentUtility::TOO_FAR, $field . ' is too large.');
            }
            $values[$setting] = (int) $value;
        }
    }
    $scale = $getNumber('bleedScale');
    if ($scale !== null) {
        if (!($scale >= PrintSheetUtility::MIN_SCALE && $scale <= PrintSheetUtility::MAX_SCALE)) {
            $fail(422, PrintAlignmentUtility::TOO_FAR, 'bleedScale is out of range.');
        }
        $values['bleed_scale'] = round((float) $scale, 1);
    }
    foreach (['edgeFill' => ['edge_fill', ['1' => true, '0' => false]], 'pageSize' => ['page_size', ['paper' => 'paper', '4x6' => '4x6']]] as $field => [$setting, $choices]) {
        if (isset($input[$field])) {
            $value = $input[$field];
            if (!is_string($value) || !array_key_exists($value, $choices)) {
                $fail(422, PrintAlignmentUtility::INVALID, $field . ' has an unknown value.');
            }
            $values[$setting] = $choices[$value];
        }
    }

    return $values;
};
$toNames = static fn (array $print): array => array_map(static fn (string $setting): mixed => $print[$setting], $settings);
$describe = static fn (array $print): array => [
    'values' => $toNames($print),
    'defaults' => $toNames(ConfigurationService::getInstance()->getDefaultConfiguration()['print']),
    'limits' => [
        'offset' => PrintSheetUtility::MAX_OFFSET,
        'minScale' => PrintSheetUtility::MIN_SCALE,
        'maxScale' => PrintSheetUtility::MAX_SCALE,
        'reading' => PrintAlignmentUtility::MAX_READING,
        'cutReading' => PrintAlignmentUtility::MAX_CUT_READING,
        'readingStep' => PrintAlignmentUtility::STEP,
    ],
];

try {
    $action = $input['action'] ?? '';
    if ($method === 'GET' && $action === '') {
        $respond($describe($config['print']));
    } elseif ($method === 'GET' && $action === 'sheet') {
        $sheet = PrintAlignmentUtility::createTestSheet();
        $values = $getValues();
        if ($values !== []) {
            $sheet = PrintSheetUtility::create($sheet, PrintSheetUtility::getCorrection($values));
        }
        header('Content-Type: image/png');
        imagepng($sheet);
        exit();
    } elseif ($method === 'POST' && $action === 'measure') {
        $reading = ['whiteBorder' => ($input['whiteBorder'] ?? '') === '1', 'cut' => $getNumber('cut')];
        foreach (PrintAlignmentUtility::EDGES as $edge) {
            $reading[$edge] = $getNumber($edge);
        }
        $result = PrintAlignmentUtility::measure($reading);
        if (is_string($result)) {
            $fail(422, $result, 'These answers give no correction.');
        }
        $respond(['values' => $result]);
    } elseif ($method === 'POST' && ($action === 'save' || $action === 'reset')) {
        $configuration = ConfigurationService::getInstance();
        $data = $configuration->getProcessedConfiguration();
        $values = $action === 'reset'
            ? array_intersect_key($configuration->getDefaultConfiguration()['print'], array_flip($settings))
            : $getValues();
        $data['print'] = array_replace($data['print'], $values);
        if (!$configuration->update($data, $configuration->getConfigurationRevision())) {
            $fail(409, 'changed', 'The settings changed at the same time.');
        }
        $respond($describe(array_replace($config['print'], $values)));
    } elseif ($method === 'POST' && $action === 'printed') {
        // Paper only. It is no print of a guest, so the limits and the print list stay as they are.
        (new PaperCounterService())->take(1);
        $respond(['counted' => (new DailySummaryService())->addSheets(1) !== null]);
    }
    $fail(400, 'request', 'Unknown action.');
} catch (\Throwable $e) {
    LoggerService::getInstance()->getLogger('main')->error('Print alignment request failed.', ['error' => (string) $e]);
    $fail(500, 'server', 'Internal server error.');
}
