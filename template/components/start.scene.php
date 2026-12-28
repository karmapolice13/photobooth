<?php

use Photobooth\Service\AssetService;
use Photobooth\Utility\MotionUtility;

// The moving background that staff chose, see _motion.scss. It is hidden without one, and api.motion in core.js changes
// the shapes when the choice changes.
$scenes = AssetService::getInstance()->getUrl('resources/img/motion/scenes.svg');
$scene = MotionUtility::getActive($config)['scene'];
?>
<div class="motion-scene" data-shapes="<?= $scenes ?>" aria-hidden="true">
    <?php for ($index = 0; $index < 14; $index++): ?>
        <i><svg viewBox="0 0 24 24"><use href="<?= $scenes . '#' . $scene . '-' . ($index % 3 + 1) ?>"></use></svg></i>
    <?php endfor; ?>
</div>
