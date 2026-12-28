<?php

use Photobooth\Service\LanguageService;
use Photobooth\Utility\AdminInput;

$languageService = LanguageService::getInstance();

?>
<div class="qr-card w-full max-w-xl p-8!">
    <form method="post">

        <h1 class="text-center mb-2">Login</h1>

        <div class="w-full text-center text-gray-500 mb-8">
            <?=$languageService->translate('login_please')?>
        </div>

        <!-- user -->
        <div class="relative">
            <label class="<?=$labelClass?>" for="username"><?=$languageService->translate('login_username')?></label>
            <input class="<?=$inputClass?>" type="text" name="username" id="username" autocomplete="on" required>
        </div>

        <!-- pw -->
        <div class="relative mt-2">
            <label class="<?=$labelClass?>" for="password"><?=$languageService->translate('login_password')?></label>
            <?=AdminInput::renderPasswordField('password', 'password', $languageService->translate('login_password'), 'autocomplete="current-password" required')?>
        </div>

        <!-- btn -->
        <div class="mt-6">
            <input class="<?=$btnClass?>" type="submit" name="submit" value="Login">
        </div>
        <?php if ($error !== false) {
            echo '<p class="qr-note qr-note--error" role="alert">' . $languageService->translate('login_invalid') . '</p>';
        } ?>
    </form>
</div>
