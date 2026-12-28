<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once __DIR__ . '/../admin_boot.php';

use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\SeasonLookService;
use Photobooth\Utility\PathUtility;

$languageService = LanguageService::getInstance();
$assetService = AssetService::getInstance();
$t = static fn (string $key): string => htmlspecialchars($languageService->translate('screens:' . $key), ENT_QUOTES);

$settings = [
    'loginUrl' => PathUtility::getPublicPath('login'),
    'texts' => array_filter($languageService->all(), static fn (string $key): bool => str_starts_with($key, 'screens:'), ARRAY_FILTER_USE_KEY),
];
$groups = ['normal' => [SeasonLookService::OFF]] + SeasonLookService::LOOKS;
$stripsLink = '<a class="screens__link" href="' . PathUtility::getPublicPath('admin/strips') . '">' . htmlspecialchars($languageService->translate('strips:title'), ENT_QUOTES) . '</a>';

// Buttons, cards, and questions look like those of the QR Download page.
$adminStyles = ['resources/css/admin-download.css', 'resources/css/admin-screens.css'];
$pageTitle = $languageService->translate('screens:title') . ' - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
?>

<div class="qr-setup screens" id="screens" data-settings="<?= htmlspecialchars(json_encode($settings, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES) ?>">
    <header class="qr-setup__bar">
        <a class="qr-button qr-button--plain" href="<?= PathUtility::getPublicPath('admin') ?>#userinterface"><i class="fa fa-arrow-left" aria-hidden="true"></i> <?= $t('back_to_settings') ?></a>
        <h1><?= $t('title') ?></h1>
    </header>

    <main class="qr-setup__main">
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
            <p class="qr-note screens__note"><i class="fa fa-circle-info" aria-hidden="true"></i> <?= $t('apply_note') ?></p>
            <p class="qr-note qr-note--error" id="screens-camera" hidden><?= $t('camera_behind') ?></p>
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
                    <button type="button" class="qr-button qr-button--plain screens-card__large" aria-label="<?= $t('view_large') ?>: <?= $t('name_' . $look) ?>"><i class="fa fa-magnifying-glass-plus" aria-hidden="true"></i> <?= $t('view_large') ?></button>
                </li>
<?php   endforeach; ?>
            </ul>
        </section>
<?php endforeach; ?>
        <p class="screens__dates" id="screens-source"><?= sprintf($t('dates_from'), $stripsLink) ?></p>
    </main>
    <dialog class="qr-dialog screens__dialog" id="screens-dialog" aria-labelledby="screens-dialog-title"></dialog>
</div>

<?php
include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
echo '<script src="' . $assetService->getUrl('resources/js/admin/screens.js') . '"></script>';
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
