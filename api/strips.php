<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Exception\DesignPackageException;
use Photobooth\Exception\StripDesignException;
use Photobooth\FileUploader;
use Photobooth\Service\ActivityLogService;
use Photobooth\Service\DailySummaryService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\PaperCounterService;
use Photobooth\Service\StripDesignEditorService;
use Photobooth\Service\StripDesignService;
use Photobooth\Service\StripFolderService;
use Photobooth\Utility\PrintSheetUtility;
use Photobooth\Utility\QrCodeUtility;
use Photobooth\Utility\StripArtwork;

/*
 * The Strip Designs page of the admin panel. StripDesignEditorService does the work and checks everything.
 *
 * GET  list, get (id), download (id, only: "picture", or empty for the design file,
 *      version: "2" for a design file that booths before 1.4.0 can read)
 * POST import (file "template"), package (file "template"), propose (id, picture), suggest (picture, id),
 *      cut (picture, boxes, mode, radius, tolerance, id), preview (data, sheet), printed, save (data, token, keep),
 *      duplicate (id, name), enable (id, enabled, token), season (id, season, token),
 *      seasonal (ids, and enabled or season), delete (id, token),
 *      folders (folders, token)
 *      For the Template Editor: art (file "template", a picture of any shape), font (file "template", a TTF), qr (link)
 *
 * "list" also answers with the folders for guests and "foldersToken". "folders" saves all of them. See StripFolderService.
 *
 * "data", "boxes", "ids", "folders", and "season" are JSON. An empty "season" stands for all year. Without a token, "save" adds
 * a new design. With "keep", the old version of a replaced design is kept like a deleted one. "package" (a design file) and "propose" (another picture for a design) only answer with "data" for
 * "save", so staff see it first.
 *
 * Errors have "error" for the log and "reason" for the page: a constant of StripDesignException or
 * DesignPackageException, or login, csrf, method, request, upload_limit, upload_failed, or server. "detail" is the
 * name of the file in the ZIP that is the problem.
 *
 * "suggest", "import", "propose", and "cut" also say where the boxes come from: "source" is "holes", "frames" (the empty
 * photo frames of Canva, which are not see-through yet), or null. Then "problem" is "none", "shape" (not sure),
 * "crosses_cut", "too_many", or "jpg" (only a PNG is exact enough). "front" is "kept" if artwork in front of a frame
 * stays there, "lost" if it would be cut off, or "none". "cutLine" of a picture is null or a line of the artwork near
 * the cut: {"top": x, "bottom": x, "isStraight": bool, "isCentered": bool}. "cut" with the mode "frames" makes exactly
 * the frames of Canva see-through. It needs no boxes.
 *
 * "preview" with "sheet" is for the printer: it has the correction of the printer and of "data".
 *
 * "download" answers with the file, and "preview" with a JPG. "printed" counts one test sheet that the page sent to
 * the printer. "counted" is false if it could not be counted.
 */

header('Cache-Control: no-store');

$respond = static function (array $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit();
};
$fail = static fn (int $status, string $reason, string $message, string $detail = ''): never => $respond(['error' => $message, 'reason' => $reason] + ($detail === '' ? [] : ['detail' => $detail]), $status);

// The same rule as in admin/admin_boot.php, but the page needs an answer instead of the login page.
if ($config['login']['enabled'] && ($_SESSION['auth'] ?? false) !== true) {
    $fail(401, 'login', 'Login required');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET') {
    $input = $_GET;
    $actions = ['list', 'get', 'download'];
} elseif ($method === 'POST') {
    // PHP drops everything if the request is larger than post_max_size, also the token.
    if ($_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $fail(413, 'upload_limit', 'The request is larger than PHP allows.');
    }
    $token = $_POST['csrf'] ?? null;
    if (!is_string($token) || !hash_equals((string) ($_SESSION['csrf'] ?? ''), $token)) {
        $fail(403, 'csrf', 'Invalid CSRF token');
    }
    $input = $_POST;
    $actions = ['import', 'package', 'propose', 'suggest', 'cut', 'preview', 'printed', 'save', 'duplicate', 'enable', 'season', 'seasonal', 'delete', 'folders', 'art', 'font', 'qr'];
} else {
    header('Allow: GET, POST');
    $fail(405, 'method', 'Method not allowed.');
}
// Drawing a preview takes a while, and other requests must not wait for it.
session_write_close();

$text = static function (string $field) use ($input): string {
    $value = $input[$field] ?? '';

    return is_string($value) ? $value : '';
};
$json = static function (string $field) use ($text, $fail): array {
    $value = json_decode($text($field), true, 8);
    if (!is_array($value)) {
        $fail(400, 'request', $field . ' is not valid JSON.');
    }

    return $value;
};

$respondSaved = static function (array $design) use ($respond): never {
    ActivityLogService::add(ActivityLogService::DESIGN_SAVED, ['design' => $design['id']]);
    $respond(['design' => $design]);
};

$action = $text('action');
if (!in_array($action, $actions, true)) {
    $fail(400, 'request', 'Unknown action.');
}

try {
    $editor = StripDesignEditorService::getInstance();
    switch ($action) {
        case 'list':
            $respond(['designs' => $editor->list()] + StripFolderService::getInstance()->list());
            // no break
        case 'get':
            $respond(['design' => $editor->get($text('id'))]);
            // no break
        case 'download':
            $file = $editor->export($text('id'), $text('only') === 'picture', $text('version') === '2');
            header('Content-Type: ' . $file['type']);
            header('Content-Disposition: attachment; filename="' . $file['name'] . '"');
            header('Content-Length: ' . strlen($file['content']));
            header('X-Content-Type-Options: nosniff');
            echo $file['content'];
            exit();
        case 'propose':
            $respond($editor->proposePicture($text('id'), $text('picture')));
            // no break
        case 'import':
        case 'package':
        case 'art':
        case 'font':
            $upload = $_FILES['template'] ?? null;
            $error = is_array($upload) && is_int($upload['error'] ?? null) ? $upload['error'] : UPLOAD_ERR_NO_FILE;
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
                $fail(413, 'upload_limit', 'The file is larger than PHP allows.');
            }
            if ($error !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
                LoggerService::getInstance()->getLogger('main')->error('Upload of a strip template failed.', ['code' => $error]);
                $fail(400, 'upload_failed', 'The file did not arrive.');
            }
            if ($action === 'font') {
                $uploader = new FileUploader('private/fonts', array_map(static fn (mixed $value): array => [$value], $upload), LoggerService::getInstance()->getLogger('main'));
                $result = $uploader->uploadFiles();
                $isThere = in_array('upload_file_already_exists', $result['failedFiles'], true);
                if (!$result['success'] && !$isThere) {
                    $fail(422, 'font', 'The file is not a font that can be used.');
                }
                $respond(['fonts' => $editor->getOwnFonts(), 'name' => $result['uploadedFiles'][0] ?? null]);
            }
            $respond(match ($action) {
                'package' => ['package' => $editor->readPackage($upload['tmp_name'])],
                'art' => ['picture' => $editor->importArtworkPicture($upload['tmp_name'])],
                default => ['picture' => $editor->importTemplate($upload['tmp_name'], $text('sheet') === 'full')],
            });
            // no break
        case 'qr':
            $link = $text('link');
            if ($link === '' || strlen($link) > StripArtwork::MAX_LINK) {
                $fail(422, 'invalid', 'The link must have 1 to ' . StripArtwork::MAX_LINK . ' characters.');
            }
            $respond(['rows' => QrCodeUtility::getRows($link)]);
            // no break
        case 'suggest':
            $respond($editor->suggestSlots($text('picture'), $text('id')));
            // no break
        case 'cut':
            if ($text('mode') === 'frames') {
                $respond(['picture' => $editor->cutFrames($text('picture'), $text('id'))]);
            }
            $respond(['picture' => $editor->cutOut(
                $text('picture'),
                $json('boxes'),
                $text('mode') === 'color',
                (int) $text('radius'),
                $text('tolerance') === '' ? 12 : (int) $text('tolerance'),
                $text('id')
            )]);
            // no break
        case 'preview':
            $design = $json('data');
            $image = $editor->renderPreview($design);
            if ($text('sheet') === '1') {
                // As a guest would get it. The rest of the page shows pictures without the correction of the print.
                /** @var array{offsetX: int, offsetY: int, bleedScale: int|float} $correction Checked by renderPreview() */
                $correction = ($design['printCalibration'] ?? []) + StripDesignService::PRINT_CALIBRATION;
                $image = PrintSheetUtility::create($image, PrintSheetUtility::getCorrection($config['print'], $correction));
            }
            header('Content-Type: image/jpeg');
            imagejpeg($image, null, $text('sheet') === '1' ? 100 : 90);
            exit();
        case 'printed':
            // Paper only. It is no print of a guest, so the limits and the print list stay as they are.
            (new PaperCounterService())->take(1);
            $respond(['counted' => (new DailySummaryService())->addSheets(1) !== null]);
            // no break
        case 'save':
            $respondSaved($editor->save($json('data'), $text('token') === '' ? null : $text('token'), $text('keep') === '1'));
            // no break
        case 'duplicate':
            $respondSaved($editor->duplicate($text('id'), $text('name')));
            // no break
        case 'enable':
            $respondSaved($editor->setEnabled($text('id'), $text('enabled') === '1', $text('token')));
            // no break
        case 'season':
            $respondSaved($editor->setSeason($text('id'), $text('season') === '' ? null : $json('season'), $text('token')));
            // no break
        case 'seasonal':
            $editor->changeSeasonal($json('ids'), isset($input['season'])
                ? ['season' => $text('season') === '' ? null : $json('season')]
                : ['enabled' => $text('enabled') === '1']);
            ActivityLogService::add(ActivityLogService::DESIGN_SAVED, ['count' => count($json('ids'))]);
            $respond(['changed' => true]);
            // no break
        case 'delete':
            $editor->delete($text('id'), $text('token'));
            ActivityLogService::add(ActivityLogService::DESIGN_DELETED, ['design' => $text('id')]);
            $respond(['deleted' => true]);
            // no break
        case 'folders':
            $saved = StripFolderService::getInstance()->save($json('folders'), $text('token'));
            if ($saved['foldersToken'] !== $text('token')) {
                ActivityLogService::add(ActivityLogService::FOLDERS_SAVED, ['count' => count($saved['folders'])]);
            }
            $respond($saved);
    }
} catch (DesignPackageException $e) {
    $fail(422, $e->reason, $e->getMessage(), $e->detail);
} catch (StripDesignException $e) {
    $status = match ($e->reason) {
        StripDesignException::NOT_FOUND => 404,
        StripDesignException::STALE, StripDesignException::EXISTS => 409,
        StripDesignException::STORAGE => 500,
        default => 422,
    };
    if ($status === 500) {
        LoggerService::getInstance()->getLogger('main')->error('A strip design could not be saved.', ['error' => (string) ($e->getPrevious() ?? $e)]);
    }
    $fail($status, $e->reason, $e->getMessage());
} catch (\Throwable $e) {
    LoggerService::getInstance()->getLogger('main')->error('Strip designs request failed.', ['action' => $action, 'error' => (string) $e]);
    $fail(500, 'server', 'Internal server error.');
}
