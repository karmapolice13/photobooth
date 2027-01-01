<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once __DIR__ . '/../admin_boot.php';

use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\BackupService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

$languageService = LanguageService::getInstance();
$t = static fn (string $key): string => htmlspecialchars($languageService->translate('backup:' . $key), ENT_QUOTES);

$hasLogin = (bool) $config['login']['enabled'];
$settings = [
    'loginUrl' => PathUtility::getPublicPath('login'),
    // Dates are those of the booth, also on the phone of the owner.
    'timeZone' => date_default_timezone_get(),
    'texts' => array_filter($languageService->all(), static fn (string $key): bool => str_starts_with($key, 'backup:'), ARRAY_FILTER_USE_KEY),
];

// Buttons, cards, and questions look like those of the QR Download page.
$adminStyles = ['resources/css/admin-download.css', 'resources/css/admin-cleanup.css', 'resources/css/admin-backup.css'];
$pageTitle = $languageService->translate('backup:title') . ' - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
?>

<div class="qr-setup cleanup backup" id="backup" data-settings="<?= htmlspecialchars(json_encode($settings, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES) ?>">
    <?= getAdminBar($languageService->translate('backup:title'), PathUtility::getPublicPath('admin'), $languageService->translate('backup:back_to_settings')) ?>

    <main class="qr-setup__main">
        <p class="qr-setup__intro"><?= $t('intro') ?></p>

<?php if (!$hasLogin): ?>
        <section class="qr-card qr-card--warning">
            <h2><i class="fa fa-lock" aria-hidden="true"></i> <?= $t('login_off_title') ?></h2>
            <p><?= $t('login_off_text') ?></p>
            <a class="qr-button" href="<?= PathUtility::getPublicPath('admin') ?>#authentication"><?= $t('login_off_open') ?></a>
        </section>
<?php else: ?>
        <section class="qr-card qr-status" id="backup-status" data-state="loading" aria-labelledby="backup-status-title">
            <div class="qr-status__head">
                <span class="qr-status__icon"><i class="fa fa-circle-notch" aria-hidden="true"></i></span>
                <div role="status">
                    <h2 id="backup-status-title"><?= $t('state_loading') ?></h2>
                    <p id="backup-status-text"></p>
                </div>
                <button type="button" class="qr-switch" id="backup-enabled" role="switch" aria-checked="false" disabled>
                    <span class="qr-switch__label"><?= $t('enabled') ?></span>
                    <span class="qr-switch__track" aria-hidden="true"></span>
                    <span class="qr-switch__value" aria-hidden="true"></span>
                </button>
            </div>
            <form class="cleanup__days" id="backup-form" novalidate>
                <div class="qr-field backup__drive">
                    <label for="backup-drive"><?= $t('drive') ?></label>
                    <div class="backup__row">
                        <select id="backup-drive" aria-describedby="backup-drive-help backup-drive-error" disabled></select>
                        <button type="button" class="qr-button qr-button--plain qr-button--round" id="backup-search" aria-label="<?= $t('search') ?>" title="<?= $t('search') ?>" disabled><i class="fa fa-rotate" aria-hidden="true"></i></button>
                    </div>
                    <p id="backup-drive-help"><?= $t('drive_help') ?></p>
                    <p class="qr-field__error" id="backup-drive-error" role="alert" hidden></p>
                </div>
                <div class="qr-field">
                    <label for="backup-time"><?= $t('time') ?></label>
                    <input type="time" id="backup-time" value="<?= BackupService::DEFAULT_TIME ?>" aria-describedby="backup-time-help" required disabled>
                    <p id="backup-time-help"><?= $t('time_help') ?></p>
                    <p class="qr-field__error" id="backup-time-error" role="alert" hidden><?= $t('time_error') ?></p>
                </div>
                <button type="submit" class="qr-button" id="backup-save" hidden><i class="fa fa-check" aria-hidden="true"></i> <?= $t('save') ?></button>
            </form>
        </section>

        <section class="qr-card" id="backup-result" aria-labelledby="backup-result-title" hidden>
            <h2 id="backup-result-title"><?= $t('result') ?></h2>
            <p class="qr-note qr-note--error" id="backup-problem" hidden></p>
            <dl class="qr-facts">
                <div>
                    <dt><?= $t('last') ?></dt>
                    <dd id="backup-last"></dd>
                </div>
                <div>
                    <dt><?= $t('count') ?></dt>
                    <dd id="backup-count"></dd>
                </div>
            </dl>
            <progress class="backup__bar" id="backup-bar" max="1" aria-labelledby="backup-progress" hidden></progress>
            <div class="cleanup__now">
                <button type="button" class="qr-button" id="backup-now"><i class="fa fa-hard-drive" aria-hidden="true"></i> <?= $t('now') ?></button>
                <p id="backup-progress" role="status"></p>
            </div>
        </section>
<?php endif; ?>

        <div class="cleanup__columns">
            <section class="qr-card">
                <h2><i class="fa fa-shield-halved" aria-hidden="true"></i> <?= $t('in') ?></h2>
                <ul>
<?php foreach (['in_photos', 'in_own', 'in_not', 'in_keep'] as $key): ?>
                    <li><?= $t($key) ?></li>
<?php endforeach; ?>
                </ul>
            </section>
            <section class="qr-card">
                <h2><i class="fa fa-circle-info" aria-hidden="true"></i> <?= $t('know') ?></h2>
                <ul>
                    <li><strong><?= $t('know_safe') ?></strong></li>
<?php foreach (['know_plugged', 'know_restore', 'know_second'] as $key): ?>
                    <li><?= $t($key) ?></li>
<?php endforeach; ?>
                </ul>
            </section>
        </div>
    </main>
    <dialog class="qr-dialog" id="backup-dialog" aria-labelledby="backup-dialog-title"></dialog>
</div>

<?php
include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
echo '<script src="' . AssetService::getInstance()->getUrl('resources/js/admin/backup.js') . '"></script>';
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
