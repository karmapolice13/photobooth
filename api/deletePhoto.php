<?php

/** @var array $config */

require_once '../lib/boot.php';

use Photobooth\Enum\FolderEnum;
use Photobooth\FileDelete;
use Photobooth\Service\ActivityLogService;
use Photobooth\Service\DatabaseManagerService;
use Photobooth\Service\DownloadService;
use Photobooth\Service\ImageMetadataCacheService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\OutboxService;
use Photobooth\Utility\FileLock;
use Photobooth\Utility\PathUtility;

header('Content-Type: application/json');

checkBoothAccessOrFail($config);
checkCsrfOrFail($_POST);
session_write_close();

$logger = LoggerService::getInstance()->getLogger('main');
$logger->debug(basename($_SERVER['PHP_SELF']));

try {
    if (empty($_POST['file'])) {
        throw new \Exception('No file provided');
    }
    $file = basename((string)$_POST['file']);
    if ($file === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $file)) {
        throw new \Exception('Invalid file name provided');
    }
    // Do not delete the photos of a collage while it is made. Held until the request ends.
    $photoLock = FileLock::acquireForPhoto($file);
    // First, so the guest can try again if this does not work.
    DownloadService::getInstance()->cancel($file);
} catch (\Exception $e) {
    // Handle the exception
    $logger->error($e->getMessage(), $_POST);
    echo json_encode(['error' => $e->getMessage()]);
    die();
}

$fileBaseName = pathinfo($file, PATHINFO_FILENAME);
$filesToDelete = [$file];
$imagesDir = FolderEnum::IMAGES->absolute();
$paths = [
    $imagesDir,
    FolderEnum::THUMBS->absolute(),
    // Copies that versions with a green screen made
    PathUtility::getAbsolutePath('data/keying'),
];

$paths[] = FolderEnum::TEMP->absolute();

// Collect possible single images belonging to the collage
// Catch any single images that match the base pattern, even if keep_single_images is off or limit changed
foreach ($paths as $path) {
    $matches = glob($path . DIRECTORY_SEPARATOR . $fileBaseName . '-*.jpg');
    if ($matches !== false) {
        foreach ($matches as $matchedFile) {
            $filesToDelete[] = basename($matchedFile);
        }
    }
    // Versions with AI styles named the single photos of a changed strip like this.
    if ($path === FolderEnum::TEMP->absolute() && preg_match('/^(.+)_ai_([a-z0-9-]+)$/', $fileBaseName, $aiMatch) === 1) {
        $pattern = '/^' . preg_quote($aiMatch[1], '/') . '-\d+_ai_' . preg_quote($aiMatch[2], '/') . '\.jpg$/';
        $aiMatches = glob($path . DIRECTORY_SEPARATOR . $aiMatch[1] . '-*_ai_' . $aiMatch[2] . '.jpg');
        if ($aiMatches !== false) {
            foreach ($aiMatches as $matchedFile) {
                $base = basename($matchedFile);
                if (preg_match($pattern, $base) === 1) {
                    $filesToDelete[] = $base;
                }
            }
        }
    }
}

$filesToDelete = array_values(array_unique($filesToDelete));

$logData = [
    'success' => true,
    'file' => $file,
    'files' => [],
    'deletedImages' => [],
];

// Remove cached metadata for this file and its thumb, if present
ImageMetadataCacheService::getInstance()->remove(FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR . $file);
ImageMetadataCacheService::getInstance()->remove(FolderEnum::THUMBS->absolute() . DIRECTORY_SEPARATOR . $file);

$isThere = is_file($imagesDir . DIRECTORY_SEPARATOR . $file);
foreach ($filesToDelete as $fileName) {
    // Guests and staff expect that the photo is gone. So no copy is kept, also with "keep_original".
    $delete = new FileDelete($fileName, $paths);
    $delete->deleteFiles();
    $singleLogData = $delete->getLogData();
    $logData['files'][$fileName] = $singleLogData;
    if (!is_file($imagesDir . DIRECTORY_SEPARATOR . $fileName)) {
        $logData['deletedImages'][] = $fileName;
    }
    if (!$singleLogData['success']) {
        $logData['success'] = false;
        continue;
    }

    if ($config['database']['enabled']) {
        $database = DatabaseManagerService::getInstance();
        $database->deleteContentFromDB($fileName);
    }

    if ($config['ftp']['enabled'] && $config['ftp']['delete']) {
        OutboxService::getInstance()->addDeletion($fileName);
    }
}

// Its printed sheets, its QR code, and what was kept of it, for example after a retake
foreach ([FolderEnum::PRINT->absolute(), FolderEnum::QR->absolute(), FolderEnum::TEMP->absolute() . DIRECTORY_SEPARATOR . 'deleted'] as $path) {
    $copies = [...(glob($path . DIRECTORY_SEPARATOR . $fileBaseName . '.*') ?: []), ...(glob($path . DIRECTORY_SEPARATOR . $fileBaseName . '-*.*') ?: [])];
    foreach ($copies as $copy) {
        if (is_file($copy) && !@unlink($copy) && is_file($copy)) {
            $logData['success'] = false;
            $logData['failed'][] = basename($copy);
        }
    }
}

if (!$logData['success'] || $config['dev']['loglevel'] > 1) {
    $logger->debug('data', $logData);
}

if ($isThere && in_array($file, $logData['deletedImages'], true)) {
    ActivityLogService::add(ActivityLogService::PHOTO_DELETED, ['count' => 1]);
}

$logString = json_encode($logData);
echo $logString;
exit();
