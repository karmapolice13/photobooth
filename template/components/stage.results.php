<?php

declare(strict_types=1);

use Photobooth\Service\LanguageService;
use Photobooth\Service\StripDesignService;
use Photobooth\Utility\ComponentUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\QrLinkUtility;
use Photobooth\Utility\ThemeUtility;

echo '<div class="stage stage--result rotarygroup" data-stage="result">';
echo '<div class="stage-inner stage-result">';
echo '<div class="stage-result__picture"><div class="stage-result__image"></div>';

$aiEnablePicture = !array_key_exists('enable_picture', $config['ai'] ?? []) || !empty($config['ai']['enable_picture']);
$aiEnableCollage = !empty($config['ai']['enable_collage']);
$aiUiVisible = !empty($config['ai']['enabled']) && ($aiEnablePicture || $aiEnableCollage);
$languageService = LanguageService::getInstance();
$isStrip = $config['collage']['enabled'] && ThemeUtility::isStripLayout($config, StripDesignService::getInstance()->getDesigns() !== []);
$hasOneMode = count(array_filter(['picture', 'custom', 'collage', 'video'], static fn (string $mode): bool => (bool) $config[$mode]['enabled'])) === 1;
$esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

if ($aiUiVisible) {
    $aiActiveThemes = array_values(array_filter(
        is_array($config['ai']['active_themes'] ?? null) ? $config['ai']['active_themes'] : [],
        static fn (mixed $v): bool => is_string($v) && trim($v) !== ''
    ));
    $aiAutoApply = !empty($config['ai']['auto_apply']) && count($aiActiveThemes) === 1;
    $dataAttrs = [
        'data-enable-picture' => $aiEnablePicture ? '1' : '0',
        'data-enable-collage' => $aiEnableCollage ? '1' : '0',
        'data-auto-apply' => $aiAutoApply ? '1' : '0',
        'data-auto-theme-id' => $aiAutoApply ? trim($aiActiveThemes[0]) : '',
        'data-previews-url' => PathUtility::getPublicPath('private/ai/previews'),
        'data-label-loading' => $languageService->translate('ai:status_loading'),
        'data-label-queued' => $languageService->translate('ai:status_queued'),
        'data-label-running' => $languageService->translate('ai:status_running'),
        'data-label-fallback' => $languageService->translate('ai:status_fallback'),
        'data-label-canceled' => $languageService->translate('ai:status_canceled'),
        'data-label-error' => $languageService->translate('ai:status_error'),
        'data-label-limit' => $languageService->translate('ai:status_limit_reached'),
        'data-label-timeout' => $languageService->translate('ai:status_timeout'),
        'data-label-empty' => $languageService->translate('ai:themes_empty'),
        'data-label-original' => $languageService->translate('ai:keep_original'),
        'data-label-cancel' => $languageService->translate('cancel'),
        'data-timeout-seconds' => (string) max(1, (int) ($config['ai']['timeout_seconds'] ?? 40)),
    ];

    $attrString = '';
    foreach ($dataAttrs as $key => $value) {
        $attrString .= ' ' . $key . '="' . $esc($value) . '"';
    }

    echo '<div class="ai-theme-bar" data-ai-theme-bar' . $attrString . '>';
    echo '<div class="ai-theme-status is-hidden" data-ai-status aria-live="polite"></div>';
    echo '</div>';
}

echo '</div>';

$secondary = static fn (string $label, string $icon, string $command): string
    => ComponentUtility::renderButton($label, $icon, $command, true, ['class' => 'button--secondary']);

// With one mode, "Retake" says enough. The finished picture is kept.
$again = static fn (string $label, string $icon, string $command): string
    => $secondary($hasOneMode ? 'retake' : $label, $config['icons'][$hasOneMode ? 'refresh' : $icon], $command);

$printButton = $config['print']['from_result']
    ? ComponentUtility::renderButton('print', $config['icons']['print'], 'printbtn', true, ['class' => 'button--primary'])
    : '';
// The booth cannot notice an empty paper tray.
$printHelp = $config['print']['from_result'] || $config['print']['auto']
    ? '<p class="print-help">' . $esc($languageService->translate($isStrip && $hasOneMode ? 'print_help_strip' : 'print_help')) . '</p>'
    : '';
if ($config['print']['session_limit'] > 0) {
    $printHelp .= '<p class="print-limit" role="status" hidden>' . $esc($languageService->translate('print_session_limit')) . '</p>';
}

$more = '';
if ($config['ui']['result_buttons']) {
    // Phones cannot open links to localhost. The admin panel tells the operator what to change.
    if ($config['qr']['enabled'] && !QrLinkUtility::isLocalOnly(QrLinkUtility::forPhoto($config, 'photo.jpg'))) {
        $more .= $secondary('qr', $config['icons']['qr'], 'qrbtn');
    }
}
if ($config['filters']['enabled']) {
    $more .= $secondary('selectFilter', $config['icons']['filter'], 'imageFilter');
}
if ($aiUiVisible) {
    $more .= ComponentUtility::renderButton('ai:open_picker', $config['icons']['ai'], 'ai-theme-open-btn', true, [
        'class' => 'button--secondary is-hidden',
        'data-ai-open-picker' => 'true',
        'aria-controls' => 'aiThemeModal',
        'aria-expanded' => 'false',
    ]);
    $more .= ComponentUtility::renderButton('ai:keep_original', $config['icons']['close'], 'ai-theme-keep-btn', true, [
        'class' => 'button--secondary is-hidden',
        'data-ai-keep-original' => 'true',
    ]);
}
if ($config['ui']['result_buttons']) {
    if ($config['mail']['enabled']) {
        $more .= $secondary('mail', $config['icons']['mail'], 'mailbtn');
    }
    if ($config['gallery']['enabled']) {
        $more .= $secondary('gallery', $config['icons']['gallery'], 'gallerybtn');
    }
    if (!$config['button']['force_buzzer']) {
        if ($config['picture']['enabled']) {
            $more .= $again('newPhoto', 'take_picture', 'newpic');
        }
        if ($config['custom']['enabled']) {
            $more .= $again('newCustom', 'take_custom', 'newcustom');
        }
        if ($config['collage']['enabled']) {
            $more .= $again('newCollage', 'take_collage', 'newcollage');
        }
        if ($config['video']['enabled']) {
            $more .= $again('newVideo', 'take_video', 'newvideo');
        }
    }
}

// Areas without buttons are left out, so they take no space.
$panel = '';
foreach ([
    'top' => $config['button']['homescreen'] ? $secondary('done', 'fa fa-check', 'homebtn') : '',
    'main' => $printButton . $printHelp . ($more === '' ? '' : '<div class="stage-result__more">' . $more . '</div>'),
    'end' => $config['picture']['allow_delete'] ? $secondary('delete', $config['icons']['delete'], 'deletebtn') : '',
] as $area => $content) {
    $panel .= $content === '' ? '' : '<div class="stage-result__' . $area . '">' . $content . '</div>';
}
echo $panel === '' ? '' : '<div class="stage-result__panel">' . $panel . '</div>';

echo '</div>';
echo '</div>';
