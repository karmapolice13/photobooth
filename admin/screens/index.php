<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once __DIR__ . '/../admin_boot.php';

use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\ScreenDesignService;
use Photobooth\Service\SeasonLookService;
use Photobooth\Utility\DesignPackage;
use Photobooth\Utility\MotionUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\StripTemplateUtility;

$languageService = LanguageService::getInstance();
$assetService = AssetService::getInstance();
$t = static fn (string $key): string => htmlspecialchars($languageService->translate('screens:' . $key), ENT_QUOTES);

// "0" means that PHP has no limit.
$getLimit = static fn (int $limit): int => min(array_filter([
    ini_parse_quantity((string) ini_get('upload_max_filesize')),
    ini_parse_quantity((string) ini_get('post_max_size')),
    $limit,
], static fn (int $value): bool => $value > 0));
$settings = [
    'loginUrl' => PathUtility::getPublicPath('login'),
    'logos' => array_map(static fn (?string $file): ?string => $file === null ? null : $assetService->getUrl('resources/img/brand/' . $file), ScreenDesignService::LOGOS),
    // Words of the guest screens, for the small pictures of own screens
    'startLabel' => $languageService->translate('tap_to_start'),
    'menuLabel' => $languageService->translate('strip_design_title'),
    'galleryLabel' => $languageService->translate('gallery'),
    'printLabel' => $languageService->translate('print'),
    'motions' => ScreenDesignService::MOTIONS,
    // The animation menu
    'motionValues' => MotionUtility::VALUES,
    'motionSets' => MotionUtility::SETS,
    'shapes' => $assetService->getUrl('resources/img/motion/scenes.svg'),
    'guests' => $assetService->getUrl('resources/img/motion/guests.svg'),
    'maxLayers' => ScreenDesignService::MAX_LAYERS,
    'minContrast' => ScreenDesignService::MIN_CONTRAST,
    'maxBytes' => $getLimit(StripTemplateUtility::MAX_FILE_BYTES),
    'maxPackageBytes' => $getLimit(DesignPackage::MAX_BYTES),
    // Uploading a file works as on the Strip Designs page, so its words are used, too.
    'texts' => array_filter($languageService->all(), static fn (string $key): bool => str_starts_with($key, 'screens:') || str_starts_with($key, 'strips:'), ARRAY_FILTER_USE_KEY),
];
$groups = ['normal' => [SeasonLookService::OFF]] + SeasonLookService::LOOKS;
$stripsLink = '<a class="screens__link" href="' . PathUtility::getPublicPath('admin/strips') . '">' . htmlspecialchars($languageService->translate('strips:title'), ENT_QUOTES) . '</a>';

// Buttons, cards, and questions look like those of the QR Download page. The pictures of own screens use the booth font.
$adminStyles = ['resources/css/fonts.css', 'resources/css/admin-download.css', 'resources/css/admin-screens.css'];
$pageTitle = $languageService->translate('screens:title') . ' - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
?>

<div class="qr-setup screens" id="screens" data-settings="<?= htmlspecialchars(json_encode($settings, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES) ?>">
    <?= getAdminBar($languageService->translate('screens:title'), PathUtility::getPublicPath('admin') . '#userinterface', $languageService->translate('screens:back_to_settings'), '<button type="button" class="qr-button" data-action="upload" disabled><i class="fa fa-upload" aria-hidden="true"></i> ' . $t('upload') . '</button>') ?>

    <main class="qr-setup__main">
        <?php include PathUtility::getAbsolutePath('admin/components/eventNotice.php'); ?>
        <p><?= $t('intro') ?></p>

        <section class="qr-card qr-status" aria-labelledby="screens-today">
            <div class="qr-status__head">
                <div role="status">
                    <h2 id="screens-today"><?= $t('loading') ?></h2>
                    <p id="screens-mode"></p>
                </div>
                <button type="button" class="qr-switch" id="screens-by-date" role="switch" aria-checked="false" disabled>
                    <span class="qr-switch__label"><?= $t('by_date') ?></span>
                    <span class="qr-switch__track" aria-hidden="true"></span>
                    <span class="qr-switch__value" aria-hidden="true"></span>
                </button>
            </div>
            <div class="screens-random">
                <label class="screens-random__label">
                    <input type="checkbox" id="screens-random" aria-describedby="screens-random-text" disabled>
                    <span><?= $t('random') ?></span>
                </label>
                <p id="screens-random-text"><?= $t('random_text') ?></p>
            </div>
            <p class="qr-note screens__note"><i class="fa fa-circle-info" aria-hidden="true"></i> <?= $t('apply_note') ?></p>
            <p class="qr-note qr-note--error" id="screens-camera" hidden><?= $t('camera_behind') ?></p>
        </section>

        <section class="qr-card qr-status" aria-labelledby="screens-start-title">
            <h2 id="screens-start-title"><?= $t('start') ?></h2>
            <p><?= $t('start_text') ?></p>
            <div class="start-menu" id="screens-start"></div>
        </section>

        <section class="qr-card qr-status" aria-labelledby="screens-animations-title">
            <div class="qr-status__head">
                <div>
                    <h2 id="screens-animations-title"><?= $t('animations') ?></h2>
                    <p><?= $t('animations_text') ?></p>
                </div>
                <button type="button" class="qr-switch" id="screens-animations" role="switch" aria-checked="false" aria-labelledby="screens-animations-title" disabled>
                    <span class="qr-switch__track" aria-hidden="true"></span>
                    <span class="qr-switch__value" aria-hidden="true"></span>
                </button>
            </div>
            <div class="motion-menu" id="screens-motion"></div>
        </section>

        <section aria-labelledby="screens-own">
            <h2 id="screens-own"><?= $t('own') ?></h2>
            <p class="screens__dates"><?= $t('own_text') ?></p>
            <ul class="screens__cards" id="screens-own-cards"></ul>
            <div class="screens__buttons">
                <button type="button" class="qr-button" data-action="new" disabled><i class="fa fa-plus" aria-hidden="true"></i> <?= $t('new') ?></button>
                <button type="button" class="qr-button qr-button--plain" data-action="upload" disabled><i class="fa fa-upload" aria-hidden="true"></i> <?= $t('upload') ?></button>
            </div>
            <details class="qr-card qr-guide screens__help">
                <summary><h3><?= $t('help_title') ?></h3></summary>
                <ol class="qr-guide__steps">
<?php foreach (['download', 'change', 'upload'] as $step): ?>
                    <li><strong><?= $t('help_' . $step) ?></strong><p><?= $t('help_' . $step . '_text') ?></p></li>
<?php endforeach; ?>
                </ol>
                <p><?= $t('guides') ?></p>
                <ul class="screens__guides">
<?php foreach (ScreenDesignService::SCREENS as $screen): ?>
                    <li><a href="<?= $assetService->getUrl(ScreenDesignService::APP_DIRECTORY . '/guides/guide-' . $screen . '.png') ?>" download="guide-<?= $screen ?>.png">
                        <img src="<?= $assetService->getUrl(ScreenDesignService::APP_DIRECTORY . '/guides/guide-' . $screen . '.png') ?>" width="1920" height="1080" alt="">
                        <span><i class="fa fa-download" aria-hidden="true"></i> <?= $t('screen_' . $screen) ?></span>
                    </a></li>
<?php endforeach; ?>
                </ul>
                <p><?= $t('help_layers') ?></p>
            </details>
        </section>

<?php foreach ($groups as $group => $looks): ?>
        <section aria-labelledby="screens-<?= $group ?>" data-group="<?= $group ?>">
            <h2 id="screens-<?= $group ?>"><?= $t($group) ?></h2>
<?php   if ($group !== 'normal'): ?>
            <p class="screens__dates" data-dates="<?= $group ?>"></p>
<?php   endif; ?>
            <ul class="screens__cards">
<?php   foreach ($looks as $look): ?>
                <li class="screens-card" data-look="<?= $look ?>">
                    <button type="button" class="screens-card__choose" aria-pressed="false" disabled>
                        <img src="<?= $assetService->getUrl(SeasonLookService::getPicture($look)) ?>" width="1024" height="576" alt="">
                        <span class="screens-card__name"><?= $t('name_' . $look) ?></span>
                        <span class="screens-card__marks"></span>
                    </button>
                    <div class="screens-card__tools">
<?php       foreach (['large' => ['view_large', 'magnifying-glass-plus']] + ($group === 'normal' ? [] : ['download' => ['download', 'download'], 'copy' => ['copy', 'copy']]) as $tool => [$label, $icon]): ?>
                        <button type="button" class="qr-button qr-button--plain" data-tool="<?= $tool ?>" aria-label="<?= $t($label) ?>: <?= $t('name_' . $look) ?>"><i class="fa fa-<?= $icon ?>" aria-hidden="true"></i> <?= $t($label) ?></button>
<?php       endforeach; ?>
                    </div>
                </li>
<?php   endforeach; ?>
            </ul>
        </section>
<?php endforeach; ?>
        <p class="screens__dates" id="screens-source"><?= sprintf($t('dates_from'), $stripsLink) ?></p>
    </main>
    <input type="file" id="screens-file" hidden>
    <dialog class="qr-dialog screens__dialog" id="screens-dialog" aria-labelledby="screens-dialog-title"></dialog>
</div>

<?php
include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
echo '<script src="' . $assetService->getUrl('resources/js/admin/start-menu.js') . '"></script>';
echo '<script src="' . $assetService->getUrl('resources/js/admin/motion-menu.js') . '"></script>';
echo '<script src="' . $assetService->getUrl('resources/js/admin/screens.js') . '"></script>';
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
