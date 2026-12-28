<?php

declare(strict_types=1);

namespace Photobooth\Utility;

/**
 * AWS signature version 4 for S3, with the region that Cloudflare R2 uses.
 *
 * @see https://docs.aws.amazon.com/AmazonS3/latest/API/sig-v4-authenticating-requests.html
 * @see https://developers.cloudflare.com/r2/api/s3/presigned-urls/
 */
final class S3Signature
{
    public const MAX_SECONDS = 604800;

    private const ALGORITHM = 'AWS4-HMAC-SHA256';

    public function __construct(
        #[\SensitiveParameter] private readonly string $keyId,
        #[\SensitiveParameter] private readonly string $secret,
        private readonly string $region = 'auto'
    ) {
    }

    /**
     * Headers of a request, with the signature. "host" is part of the signature, but not of the result.
     *
     * @param array<string, string> $query
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public function signHeaders(string $method, string $host, string $path, array $query, array $headers, string $body, int $time): array
    {
        $bodyHash = hash('sha256', $body);
        $headers = array_change_key_case($headers) + [
            'host' => $host,
            'x-amz-content-sha256' => $bodyHash,
            'x-amz-date' => gmdate('Ymd\THis\Z', $time),
        ];
        ksort($headers, SORT_STRING);
        $signature = $this->sign($method, $path, self::buildQuery($query), $headers, $bodyHash, $time);
        $headers['authorization'] = self::ALGORITHM
            . ' Credential=' . $this->keyId . '/' . $this->scope($time)
            . ',SignedHeaders=' . implode(';', array_keys($headers))
            . ',Signature=' . $signature;
        unset($headers['host']);

        return $headers;
    }

    /**
     * A link that everyone can open until it ends. The same values always give the same link.
     */
    public function createLink(string $origin, string $path, int $time, int $seconds): string
    {
        if ($seconds < 1 || $seconds > self::MAX_SECONDS) {
            throw new \InvalidArgumentException('A signed link is valid for up to 7 days.');
        }
        $query = self::buildQuery([
            'X-Amz-Algorithm' => self::ALGORITHM,
            'X-Amz-Credential' => $this->keyId . '/' . $this->scope($time),
            'X-Amz-Date' => gmdate('Ymd\THis\Z', $time),
            'X-Amz-Expires' => (string) $seconds,
            'X-Amz-SignedHeaders' => 'host',
        ]);
        $signature = $this->sign('GET', $path, $query, ['host' => self::getHost($origin)], 'UNSIGNED-PAYLOAD', $time);

        return $origin . self::encodePath($path) . '?' . $query . '&X-Amz-Signature=' . $signature;
    }

    /**
     * The host as browsers send it, with a port that is not the usual one.
     */
    public static function getHost(string $origin): string
    {
        return (string) preg_replace('#^https?://#', '', $origin);
    }

    public static function encodePath(string $path): string
    {
        return str_replace('%2F', '/', rawurlencode($path));
    }

    /**
     * @param array<string, string> $query
     */
    public static function buildQuery(array $query): string
    {
        ksort($query, SORT_STRING);
        $parts = [];
        foreach ($query as $name => $value) {
            $parts[] = rawurlencode((string) $name) . '=' . rawurlencode($value);
        }

        return implode('&', $parts);
    }

    /**
     * @param array<string, string> $headers Sorted, with lower case names
     */
    private function sign(string $method, string $path, string $query, array $headers, string $bodyHash, int $time): string
    {
        $headerLines = '';
        foreach ($headers as $name => $value) {
            $headerLines .= $name . ':' . trim((string) preg_replace('/ +/', ' ', $value)) . "\n";
        }
        $request = implode("\n", [$method, self::encodePath($path), $query, $headerLines, implode(';', array_keys($headers)), $bodyHash]);
        $text = implode("\n", [self::ALGORITHM, gmdate('Ymd\THis\Z', $time), $this->scope($time), hash('sha256', $request)]);

        $key = 'AWS4' . $this->secret;
        foreach (explode('/', $this->scope($time)) as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }

        return hash_hmac('sha256', $text, $key);
    }

    private function scope(int $time): string
    {
        return gmdate('Ymd', $time) . '/' . $this->region . '/s3/aws4_request';
    }
}
