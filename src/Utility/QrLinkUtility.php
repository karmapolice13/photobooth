<?php

declare(strict_types=1);

namespace Photobooth\Utility;

use Photobooth\Service\DownloadService;
use Photobooth\Service\RemoteStorageService;

/**
 * Links and Wi-Fi details for the QR codes that guests scan.
 */
final class QrLinkUtility
{
    /**
     * Link for the QR code that a guest scans: the online download, if the strip has one, or the photo on the booth.
     * Null for a strip that the guest deleted. The online link is secret, so never log or cache it.
     *
     * @param array<string, mixed> $config
     * @return array{url: string, online: bool}|null
     */
    public static function forGuest(array $config, string $filename): ?array
    {
        $downloads = DownloadService::getInstance();
        $url = $downloads->getLink($filename);
        if ($url !== null) {
            return ['url' => $url, 'online' => true];
        }

        return $downloads->getStatus($filename)['state'] === 'canceled' ? null : ['url' => self::forPhoto($config, $filename), 'online' => false];
    }

    /**
     * Full link to a photo on the booth. A relative QR URL uses the network address of the
     * booth, because the booth itself usually runs on localhost.
     *
     * @param array<string, mixed> $config
     */
    public static function forPhoto(array $config, string $filename): string
    {
        $url = (string) $config['qr']['url'];
        if ($config['ftp']['enabled'] && $config['ftp']['useForQr']) {
            $url = RemoteStorageService::getInstance()->getWebpageUri();
            if ($config['qr']['append_filename']) {
                $url .= '/images/';
            }
        }
        if ($config['qr']['append_filename']) {
            $url .= $filename;
        }
        if (PathUtility::isUrl($url)) {
            return $url;
        }

        $origin = self::normalizeAddress((string) ($config['qr']['address'] ?? ''));

        return $origin === null ? PathUtility::getPublicPath($url, true) : $origin . PathUtility::getPublicPath($url);
    }

    /**
     * Turns "192.168.8.10" or a copied link into "http://192.168.8.10".
     * An address without a port uses the port of the booth page.
     */
    public static function normalizeAddress(string $address): ?string
    {
        $address = trim($address);
        $hasScheme = preg_match('#^https?://#i', $address) === 1;
        if (!$hasScheme && str_contains($address, '://')) {
            return null;
        }
        $parts = parse_url($hasScheme ? $address : 'http://' . $address);
        $host = $parts['host'] ?? '';
        if (!is_array($parts) || isset($parts['user']) || !preg_match('/^([a-z0-9]([a-z0-9.-]*[a-z0-9])?|\[[0-9a-f:]+\])$/i', $host)) {
            return null;
        }

        $port = $parts['port'] ?? null;
        $isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        if (!$hasScheme && $port === null && !$isHttps && preg_match('/:(\d+)$/', (string) ($_SERVER['HTTP_HOST'] ?? ''), $matches)) {
            $port = $matches[1];
        }

        return strtolower($parts['scheme'] ?? 'http') . '://' . strtolower($host) . ($port === null ? '' : ':' . $port);
    }

    /**
     * True for a link that only opens on the booth itself.
     */
    public static function isLocalOnly(string $url): bool
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));

        return in_array($host, ['', 'localhost', '::1', '0.0.0.0'], true)
            || str_ends_with($host, '.localhost')
            || str_starts_with($host, '127.');
    }

    /**
     * Text of a QR code that lets a phone join the Wi-Fi. Without a password the network is open.
     */
    public static function wifi(string $ssid, string $password): string
    {
        $escape = static fn (string $text): string => addcslashes($text, '\\;,:"');

        return 'WIFI:T:' . ($password === '' ? 'nopass' : 'WPA') . ';S:' . $escape($ssid) . ';'
            . ($password === '' ? '' : 'P:' . $escape($password) . ';') . ';';
    }

    /**
     * IPv4 addresses of this computer that other devices may reach.
     *
     * @return list<string>
     */
    public static function getNetworkAddresses(): array
    {
        $addresses = [];
        foreach (function_exists('net_get_interfaces') ? (net_get_interfaces() ?: []) : [] as $interface) {
            if (!($interface['up'] ?? true)) {
                continue;
            }
            foreach ($interface['unicast'] ?? [] as $entry) {
                $address = (string) ($entry['address'] ?? '');
                if (
                    filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                    && !str_starts_with($address, '127.')
                    && !str_starts_with($address, '169.254.')
                ) {
                    $addresses[] = $address;
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    /**
     * Translation key that tells the operator whether phones can open the QR code.
     *
     * @param array<string, mixed> $config
     * @param list<string> $networkAddresses
     */
    public static function getStatus(array $config, array $networkAddresses): string
    {
        $address = trim((string) ($config['qr']['address'] ?? ''));
        $origin = self::normalizeAddress($address);
        if ($address !== '' && $origin === null) {
            return 'qr:status_invalid';
        }

        $url = self::forPhoto($config, 'photo.jpg');
        if (self::isLocalOnly($url)) {
            return 'qr:status_local';
        }

        $host = (string) parse_url($url, PHP_URL_HOST);
        if (
            $origin !== null
            && str_starts_with($url, $origin)
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && $networkAddresses !== []
            && !in_array($host, $networkAddresses, true)
        ) {
            return 'qr:status_changed';
        }

        return 'qr:status_ok';
    }
}
