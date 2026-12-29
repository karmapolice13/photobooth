<?php

use Photobooth\Service\LanguageService;
use Photobooth\Utility\ThanksPageUtility;

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$translate = static fn (string $key): string => $escape(LanguageService::getInstance()->translate($key));
$thanksTexts = array_map($escape, ThanksPageUtility::getTexts($config));
?>
<!-- After a print, in front of the result, see api.thanksPage in core.js. It looks like the get ready page. -->
<div class="stage stage--designs stage--ready stage--thanks rotarygroup" data-stage="thanks" role="dialog" aria-labelledby="thanksTitle" aria-describedby="thanksText">
    <div class="stage-inner ready thanks is-without-camera">
        <div class="ready__content">
            <!-- A heart that shines -->
            <svg class="ready__props" viewBox="0 0 440 150" aria-hidden="true">
                <path class="ready__accent" d="M220 138C166 100 146 76 146 52 146 14 199 8 220 42 241 8 294 14 294 52 294 76 274 100 220 138Z" />
                <path class="ready__line" d="M106 34 84 22M100 70H74M108 104 88 116M334 34 356 22M340 70H366M332 104 352 116" />
            </svg>
            <h2 class="ready__title" id="thanksTitle" tabindex="-1"><?= $thanksTexts['thanks_title'] ?></h2>
            <p class="ready__text" id="thanksText"><?= $thanksTexts['thanks_text'] ?></p>
            <div class="ready__actions">
                <div class="ready__buttons">
                    <button type="button" class="button button--primary rotaryfocus" id="btnThanksDone">
                        <span class="button--icon"><i class="fa fa-check" aria-hidden="true"></i></span>
                        <span class="button--label"><?= $translate('done') ?></span>
                    </button>
                    <button type="button" class="button button--secondary rotaryfocus" id="btnThanksBack">
                        <span class="button--icon"><i class="fa fa-arrow-left" aria-hidden="true"></i></span>
                        <span class="button--label"><?= $translate('thanks_back') ?></span>
                    </button>
                </div>
            </div>
            <!-- The number is hidden, so a screen reader does not say every second. -->
            <p class="thanks__timer"><?= $translate('ready_back_in') ?> <span class="thanks__seconds" aria-hidden="true"></span></p>
        </div>
    </div>
</div>
