<?php

use Photobooth\Service\LanguageService;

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
            <input class="<?=$inputClass?>"  type="password" name="password" id="password" autocomplete="on" required>
            <span toggle="#password" class="absolute w-11! h-11 bottom-0 right-0 cursor-pointer text-brand-1 text-center leading-11! password-toggle <?=$config['icons']['password_visibility']?>"></span>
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
