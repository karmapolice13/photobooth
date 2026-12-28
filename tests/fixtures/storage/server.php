<?php

declare(strict_types=1);

/*
 * A small imitation of R2 for the tests. It checks every signature by itself, without the code of the booth.
 *
 * S3_FOLDER holds the files, log.txt with all requests, and mode.json:
 *   offset      seconds that the clock of the storage is ahead
 *   lifecycle   "denied", "none", or a number of days
 *   expiration  number of days for the header x-amz-expiration
 *   fail        "METHOD name" that gets an error 503
 *   sleep       "METHOD name" that takes a second
 *   readonly    the key may only read
 *   plain       forget the headers that were stored with a file
 */

const KEY_ID = '0123456789abcdef0123456789abcdef';
const SECRET = 'invented0invented0invented0invented0invented0invented0invented00';
const BUCKET = 'strips';

$folder = (string) getenv('S3_FOLDER');
$mode = json_decode((string) @file_get_contents($folder . '/mode.json'), true) ?: [];
$now = time() + ($mode['offset'] ?? 0);
$method = $_SERVER['REQUEST_METHOD'];
[$path, $query] = explode('?', $_SERVER['REQUEST_URI'], 2) + [1 => ''];
$body = (string) file_get_contents('php://input');
header('Date: ' . gmdate('D, d M Y H:i:s', $now) . ' GMT');
header_remove('X-Powered-By');
header('Content-Type: application/xml');

$fail = static function (int $status, string $code): never {
    http_response_code($status);
    // Real storages repeat the key in some errors. It must not get into the log of the booth.
    exit('<?xml version="1.0"?><Error><Code>' . $code . '</Code><Message>' . $_SERVER['REQUEST_URI'] . '</Message></Error>');
};

$headers = array_change_key_case(getallheaders());
$parameters = [];
foreach (array_filter(explode('&', $query)) as $part) {
    [$name, $value] = explode('=', $part, 2) + [1 => ''];
    $parameters[rawurldecode($name)] = rawurldecode($value);
}
$isLink = isset($parameters['X-Amz-Signature']);
if ($isLink) {
    $credential = $parameters['X-Amz-Credential'] ?? '';
    $signedHeaders = $parameters['X-Amz-SignedHeaders'] ?? '';
    $signature = $parameters['X-Amz-Signature'];
    $date = $parameters['X-Amz-Date'] ?? '';
    $bodyHash = 'UNSIGNED-PAYLOAD';
    $query = implode('&', array_filter(explode('&', $query), static fn (string $part): bool => !str_starts_with($part, 'X-Amz-Signature=')));
} elseif (preg_match('~^AWS4-HMAC-SHA256 Credential=([^,]+),SignedHeaders=([^,]+),Signature=([0-9a-f]{64})$~', $headers['authorization'] ?? '', $matches) === 1) {
    [, $credential, $signedHeaders, $signature] = $matches;
    $date = $headers['x-amz-date'] ?? '';
    $bodyHash = $headers['x-amz-content-sha256'] ?? '';
    if ($bodyHash !== hash('sha256', $body)) {
        $fail(400, 'XAmzContentSHA256Mismatch');
    }
} else {
    $fail(403, 'AccessDenied');
}
[$keyId, $day, $region, $service, $end] = explode('/', $credential) + ['', '', '', '', ''];
if ($keyId !== KEY_ID) {
    $fail(403, 'InvalidAccessKeyId');
}
$lines = '';
foreach (explode(';', $signedHeaders) as $name) {
    $lines .= $name . ':' . ($headers[$name] ?? '') . "\n";
}
$request = $method . "\n" . $path . "\n" . $query . "\n" . $lines . "\n" . $signedHeaders . "\n" . $bodyHash;
$text = "AWS4-HMAC-SHA256\n" . $date . "\n" . $day . '/auto/s3/aws4_request' . "\n" . hash('sha256', $request);
$hash = static fn (string $key, string $data): string => hash_hmac('sha256', $data, $key, true);
$key = $hash($hash($hash($hash('AWS4' . SECRET, $day), 'auto'), 's3'), 'aws4_request');
if ($region !== 'auto' || $service !== 's3' || $end !== 'aws4_request' || !hash_equals(bin2hex($hash($key, $text)), $signature)) {
    $fail(403, 'SignatureDoesNotMatch');
}
$signedAt = (int) strtotime($date);
if ($isLink) {
    $seconds = (int) $parameters['X-Amz-Expires'];
    if ($seconds < 1 || $seconds > 604800) {
        $fail(400, 'AuthorizationQueryParametersError');
    }
    if ($signedAt > $now || $now > $signedAt + $seconds) {
        $fail(403, 'AccessDenied');
    }
} elseif (abs($signedAt - $now) > 900) {
    $fail(403, 'RequestTimeTooSkewed');
}

$parts = explode('/', ltrim($path, '/'), 2);
if ($parts[0] !== BUCKET) {
    $fail(404, 'NoSuchBucket');
}
$name = rawurldecode($parts[1] ?? '');
$line = $method . ' ' . ($name === '' ? '?' . $query : $name) . ($isLink ? ' link' : '');
file_put_contents($folder . '/log.txt', $line . "\n", FILE_APPEND | LOCK_EX);
if ($name === '') {
    $rule = $mode['lifecycle'] ?? 'denied';
    if ($rule === 'denied') {
        $fail(403, 'AccessDenied');
    }
    if ($rule === 'none') {
        $fail(404, 'NoSuchLifecycleConfiguration');
    }
    exit('<LifecycleConfiguration xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
        . '<Rule><ID>a</ID><Filter><Prefix>other/</Prefix></Filter><Status>Enabled</Status><Expiration><Days>1</Days></Expiration></Rule>'
        . '<Rule><ID>b</ID><Filter><Prefix></Prefix></Filter><Status>Disabled</Status><Expiration><Days>2</Days></Expiration></Rule>'
        . '<Rule><ID>c</ID><Filter><Prefix></Prefix></Filter><Status>Enabled</Status><Expiration><Days>' . $rule . '</Days></Expiration></Rule>'
        . '</LifecycleConfiguration>');
}
$matchesMode = static fn (string $setting): bool => isset($mode[$setting]) && fnmatch($mode[$setting], $method . ' ' . $name);
if ($matchesMode('sleep')) {
    sleep(1);
}
if ($matchesMode('fail')) {
    $fail(503, 'ServiceUnavailable');
}
$file = $folder . '/objects/' . rawurlencode($name);
if (isset($mode['expiration'])) {
    header('x-amz-expiration: expiry-date="' . gmdate('D, d M Y H:i:s', $now + $mode['expiration'] * 86400) . ' GMT", rule-id="c"');
}
switch ($method) {
    case 'PUT':
        if ($mode['readonly'] ?? false) {
            $fail(403, 'AccessDenied');
        }
        $kept = array_intersect_key($headers, ['content-type' => 1, 'content-disposition' => 1, 'cache-control' => 1]);
        file_put_contents($file . '.json', json_encode($kept));
        file_put_contents($file, $body);
        break;
    case 'DELETE':
        @unlink($file);
        @unlink($file . '.json');
        http_response_code(204);
        break;
    default:
        if (!is_file($file)) {
            $fail(404, 'NoSuchKey');
        }
        header('Content-Type: application/octet-stream');
        foreach (($mode['plain'] ?? false) ? [] : (array) json_decode((string) file_get_contents($file . '.json'), true) as $header => $value) {
            header($header . ': ' . $value);
        }
        header('Content-Length: ' . filesize($file));
        readfile($file);
}
