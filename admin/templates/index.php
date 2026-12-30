<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once __DIR__ . '/../admin_boot.php';

use Photobooth\Enum\ImageFilterEnum;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\StripDesignEditorService;
use Photobooth\Service\StripDesignService;
use Photobooth\Utility\ImageUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\StripArtwork;

$languageService = LanguageService::getInstance();
$t = static fn (string $key): string => htmlspecialchars($languageService->translate('template:' . $key), ENT_QUOTES);

$samples = [];
try {
    $samples = array_map(PathUtility::getPublicPath(...), ImageUtility::getDemoImages(StripDesignService::MAX_SHOTS, random: false));
} catch (\Exception) {
    // The photo boxes only show their numbers. The page still works.
}
$dates = [];
foreach (array_keys(StripDesignService::DATE_FORMATS) as $format) {
    $dates[$format] = ['text' => StripDesignService::formatDate($format, new DateTimeImmutable()), 'letters' => StripDesignService::getDateLetters($format)];
}
$filters = ['' => $languageService->translate('template:filter_none')];
foreach (ImageFilterEnum::cases() as $filter) {
    $filters[$filter->value] = $filter->label();
}
$settings = [
    'samples' => array_values($samples),
    'dates' => $dates,
    'filters' => $filters,
    'fonts' => array_map(static fn (array $font): array => [
        'name' => $font['name'],
        'urls' => array_map(static fn (string $file): string => PathUtility::getPublicPath('resources/fonts/' . $file), $font['files']),
    ], StripArtwork::FONTS),
    'ownFonts' => (object) StripDesignEditorService::getInstance()->getOwnFonts(),
    'logos' => array_map(static fn (string $name): string => PathUtility::getPublicPath('resources/img/brand/' . $name . '.png'), ['logo', 'logo-cream', 'logo-cream-gold', 'logo-cream-orange']),
    'listUrl' => PathUtility::getPublicPath('admin/strips'),
    'loginUrl' => PathUtility::getPublicPath('login'),
    'maxText' => StripArtwork::MAX_TEXT,
    'maxLink' => StripArtwork::MAX_LINK,
    'texts' => array_filter($languageService->all(), static fn (string $key): bool => str_starts_with($key, 'template:') || str_starts_with($key, 'strips:'), ARRAY_FILTER_USE_KEY),
];

$adminStyles = ['resources/css/admin-strips.css', 'resources/css/admin-templates.css'];
$pageTitle = $languageService->translate('template:title') . ' - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');

$tool = static fn (string $action, string $icon): string => '<button type="button" class="template-tool" data-action="' . $action . '" title="' . $t($action) . '" aria-label="' . $t($action) . '"><i class="fa ' . $icon . '" aria-hidden="true"></i></button>';
?>

<div class="strips template" id="template" data-settings="<?= htmlspecialchars(json_encode($settings, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES) ?>">

    <!-- Start of a new design -->
    <div class="strips-page" data-page="start" hidden>
        <?= getAdminBar(
            $languageService->translate('template:title'),
            PathUtility::getPublicPath('admin'),
            $languageService->translate('strips:back_to_settings'),
            '<a class="qr-button qr-button--plain" href="' . PathUtility::getPublicPath('admin/strips') . '"><i class="fa fa-table-columns" aria-hidden="true"></i> ' . htmlspecialchars($languageService->translate('strips:title'), ENT_QUOTES) . '</a>'
        ) ?>
        <main class="template-start">
            <div class="strips-note strips-note--warning" id="template-draft" hidden>
                <i class="fa fa-triangle-exclamation" aria-hidden="true"></i>
                <p></p>
                <button type="button" class="strips-button" data-action="continue-draft"><?= $t('draft_continue') ?></button>
                <button type="button" class="strips-button strips-button--plain" data-action="discard-draft"><?= $t('draft_discard') ?></button>
            </div>
            <section id="template-own" hidden>
                <h2><?= $t('own_title') ?></h2>
                <p><?= $t('own_text') ?></p>
                <div class="template-own"></div>
            </section>
            <h2><?= $t('start_title') ?></h2>
            <p><?= $t('start_text') ?></p>
            <?php foreach (['single-strip' => 'strip', 'two-up-sheet' => 'sheet', 'full-sheet' => 'full', 'full-sheet-wide' => 'full_wide'] as $sheetMode => $kind): ?>
                <section>
                    <h3><?= $t('start_' . $kind) ?></h3>
                    <p class="strips-hint"><?= $t('start_' . $kind . '_text') ?></p>
                    <div class="template-start__choices">
                        <?php foreach ([0, 1, 2, 3, 4] as $count): ?>
                            <button type="button" data-start="<?= $sheetMode ?>" data-photos="<?= $count ?>">
                                <span class="template-start__picture template-start__picture--<?= str_replace('_', '-', $kind) ?>" aria-hidden="true"></span>
                                <?= $count === 0 ? $t('start_empty') : ($count === 1 ? $t('start_photo') : sprintf($t('start_photos'), $count)) ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endforeach; ?>
        </main>
    </div>

    <!-- The editor -->
    <div class="strips-page" data-page="editor" hidden>
        <header class="strips-bar">
            <?= getAdminLogo() ?>
            <button type="button" class="strips-button strips-button--plain" data-action="close"><i class="fa fa-arrow-left" aria-hidden="true"></i> <?= htmlspecialchars($languageService->translate('strips:title'), ENT_QUOTES) ?></button>
            <label class="strips-name"><span><?= $t('name') ?></span><input type="text" id="template-name" maxlength="40" autocomplete="off"></label>
            <span class="strips-saved" id="template-saved" role="status"></span>
            <?= $tool('undo', 'fa-rotate-left') . $tool('redo', 'fa-rotate-right') ?>
            <button type="button" class="strips-button strips-button--plain" data-action="preview"><i class="fa fa-eye" aria-hidden="true"></i> <?= $t('preview') ?></button>
            <button type="button" class="strips-button" data-action="save"><i class="fa fa-check" aria-hidden="true"></i> <?= $t('save') ?></button>
        </header>
        <main class="template-editor">
            <aside class="template-side" aria-label="<?= $t('add') ?>">
                <h2><?= $t('add') ?></h2>
                <div class="template-add">
                    <?php foreach (['photo' => 'fa-camera', 'picture' => 'fa-image', 'logo' => 'fa-star', 'text' => 'fa-font', 'date' => 'fa-calendar-day', 'rect' => 'fa-square', 'ellipse' => 'fa-circle', 'qr' => 'fa-qrcode'] as $type => $icon): ?>
                        <button type="button" data-add="<?= $type ?>"><i class="fa <?= $icon ?>" aria-hidden="true"></i><span><?= $t('type_' . $type) ?></span></button>
                    <?php endforeach; ?>
                </div>
                <h2><?= $t('layers') ?></h2>
                <div class="template-buttons" id="template-order">
                    <?= $tool('front', 'fa-angles-up') . $tool('forward', 'fa-angle-up') . $tool('backward', 'fa-angle-down') . $tool('back_layer', 'fa-angles-down') ?>
                </div>
                <p class="strips-hint" id="template-no-layers"><?= $t('layers_empty') ?></p>
                <ol class="template-layers" id="template-layers"></ol>
            </aside>
            <section class="template-work" aria-label="<?= $t('picture') ?>">
                <div class="template-view" id="template-view">
                    <div class="template-stage" id="template-stage">
                        <canvas></canvas>
                        <div class="template-guides" id="template-guides" aria-hidden="true"></div>
                        <div class="template-lines" id="template-lines" aria-hidden="true"></div>
                        <div class="template-selection" id="template-selection" hidden>
                            <?php foreach (['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w', 'turn'] as $handle): ?>
                                <span data-handle="<?= $handle ?>"></span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                <div class="template-tools" role="toolbar" aria-label="<?= $t('view') ?>">
                    <button type="button" class="template-tool" data-action="snap" aria-pressed="true" title="<?= $t('snap') ?>"><i class="fa fa-magnet" aria-hidden="true"></i> <?= $t('snap') ?></button>
                    <button type="button" class="template-tool" data-action="guides" aria-pressed="true" title="<?= $t('guides') ?>"><i class="fa fa-border-none" aria-hidden="true"></i> <?= $t('guides') ?></button>
                    <button type="button" class="template-tool" data-action="photos" aria-pressed="false" title="<?= $t('photos') ?>"><i class="fa fa-image" aria-hidden="true"></i> <?= $t('photos') ?></button>
                    <?= $tool('zoom-out', 'fa-magnifying-glass-minus') ?>
                    <output id="template-zoom">100 %</output>
                    <?= $tool('zoom-in', 'fa-magnifying-glass-plus') ?>
                </div>
                <p class="template-hint" id="template-hint" role="status" hidden></p>
            </section>
            <aside class="template-side" id="template-panel" aria-label="<?= $t('settings') ?>"></aside>
        </main>
    </div>

    <input type="file" id="template-picture" accept="image/png,image/jpeg,.png,.jpg,.jpeg" hidden>
    <input type="file" id="template-font" accept=".ttf" hidden>
    <dialog class="strips-dialog" id="template-dialog" aria-labelledby="template-dialog-title"></dialog>
</div>

<?php
        include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
$assetService = AssetService::getInstance();
foreach (['stripsMath', 'photoBoxes', 'templateItems', 'templateDraw', 'templates'] as $script) {
    echo '<script src="' . $assetService->getUrl('resources/js/admin/' . $script . '.js') . '"></script>';
}
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
