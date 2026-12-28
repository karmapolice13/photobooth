<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once __DIR__ . '/../admin_boot.php';

use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

$languageService = LanguageService::getInstance();
$t = static fn (string $key): string => htmlspecialchars($languageService->translate('summary:' . $key), ENT_QUOTES);

$settings = [
    'loginUrl' => PathUtility::getPublicPath('login'),
    'texts' => array_filter($languageService->all(), static fn (string $key): bool => str_starts_with($key, 'summary:'), ARRAY_FILTER_USE_KEY),
];

// Buttons, cards, and questions look like those of the QR Download page.
$adminStyles = ['resources/css/admin-download.css', 'resources/css/admin-summary.css'];
$pageTitle = $languageService->translate('summary:title') . ' - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
?>

<div class="qr-setup summary" id="summary" data-settings="<?= htmlspecialchars(json_encode($settings, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES) ?>">
    <header class="qr-setup__bar">
        <a class="qr-button qr-button--plain" href="<?= PathUtility::getPublicPath('admin') ?>#print"><i class="fa fa-arrow-left" aria-hidden="true"></i> <?= $t('back_to_settings') ?></a>
        <h1><?= $t('title') ?></h1>
    </header>

    <main class="qr-setup__main">
        <div class="summary__periods" role="group" aria-label="<?= $t('period') ?>">
            <button type="button" class="qr-button qr-button--plain" data-days="1" aria-pressed="false"><?= $t('today') ?></button>
            <button type="button" class="qr-button qr-button--plain" data-days="7" aria-pressed="false"><?= $t('days_7') ?></button>
            <button type="button" class="qr-button qr-button--plain" data-days="30" aria-pressed="false"><?= $t('days_30') ?></button>
            <button type="button" class="qr-button qr-button--plain" id="summary-own" aria-pressed="false" aria-expanded="false" aria-controls="summary-dates"><?= $t('own_dates') ?></button>
        </div>
        <form class="qr-card summary__dates" id="summary-dates" novalidate hidden>
            <div class="qr-field">
                <label for="summary-from"><?= $t('from') ?></label>
                <input type="date" id="summary-from" name="from">
            </div>
            <div class="qr-field">
                <label for="summary-to"><?= $t('to') ?></label>
                <input type="date" id="summary-to" name="to">
            </div>
            <button type="submit" class="qr-button"><?= $t('show') ?></button>
            <p class="summary__dates-error" id="summary-dates-error" role="alert" hidden></p>
        </form>

        <div class="summary__head">
            <h2 id="summary-range" role="status"><?= $t('loading') ?></h2>
            <div class="summary__actions" id="summary-actions" hidden>
                <button type="button" class="qr-button" id="summary-export"><i class="fa fa-file-arrow-down" aria-hidden="true"></i> <?= $t('export') ?></button>
                <button type="button" class="qr-button qr-button--danger" id="summary-delete"><i class="fa fa-trash" aria-hidden="true"></i> <?= $t('delete') ?></button>
            </div>
        </div>

        <p class="summary__damaged" id="summary-damaged" hidden><i class="fa fa-triangle-exclamation" aria-hidden="true"></i> <span></span></p>

        <section class="qr-card summary__empty" id="summary-empty" hidden>
            <i class="fa fa-camera" aria-hidden="true"></i>
            <h3><?= $t('empty') ?></h3>
            <p><?= $t('empty_text') ?></p>
        </section>

        <div class="summary__result" id="summary-result" hidden>
            <dl class="summary__totals">
<?php foreach (['strips', 'sheets', 'retakes'] as $total): ?>
                <div class="qr-card">
                    <dt><?= $t($total) ?></dt>
                    <dd id="summary-<?= $total ?>"></dd>
                    <dd class="summary__help"><?= $t($total . '_help') ?></dd>
                </div>
<?php endforeach; ?>
            </dl>
            <div class="summary__columns">
                <section class="qr-card" aria-labelledby="summary-designs-title">
                    <h3 id="summary-designs-title"><?= $t('designs') ?></h3>
                    <ol class="summary__designs" id="summary-designs"></ol>
                    <button type="button" class="qr-button qr-button--plain" id="summary-all-designs" hidden></button>
                    <p class="summary__help" id="summary-no-design" hidden></p>
                </section>
                <section class="qr-card" aria-labelledby="summary-days-title">
                    <h3 id="summary-days-title"><?= $t('days') ?></h3>
                    <table class="summary__days">
                        <thead>
                            <tr>
                                <th scope="col"><?= $t('day') ?></th>
                                <th scope="col"><?= $t('strips') ?></th>
                                <th scope="col"><?= $t('sheets') ?></th>
                                <th scope="col"><?= $t('retakes') ?></th>
                            </tr>
                        </thead>
                        <tbody id="summary-days"></tbody>
                    </table>
                </section>
            </div>
        </div>
    </main>
    <dialog class="qr-dialog" id="summary-dialog" aria-labelledby="summary-dialog-title"></dialog>
</div>

<?php
include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
echo '<script src="' . AssetService::getInstance()->getUrl('resources/js/admin/summary.js') . '"></script>';
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
