<?php

declare(strict_types=1);

namespace Photobooth\Exception;

/**
 * The mail server works, but it does not accept the address.
 */
class RecipientRejectedException extends \RuntimeException
{
}
