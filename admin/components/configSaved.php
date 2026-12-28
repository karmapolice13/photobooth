<?php

/**
 * Tells the result of a page that changes the settings, then opens the admin panel.
 *
 * @var string $message
 * @var string $status "success" or "error"
 */

use Photobooth\Utility\PathUtility;

$adminHead = '<meta http-equiv="refresh" content="2;url=' . PathUtility::getPublicPath('admin') . '">';
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
?>
<div class="qr-setup">
    <?= getAdminBar('') ?>
    <main class="qr-setup__main">
        <div class="qr-card max-w-xl mx-auto text-center" role="status">
            <h1<?= $status === 'error' ? ' class="text-(--bad)!"' : '' ?>><?= htmlspecialchars($message) ?></h1>
            <p class="mt-2">Redirecting…</p>
        </div>
    </main>
</div>
</body>
</html>
