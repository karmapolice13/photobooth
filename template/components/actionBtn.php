<?php

use Photobooth\Service\LanguageService;
use Photobooth\Service\PrintManagerService;
use Photobooth\Utility\ComponentUtility;
use Photobooth\Utility\StartPageUtility;

$languageService = LanguageService::getInstance();
$printManager = PrintManagerService::getInstance();

echo '<div class="buttonbar">';
if ($config['button']['force_buzzer']) {
    echo '<div class="buzzer-message">' . $config['button']['buzzer_message'] . '</div>';
} else {
    $startButtons = StartPageUtility::getStartButtons($config);
    if ($startButtons !== []) {
        echo '<div class="start-buttons">';
        foreach ($startButtons as $command => $button) {
            echo ComponentUtility::renderButton($button['label'], $config['icons'][$button['icon']], $command, true, ['class' => 'button--primary button--start']);
        }
        echo '</div><div class="buttonbar__break"></div>';
    }
}
$secondary = ['class' => 'button--secondary'];
if ($config['button']['reload']) {
    echo ComponentUtility::renderButton('reload', $config['icons']['refresh'], 'reload', true, $secondary);
}
if ($config['gallery']['enabled']) {
    echo ComponentUtility::renderButton('gallery', $config['icons']['gallery'], 'gallery-button', true, $secondary);
}
if ($config['button']['show_cups']) {
    echo ComponentUtility::renderButton('cups', $config['icons']['cups'], 'cups-button', true, $secondary);
}
if ($config['button']['show_printUnlock']) {
    echo ComponentUtility::renderButton('reset_lock', $config['icons']['print'], 'print-unlock-button', true, ['class' => 'button--secondary' . ($printManager->isPrintLocked() ? '' : ' hidden')]);
}
echo '</div>';
