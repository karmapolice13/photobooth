<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once __DIR__ . '/../admin_boot.php';

use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\PrintAlignmentUtility;
use Photobooth\Utility\PrintSheetUtility;

$languageService = LanguageService::getInstance();
$t = static fn (string $key): string => htmlspecialchars($languageService->translate('print_alignment:' . $key), ENT_QUOTES);

$settings = [
    'loginUrl' => PathUtility::getPublicPath('login'),
    'texts' => array_filter($languageService->all(), static fn (string $key): bool => str_starts_with($key, 'print_alignment:'), ARRAY_FILTER_USE_KEY),
];

// Buttons, cards, and questions look like those of the QR Download page.
$adminStyles = ['resources/css/admin-download.css', 'resources/css/admin-print.css'];
$pageTitle = $languageService->translate('print_alignment:title') . ' - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
?>

<div class="qr-setup alignment" id="alignment" data-settings="<?= htmlspecialchars(json_encode($settings, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES) ?>">
    <?= getAdminBar($languageService->translate('print_alignment:title'), PathUtility::getPublicPath('admin') . '#print', $languageService->translate('print_alignment:back_to_settings')) ?>

    <main class="qr-setup__main">
        <section class="qr-card qr-status" id="alignment-status" data-state="loading" aria-labelledby="alignment-status-title">
            <div class="qr-status__head">
                <span class="qr-status__icon"><i class="fa fa-circle-notch" aria-hidden="true"></i></span>
                <div role="status">
                    <h2 id="alignment-status-title"><?= $t('state_loading') ?></h2>
                    <p id="alignment-status-text"></p>
                </div>
                <button type="button" class="qr-button qr-button--plain" id="alignment-reset" hidden><i class="fa fa-rotate-left" aria-hidden="true"></i> <?= $t('reset') ?></button>
            </div>
            <p class="alignment__good"><strong><?= $t('good') ?></strong> <?= $t('good_text') ?></p>
        </section>

        <div class="alignment__columns">
            <div class="alignment__steps">
                <section class="qr-card" aria-labelledby="alignment-print-title">
                    <h2 id="alignment-print-title"><span class="alignment__number">1</span> <?= $t('step_print') ?></h2>
                    <p><?= $t('step_print_text') ?></p>
<?php if ($config['print']['method'] !== 'browser'): ?>
                    <p class="qr-note"><?= $t('other_method') ?></p>
<?php endif; ?>
                    <button type="button" class="qr-button" id="alignment-print"><i class="fa fa-print" aria-hidden="true"></i> <?= $t('print') ?></button>
                </section>

                <section class="qr-card" aria-labelledby="alignment-read-title">
                    <h2 id="alignment-read-title"><span class="alignment__number">2</span> <?= $t('step_read') ?></h2>
                    <fieldset class="alignment__choice">
                        <legend><?= $t('border_question') ?></legend>
                        <label><input type="radio" name="alignment-border" value="0" checked> <span><strong><?= $t('border_no') ?></strong> <?= $t('border_no_text') ?></span></label>
                        <label><input type="radio" name="alignment-border" value="1"> <span><strong><?= $t('border_yes') ?></strong> <?= $t('border_yes_text') ?></span></label>
                    </fieldset>
                    <div class="qr-card qr-card--warning" id="alignment-driver" role="status" hidden>
                        <h3><i class="fa fa-triangle-exclamation" aria-hidden="true"></i> <?= $t('driver_title') ?></h3>
                        <p><?= $t('driver_text') ?></p>
                        <ol>
<?php foreach (['driver_open', 'driver_paper', 'driver_scale', 'driver_again'] as $key): ?>
                            <li><?= $t($key) ?></li>
<?php endforeach; ?>
                        </ol>
                    </div>
                    <form id="alignment-form" novalidate>
                        <p><?= $t('step_read_text') ?></p>
                        <div class="alignment__edges">
<?php foreach (PrintAlignmentUtility::EDGES as $edge): ?>
                            <div class="qr-field alignment__edge alignment__edge--<?= $edge ?>">
                                <label for="alignment-<?= $edge ?>"><?= $t('edge_' . $edge) ?></label>
                                <input type="number" id="alignment-<?= $edge ?>" data-edge="<?= $edge ?>" inputmode="decimal" min="0" max="<?= PrintAlignmentUtility::MAX_READING ?>" step="<?= PrintAlignmentUtility::STEP ?>" placeholder="0" autocomplete="off" aria-describedby="alignment-form-error">
                            </div>
<?php endforeach; ?>
                            <div class="qr-field alignment__edge alignment__edge--cut">
                                <label for="alignment-cut"><?= $t('cut') ?></label>
                                <select id="alignment-cut">
                                    <option value=""><?= $t('cut_none') ?></option>
                                    <option value="0"><?= $t('cut_middle') ?></option>
<?php foreach ([-1 => 'cut_left', 1 => 'cut_right'] as $side => $key): ?>
<?php for ($distance = PrintAlignmentUtility::STEP; $distance <= PrintAlignmentUtility::MAX_CUT_READING; $distance += PrintAlignmentUtility::STEP): ?>
                                    <option value="<?= $side * $distance ?>"><?= htmlspecialchars(sprintf($languageService->translate('print_alignment:' . $key), $distance), ENT_QUOTES) ?></option>
<?php endfor; ?>
<?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <p class="qr-field__error" id="alignment-form-error" role="alert" hidden></p>
                        <button type="submit" class="qr-button"><i class="fa fa-calculator" aria-hidden="true"></i> <?= $t('measure') ?></button>
                    </form>
                </section>
            </div>

            <section class="qr-card" id="alignment-result" aria-labelledby="alignment-result-title">
                <h2 id="alignment-result-title"><span class="alignment__number">3</span> <?= $t('step_save') ?></h2>
                <p id="alignment-result-text" role="status"></p>
                <div class="alignment__pictures">
<?php foreach (['before', 'after'] as $picture): ?>
                    <figure>
                        <div class="alignment__sheet" id="alignment-<?= $picture ?>">
                            <img alt="">
<?php foreach (PrintAlignmentUtility::EDGES as $edge): ?>
                            <span class="alignment__lost alignment__lost--<?= $edge ?>" data-lost="<?= $edge ?>"></span>
<?php endforeach; ?>
                            <span class="alignment__cut"></span>
                        </div>
                        <figcaption><?= $t($picture) ?></figcaption>
                    </figure>
<?php endforeach; ?>
                </div>
                <p class="alignment__legend" id="alignment-legend" hidden><span></span> <?= $t('legend') ?></p>
                <div class="alignment__values">
                    <div class="qr-field">
                        <label for="alignment-offsetX"><?= $t('offset_x') ?></label>
                        <input type="number" id="alignment-offsetX" data-value="offsetX" step="1" min="-<?= PrintSheetUtility::MAX_OFFSET ?>" max="<?= PrintSheetUtility::MAX_OFFSET ?>" autocomplete="off" aria-describedby="alignment-offsetX-text">
                        <p id="alignment-offsetX-text"></p>
                    </div>
                    <div class="qr-field">
                        <label for="alignment-offsetY"><?= $t('offset_y') ?></label>
                        <input type="number" id="alignment-offsetY" data-value="offsetY" step="1" min="-<?= PrintSheetUtility::MAX_OFFSET ?>" max="<?= PrintSheetUtility::MAX_OFFSET ?>" autocomplete="off" aria-describedby="alignment-offsetY-text">
                        <p id="alignment-offsetY-text"></p>
                    </div>
                    <div class="qr-field">
                        <label for="alignment-bleedScale"><?= $t('scale') ?></label>
                        <input type="number" id="alignment-bleedScale" data-value="bleedScale" inputmode="decimal" step="0.1" min="<?= PrintSheetUtility::MIN_SCALE ?>" max="<?= PrintSheetUtility::MAX_SCALE ?>" autocomplete="off" aria-describedby="alignment-bleedScale-text">
                        <p id="alignment-bleedScale-text"><?= $t('scale_text') ?></p>
                    </div>
                </div>
                <p class="qr-field__error" id="alignment-values-error" role="alert" hidden></p>
                <div class="alignment__option">
                    <button type="button" class="qr-switch" id="alignment-edgeFill" role="switch" aria-checked="true" aria-describedby="alignment-edgeFill-text">
                        <span class="qr-switch__track" aria-hidden="true"></span>
                        <span class="qr-switch__label"><?= $t('edge_fill') ?></span>
                    </button>
                    <p id="alignment-edgeFill-text"><?= $t('edge_fill_text') ?></p>
                </div>
                <div class="qr-field alignment__option">
                    <label for="alignment-pageSize"><?= $t('page_size') ?></label>
                    <select id="alignment-pageSize" aria-describedby="alignment-pageSize-text">
                        <option value="paper"><?= $t('page_size_paper') ?></option>
                        <option value="4x6"><?= $t('page_size_4x6') ?></option>
                    </select>
                    <p id="alignment-pageSize-text"><?= $t('page_size_text') ?></p>
                </div>
                <div class="alignment__buttons">
                    <button type="button" class="qr-button" id="alignment-save" disabled><i class="fa fa-check" aria-hidden="true"></i> <?= $t('save') ?></button>
                    <button type="button" class="qr-button qr-button--plain" id="alignment-discard" disabled><?= $t('discard') ?></button>
                    <button type="button" class="qr-button qr-button--plain" id="alignment-check"><i class="fa fa-print" aria-hidden="true"></i> <?= $t('check') ?></button>
                </div>
                <p class="alignment__note"><?= $t('scope') ?></p>
            </section>
        </div>
    </main>
    <dialog class="qr-dialog" id="alignment-dialog" aria-labelledby="alignment-dialog-title"></dialog>
</div>

<?php
include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
echo '<script src="' . AssetService::getInstance()->getUrl('resources/js/admin/printAlignment.js') . '"></script>';
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
