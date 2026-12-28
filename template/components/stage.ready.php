<?php

use Photobooth\Service\LanguageService;
use Photobooth\Utility\ReadyPageUtility;

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$readyTexts = array_map($escape, ReadyPageUtility::getTexts($config));
$readyBack = $escape(LanguageService::getInstance()->translate('back'));
$isTurned = in_array($config['preview']['rotation'], ['90deg', '-90deg'], true);
?>
<!-- Before the first photo of a strip, see api.readyPage in core.js. It looks like the menu of the strips. -->
<div class="stage stage--designs stage--ready rotarygroup" data-stage="ready" role="dialog" aria-labelledby="readyTitle" aria-describedby="readyText">
    <div class="stage-inner ready">
        <!-- Guests see themselves, mirrored and turned like the picture before a photo -->
        <div class="ready__camera">
            <div class="ready__frame">
                <video class="ready__video <?= $escape($config['preview']['flip']) ?><?= $isTurned ? ' ready__video--turned' : '' ?>" autoplay muted playsinline aria-hidden="true"></video>
                <p class="ready__camera-message" role="status"></p>
            </div>
        </div>
        <div class="ready__content">
            <!-- A party hat, glasses, and a sign, only without a camera picture -->
            <svg class="ready__props" viewBox="0 0 440 150" aria-hidden="true">
                <path class="ready__accent" d="M70 22 116 132Q70 148 24 132Z" />
                <path class="ready__detail" d="M55 58 85 58 90 70 50 70ZM41 91 99 91 105 105 35 105Z" />
                <circle class="ready__ink" cx="70" cy="17" r="13" />
                <path class="ready__line" d="M203 78Q217 66 231 78M156 72 142 60M278 72 292 60" />
                <circle class="ready__line" cx="179" cy="84" r="25" />
                <circle class="ready__line" cx="255" cy="84" r="25" />
                <path class="ready__line" d="M371 98V144" />
                <rect class="ready__accent" x="320" y="10" width="102" height="88" rx="16" />
                <path class="ready__detail" d="M371 80C350 63 341 53 341 42 341 25 363 23 371 37 379 23 401 25 401 42 401 53 392 63 371 80Z" />
            </svg>
            <h2 class="ready__title" id="readyTitle" tabindex="-1"><?= $readyTexts['ready_title'] ?></h2>
            <p class="ready__text" id="readyText"><?= $readyTexts['ready_text'] ?></p>
            <div class="ready__actions">
                <!-- The number is hidden, so a screen reader does not say every second. -->
                <div class="ready__timer">
                    <p class="ready__timer-text" role="status"></p>
                    <span class="ready__seconds" aria-hidden="true"></span>
                </div>
                <div class="ready__buttons">
                    <button type="button" class="button button--primary rotaryfocus" id="btnReadyStart">
                        <span class="button--icon"><i class="<?= $escape($config['icons']['take_picture'] ?? '') ?>" aria-hidden="true"></i></span>
                        <span class="button--label"><?= $readyTexts['ready_button'] ?></span>
                    </button>
                    <button type="button" class="button button--secondary rotaryfocus" id="btnReadyBack">
                        <span class="button--icon"><i class="fa fa-arrow-left" aria-hidden="true"></i></span>
                        <span class="button--label"><?= $readyBack ?></span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>
