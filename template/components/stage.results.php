<?php

declare(strict_types=1);

use Photobooth\Service\CashService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\StripDesignService;
use Photobooth\Utility\ComponentUtility;
use Photobooth\Utility\QrLinkUtility;
use Photobooth\Utility\ThemeUtility;

echo '<div class="stage stage--result rotarygroup" data-stage="result">';
echo '<div class="stage-inner stage-result">';
echo '<div class="stage-result__picture"><div class="stage-result__image"></div>';

$languageService = LanguageService::getInstance();
$isStrip = $config['collage']['enabled'] && ThemeUtility::isStripLayout($config, StripDesignService::getInstance()->getDesigns() !== []);
$hasOneMode = count(array_filter(['picture', 'custom', 'collage', 'video'], static fn (string $mode): bool => (bool) $config[$mode]['enabled'])) === 1;
$esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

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
if (CashService::isOn($config)) {
    // cash.js writes how many prints are paid, and what the next one costs.
    $printHelp .= '<p class="cash-more" role="status" hidden></p>';
} elseif ($config['print']['session_limit'] > 0) {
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
if ($config['ui']['result_buttons']) {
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
