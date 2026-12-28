<?php

use Photobooth\Service\LanguageService;
use Photobooth\Service\PrintManagerService;
use Photobooth\Utility\ComponentUtility;

$languageService = LanguageService::getInstance();
$printManager = PrintManagerService::getInstance();

$aiEnablePicture = !array_key_exists('enable_picture', $config['ai'] ?? []) || !empty($config['ai']['enable_picture']);
$aiEnableCollage = !empty($config['ai']['enable_collage']);
$aiUiVisible = !empty($config['ai']['enabled']) && ($aiEnablePicture || $aiEnableCollage);
$aiActiveThemes = array_values(array_filter(
    is_array($config['ai']['active_themes'] ?? null) ? $config['ai']['active_themes'] : [],
    static fn (mixed $v): bool => is_string($v) && trim($v) !== ''
));
$aiShowAutoNotice = $aiUiVisible && !empty($config['ai']['auto_apply']) && count($aiActiveThemes) === 1;
echo $aiShowAutoNotice ? '<div class="buttonbar buttonbar--ai-auto">' : '<div class="buttonbar">';
if ($config['button']['force_buzzer']) {
    echo '<div class="buzzer-message">' . $config['button']['buzzer_message'] . '</div>';
} else {
    // Command => section, label, and icon
    $captureButtons = array_filter([
        'takePic' => ['picture', 'takePhoto', 'take_picture'],
        'takeCustom' => ['custom', $config['custom']['btn_text'], 'take_custom'],
        'takeCollage' => ['collage', 'takeCollage', 'take_collage'],
        'takeVideo' => ['video', 'takeVideo', 'take_video'],
    ], static fn (array $button): bool => (bool) $config[$button[0]]['enabled']);

    if (count($captureButtons) === 1) {
        // With one choice, guests only need to know where to tap. The text of the custom button is kept.
        [$section, $label] = reset($captureButtons);
        echo ComponentUtility::renderButton(
            $section === 'custom' ? $label : 'tap_to_start',
            $config['icons'][$section === 'custom' ? 'take_custom' : 'take_picture'],
            (string) key($captureButtons),
            true,
            ['class' => 'button--primary button--start']
        );
        echo '<div class="buttonbar__break"></div>';
    } else {
        foreach ($captureButtons as $command => [, $label, $icon]) {
            echo ComponentUtility::renderButton($label, $config['icons'][$icon], $command);
        }
    }
}
if ($config['button']['reload']) {
    echo ComponentUtility::renderButton('reload', $config['icons']['refresh'], 'reload');
}
if ($config['gallery']['enabled']) {
    echo ComponentUtility::renderButton('gallery', $config['icons']['gallery'], 'gallery-button');
}
if ($config['button']['show_cups']) {
    echo ComponentUtility::renderButton('cups', $config['icons']['cups'], 'cups-button');
}
if ($config['button']['show_printUnlock']) {
    echo ComponentUtility::renderButton('reset_lock', $config['icons']['print'], 'print-unlock-button', true, $printManager->isPrintLocked() ? [] : ['class' => 'hidden']);
}
if ($aiShowAutoNotice) {
    $aiAutoNotice = trim((string) ($config['ai']['auto_apply_notice'] ?? ''));
    if ($aiAutoNotice === '') {
        $aiAutoNotice = $languageService->translate('ai:start_auto_apply_notice');
    }
    echo '<div class="buzzer-message ai-auto-notice">' . htmlspecialchars($aiAutoNotice, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>';
}
echo '</div>';
