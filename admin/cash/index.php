<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once __DIR__ . '/../admin_boot.php';

use Photobooth\Configuration\Section\CashConfiguration;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

$languageService = LanguageService::getInstance();
$t = static fn (string $key): string => htmlspecialchars($languageService->translate('cash:' . $key), ENT_QUOTES);

$hasLogin = (bool) $config['login']['enabled'];
$settings = [
    'loginUrl' => PathUtility::getPublicPath('login'),
    // Dates are those of the booth, also on the phone of the owner.
    'timeZone' => date_default_timezone_get(),
    'texts' => array_filter($languageService->all(), static fn (string $key): bool => str_starts_with($key, 'cash:'), ARRAY_FILTER_USE_KEY),
];
$numbers = [
    'price' => [1, CashConfiguration::MAX_PRICE],
    'extra_price' => [0, CashConfiguration::MAX_PRICE],
    'max_prints' => [1, CashConfiguration::MAX_PRINTS],
];

// Buttons, cards, and questions look like those of the QR Download page.
$adminStyles = ['resources/css/admin-download.css', 'resources/css/admin-cleanup.css', 'resources/css/admin-cash.css'];
$pageTitle = $languageService->translate('cash:title') . ' - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
?>

<div class="qr-setup cleanup cash-page" id="cash" data-settings="<?= htmlspecialchars(json_encode($settings, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES) ?>">
    <?= getAdminBar($languageService->translate('cash:title'), PathUtility::getPublicPath('admin'), $languageService->translate('cash:back_to_settings')) ?>

    <main class="qr-setup__main">
        <p class="qr-setup__intro"><?= $t('intro') ?></p>
        <p class="qr-note"><?= $t('machine_missing') ?></p>

<?php if (!$hasLogin): ?>
        <section class="qr-card qr-card--warning">
            <h2><i class="fa fa-lock" aria-hidden="true"></i> <?= $t('login_off_title') ?></h2>
            <p><?= $t('login_off_text') ?></p>
            <a class="qr-button" href="<?= PathUtility::getPublicPath('admin') ?>#authentication"><?= $t('login_off_open') ?></a>
        </section>
<?php else: ?>
        <section class="qr-card qr-status" id="cash-status" data-state="loading" aria-labelledby="cash-status-title">
            <div class="qr-status__head">
                <span class="qr-status__icon"><i class="fa fa-circle-notch" aria-hidden="true"></i></span>
                <div role="status">
                    <h2 id="cash-status-title"><?= $t('state_loading') ?></h2>
                    <p id="cash-status-text"></p>
                </div>
                <button type="button" class="qr-switch" id="cash-enabled" role="switch" aria-checked="false" disabled>
                    <span class="qr-switch__label"><?= $t('enabled') ?></span>
                    <span class="qr-switch__track" aria-hidden="true"></span>
                    <span class="qr-switch__value" aria-hidden="true"></span>
                </button>
            </div>
            <form class="cash-page__form" id="cash-form" novalidate>
<?php foreach ($numbers as $name => [$min, $max]): ?>
                <div class="qr-field">
                    <label for="cash-<?= $name ?>"><?= $t($name) ?></label>
                    <input type="text" inputmode="numeric" maxlength="6" autocomplete="off" id="cash-<?= $name ?>" name="<?= $name ?>" data-min="<?= $min ?>" data-max="<?= $max ?>" aria-describedby="cash-<?= $name ?>-help cash-<?= $name ?>-error" required disabled>
                    <p id="cash-<?= $name ?>-help"><?= $t($name . '_help') ?></p>
                    <p class="qr-field__error" id="cash-<?= $name ?>-error" role="alert" hidden><?= str_replace(['%1', '%2'], [number_format($min), number_format($max)], $t('error_number')) ?></p>
                </div>
<?php endforeach; ?>
                <button type="submit" class="qr-button" id="cash-save"><i class="fa fa-check" aria-hidden="true"></i> <?= $t('save') ?></button>
            </form>
        </section>

        <section class="qr-card" aria-labelledby="cash-box-title">
            <h2 id="cash-box-title"><?= $t('box') ?></h2>
            <p class="cash-page__amount" id="cash-box"></p>
            <p id="cash-box-since"></p>
            <div class="cash-page__buttons">
                <button type="button" class="qr-button" id="cash-empty" disabled><i class="fa fa-box-open" aria-hidden="true"></i> <?= $t('empty') ?></button>
            </div>
            <h3><?= $t('days') ?></h3>
            <p id="cash-none" hidden><?= $t('days_none') ?></p>
            <div class="cash-page__table" tabindex="0" role="region" aria-label="<?= $t('days') ?>">
                <table id="cash-days" hidden>
                    <thead>
                        <tr>
<?php foreach (['day', 'money', 'pieces', 'visits', 'given', 'tested'] as $key): ?>
                            <th scope="col"><?= $t('col_' . $key) ?></th>
<?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
            <div id="cash-emptied" hidden>
                <h3><?= $t('emptied') ?></h3>
                <ul></ul>
            </div>
        </section>

        <section class="qr-card" aria-labelledby="cash-test-title">
            <h2 id="cash-test-title"><i class="fa fa-coins" aria-hidden="true"></i> <?= $t('test') ?></h2>
            <p><?= $t('test_text') ?></p>
<?php foreach (['bills' => [20, 50, 100, 200, 500, 1000], 'coins' => [1, 5, 10, 20]] as $kind => $values): ?>
            <h3><?= $t('test_' . $kind) ?></h3>
            <div class="cash-page__buttons">
<?php foreach ($values as $value): ?>
                <button type="button" class="qr-button qr-button--plain" data-test="<?= $value ?>">₱<?= number_format($value) ?></button>
<?php endforeach; ?>
            </div>
<?php endforeach; ?>
            <p class="cash-page__credit" id="cash-credit" role="status"></p>
            <div class="cash-page__buttons">
                <button type="button" class="qr-button qr-button--plain" id="cash-clear" hidden><i class="fa fa-eraser" aria-hidden="true"></i> <?= $t('clear') ?></button>
            </div>
        </section>
<?php endif; ?>

        <section class="qr-card">
            <h2><i class="fa fa-circle-info" aria-hidden="true"></i> <?= $t('know') ?></h2>
            <ul>
<?php foreach (['know_change', 'know_credit', 'know_events', 'know_staff', 'know_tax'] as $key): ?>
                <li><?= $t($key) ?></li>
<?php endforeach; ?>
            </ul>
        </section>
    </main>
    <dialog class="qr-dialog" id="cash-dialog" aria-labelledby="cash-dialog-title"></dialog>
</div>

<?php
include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
echo '<script src="' . AssetService::getInstance()->getUrl('resources/js/admin/cash.js') . '"></script>';
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
