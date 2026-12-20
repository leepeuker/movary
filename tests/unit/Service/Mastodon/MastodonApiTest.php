<?php declare(strict_types=1);

namespace Tests\Unit\Movary\Service\Mastodon;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Movary\Service\Mastodon\MastodonApi;
use Movary\Util\DnsResolver;
use Movary\Util\SafeHttpClient;
use Movary\Util\UrlValidator;
use Movary\ValueObject\Exception\InvalidSafeUrl;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

#[CoversClass(\Movary\Service\Mastodon\MastodonApi::class)]
class MastodonApiTest extends TestCase
{
    public static function provideUnsafeUsernames() : array
    {
        return [
            ['@user@127.0.0.1'],
            ['@user@169.254.169.254'],
            ['@user@[::1]'],
            ['@user@internal.example'],
            ['@user@example.social:22'],
        ];
    }

    public static function provideUnsuccessfulStatusCodes() : array
    {
        return [[302], [400], [401], [500]];
    }

    public function testPublicServerCanReceivePost() : void
    {
        $handler = new MockHandler([new Response(200)]);
        $subject = $this->createSubjectWithHandler($handler);

        $subject->createPost('test-token', '@user@example.social', 'private', 'Test message');

        $request = $handler->getLastRequest();
        self::assertInstanceOf(RequestInterface::class, $request);
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://93.184.216.34/api/v1/statuses', (string)$request->getUri());
        self::assertSame('example.social', $request->getHeaderLine('Host'));
        self::assertSame('Bearer test-token', $request->getHeaderLine('Authorization'));
        self::assertNotEmpty($request->getHeaderLine('Idempotency-Key'));
        self::assertSame('status=Test+message&visibility=private', (string)$request->getBody());
    }

    #[DataProvider('provideUnsafeUsernames')]
    public function testUnsafeServerIsRejectedBeforeSendingPost(string $username) : void
    {
        $handler = new MockHandler([new Response(200)]);
        $subject = $this->createSubjectWithHandler($handler, ['10.0.0.1']);

        $this->expectException(InvalidSafeUrl::class);

        try {
            $subject->createPost('test-token', $username, 'private', 'Test message');
        } finally {
            self::assertCount(1, $handler);
        }
    }

    #[DataProvider('provideUnsuccessfulStatusCodes')]
    public function testUnsuccessfulResponseIsRejectedWithoutFollowingRedirects(int $statusCode) : void
    {
        $handler = new MockHandler([
            new Response($statusCode, ['Location' => 'https://127.0.0.1/']),
            new Response(200),
        ]);
        $subject = $this->createSubjectWithHandler($handler);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Mastodon API request failed with status code: ' . $statusCode);

        try {
            $subject->createPost('test-token', '@user@example.social', 'private', 'Test message');
        } finally {
            self::assertCount(1, $handler);
        }
    }

    /** @param list<string> $addresses */
    private function createSubjectWithHandler(MockHandler $handler, array $addresses = ['93.184.216.34']) : MastodonApi
    {
        $dnsResolver = $this->createStub(DnsResolver::class);
        $dnsResolver->method('resolve')->willReturn($addresses);

        return new MastodonApi(new SafeHttpClient(
            new UrlValidator($dnsResolver),
            [],
            ['handler' => HandlerStack::create($handler), 'http_errors' => false],
            false,
        ));
    }
}
