<?php declare(strict_types=1);

namespace Tests\Unit\Movary\Api\Letterboxd;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Movary\Api\Letterboxd\LetterboxdWebScrapper;
use Movary\Util\DnsResolver;
use Movary\Util\SafeHttpClient;
use Movary\Util\UrlValidator;
use Movary\ValueObject\Exception\InvalidSafeUrl;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

#[CoversClass(\Movary\Api\Letterboxd\LetterboxdWebScrapper::class)]
class LetterboxdWebScrapperTest extends TestCase
{
    public static function provideTestScrapeLetterboxIdByDiaryUriData() : array
    {
        return [
            [
                'analytic_params[\'film_id\'] = \'kjMW\';',
                'kjMW',
            ],
            [
                'analytic_params[\'film_id\'] = \'9AG0\';',
                '9AG0',
            ],
        ];
    }

    #[DataProvider('provideTestScrapeLetterboxIdByDiaryUriData')]
    public function testScrapeLetterboxIdByDiaryUri(string $responseContent, string $letterboxId) : void
    {
        $httpClientMock = $this->createMock(SafeHttpClient::class);
        $subject = new LetterboxdWebScrapper($httpClientMock);
        $diaryUri = 'uri';

        /** @var ResponseInterface|MockObject $responseMock */
        $responseMock = $this->createMock(ResponseInterface::class);
        /** @var StreamInterface|MockObject $streamInterfaceMock */
        $streamInterfaceMock = $this->createMock(StreamInterface::class);

        $responseMock->expects(self::once())->method('getBody')->willReturn($streamInterfaceMock);
        $streamInterfaceMock->expects(self::once())->method('getContents')->willReturn($responseContent);

        $httpClientMock->expects(self::once())->method('request')->with('GET', $diaryUri)->willReturn($responseMock);

        self::assertSame(
            $letterboxId,
            $subject->scrapeLetterboxIdByDiaryUri($diaryUri),
        );
    }

    public function testScrapeLetterboxIdByDiaryUriThrowsRuntimeExceptionIfIdCouldNotBeFound() : void
    {
        $httpClientMock = $this->createMock(SafeHttpClient::class);
        $subject = new LetterboxdWebScrapper($httpClientMock);
        $diaryUri = 'uri';
        $responseContent = '';

        /** @var ResponseInterface|MockObject $responseMock */
        $responseMock = $this->createMock(ResponseInterface::class);
        /** @var StreamInterface|MockObject $streamInterfaceMock */
        $streamInterfaceMock = $this->createMock(StreamInterface::class);

        $responseMock->expects(self::once())->method('getBody')->willReturn($streamInterfaceMock);
        $streamInterfaceMock->expects(self::once())->method('getContents')->willReturn($responseContent);

        $httpClientMock->expects(self::once())->method('request')->with('GET', $diaryUri)->willReturn($responseMock);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Could not find letterboxd id on page: uri');

        $subject->scrapeLetterboxIdByDiaryUri($diaryUri);
    }

    public static function provideUnsafeUrls() : array
    {
        return [
            ['http://169.254.169.254/latest/meta-data/'],
            ['http://127.0.0.1/'],
            ['http://10.0.0.1/'],
            ['http://[::1]/'],
            ['http://[fd00::1]/'],
            ['http://localhost/'],
            ['file:///etc/passwd'],
            ['http://example.com:22/'],
        ];
    }

    #[DataProvider('provideUnsafeUrls')]
    public function testUnsafeDiaryUrlIsRejectedBeforeSendingRequest(string $url) : void
    {
        $handler = new MockHandler([new Response()]);
        $subject = $this->createSubjectWithHandler($handler, ['127.0.0.1']);

        $this->expectException(InvalidSafeUrl::class);

        try {
            $subject->scrapeLetterboxIdByDiaryUri($url);
        } finally {
            self::assertCount(1, $handler);
        }
    }

    #[DataProvider('provideUnsafeUrls')]
    public function testUnsafeRedirectIsRejectedBeforeSendingRequest(string $url) : void
    {
        $handler = new MockHandler([
            new Response(302, ['Location' => $url]),
            new Response(),
        ]);
        $subject = $this->createSubjectWithHandler($handler);

        $this->expectException(InvalidSafeUrl::class);

        try {
            $subject->scrapeLetterboxIdByDiaryUri('https://letterboxd.com/user/film/movie/');
        } finally {
            self::assertCount(1, $handler);
        }
    }

    public function testPublicDiaryUrlAndRelativeRedirectAreSupported() : void
    {
        $handler = new MockHandler([
            new Response(302, ['Location' => '/user/film/movie/']),
            new Response(200, [], "analytic_params['film_id'] = 'kjMW';"),
        ]);
        $subject = $this->createSubjectWithHandler($handler);

        self::assertSame('kjMW', $subject->scrapeLetterboxIdByDiaryUri('https://letterboxd.com/diary/'));
        self::assertCount(0, $handler);
        self::assertSame('/user/film/movie/', $handler->getLastRequest()?->getUri()->getPath());
    }

    public function testShortLinkRedirectAndTmdbIdCacheAreSupported() : void
    {
        $handler = new MockHandler([
            new Response(301, ['Location' => 'https://letterboxd.com/film/movie/']),
            new Response(200, [], '<body data-tmdb-id="123">'),
        ]);
        $subject = $this->createSubjectWithHandler($handler);

        self::assertSame(123, $subject->scrapeTmdbIdByLetterboxdId('kjMW'));
        self::assertSame(123, $subject->scrapeTmdbIdByLetterboxdId('kjMW'));
        self::assertCount(0, $handler);
        self::assertSame('letterboxd.com', $handler->getLastRequest()?->getHeaderLine('Host'));
    }

    public function testRedirectLoopIsBounded() : void
    {
        $handler = new MockHandler(array_fill(0, 7, new Response(302, ['Location' => '/loop'])));
        $subject = $this->createSubjectWithHandler($handler);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Too many Letterboxd redirects.');

        try {
            $subject->scrapeLetterboxIdByDiaryUri('https://letterboxd.com/loop');
        } finally {
            self::assertCount(1, $handler);
        }
    }

    public static function providePrivateHostnameRedirects() : array
    {
        return [['https://internal.example/'], ['/next']];
    }

    #[DataProvider('providePrivateHostnameRedirects')]
    public function testRedirectToHostnameResolvingToPrivateAddressIsRejected(string $location) : void
    {
        $handler = new MockHandler([
            new Response(302, ['Location' => $location]),
            new Response(),
        ]);
        $dnsResolver = $this->createMock(DnsResolver::class);
        $dnsResolver->expects(self::exactly(2))->method('resolve')->willReturnOnConsecutiveCalls(
            ['93.184.216.34'],
            ['10.0.0.1'],
        );
        $subject = new LetterboxdWebScrapper(new SafeHttpClient(
            new UrlValidator($dnsResolver),
            [],
            ['handler' => HandlerStack::create($handler)],
            false,
        ));

        $this->expectException(InvalidSafeUrl::class);

        try {
            $subject->scrapeLetterboxIdByDiaryUri('https://letterboxd.com/diary/');
        } finally {
            self::assertCount(1, $handler);
        }
    }

    /** @param list<string> $addresses */
    private function createSubjectWithHandler(MockHandler $handler, array $addresses = ['93.184.216.34']) : LetterboxdWebScrapper
    {
        $dnsResolver = $this->createStub(DnsResolver::class);
        $dnsResolver->method('resolve')->willReturnCallback(
            static fn(string $host) : array => $host === 'localhost' ? ['127.0.0.1'] : $addresses,
        );

        return new LetterboxdWebScrapper(new SafeHttpClient(
            new UrlValidator($dnsResolver),
            [],
            ['handler' => HandlerStack::create($handler)],
            false,
        ));
    }
}
