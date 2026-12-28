<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Exception\DownloadStorageException;
use Photobooth\Utility\S3Signature;

/**
 * Requests to one R2 bucket.
 *
 * It uses the HTTPS of PHP itself with the openssl extension. On Windows, that checks certificates with
 * the store of Windows, so no CA file and no curl extension are needed. PHP puts the address into its
 * warnings, so these are only read to find the reason and are never passed on.
 */
class DownloadClient
{
    public const MAX_CLOCK_OFFSET = 900;

    private const TIMEOUT = 20;
    private const MAX_RESPONSE = 20000000;

    private readonly string $origin;
    private readonly string $bucket;
    private readonly S3Signature $signature;
    private ?int $serverTime = null;

    /**
     * @param array{account: string, bucket: string, key_id: string, secret: string, ...} $settings
     * @param string|null $origin Only for tests. No setting leads here.
     */
    public function __construct(#[\SensitiveParameter] array $settings, ?string $origin = null)
    {
        $this->origin = $origin ?? 'https://' . $settings['account'] . '.r2.cloudflarestorage.com';
        $this->signature = new S3Signature($settings['key_id'], $settings['secret']);
        $this->bucket = $settings['bucket'];
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string> Headers of the answer
     */
    public function put(string $name, string $content, array $headers): array
    {
        return $this->sendSigned('PUT', '/' . $name, [], $headers, $content)['headers'];
    }

    /**
     * A file that does not exist counts as deleted.
     */
    public function delete(string $name): void
    {
        $this->sendSigned('DELETE', '/' . $name);
    }

    /**
     * Days until the bucket deletes files, null without such a rule.
     */
    public function getRuleDays(): ?int
    {
        try {
            $answer = $this->sendSigned('GET', '', ['lifecycle' => '']);
        } catch (DownloadStorageException $e) {
            if (str_contains($e->getMessage(), 'NoSuchLifecycleConfiguration')) {
                return null;
            }
            throw $e;
        }
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($answer['body'], options: LIBXML_NONET);
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            throw new DownloadStorageException(DownloadStorageException::SERVER, 'unexpected answer');
        }
        $days = [];
        foreach ($xml->Rule as $rule) {
            $isForAll = (string) $rule->Prefix === '' && (string) $rule->Filter->Prefix === ''
                && !isset($rule->Filter->Tag) && !isset($rule->Filter->And)
                && !isset($rule->Filter->ObjectSizeGreaterThan) && !isset($rule->Filter->ObjectSizeLessThan);
            if ((string) $rule->Status === 'Enabled' && $isForAll && (int) $rule->Expiration->Days > 0) {
                $days[] = (int) $rule->Expiration->Days;
            }
        }

        return $days === [] ? null : min($days);
    }

    public function createLink(string $name, int $time, int $seconds): string
    {
        return $this->signature->createLink($this->origin, '/' . $this->bucket . '/' . $name, $time, $seconds);
    }

    /**
     * Opens a link like a phone does, without the keys.
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function open(#[\SensitiveParameter] string $link): array
    {
        return $this->request('GET', $link, [], '');
    }

    /**
     * Time of the storage, from its last answer or from a new request.
     */
    public function getServerTime(): int
    {
        if ($this->serverTime === null) {
            $this->request('GET', $this->origin . '/', [], '');
        }

        return $this->serverTime ?? throw new DownloadStorageException(DownloadStorageException::SERVER, 'answer without a date');
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function sendSigned(string $method, string $name, array $query = [], array $headers = [], string $body = ''): array
    {
        $path = '/' . $this->bucket . $name;
        $signed = $this->signature->signHeaders($method, S3Signature::getHost($this->origin), $path, $query, $headers, $body, time());
        $url = $this->origin . S3Signature::encodePath($path) . ($query === [] ? '' : '?' . S3Signature::buildQuery($query));
        $answer = $this->request($method, $url, $signed, $body);
        if ($answer['status'] >= 200 && $answer['status'] < 300) {
            return $answer;
        }

        preg_match('#<Code>([A-Za-z]{1,60})</Code>#', $answer['body'], $matches);
        $code = $matches[1] ?? '';
        $offset = $this->serverTime === null ? 0 : abs(time() - $this->serverTime);
        $reason = match (true) {
            in_array($code, ['RequestTimeTooSkewed', 'RequestExpired'], true) => DownloadStorageException::CLOCK,
            $answer['status'] === 403 && $offset > self::MAX_CLOCK_OFFSET => DownloadStorageException::CLOCK,
            in_array($code, ['InvalidAccessKeyId', 'SignatureDoesNotMatch', 'Unauthorized'], true), $answer['status'] === 401 => DownloadStorageException::KEY,
            $code === 'NoSuchBucket' => DownloadStorageException::BUCKET,
            $answer['status'] === 403 => DownloadStorageException::ACCESS,
            default => DownloadStorageException::SERVER,
        };

        throw new DownloadStorageException($reason, trim('HTTP ' . $answer['status'] . ' ' . $code));
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function request(string $method, #[\SensitiveParameter] string $url, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] string $body): array
    {
        $lines = ['Connection: close', 'User-Agent: photobooth'];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $http = [
            'method' => $method,
            'header' => $lines,
            'protocol_version' => 1.1,
            'timeout' => self::TIMEOUT,
            'ignore_errors' => true,
            // A signed request belongs to this host only.
            'follow_location' => 0,
        ];
        if ($method === 'PUT') {
            $http['content'] = $body;
        }
        $context = stream_context_create([
            'http' => $http,
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ],
        ]);

        $warnings = '';
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings .= $message . "\n";

            return true;
        });
        try {
            $stream = fopen($url, 'rb', false, $context);
            if ($stream === false) {
                throw self::explainWarnings($warnings);
            }
            try {
                $answer = (string) stream_get_contents($stream, self::MAX_RESPONSE);
                $meta = stream_get_meta_data($stream);
            } finally {
                fclose($stream);
            }
        } finally {
            restore_error_handler();
        }

        $status = 0;
        $received = [];
        foreach ((array) ($meta['wrapper_data'] ?? []) as $line) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', (string) $line, $matches) === 1) {
                $status = (int) $matches[1];
                $received = [];
            } elseif (str_contains((string) $line, ':')) {
                [$name, $value] = explode(':', (string) $line, 2);
                $received[strtolower(trim($name))] = trim($value);
            }
        }
        $time = strtotime($received['date'] ?? '');
        if ($time !== false) {
            $this->serverTime = $time;
        }
        $isCut = isset($received['content-length']) && strlen($answer) < min((int) $received['content-length'], self::MAX_RESPONSE);
        if ($status === 0 || $meta['timed_out'] || $isCut) {
            throw new DownloadStorageException(DownloadStorageException::OFFLINE, 'the connection was lost');
        }

        return ['status' => $status, 'headers' => $received, 'body' => $answer];
    }

    private static function explainWarnings(string $warnings): DownloadStorageException
    {
        return match (true) {
            preg_match('/certificate|Peer.+did not match/i', $warnings) === 1 => new DownloadStorageException(DownloadStorageException::CERTIFICATE),
            // R2 has no certificate for an account that does not exist.
            stripos($warnings, 'handshake failure') !== false => new DownloadStorageException(DownloadStorageException::ACCOUNT, 'handshake refused'),
            stripos($warnings, 'Unable to find the wrapper') !== false => new DownloadStorageException(DownloadStorageException::CERTIFICATE, 'the openssl extension of PHP is off'),
            default => new DownloadStorageException(DownloadStorageException::OFFLINE, 'no connection'),
        };
    }
}
