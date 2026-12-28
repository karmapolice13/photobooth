<?php

declare(strict_types=1);

namespace Photobooth\Exception;

/**
 * The online storage of the QR download cannot be used.
 *
 * The message is for the log and never holds a link, a key, or an address. The reason is for the pages.
 */
class DownloadStorageException extends \RuntimeException
{
    /** No complete settings yet. */
    public const NOT_SET_UP = 'not_set_up';
    /** The account ID is not valid, or this account has no R2. */
    public const ACCOUNT = 'account';
    /** The bucket name is not valid, or the bucket does not exist. */
    public const BUCKET = 'bucket';
    /** The keys are not valid, or the storage does not know them. */
    public const KEY = 'key';
    /** The keys may not use this bucket, or may only read. */
    public const ACCESS = 'access';
    /** The number of days is not 1 to 7. */
    public const DAYS = 'days';
    /** The private folder outside of the web folder cannot be used. */
    public const FOLDER = 'folder';
    /** No connection to the internet or to the storage. */
    public const OFFLINE = 'offline';
    /** The secure connection cannot be checked. Often the date of the computer is wrong. */
    public const CERTIFICATE = 'certificate';
    /** Date or time of the computer is wrong. */
    public const CLOCK = 'clock';
    /** The storage is busy or has a problem. */
    public const SERVER = 'server';
    /** The files are online, but a phone would not get the page or the picture as intended. */
    public const PAGE = 'page';
    /** A file of the booth cannot be read. */
    public const FILE = 'file';

    /**
     * @param bool $isOnlyThisStrip The storage works, so other uploads need not wait
     */
    public function __construct(public readonly string $reason, string $message = '', public readonly bool $isOnlyThisStrip = false)
    {
        parent::__construct('Online storage: ' . $reason . ($message === '' ? '' : ' (' . $message . ')'));
    }
}
