<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once __DIR__ . '/../admin_boot.php';

use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

$languageService = LanguageService::getInstance();
$t = static fn (string $key): string => htmlspecialchars($languageService->translate('qr_download:' . $key), ENT_QUOTES);
// Names of buttons and menus at Cloudflare are in “quotes” in the texts.
$rich = static fn (string $key): string => (string) preg_replace('/“([^”]+)”/u', '<b>$1</b>', $t($key));

$hasLogin = (bool) $config['login']['enabled'];
$settings = [
    'hasLogin' => $hasLogin,
    'loginUrl' => PathUtility::getPublicPath('login'),
    'texts' => array_filter($languageService->all(), static fn (string $key): bool => str_starts_with($key, 'qr_download:'), ARRAY_FILTER_USE_KEY),
];
$guide = [
    'account' => ['link' => 'https://dash.cloudflare.com/sign-up'],
    'r2' => [],
    'bucket' => [],
    'rule' => [],
    'token' => [],
    'copy' => [],
    'test' => [],
];
$fields = [
    'account' => ['maxlength' => 64, 'isKey' => false],
    'bucket' => ['maxlength' => 63, 'isKey' => false],
    'key_id' => ['maxlength' => 128, 'isKey' => true],
    'secret' => ['maxlength' => 128, 'isKey' => true],
];

$adminStyles = ['resources/css/admin-download.css'];
$pageTitle = $languageService->translate('qr_download:title') . ' - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
?>

<div class="qr-setup" id="qr-setup" data-settings="<?= htmlspecialchars(json_encode($settings, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES) ?>">
    <?= getAdminBar($languageService->translate('qr_download:title'), PathUtility::getPublicPath('admin') . '#qr', $languageService->translate('qr_download:back_to_settings')) ?>

    <main class="qr-setup__main">
        <?php include PathUtility::getAbsolutePath('admin/components/eventNotice.php'); ?>
        <p class="qr-setup__intro"><?= $t('intro') ?></p>

<?php if (!$hasLogin): ?>
        <section class="qr-card qr-card--warning">
            <h2><i class="fa fa-lock" aria-hidden="true"></i> <?= $t('login_off_title') ?></h2>
            <p><?= $t('login_off_text') ?></p>
            <ol>
                <li><?= $rich('login_off_step_1') ?></li>
                <li><?= $rich('login_off_step_2') ?></li>
                <li><?= $rich('login_off_step_3') ?></li>
            </ol>
            <a class="qr-button" href="<?= PathUtility::getPublicPath('admin') ?>#authentication"><?= $t('login_off_open') ?></a>
        </section>
<?php else: ?>
        <section class="qr-card qr-status" id="qr-status" data-state="loading" aria-labelledby="qr-status-title">
            <div class="qr-status__head">
                <span class="qr-status__icon"><i class="fa fa-circle-notch" aria-hidden="true"></i></span>
                <div role="status">
                    <h2 id="qr-status-title"><?= $t('state_loading') ?></h2>
                    <p id="qr-status-text"></p>
                </div>
                <button type="button" class="qr-switch" id="qr-enabled" role="switch" aria-checked="false" disabled>
                    <span class="qr-switch__label"><?= $t('enabled') ?></span>
                    <span class="qr-switch__track" aria-hidden="true"></span>
                    <span class="qr-switch__value" aria-hidden="true"></span>
                </button>
            </div>
            <p class="qr-note qr-note--error" id="qr-error" hidden></p>
            <div class="qr-status__option" id="qr-gif-option" hidden>
                <p id="qr-gif-help"><?= $t('gif_help') ?></p>
                <button type="button" class="qr-switch" id="qr-gif" role="switch" aria-checked="false" aria-describedby="qr-gif-help">
                    <span class="qr-switch__label"><?= $t('gif') ?></span>
                    <span class="qr-switch__track" aria-hidden="true"></span>
                    <span class="qr-switch__value" aria-hidden="true"></span>
                </button>
            </div>
            <dl class="qr-facts" id="qr-facts" hidden>
                <div>
                    <dt><?= $t('pending') ?></dt>
                    <dd id="qr-pending"></dd>
                </div>
                <div>
                    <dt><?= $t('online') ?></dt>
                    <dd id="qr-online"></dd>
                </div>
                <div>
                    <dt><?= $t('rule') ?></dt>
                    <dd id="qr-rule"></dd>
                </div>
                <div>
                    <dt id="qr-month-title"></dt>
                    <dd id="qr-month"></dd>
                </div>
            </dl>
        </section>
<?php endif; ?>

        <div class="qr-columns">
            <details class="qr-card qr-guide" id="qr-guide" open>
                <summary><h2><?= $t('guide') ?></h2></summary>
                <p class="qr-note"><?= $t('guide_note') ?></p>
                <ol class="qr-guide__steps">
<?php foreach ($guide as $step => $options): ?>
                    <li>
                        <h3><?= $t('guide_' . $step . '_title') ?></h3>
<?php   for ($line = 1; isset($settings['texts']['qr_download:guide_' . $step . '_' . $line]); $line++): ?>
                        <p><?= $rich('guide_' . $step . '_' . $line) ?></p>
<?php   endfor; ?>
<?php   if (isset($options['link'])): ?>
                        <p><a class="qr-link" href="<?= $options['link'] ?>" target="_blank" rel="noopener noreferrer"><?= $t('guide_' . $step . '_link') ?> <i class="fa fa-up-right-from-square" aria-hidden="true"></i></a></p>
<?php   endif; ?>
                    </li>
<?php endforeach; ?>
                </ol>
            </details>

<?php if ($hasLogin): ?>
            <form class="qr-card qr-form" id="qr-form" autocomplete="off" novalidate>
                <h2><?= $t('form') ?></h2>
<?php foreach ($fields as $name => ['maxlength' => $maxlength, 'isKey' => $isKey]): ?>
                <div class="qr-field">
                    <label for="qr-<?= $name ?>"><?= $t('field_' . $name) ?></label>
                    <input type="text" id="qr-<?= $name ?>" name="<?= $name ?>" maxlength="<?= $maxlength ?>" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" aria-describedby="qr-<?= $name ?>-help"<?= $isKey ? ' data-key' : '' ?>>
                    <p id="qr-<?= $name ?>-help"><?= $t('field_' . $name . '_help') ?></p>
                </div>
<?php endforeach; ?>
                <div class="qr-field">
                    <label for="qr-days"><?= $t('field_days') ?></label>
                    <select id="qr-days" name="days" aria-describedby="qr-days-help">
<?php for ($days = 1; $days <= 7; $days++): ?>
                        <option value="<?= $days ?>"><?= $days ?></option>
<?php endfor; ?>
                    </select>
                    <p id="qr-days-help"><?= $t('field_days_help') ?></p>
                </div>
                <p class="qr-note" id="qr-key-note"><i class="fa fa-key" aria-hidden="true"></i> <span></span></p>
                <div class="qr-form__buttons">
                    <button type="submit" class="qr-button" id="qr-save"><i class="fa fa-check" aria-hidden="true"></i> <?= $t('save') ?></button>
                    <button type="button" class="qr-button" id="qr-test"><i class="fa fa-cloud-arrow-up" aria-hidden="true"></i> <?= $t('test') ?></button>
                </div>
                <div class="qr-test" id="qr-test-result" role="status" hidden></div>
                <button type="button" class="qr-button qr-button--danger" id="qr-forget" hidden><i class="fa fa-trash" aria-hidden="true"></i> <?= $t('forget') ?></button>
            </form>
<?php endif; ?>
        </div>
    </main>
    <dialog class="qr-dialog" id="qr-dialog" aria-labelledby="qr-dialog-title"></dialog>
</div>

<?php
include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
echo '<script src="' . AssetService::getInstance()->getUrl('resources/js/admin/download.js') . '"></script>';
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
