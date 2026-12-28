<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Utility\S3Signature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The examples with their results come from the documentation of AWS.
 *
 * @see https://docs.aws.amazon.com/AmazonS3/latest/API/sig-v4-header-based-auth.html
 * @see https://docs.aws.amazon.com/AmazonS3/latest/API/sigv4-query-string-auth.html
 */
final class S3SignatureTest extends TestCase
{
    private const HOST = 'examplebucket.s3.amazonaws.com';

    private S3Signature $signature;
    private int $time;

    protected function setUp(): void
    {
        $this->signature = new S3Signature('AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1');
        $this->time = (int) gmmktime(0, 0, 0, 5, 24, 2013);
    }

    /**
     * @return array<string, array{string, string, array<string, string>, array<string, string>, string, string}>
     */
    public static function examples(): array
    {
        return [
            'GET object' => ['GET', '/test.txt', [], ['Range' => 'bytes=0-9'], '', 'f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41'],
            'PUT object' => [
                'PUT', '/test$file.text', [], ['Date' => 'Fri, 24 May 2013 00:00:00 GMT', 'x-amz-storage-class' => 'REDUCED_REDUNDANCY'],
                'Welcome to Amazon S3.', '98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd',
            ],
            'GET bucket lifecycle' => ['GET', '/', ['lifecycle' => ''], [], '', 'fea454ca298b7da1c68078a5d1bdbfbbe0d65c699e0f91ac7a200a0136783543'],
            'List objects' => ['GET', '/', ['prefix' => 'J', 'max-keys' => '2'], [], '', '34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7'],
        ];
    }

    #[DataProvider('examples')]
    public function testHeadersMatchTheOfficialExamples(string $method, string $path, array $query, array $headers, string $body, string $expected): void
    {
        $signed = $this->signature->signHeaders($method, self::HOST, $path, $query, $headers, $body, $this->time);

        self::assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request,SignedHeaders=', $signed['authorization']);
        self::assertStringEndsWith(',Signature=' . $expected, $signed['authorization']);
    }

    public function testLinkMatchesTheOfficialExample(): void
    {
        self::assertSame(
            'https://' . self::HOST . '/test.txt?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request'
            . '&X-Amz-Date=20130524T000000Z&X-Amz-Expires=86400&X-Amz-SignedHeaders=host'
            . '&X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404',
            $this->signature->createLink('https://' . self::HOST, '/test.txt', $this->time, 86400)
        );
    }

    /**
     * Calculated with botocore 1.x for the region of R2.
     */
    public function testLinkForR2MatchesBotocore(): void
    {
        $signature = new S3Signature('AKIDinvented0000', 'inventedsecret/+=inventedsecret00');
        $link = $signature->createLink('https://' . str_repeat('c', 32) . '.r2.cloudflarestorage.com', '/strips/a-_Zz09/index.html', (int) gmmktime(18, 5, 12, 12, 28, 2026), 604800);

        self::assertStringEndsWith('&X-Amz-Signature=8af40df6087092acb09ddb5b46c1f0051fb447a41c5e22f639ef8d5281c67f9b', $link);
    }

    public function testLinkIsNeverValidForMoreThanSevenDays(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->signature->createLink('https://' . self::HOST, '/test.txt', $this->time, 604801);
    }
}
