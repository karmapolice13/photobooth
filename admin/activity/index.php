<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once __DIR__ . '/../admin_boot.php';

use Photobooth\Service\ActivityLogService;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

$languageService = LanguageService::getInstance();
$t = static fn (string $key): string => htmlspecialchars($languageService->translate('activity:' . $key), ENT_QUOTES);

$settings = [
    'loginUrl' => PathUtility::getPublicPath('login'),
    'texts' => array_filter($languageService->all(), static fn (string $key): bool => str_starts_with($key, 'activity:'), ARRAY_FILTER_USE_KEY),
];

// Buttons and cards look like those of the QR Download page, and the head like that of the Daily Summary.
$adminStyles = ['resources/css/admin-download.css', 'resources/css/admin-summary.css', 'resources/css/admin-activity.css'];
$pageTitle = $languageService->translate('activity:title') . ' - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
?>

<div class="qr-setup summary activity" id="activity" data-settings="<?= htmlspecialchars(json_encode($settings, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES) ?>">
    <?= getAdminBar($languageService->translate('activity:title'), PathUtility::getPublicPath('admin'), $languageService->translate('activity:back_to_settings')) ?>

    <main class="qr-setup__main">
        <p><?= $t('intro') ?></p>
        <div class="activity__choices">
            <div class="qr-field">
                <label for="activity-month"><?= $t('month') ?></label>
                <select id="activity-month" class="adminField" disabled></select>
            </div>
            <div class="qr-field">
                <label for="activity-kind"><?= $t('kind') ?></label>
                <select id="activity-kind" class="adminField">
                    <option value=""><?= $t('kind_all') ?></option>
<?php foreach (ActivityLogService::KINDS as $kind): ?>
                    <option value="<?= $kind ?>"><?= $t('kind_' . $kind) ?></option>
<?php endforeach; ?>
                </select>
            </div>
            <button type="button" class="qr-button" id="activity-export" hidden><i class="fa fa-file-arrow-down" aria-hidden="true"></i> <?= $t('export') ?></button>
        </div>

        <p id="activity-status" role="status"><?= $t('loading') ?></p>
        <p class="summary__damaged" id="activity-problem" role="alert" hidden><i class="fa fa-triangle-exclamation" aria-hidden="true"></i> <span></span> <a class="qr-button" href="<?= htmlspecialchars($settings['loginUrl'], ENT_QUOTES) ?>" target="_blank" hidden><?= $t('login') ?></a></p>

        <section class="qr-card summary__empty" id="activity-empty" hidden>
            <i class="fa fa-clipboard-list" aria-hidden="true"></i>
            <h2><?= $t('empty') ?></h2>
            <p><?= $t('empty_text') ?></p>
        </section>
        <div class="activity__days" id="activity-days"></div>
        <button type="button" class="qr-button qr-button--plain" id="activity-more" hidden><?= $t('more') ?></button>

        <p class="summary__help"><?= $t('note') ?></p>
    </main>
</div>

<?php
include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
echo '<script src="' . AssetService::getInstance()->getUrl('resources/js/admin/activity.js') . '"></script>';
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
