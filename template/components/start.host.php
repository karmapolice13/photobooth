<?php

use Photobooth\Service\EventService;

// The words of the hosts while an event runs. The name of the event is only for staff.
$hostLine = trim((string) ($config[EventService::SECTION]['host_line'] ?? ''));

if ($hostLine !== '') {
    echo '<p class="host-line' . (mb_strlen($hostLine) > 60 ? ' host-line--long' : '') . '">' . htmlspecialchars($hostLine, ENT_QUOTES) . '</p>';
}
