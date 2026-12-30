<?php

use Photobooth\Service\LanguageService;
use Photobooth\Utility\PrivacyNoticeUtility;
use Photobooth\Utility\StartPageUtility;

if (PrivacyNoticeUtility::isOn($config)) {
    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $translate = static fn (string $key): string => $escape(LanguageService::getInstance()->translate($key));
    $privacyTexts = PrivacyNoticeUtility::getTexts($config, PrivacyNoticeUtility::getFacts($config));
    $privacyCorner = StartPageUtility::getLockCorner($config);
    // Beside the lock, or beside the hidden corner if that has its place
    $isBeside = StartPageUtility::hasLock($config) || StartPageUtility::getHiddenCorner($config) === $privacyCorner;
    ?>
    <button type="button" class="privacy-button privacy-button--<?= $privacyCorner . ($isBeside ? ' privacy-button--beside' : '') ?> rotaryfocus" id="btnPrivacy" aria-haspopup="dialog"><?= $translate('privacy') ?></button>
    <!-- core.js makes the window of it. -->
    <template id="privacyNotice">
        <div class="dialog-message">
            <h2 id="privacyTitle"><?= $translate('privacy_title') ?></h2>
            <ul>
                <?php foreach ($privacyTexts['facts'] as $fact): ?>
                    <li><?= $escape($fact) ?></li>
                <?php endforeach; ?>
            </ul>
            <?php if ($privacyTexts['text'] !== ''): ?>
                <p class="privacy-dialog__own"><?= $escape($privacyTexts['text']) ?></p>
            <?php endif; ?>
            <p><strong><?= $translate('privacy_delete') ?></strong></p>
            <?php if ($privacyTexts['contact'] !== ''): ?>
                <p><?= $translate('privacy_contact') . ' ' . $escape($privacyTexts['contact']) ?></p>
            <?php endif; ?>
        </div>
    </template>
    <?php
}
