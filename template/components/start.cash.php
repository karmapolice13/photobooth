<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

use Photobooth\Service\AssetService;
use Photobooth\Service\CashService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\StripDesignService;

if (!CashService::isOn($config)) {
    return;
}
$cashText = static fn (string $key, int $pesos = 0): string => htmlspecialchars(str_replace('%s', '₱' . number_format($pesos), LanguageService::getInstance()->translate($key)), ENT_QUOTES);
?>
<!-- Guests pay before the first photo, see cash.js. The server decides what is paid. -->
<section class="cash" id="cash" data-state="waiting" aria-label="<?= $cashText('cash_title') ?>">
    <p class="cash__price"><?= $cashText('cash_price', $config['cash']['price']) ?></p>
<?php if ($config['collage']['enabled'] && !StripDesignService::getInstance()->hasWholePrints()): ?>
    <p class="cash__includes"><?= $cashText('cash_includes_strips') ?></p>
<?php endif; ?>
    <span class="cash__bar" aria-hidden="true"><span></span></span>
    <p class="cash__state" role="status"></p>
    <p class="cash__note"><?= $cashText('cash_no_change') ?></p>
</section>
<script src="<?= AssetService::getInstance()->getUrl('resources/js/cash.js') ?>"></script>
