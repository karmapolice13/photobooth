<?php

declare(strict_types=1);

namespace Photobooth\Exception;

/**
 * Why money, a visit, or a setting was refused. Nothing was changed.
 */
final class CashException extends \RuntimeException
{
    /** Guests have not paid enough for a visit. */
    public const PAYMENT = 'payment';
    public const PRICE = 'price';
    public const EXTRA_PRICE = 'extra_price';
    public const MAX_PRINTS = 'max_prints';
    public const AMOUNT = 'amount';
    /** The booth takes no money now. "detail" is the reason of CashService::getStatus(). */
    public const REFUSED = 'refused';
    /** The settings were changed somewhere else in the meantime. */
    public const CHANGED = 'changed';

    public function __construct(public readonly string $reason, public readonly string $detail = '')
    {
        parent::__construct('Cash: ' . $reason . ($detail === '' ? '' : ' (' . $detail . ')'));
    }
}
