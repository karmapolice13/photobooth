<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once __DIR__ . '/../admin_boot.php';

use Photobooth\Configuration\Section\CleanupConfiguration;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

$languageService = LanguageService::getInstance();
$t = static fn (string $key): string => htmlspecialchars($languageService->translate('cleanup:' . $key), ENT_QUOTES);

$hasLogin = (bool) $config['login']['enabled'];
$settings = [
    'loginUrl' => PathUtility::getPublicPath('login'),
    // Dates are those of the booth, also on the phone of the owner.
    'timeZone' => date_default_timezone_get(),
    'texts' => array_filter($languageService->all(), static fn (string $key): bool => str_starts_with($key, 'cleanup:'), ARRAY_FILTER_USE_KEY),
];

// Buttons, cards, and questions look like those of the QR Download page.
$adminStyles = ['resources/css/admin-download.css', 'resources/css/admin-cleanup.css'];
$pageTitle = $languageService->translate('cleanup:title') . ' - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
?>

<div class="qr-setup cleanup" id="cleanup" data-settings="<?= htmlspecialchars(json_encode($settings, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES) ?>">
    <?= getAdminBar($languageService->translate('cleanup:title'), PathUtility::getPublicPath('admin'), $languageService->translate('cleanup:back_to_settings')) ?>

    <main class="qr-setup__main">
        <p class="qr-setup__intro"><?= $t('intro') ?></p>

<?php if (!$hasLogin): ?>
        <section class="qr-card qr-card--warning">
            <h2><i class="fa fa-lock" aria-hidden="true"></i> <?= $t('login_off_title') ?></h2>
            <p><?= $t('login_off_text') ?></p>
            <a class="qr-button" href="<?= PathUtility::getPublicPath('admin') ?>#authentication"><?= $t('login_off_open') ?></a>
        </section>
<?php else: ?>
        <section class="qr-card qr-status" id="cleanup-status" data-state="loading" aria-labelledby="cleanup-status-title">
            <div class="qr-status__head">
                <span class="qr-status__icon"><i class="fa fa-circle-notch" aria-hidden="true"></i></span>
                <div role="status">
                    <h2 id="cleanup-status-title"><?= $t('state_loading') ?></h2>
                    <p id="cleanup-status-text"></p>
                </div>
                <button type="button" class="qr-switch" id="cleanup-enabled" role="switch" aria-checked="false" disabled>
                    <span class="qr-switch__label"><?= $t('enabled') ?></span>
                    <span class="qr-switch__track" aria-hidden="true"></span>
                    <span class="qr-switch__value" aria-hidden="true"></span>
                </button>
            </div>
            <form class="cleanup__days" id="cleanup-form" novalidate>
                <div class="qr-field">
                    <label for="cleanup-days"><?= $t('days') ?></label>
                    <input type="number" id="cleanup-days" name="days" inputmode="numeric" min="<?= CleanupConfiguration::MIN_DAYS ?>" max="<?= CleanupConfiguration::MAX_DAYS ?>" step="1" aria-describedby="cleanup-days-help" disabled>
                    <p id="cleanup-days-help"><?= $t('days_help') ?></p>
                    <p class="qr-field__error" id="cleanup-days-error" role="alert" hidden><?= $t('days_error') ?></p>
                </div>
                <button type="submit" class="qr-button" id="cleanup-save" hidden><i class="fa fa-check" aria-hidden="true"></i> <?= $t('save') ?></button>
            </form>
        </section>

        <section class="qr-card qr-card--warning" id="cleanup-clock" hidden>
            <h2><i class="fa fa-clock" aria-hidden="true"></i> <?= $t('clock_title') ?></h2>
            <p id="cleanup-clock-text"></p>
            <button type="button" class="qr-button" id="cleanup-clock-right"><?= $t('clock_right') ?></button>
        </section>

        <section class="qr-card" id="cleanup-result" aria-labelledby="cleanup-result-title" hidden>
            <h2 id="cleanup-result-title"><?= $t('result') ?></h2>
            <p class="qr-note qr-note--error" id="cleanup-problem" hidden></p>
            <dl class="qr-facts">
                <div>
                    <dt><?= $t('last') ?></dt>
                    <dd id="cleanup-last"></dd>
                </div>
                <div>
                    <dt><?= $t('photos') ?></dt>
                    <dd id="cleanup-photos"></dd>
                </div>
                <div id="cleanup-due-box">
                    <dt><?= $t('due') ?></dt>
                    <dd id="cleanup-due"></dd>
                </div>
            </dl>
            <div class="cleanup__now">
                <button type="button" class="qr-button qr-button--danger" id="cleanup-now" hidden><i class="fa fa-trash" aria-hidden="true"></i> <?= $t('now') ?></button>
                <button type="button" class="qr-button qr-button--plain" id="cleanup-stop" hidden><?= $t('stop') ?></button>
                <p id="cleanup-progress" role="status"></p>
            </div>
        </section>
<?php endif; ?>

        <div class="cleanup__columns">
            <section class="qr-card">
                <h2><i class="fa fa-trash" aria-hidden="true"></i> <?= $t('goes') ?></h2>
                <ul>
<?php foreach (['goes_photos', 'goes_copies', 'goes_gallery'] as $key): ?>
                    <li><?= $t($key) ?></li>
<?php endforeach; ?>
                </ul>
            </section>
            <section class="qr-card">
                <h2><i class="fa fa-shield-halved" aria-hidden="true"></i> <?= $t('stays') ?></h2>
                <ul>
<?php foreach (['stays_own', 'stays_counts', 'stays_waiting', 'stays_online'] as $key): ?>
                    <li><?= $t($key) ?></li>
<?php endforeach; ?>
                    <li><strong><?= $t('stays_backups') ?></strong></li>
                </ul>
            </section>
        </div>
    </main>
    <dialog class="qr-dialog" id="cleanup-dialog" aria-labelledby="cleanup-dialog-title"></dialog>
</div>

<?php
include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
echo '<script src="' . AssetService::getInstance()->getUrl('resources/js/admin/cleanup.js') . '"></script>';
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
