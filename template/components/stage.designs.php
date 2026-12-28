<?php

use Photobooth\Service\LanguageService;

$languageService = LanguageService::getInstance();
$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$cancelLabel = $escape($languageService->translate('cancel'));
?>
<!-- Strip designs. api.stripMenu in core.js adds the cards. -->
<div class="stage stage--designs rotarygroup" data-stage="designs" role="dialog" aria-labelledby="stripMenuTitle">
    <div class="stage-inner strip-menu">
        <h2 class="strip-menu__title" id="stripMenuTitle" tabindex="-1"></h2>
        <div class="strip-menu__view"></div>
        <div class="strip-menu__message" role="status"></div>
        <button type="button" class="capture-cancel rotaryfocus" id="btnStripMenuCancel" aria-label="<?= $cancelLabel ?>" title="<?= $cancelLabel ?>">
            <i class="fa fa-times" aria-hidden="true"></i>
        </button>
    </div>
</div>
