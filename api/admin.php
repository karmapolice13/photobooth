<?php

/** @var array $config */
/** @var array $defaultConfig */

require_once __DIR__ . '/../admin/admin_boot.php';

use Photobooth\Collage;
use Photobooth\Enum\FolderEnum;
use Photobooth\Service\ActivityLogService;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\DatabaseManagerService;
use Photobooth\Service\ImageMetadataCacheService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\OutboxService;
use Photobooth\Service\PrintManagerService;
use Photobooth\Service\ThemeService;
use Photobooth\Service\ProcessService;
use Photobooth\Service\SeasonLookService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\ArrayUtility;
use Photobooth\Utility\AdminKeypad;
use Photobooth\Utility\AdminSettingsCheck;
use Photobooth\Utility\EventList;
use Photobooth\Utility\ImageUtility;
use Photobooth\Utility\MotionUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\ReadyPageUtility;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

header('Content-Type: application/json');
$loggerService = LoggerService::getInstance();
$logger = $loggerService->getLogger('main');
$logger->debug(basename($_SERVER['PHP_SELF']));

checkCsrfOrFail($_POST);

$configurationService = ConfigurationService::getInstance();
$defaultConfig = $configurationService->getDefaultConfiguration();

$data = ArrayUtility::replaceBooleanValues($_POST);
// Text stays text, even if it is "true" or "false".
$textFields = ['collage' => array_keys(ReadyPageUtility::LIMITS), 'print' => ['printer', 'unlock_notice'], 'login' => ['username', 'password', 'pin', 'rental_pin', 'staff_pin']];
foreach ($textFields as $section => $fields) {
    foreach ($fields as $field) {
        if (is_string($_POST[$section][$field] ?? null)) {
            $data[$section][$field] = $_POST[$section][$field];
        }
    }
}
$action = $data['type'] ?? null;

if ($action === 'unlockPrint') {
    $printManager = PrintManagerService::getInstance();
    if ($printManager->unlockPrint()) {
        ActivityLogService::add(ActivityLogService::PRINT_UNLOCKED);
    }
    echo json_encode(['success' => !$printManager->isPrintLocked()]);
    exit();
}

if ($action === 'resetPrintCount') {
    $success = PrintManagerService::getInstance()->resetCounter();
    $logger->info($success ? 'Print counter reset.' : 'Print counter could not be reset.');
    if ($success) {
        ActivityLogService::add(ActivityLogService::PRINT_COUNT_RESET);
    }
    echo json_encode(['success' => $success]);
    exit();
}

// Reset
if ($action === 'reset') {
    // First step in resetting the photobooth is always resetting the logs
    // This ensures we are able to write logmessages afterwards.
    $loggerService->addLogger('main');
    $loggerService->addLogger('synctodrive');
    $loggerService->addLogger('remotebuzzer');
    $loggerService->reset();

    $logger->debug(basename($_SERVER['PHP_SELF']));
    $resetOptions = [
        'remove_media' => (bool) ($data['reset']['remove_media'] ?? false),
        'remove_print_db' => (bool) ($data['reset']['remove_print_db'] ?? false),
        'remove_config' => (bool) ($data['reset']['remove_config'] ?? false),
    ];
    $logger->info('Resetting Photobooth.', $resetOptions);

    // Waiting uploads end, and strips that are online are deleted there by the outbox, also later without internet.
    $clearUploads = static function () use ($logger): bool {
        try {
            OutboxService::getInstance()->clearUploads();

            return true;
        } catch (\RuntimeException $e) {
            $logger->error('Not all uploads could be cleared.', ['error' => $e->getMessage()]);

            return false;
        }
    };
    $isComplete = true;
    $photos = 0;

    // Remove images, videos and database
    if ($resetOptions['remove_media']) {
        // Many photos take longer than the usual limit.
        set_time_limit(0);
        // Before the photos, so a power cut never leaves strips online that the booth does not show any more.
        $clearUploads();
        $logger->info('Remove media.');
        $imageFolders = [
            FolderEnum::IMAGES->absolute(),
            FolderEnum::PRINT->absolute(),
            FolderEnum::QR->absolute(),
            FolderEnum::TEST->absolute(),
            FolderEnum::THUMBS->absolute(),
            FolderEnum::TEMP->absolute(),
        ];
        // Copies of the photos that versions with a green screen made
        if (is_dir(PathUtility::getAbsolutePath('data/keying'))) {
            $imageFolders[] = PathUtility::getAbsolutePath('data/keying');
        }
        $filesystem = (new Filesystem());
        $finder = (new Finder())
            ->files()
            ->in($imageFolders)
            ->name(['*.jpg', '*.mp4', '*.gif'])
            // Only the Events page deletes photos of events, because it asks before.
            ->notName(EventList::FILE_PATTERN);
        foreach ($finder as $file) {
            $logger->info($file->getRealPath() . ' deleted.');
            $photos += str_starts_with($file->getPathname(), FolderEnum::IMAGES->absolute()) ? 1 : 0;
            $filesystem->remove($file->getRealPath());
        }
        $filesystem->remove(glob(FolderEnum::TEST->absolute() . DIRECTORY_SEPARATOR . '*-text.png') ?: []);

        // delete db.txt under lock and remove lock file
        $database = DatabaseManagerService::forShop();
        if ($database->clearDB()) {
            $logger->debug($database->databaseFile . ' deleted.');
        }

        // Clear gallery image metadata cache as media has been removed
        ImageMetadataCacheService::getInstance()->clear();
        $logger->debug('Image metadata cache cleared.');
    }

    // Again for strips that were finished in the meantime, and if the disk was full before
    if ($resetOptions['remove_media']) {
        $isComplete = $clearUploads();
    }

    // Remove print database
    if ($resetOptions['remove_print_db']) {
        $logger->info('Remove print database.');
        PrintManagerService::forShop()->resetPrint();
    }

    // Remove personal config
    if ($resetOptions['remove_config']) {
        $logger->info('Remove "config/my.config.inc.php".');
        if (is_file(PathUtility::getAbsolutePath('config/my.config.inc.php'))) {
            unlink(PathUtility::getAbsolutePath('config/my.config.inc.php'));
        }
    }

    $what = array_keys(array_filter(['photos' => $resetOptions['remove_media'], 'prints' => $resetOptions['remove_print_db'], 'settings' => $resetOptions['remove_config']]));
    ActivityLogService::add(ActivityLogService::BOOTH_RESET, ['what' => $what] + ($resetOptions['remove_media'] ? ['count' => $photos] : []));

    http_response_code($isComplete ? 200 : 500);
    echo json_encode($isComplete
        ? ['status' => 'success', 'message' => 'Photobooth resetted.']
        : ['status' => 'error', 'message' => 'Some strips may still be online. Try the reset again.']);
} elseif ($action === 'config') {
    $logger->debug('Saving Photobooth configuration...');
    $expectedRevision = is_scalar($data['configuration_revision'] ?? null) ? (string) $data['configuration_revision'] : '';
    $captionSettings = is_string($data['theme_caption_settings'] ?? null) ? json_decode($data['theme_caption_settings'], true) : null;
    unset($data['configuration_revision'], $data['theme_caption_settings']);

    $refuseSetting = static function (string $name, string $reason) use ($logger): never {
        $logger->debug('Configuration not saved.', ['setting' => $name, 'reason' => $reason]);
        http_response_code(422);
        echo json_encode(['status' => 'error', 'message' => AdminSettingsCheck::describe($name, $reason), 'setting' => $name]);
        exit;
    };
    $problem = AdminSettingsCheck::findNumberProblem($data, $defaultConfig)
        ?? AdminSettingsCheck::findLoginProblem((array) ($data['login'] ?? []), $config['login']);
    if ($problem !== null) {
        $refuseSetting(...$problem);
    }

    $newConfig = ArrayUtility::mergeRecursive($defaultConfig, $data);
    // Keep the raw text because the form parser converts the strings 'true' and 'false' to booleans.
    $newConfig['ui']['custom_css'] = $_POST['ui']['custom_css'] ?? $config['ui']['custom_css'];

    // The Booth Screens page saves these, so this form must not reset them.
    foreach (SeasonLookService::SETTINGS as $name) {
        $newConfig['ui'][$name] = $config['ui'][$name];
    }
    foreach (MotionUtility::getChoices($config) as $moment => $value) {
        $newConfig['ui'][MotionUtility::PREFIX . $moment] = $value;
    }

    // The QR Download page saves this one.
    $newConfig['download']['gif'] = $config['download']['gif'];
    // Only the Photo Cleanup page may change these, because it asks before photos are deleted.
    $newConfig['cleanup'] = $config['cleanup'];

    $rootPath = PathUtility::getRootPath();

    $normalizePath = static function (?string $path) use ($rootPath): ?string {
        if ($path === null || $path === '') {
            return $path;
        }

        // Strip installation root from absolute filesystem paths written by the file chooser
        if ($rootPath !== '' && str_starts_with($path, $rootPath)) {
            $path = substr($path, strlen($rootPath));
        }

        // Trim leading slashes so we store project-relative paths like
        // "private/..." or "resources/..." instead of "/private/...".
        return ltrim($path, '/');
    };

    // Logo and UI images
    $newConfig['logo']['path']             = $normalizePath($newConfig['logo']['path'] ?? null);
    $newConfig['ui']['shutter_cheese_img'] = $normalizePath($newConfig['ui']['shutter_cheese_img'] ?? null);

    // Frames and backgrounds which may be selected via image picker
    $newConfig['picture']['frame']       = $normalizePath($newConfig['picture']['frame'] ?? null);
    $newConfig['collage']['frame']       = $normalizePath($newConfig['collage']['frame'] ?? null);
    $newConfig['background']['defaults'] = $normalizePath($newConfig['background']['defaults'] ?? null);
    $newConfig['background']['admin']    = $normalizePath($newConfig['background']['admin'] ?? null);
    $newConfig['collage']['placeholderpath'] = $normalizePath($newConfig['collage']['placeholderpath'] ?? null);
    $newConfig['screensaver']['image_source']   = $normalizePath($newConfig['screensaver']['image_source'] ?? null);
    $newConfig['screensaver']['video_source']   = $normalizePath($newConfig['screensaver']['video_source'] ?? null);
    // Windows shows backslashes, and the folder may be copied with its full path.
    $newConfig['screensaver']['folder_source'] = ImageUtility::normalizeFolder((string) ($newConfig['screensaver']['folder_source'] ?? ''));
    if (isset($newConfig['screensaver']['switch_seconds'])) {
        $newConfig['screensaver']['switch_seconds'] = (int)$newConfig['screensaver']['switch_seconds'];
    }
    if (isset($newConfig['screensaver']['timeout_minutes'])) {
        $newConfig['screensaver']['timeout_minutes'] = (int)$newConfig['screensaver']['timeout_minutes'];
    }
    if (isset($newConfig['screensaver']['text_backdrop_opacity'])) {
        $newConfig['screensaver']['text_backdrop_opacity'] = (float)$newConfig['screensaver']['text_backdrop_opacity'];
    }

    // Fonts selected via font picker
    $newConfig['textonpicture']['font'] = $normalizePath($newConfig['textonpicture']['font'] ?? null);
    $newConfig['textoncollage']['font'] = $normalizePath($newConfig['textoncollage']['font'] ?? null);
    $newConfig['textonprint']['font']   = $normalizePath($newConfig['textonprint']['font'] ?? null);
    $newConfig['print']['frame']        = $normalizePath($newConfig['print']['frame'] ?? null);

    $keepExistingSecret = static function (string $key, ?string $current, array $config): ?string {
        if (($current ?? '') === '' && isset($config['login'][$key])) {
            return $config['login'][$key];
        }
        return $current;
    };

    $newConfig['login']['password']   = $keepExistingSecret('password', $newConfig['login']['password'] ?? null, $config);
    $newConfig['login']['pin']        = $keepExistingSecret('pin', $newConfig['login']['pin'] ?? null, $config);
    $newConfig['login']['rental_pin'] = $keepExistingSecret('rental_pin', $newConfig['login']['rental_pin'] ?? null, $config);
    $newConfig['login']['staff_pin']  = $keepExistingSecret('staff_pin', $newConfig['login']['staff_pin'] ?? null, $config);

    // Hash password early when a new value is provided
    if (!empty($newConfig['login']['password']) && $newConfig['login']['password'] !== ($config['login']['password'] ?? null)) {
        $newConfig['login']['password'] = password_hash($newConfig['login']['password'], PASSWORD_DEFAULT);
    }

    // Normalize screensaver boolean values (checkbox submits strings)
    if (isset($newConfig['screensaver']['enabled'])) {
        $newConfig['screensaver']['enabled'] = filter_var($newConfig['screensaver']['enabled'], FILTER_VALIDATE_BOOLEAN);
    }

    if (isset($newConfig['filters']['enabled']) && $newConfig['filters']['enabled'] == true) {
        if (isset($newConfig['picture']['keep_original']) && !$newConfig['picture']['keep_original']) {
            $newConfig['filters']['enabled'] = false;
            $logger->debug('Filters disabled, you must keep original images in tmp folder to use this function.', [$newConfig['filters'], $newConfig['picture']]);
        }
    }

    if (isset($newConfig['commands']['preview']) && !empty($newConfig['commands']['preview'])) {
        if (strpos($newConfig['commands']['preview'], 'cameracontrol') !== false) {
            $newConfig['preview']['bsm'] = strpos($newConfig['commands']['preview'], '--bsm') !== false;
        }
    }

    if (isset($newConfig['remotebuzzer']['port']) && empty($newConfig['remotebuzzer']['port'])) {
        $newConfig['remotebuzzer']['port'] = 14711;
    }

    if (isset($newConfig['database']['file']) && empty($newConfig['database']['file'])) {
        $newConfig['database']['file'] = 'db';
    }

    if (EventList::getIdOfList((string) $newConfig['database']['file']) !== null) {
        // This is how the lists of events are named.
        $refuseSetting('database[file]', 'settings_check:value');
    }

    if ($newConfig['get_request']['countdown'] || $newConfig['get_request']['processed']) {
        if (isset($newConfig['get_request']['server']) && empty($newConfig['get_request']['server'])) {
            $newConfig['get_request']['countdown'] = false;
            $newConfig['get_request']['processed'] = false;
            $logger->debug('No GET request server entered. Disabled GET request options.');
        }
    }

    // Collage json config
    $newConfig['collage']['limit'] = $newConfig['collage']['limit'] ?? $defaultConfig['collage']['limit'];
    if ($newConfig['collage']['enabled']) {
        $limitData = Collage::calculateLimit($newConfig['collage'], $logger);
        $newConfig['collage']['limit'] = $limitData['limit'];
        $newConfig['collage']['placeholder'] = $limitData['placeholderEnabled'];
        if ($newConfig['collage']['limit'] < 1) {
            $newConfig['collage']['enabled'] = false;
        }
    }

    $problem = AdminSettingsCheck::findStartProblem($newConfig, $config);
    if ($problem !== null) {
        $refuseSetting(...$problem);
    }

    if ($newConfig['picture']['take_frame'] && $newConfig['picture']['frame'] === '') {
        $newConfig['picture']['take_frame'] = false;
        $logger->debug('Picture frame empty. Disabled picture frame.');
    }

    if ($newConfig['collage']['take_frame'] !== 'off' && $newConfig['collage']['frame'] === '') {
        $newConfig['collage']['take_frame'] = 'off';
        $logger->debug('Collage frame empty. Disabled collage frame.');
    }

    if ($newConfig['print']['print_frame'] && $newConfig['print']['frame'] === '') {
        $newConfig['print']['print_frame'] = false;
        $logger->debug('Print frame empty. Disabled frame on print.');
    }

    if ($newConfig['textonpicture']['enabled'] && $newConfig['textonpicture']['font'] === '') {
        $newConfig['textonpicture']['enabled'] = false;
        $logger->debug('Picture font is empty. Disabled text on picture.');
    }

    if ($newConfig['textoncollage']['enabled'] && $newConfig['textoncollage']['font'] === '') {
        $newConfig['textoncollage']['enabled'] = false;
        $logger->debug('Collage font is empty. Disabled text on picture.');
    }

    if ($newConfig['textonprint']['enabled'] && $newConfig['textonprint']['font'] === '') {
        $newConfig['textonprint']['enabled'] = false;
        $logger->debug('Print font is empty. Disabled text on print.');
    }

    // Hash password if a plain value slipped through (e.g., kept existing value while login disabled)
    if (!empty($newConfig['login']['password'])) {
        $passwordInfo = password_get_info($newConfig['login']['password']);
        if (($passwordInfo['algo'] ?? 0) === 0) {
            $newConfig['login']['password'] = password_hash($newConfig['login']['password'], PASSWORD_DEFAULT);
        }
    }

    // Hash PINs just before save to ensure storage never keeps plain values
    foreach (['pin', 'rental_pin', 'staff_pin'] as $pinField) {
        if (!empty($newConfig['login'][$pinField]) && !AdminKeypad::isHashedPin($newConfig['login'][$pinField])) {
            $newConfig['login'][$pinField] = password_hash($newConfig['login'][$pinField], PASSWORD_DEFAULT);
        }
    }

    if ($newConfig['logo']['enabled']) {
        $logoPath = $newConfig['logo']['path'];

        if (empty($logoPath)) {
            $newConfig['logo']['enabled'] = false;
            $logger->debug('Logo path empty. Logo disabled.', $newConfig['logo']);
        } else {
            try {
                $absoluteLogoPath = PathUtility::resolveFilePath($logoPath);
            } catch (\Exception $e) {
                $newConfig['logo']['enabled'] = false;
                $logger->debug('Logo file path does not exist or is not readable. Logo disabled.', [
                    'logo'  => $newConfig['logo'],
                    'error' => $e->getMessage(),
                ]);
                $absoluteLogoPath = null;
            }

            if ($absoluteLogoPath !== null) {
                $newConfig['logo']['path'] = PathUtility::fixFilePath($logoPath);
                $ext                       = pathinfo($absoluteLogoPath, PATHINFO_EXTENSION);

                if ($ext === 'svg') {
                    $logger->debug('Logo file is SVG, path saved.', $newConfig['logo']);
                } else {
                    $imageInfo = @getimagesize($absoluteLogoPath);
                    if ($imageInfo === false) {
                        $newConfig['logo']['enabled'] = false;
                        $logger->debug(
                            'Logo file is not a supported image type [' . $ext . ']. Logo disabled.',
                            $newConfig['logo'],
                        );
                    }
                }
            }
        }
    }

    try {
        $captionSettings = is_array($captionSettings) ? $captionSettings : [];
        $relativePosition = ThemeService::getRelativePictureTextPosition($config['textonpicture'], $newConfig['textonpicture'], $captionSettings);
        if ($relativePosition !== []) {
            $newConfig['textonpicture']['relative_position'] = $relativePosition;
        } else {
            unset($newConfig['textonpicture']['relative_position']);
        }
        $newConfig['textoncollage']['layout_text_positions'] = ThemeService::mergeCollageTextPositions($config['textoncollage']['layout_text_positions'], $captionSettings);
        if (!$configurationService->update($newConfig, $expectedRevision)) {
            http_response_code(409);
            echo json_encode([
                'status' => 'conflict',
                'message' => LanguageService::getInstance()->translate('configurationChangedReload'),
            ]);
            exit;
        }
        $logger->debug('New config saved.');
        echo json_encode([
            'status' => 'success',
            'message' => 'New config saved.',
            'turnedOff' => AdminSettingsCheck::describeTurnedOff($data, $newConfig),
        ]);
    } catch (InvalidConfigurationException $exception) {
        $logger->error('ERROR: Config can not be saved!', ['error' => $exception->getMessage()]);
        $refuseSetting(AdminSettingsCheck::nameFromPath((string) $exception->getPath()), 'settings_check:value');
    } catch (\Exception $exception) {
        $logger->error('ERROR: Config can not be saved!', ['error' => $exception->getMessage()]);
        echo json_encode([
            'status' => 'error',
            'message' => $exception->getMessage(),
        ]);
    }
} else {
    $logger->error('ERROR: Unknown action.');
    echo json_encode([
        'status' => 'error',
        'message' => 'Unknown action.',
    ]);
    die();
}

// Kill service daemons after config has changed
ProcessService::getInstance()->shutdown();
exit();
