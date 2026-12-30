<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once __DIR__ . '/../admin_boot.php';

use Photobooth\Enum\ImageFilterEnum;
use Photobooth\Factory\CollageConfigFactory;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\StripDesignService;
use Photobooth\Utility\DesignPackage;
use Photobooth\Utility\ImageUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\PrintSheetUtility;
use Photobooth\Utility\StripTemplateUtility;

$languageService = LanguageService::getInstance();
$t = static fn (string $key): string => htmlspecialchars($languageService->translate('strips:' . $key), ENT_QUOTES);

$samples = [];
try {
    foreach (ImageUtility::getDemoImages(6, random: false) as $file) {
        $size = getimagesize($file);
        if ($size !== false) {
            $samples[] = ['url' => PathUtility::getPublicPath($file), 'w' => $size[0], 'h' => $size[1]];
        }
    }
} catch (\Exception) {
    // The boxes stay empty. The page still works.
}

// "0" means that PHP has no limit.
$getLimit = static fn (int $limit): int => min(array_filter([
    ini_parse_quantity((string) ini_get('upload_max_filesize')),
    ini_parse_quantity((string) ini_get('post_max_size')),
    $limit,
], static fn (int $value): bool => $value > 0));
$dates = [];
foreach (array_keys(StripDesignService::DATE_FORMATS) as $format) {
    $dates[$format] = ['text' => StripDesignService::formatDate($format, new DateTimeImmutable()), 'letters' => StripDesignService::getDateLetters($format)];
}
$collageConfig = CollageConfigFactory::fromConfig($config);
$printCorrection = PrintSheetUtility::getCorrection($config['print']);
$settings = [
    'samples' => $samples,
    'dates' => $dates,
    'language' => $config['ui']['language'],
    'cameraFlip' => $collageConfig->pictureFlip,
    'cameraRotation' => $collageConfig->pictureRotation,
    'maxBytes' => $getLimit(StripTemplateUtility::MAX_FILE_BYTES),
    'maxPackageBytes' => $getLimit(DesignPackage::MAX_BYTES),
    'print' => ['offsetX' => $printCorrection['offsetX'], 'offsetY' => $printCorrection['offsetY'], 'bleedScale' => $printCorrection['bleedScale']],
    'printLimits' => ['offset' => PrintSheetUtility::MAX_OFFSET, 'minScale' => PrintSheetUtility::MIN_SCALE, 'maxScale' => PrintSheetUtility::MAX_SCALE],
    'loginUrl' => PathUtility::getPublicPath('login'),
    'texts' => array_filter($languageService->all(), static fn (string $key): bool => str_starts_with($key, 'strips:') || str_starts_with($key, 'strip_design_'), ARRAY_FILTER_USE_KEY),
];

$adminStyles = ['resources/css/admin-strips.css'];
$pageTitle = $languageService->translate('strips:title') . ' - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');

$slider = static function (string $field, string $label, int $min, int $max, float|int $step, string $unit = '') use ($t): string {
    return '<div class="strips-slider">
        <label for="strips-' . $field . '">' . $t($label) . '</label>
        <input type="range" id="strips-' . $field . '" data-photo="' . $field . '" min="' . $min . '" max="' . $max . '" step="' . $step . '">
        <output for="strips-' . $field . '" data-unit="' . $unit . '"></output>
    </div>';
};
?>

<div class="strips" id="strips" data-settings="<?= htmlspecialchars(json_encode($settings, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES) ?>">

    <!-- All designs -->
    <div class="strips-page" data-page="list" hidden>
        <?= getAdminBar(
            $languageService->translate('strips:title'),
            PathUtility::getPublicPath('admin') . '#collage',
            $languageService->translate('strips:back_to_settings'),
            '<a class="qr-button qr-button--plain" href="' . PathUtility::getPublicPath('admin/templates') . '"><i class="fa fa-pen-ruler" aria-hidden="true"></i> ' . $t('create') . '</a>'
            . '<button type="button" class="qr-button" data-action="import"><i class="fa fa-upload" aria-hidden="true"></i> ' . $t('import') . '</button>'
        ) ?>
        <main class="strips-list">
            <?php include PathUtility::getAbsolutePath('admin/components/eventNotice.php'); ?>
            <div class="strips-note strips-note--warning" id="strips-draft" hidden>
                <i class="fa fa-triangle-exclamation"></i>
                <p></p>
                <button type="button" class="strips-button" data-action="continue-draft"><?= $t('draft_continue') ?></button>
                <button type="button" class="strips-button strips-button--plain" data-action="discard-draft"><?= $t('draft_discard') ?></button>
            </div>
            <div class="strips-note strips-note--menu">
                <i class="fa fa-circle-info"></i>
                <div>
                    <p id="strips-state" role="status"></p>
                    <p class="strips-hint"><?= $t('menu_rule') ?> <?= $t('reload_booth') ?></p>
                </div>
            </div>
            <details class="strips-help" id="strips-help">
                <summary><i class="fa fa-circle-question"></i> <?= $t('help_title') ?></summary>
                <ol>
                    <?php foreach (['download', 'change', 'upload'] as $step): ?>
                        <li><strong><?= $t('help_' . $step) ?></strong> <?= $t('help_' . $step . '_text') ?></li>
                    <?php endforeach; ?>
                </ol>
                <p><strong><?= $t('help_holes') ?></strong> <?= $t('help_holes_text') ?></p>
            </details>
            <section class="strips-folders" id="strips-folders" aria-labelledby="strips-folders-title" hidden>
                <header>
                    <h2 id="strips-folders-title"><?= $t('folders') ?></h2>
                    <button type="button" class="strips-button strips-button--plain" data-action="new-folder" data-focus="new-folder"><i class="fa fa-folder-plus" aria-hidden="true"></i> <?= $t('folder_new') ?></button>
                </header>
                <p id="strips-folders-text"></p>
                <button type="button" class="strips-button" data-action="start-folders"><i class="fa fa-wand-magic-sparkles" aria-hidden="true"></i> <span></span></button>
                <ol id="strips-folders-list"></ol>
                <p class="strips-folders__state" id="strips-folders-state"></p>
            </section>
            <div class="strips-cards" id="strips-cards"></div>
            <section class="strips-seasonal" id="strips-seasonal" hidden>
                <h2><?= $t('seasonal') ?></h2>
                <p><?= $t('seasonal_text') ?></p>
                <div id="strips-seasons"></div>
            </section>
            <section class="strips-drop" id="strips-drop">
                <i class="fa fa-images"></i>
                <h2 data-when="empty"><?= $t('empty_title') ?></h2>
                <h2 data-when="filled"><?= $t('drop_title') ?></h2>
                <p><?= $t('drop_text') ?></p>
                <ul>
                    <li><span class="strips-shape strips-shape--strip"></span><span><strong><?= $t('size_strip') ?></strong><br>600 × 1800 px</span></li>
                    <li><span class="strips-shape strips-shape--sheet"></span><span><strong><?= $t('size_sheet') ?></strong><br>1200 × 1800 px</span></li>
                </ul>
                <button type="button" class="strips-button" data-action="import"><i class="fa fa-upload"></i> <?= $t('import') ?></button>
                <a class="strips-button strips-button--plain" href="<?= PathUtility::getPublicPath('admin/templates') ?>"><i class="fa fa-pen-ruler" aria-hidden="true"></i> <?= $t('create') ?></a>
                <p class="strips-hint"><?= $t('drop_hint') ?> <span id="strips-limit"></span></p>
            </section>
        </main>
    </div>

    <!-- One design -->
    <div class="strips-page" data-page="editor" hidden>
        <header class="strips-bar">
            <?= getAdminLogo() ?>
            <button type="button" class="strips-button strips-button--plain" data-action="close"><i class="fa fa-arrow-left"></i> <?= $t('all_designs') ?></button>
            <label class="strips-name"><span><?= $t('name') ?></span><input type="text" id="strips-name" maxlength="40" autocomplete="off"></label>
            <span class="strips-saved" id="strips-saved" role="status"></span>
            <button type="button" class="strips-button strips-button--plain" data-action="toggle-preview" aria-pressed="false"><i class="fa fa-eye"></i> <?= $t('preview') ?></button>
            <button type="button" class="strips-button strips-button--plain" data-action="print"><i class="fa fa-print"></i> <?= $t('test_print') ?></button>
            <button type="button" class="strips-button" data-action="save"><i class="fa fa-check"></i> <?= $t('save') ?></button>
        </header>
        <main class="strips-editor">
            <section class="strips-work" aria-label="<?= $t('template') ?>">
                <div class="strips-tools" role="toolbar">
                    <div class="strips-group">
                        <button type="button" data-mode="box" aria-pressed="true"><i class="fa fa-up-down-left-right"></i> <?= $t('move_box') ?></button>
                        <button type="button" data-mode="photo" aria-pressed="false"><i class="fa fa-crop-simple"></i> <?= $t('move_photo') ?></button>
                    </div>
                    <div class="strips-group">
                        <button type="button" data-action="snap" aria-pressed="true" title="<?= $t('snap_help') ?>"><i class="fa fa-magnet"></i> <?= $t('snap') ?></button>
                        <button type="button" data-action="guides" aria-pressed="true" title="<?= $t('guides_help') ?>"><i class="fa fa-border-none"></i> <?= $t('guides') ?></button>
                        <button type="button" data-action="photos" aria-pressed="false" title="<?= $t('photos_help') ?>"><i class="fa fa-image"></i> <?= $t('photos') ?></button>
                    </div>
                    <div class="strips-group">
                        <button type="button" data-action="undo" title="<?= $t('undo') ?>" aria-label="<?= $t('undo') ?>"><i class="fa fa-rotate-left"></i></button>
                        <button type="button" data-action="redo" title="<?= $t('redo') ?>" aria-label="<?= $t('redo') ?>"><i class="fa fa-rotate-right"></i></button>
                        <button type="button" data-action="reset" title="<?= $t('reset') ?>: <?= $t('reset_help') ?>" aria-label="<?= $t('reset') ?>"><i class="fa fa-clock-rotate-left"></i></button>
                    </div>
                    <div class="strips-group">
                        <button type="button" data-action="smaller" title="<?= $t('smaller') ?>" aria-label="<?= $t('smaller') ?>"><i class="fa fa-magnifying-glass-minus"></i></button>
                        <button type="button" data-action="larger" title="<?= $t('larger') ?>" aria-label="<?= $t('larger') ?>"><i class="fa fa-magnifying-glass-plus"></i></button>
                    </div>
                </div>
                <div class="strips-stage" id="strips-stage">
                    <div class="strips-sheet" id="strips-sheet"></div>
                </div>
                <p class="strips-hint" id="strips-stage-hint"></p>
                <ul class="strips-legend" id="strips-legend" aria-label="<?= $t('guides') ?>">
                    <li data-legend="cut"><span class="strips-legend__cut"></span> <?= $t('legend_cut') ?></li>
                    <li data-legend="safe"><span class="strips-legend__safe"></span> <?= $t('legend_safe') ?></li>
                    <li data-legend="lost"><span class="strips-legend__lost"></span> <?= $t('legend_lost') ?></li>
                </ul>
            </section>

            <section class="strips-preview" id="strips-preview" aria-label="<?= $t('preview_title') ?>">
                <div class="strips-choice strips-preview__views" role="group" aria-label="<?= $t('preview') ?>">
                    <button type="button" data-preview="picture" aria-pressed="true"><?= $t('preview_title') ?></button>
                    <button type="button" data-preview="sheet" aria-pressed="false"><?= $t('preview_sheet') ?></button>
                </div>
                <div class="strips-preview__picture"><img alt="<?= $t('preview_title') ?>" hidden><p></p></div>
                <p class="strips-hint"><span id="strips-preview-state" role="status"></span> <button type="button" class="strips-link" data-action="refresh-preview"><?= $t('preview_refresh') ?></button></p>
            </section>

            <aside class="strips-panel">
                <section class="strips-found" id="strips-found" aria-labelledby="strips-found-title" aria-live="polite" hidden>
                    <h2><i class="strips-found__icon fa" aria-hidden="true"></i> <span id="strips-found-title"></span></h2>
                    <div id="strips-found-text"></div>
                    <p class="strips-found__warning" id="strips-found-lost" hidden><i class="fa fa-triangle-exclamation" aria-hidden="true"></i> <span></span></p>
                    <p id="strips-found-line" hidden></p>
                    <div class="strips-found__buttons">
                        <button type="button" class="strips-button" data-action="cut-frames"><i class="fa fa-scissors" aria-hidden="true"></i> <?= $t('frames_clear') ?></button>
                        <button type="button" class="strips-button" data-action="save"><i class="fa fa-check" aria-hidden="true"></i> <?= $t('save') ?></button>
                        <button type="button" class="strips-button strips-button--plain" data-action="hide-found"></button>
                    </div>
                </section>
                <div class="strips-tabs" role="tablist">
                    <button type="button" role="tab" id="strips-tab-photos" aria-controls="strips-photos" data-tab="photos"><?= $t('tab_photos') ?></button>
                    <button type="button" role="tab" id="strips-tab-date" aria-controls="strips-date" data-tab="date"><?= $t('tab_date') ?></button>
                    <button type="button" role="tab" id="strips-tab-template" aria-controls="strips-template" data-tab="template"><?= $t('tab_template') ?></button>
                    <button type="button" role="tab" id="strips-tab-guests" aria-controls="strips-guests" data-tab="guests"><?= $t('tab_guests') ?></button>
                </div>

                <div class="strips-tabpage" role="tabpanel" id="strips-photos" aria-labelledby="strips-tab-photos">
                    <div class="strips-start" id="strips-start">
                        <h2><?= $t('start_title') ?></h2>
                        <p><?= $t('start_text') ?></p>
                        <div class="strips-numbers">
                            <?php foreach (range(1, 6) as $number): ?>
                                <button type="button" data-even="<?= $number ?>"><?= $number ?></button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <p class="strips-count" id="strips-count"></p>
                    <div class="strips-buttons">
                        <button type="button" data-action="add"><i class="fa fa-plus"></i> <?= $t('add_box') ?></button>
                        <button type="button" data-action="suggest"><i class="fa fa-wand-magic-sparkles"></i> <?= $t('suggest') ?></button>
                    </div>
                    <label class="strips-switch" id="strips-links-row">
                        <input type="checkbox" role="switch" id="strips-links">
                        <span><strong><?= $t('links') ?></strong><small id="strips-links-text"></small></span>
                    </label>
                    <p class="strips-hint" id="strips-no-box"><?= $t('no_box') ?></p>
                    <div id="strips-box">
                        <h2 id="strips-box-title"></h2>
                        <div class="strips-link-row" id="strips-link-row">
                            <button type="button" data-action="link" aria-pressed="false" aria-describedby="strips-link-text"><i class="fa fa-link" aria-hidden="true"></i> <span></span></button>
                            <small id="strips-link-text"></small>
                        </div>
                        <div class="strips-row">
                            <span><?= $t('photo_number') ?></span>
                            <div class="strips-numbers" id="strips-numbers"></div>
                        </div>
                        <div class="strips-fields">
                            <?php foreach (['x' => 'x', 'y' => 'y', 'w' => 'w', 'h' => 'h'] as $field => $label): ?>
                                <label><span><?= $t('field_' . $label) ?></span><input type="number" inputmode="numeric" step="1" data-box="<?= $field ?>"></label>
                            <?php endforeach; ?>
                        </div>
                        <p class="strips-near" id="strips-near" hidden><i class="fa fa-circle-info" aria-hidden="true"></i> <span></span></p>
                        <div class="strips-buttons">
                            <button type="button" data-action="duplicate"><i class="fa fa-clone"></i> <?= $t('duplicate_box') ?></button>
                            <button type="button" data-action="remove"><i class="fa fa-trash"></i> <?= $t('remove_box') ?></button>
                        </div>
                        <h2><?= $t('photo_settings') ?></h2>
                        <p class="strips-hint" id="strips-photo-hint"><?= $t('photo_settings_text') ?></p>
                        <div class="strips-row">
                            <span><?= $t('fit') ?></span>
                            <div class="strips-choice">
                                <button type="button" data-photo-value="fit:cover"><?= $t('fit_cover') ?></button>
                                <button type="button" data-photo-value="fit:contain"><?= $t('fit_contain') ?></button>
                            </div>
                        </div>
                        <?= $slider('zoom', 'zoom', 1, 4, 0.05, '%') ?>
                        <?= $slider('panX', 'pan_x', -100, 100, 1) ?>
                        <?= $slider('panY', 'pan_y', -100, 100, 1) ?>
                        <?= $slider('rotation', 'rotation', -180, 180, 1, '°') ?>
                        <div class="strips-row">
                            <span><?= $t('flip') ?></span>
                            <div class="strips-choice">
                                <button type="button" data-flip="horizontal"><i class="fa fa-left-right"></i> <?= $t('flip_horizontal') ?></button>
                                <button type="button" data-flip="vertical"><i class="fa fa-up-down"></i> <?= $t('flip_vertical') ?></button>
                            </div>
                        </div>
                        <div class="strips-row">
                            <label for="strips-filter"><?= $t('filter') ?></label>
                            <select id="strips-filter">
                                <option value=""><?= $t('filter_guest') ?></option>
                                <option value="plain"><?= $t('filter_plain') ?></option>
                                <?php foreach (ImageFilterEnum::cases() as $filter): ?>
                                    <?php if ($filter !== ImageFilterEnum::PLAIN): ?>
                                        <option value="<?= $filter->value ?>"><?= htmlspecialchars($filter->label()) ?></option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="strips-buttons">
                            <button type="button" data-action="reset-photo"><?= $t('reset_photo') ?></button>
                            <button type="button" data-action="use-for-all"><?= $t('use_for_all') ?></button>
                        </div>
                    </div>
                    <div id="strips-look">
                        <h2><?= $t('boxes') ?></h2>
                        <div class="strips-colors" id="strips-look-colors" role="group" aria-label="<?= $t('boxes_color') ?>"></div>
                        <div class="strips-row">
                            <label for="strips-look-color"><?= $t('date_color_own') ?></label>
                            <div class="strips-color">
                                <input type="color" id="strips-look-color">
                            </div>
                        </div>
                        <p class="strips-hint"><?= $t('boxes_text') ?></p>
                    </div>
                </div>

                <div class="strips-tabpage" role="tabpanel" id="strips-date" aria-labelledby="strips-tab-date" hidden>
                    <label class="strips-switch" id="strips-date-twin-row">
                        <input type="checkbox" role="switch" id="strips-date-twin">
                        <span><strong><?= $t('date_twin') ?></strong></span>
                    </label>
                    <div class="strips-choice" id="strips-date-sides" role="group" aria-label="<?= $t('date_side') ?>">
                        <button type="button" data-date-half="0"><?= $t('side_left') ?></button>
                        <button type="button" data-date-half="1"><?= $t('side_right') ?></button>
                    </div>
                    <label class="strips-switch">
                        <input type="checkbox" role="switch" id="strips-date-on">
                        <span><strong><?= $t('date_on') ?></strong><small><?= $t('date_text') ?></small></span>
                    </label>
                    <div id="strips-date-box">
                        <h2><?= $t('date_format') ?></h2>
                        <div class="strips-formats" id="strips-date-formats" role="group" aria-label="<?= $t('date_format') ?>"></div>
                        <h2><?= $t('date_look') ?></h2>
                        <div class="strips-row">
                            <span><?= $t('date_font') ?></span>
                            <div class="strips-choice" role="group" aria-label="<?= $t('date_font') ?>">
                                <button type="button" class="strips-font--dosis" data-date-value="font:dosis"><?= $t('date_font_dosis') ?></button>
                                <button type="button" class="strips-font--script" data-date-value="font:script"><?= $t('date_font_script') ?></button>
                            </div>
                        </div>
                        <div class="strips-row">
                            <span><?= $t('date_align') ?></span>
                            <div class="strips-choice" role="group" aria-label="<?= $t('date_align') ?>">
                                <?php foreach (['left', 'center', 'right'] as $align): ?>
                                    <button type="button" data-date-value="align:<?= $align ?>" title="<?= $t('align_' . $align) ?>" aria-label="<?= $t('align_' . $align) ?>"><i class="fa fa-align-<?= $align ?>"></i></button>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="strips-row">
                            <span><?= $t('date_color') ?></span>
                            <div class="strips-colors" id="strips-date-colors" role="group" aria-label="<?= $t('date_color') ?>"></div>
                        </div>
                        <div class="strips-row">
                            <label for="strips-date-color"><?= $t('date_color_own') ?></label>
                            <div class="strips-color">
                                <input type="color" id="strips-date-color">
                                <button type="button" class="strips-button strips-button--plain" data-action="pick-color" hidden><i class="fa fa-eye-dropper"></i> <?= $t('date_pick') ?></button>
                            </div>
                        </div>
                        <h2><?= $t('date_place') ?></h2>
                        <p class="strips-hint"><?= $t('date_place_text') ?></p>
                        <div class="strips-fields">
                            <?php foreach (['x', 'y', 'w', 'h'] as $field): ?>
                                <label><span><?= $t('field_' . $field) ?></span><input type="number" inputmode="numeric" step="1" data-date-box="<?= $field ?>"></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <div class="strips-tabpage" role="tabpanel" id="strips-template" aria-labelledby="strips-tab-template" hidden>
                    <h2><?= $t('layer') ?></h2>
                    <?php foreach (['overlay', 'underlay'] as $layer): ?>
                        <label class="strips-option">
                            <input type="radio" name="strips-layer" value="<?= $layer ?>">
                            <span class="strips-layer strips-layer--<?= $layer ?>"></span>
                            <span><strong><?= $t('layer_' . $layer) ?></strong><small><?= $t('layer_' . $layer . '_text') ?></small><em hidden><?= $t('suggested') ?></em></span>
                        </label>
                    <?php endforeach; ?>
                    <p class="strips-hint" id="strips-layer-hint" hidden><?= $t('layer_needs_png') ?></p>
                    <h2><?= $t('cut') ?></h2>
                    <p><?= $t('cut_text') ?></p>
                    <div class="strips-buttons" id="strips-cut-frames" hidden>
                        <button type="button" data-action="cut-frames"><i class="fa fa-wand-magic-sparkles"></i> <?= $t('frames_clear') ?></button>
                    </div>
                    <div id="strips-cut">
                        <div class="strips-choice">
                            <button type="button" data-cut="box" aria-pressed="true"><?= $t('cut_box') ?></button>
                            <button type="button" data-cut="color" aria-pressed="false"><?= $t('cut_color') ?></button>
                        </div>
                        <p class="strips-hint" id="strips-cut-help"></p>
                        <div class="strips-slider" data-cut-for="box">
                            <label for="strips-radius"><?= $t('cut_radius') ?></label>
                            <input type="range" id="strips-radius" min="0" max="250" step="5" value="0">
                            <output for="strips-radius" data-unit=" px">0 px</output>
                        </div>
                        <div class="strips-slider" data-cut-for="color" hidden>
                            <label for="strips-tolerance"><?= $t('cut_tolerance') ?></label>
                            <input type="range" id="strips-tolerance" min="0" max="60" step="1" value="12">
                            <output for="strips-tolerance" data-unit=" %">12 %</output>
                        </div>
                        <div class="strips-buttons">
                            <button type="button" data-action="cut"><i class="fa fa-scissors"></i> <?= $t('cut_show') ?></button>
                            <button type="button" data-action="cut-undo"><?= $t('cut_original') ?></button>
                        </div>
                        <div class="strips-note strips-note--warning" id="strips-cut-result" hidden>
                            <p><?= $t('cut_result') ?></p>
                            <button type="button" class="strips-button" data-action="cut-use"><?= $t('cut_use') ?></button>
                            <button type="button" class="strips-button strips-button--plain" data-action="cut-cancel"><?= $t('cut_cancel') ?></button>
                        </div>
                    </div>
                    <h2><?= $t('picture') ?></h2>
                    <div class="strips-buttons">
                        <button type="button" data-action="replace"><i class="fa fa-upload"></i> <?= $t('replace') ?></button>
                    </div>
                    <details class="strips-advanced" id="strips-advanced">
                        <summary><?= $t('advanced') ?></summary>
                        <h3><?= $t('print_correction') ?></h3>
                        <p><?= $t('print_correction_text') ?></p>
                        <p><span id="strips-printer"></span> <a href="<?= PathUtility::getPublicPath('admin/print') ?>"><?= $t('print_alignment_open') ?></a></p>
                        <div class="strips-advanced__fields">
                            <label><span><?= $t('print_x') ?></span><input type="number" inputmode="text" step="1" min="-<?= PrintSheetUtility::MAX_OFFSET ?>" max="<?= PrintSheetUtility::MAX_OFFSET ?>" data-advanced="offsetX"><small></small></label>
                            <label><span><?= $t('print_y') ?></span><input type="number" inputmode="text" step="1" min="-<?= PrintSheetUtility::MAX_OFFSET ?>" max="<?= PrintSheetUtility::MAX_OFFSET ?>" data-advanced="offsetY"><small></small></label>
                            <label><span><?= $t('print_scale') ?></span><input type="number" inputmode="decimal" step="0.1" min="<?= PrintSheetUtility::MIN_SCALE ?>" max="<?= PrintSheetUtility::MAX_SCALE ?>" data-advanced="bleedScale"><small><?= $t('print_scale_text') ?></small></label>
                        </div>
                        <div class="strips-buttons">
                            <button type="button" data-action="show-sheet"><i class="fa fa-eye"></i> <?= $t('print_show') ?></button>
                            <button type="button" data-action="reset-print"><?= $t('print_reset') ?></button>
                        </div>
                        <h3><?= $t('safe_zone') ?></h3>
                        <p><?= $t('safe_zone_text') ?></p>
                        <div class="strips-advanced__fields">
                            <label><span><?= $t('safe_zone_size') ?></span><input type="number" inputmode="numeric" step="1" min="0" max="<?= StripDesignService::MAX_SAFE_ZONE ?>" data-advanced="safeZone"><small></small></label>
                        </div>
                    </details>
                </div>

                <div class="strips-tabpage" role="tabpanel" id="strips-guests" aria-labelledby="strips-tab-guests" hidden>
                    <label class="strips-switch">
                        <input type="checkbox" role="switch" id="strips-enabled">
                        <span><strong><?= $t('enabled') ?></strong><small><?= $t('enabled_text') ?></small></span>
                    </label>
                    <h2><?= $t('group') ?></h2>
                    <p><?= $t('group_text') ?></p>
                    <div class="strips-row">
                        <label for="strips-group"><?= $t('group_label') ?></label>
                        <select id="strips-group"></select>
                    </div>
                    <div class="strips-row" id="strips-group-new-row" hidden>
                        <label for="strips-group-new"><?= $t('group_name') ?></label>
                        <input type="text" id="strips-group-new" maxlength="40" autocomplete="off">
                    </div>
                    <p id="strips-group-members"></p>
                    <div class="strips-note strips-note--warning" id="strips-group-conflict" hidden><i class="fa fa-triangle-exclamation"></i><p></p></div>
                    <h2><?= $t('after_save') ?></h2>
                    <p><?= $t('after_save_text') ?></p>
                </div>
            </aside>
        </main>
    </div>

    <input type="file" id="strips-file" accept="image/png,image/jpeg,.png,.jpg,.jpeg,.zip" hidden>
    <div class="strips-dropping" id="strips-dropping" hidden><p><i class="fa fa-upload"></i> <?= $t('drop_now') ?></p></div>
    <dialog class="strips-dialog" id="strips-dialog" aria-labelledby="strips-dialog-title"></dialog>
</div>

<?php
        include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
$assetService = AssetService::getInstance();
echo '<script src="' . $assetService->getUrl('resources/js/admin/stripsMath.js') . '"></script>';
echo '<script src="' . $assetService->getUrl('resources/js/admin/photoBoxes.js') . '"></script>';
echo '<script src="' . $assetService->getUrl('resources/js/admin/strips.js') . '"></script>';
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
