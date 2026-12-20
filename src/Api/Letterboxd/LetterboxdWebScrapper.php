<?php declare(strict_types=1);

namespace Movary\Api\Letterboxd;

use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Movary\Util\SafeHttpClient;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

class LetterboxdWebScrapper
{
    private const string BASE_URL = 'https://boxd.it/';

    private const int MAX_REDIRECTS = 5;

    private array $letterboxdIdToTmdbIdCache = [];

    public function __construct(private readonly SafeHttpClient $httpClient)
    {
    }

    public function scrapeLetterboxIdByDiaryUri(string $letterboxdDiaryUri) : string
    {
        $response = $this->request($letterboxdDiaryUri);
        $responseBodyContent = $response->getBody()->getContents();

        preg_match('/analytic_params\[\'film_id\'] = \'([A-z0-9]+)\'/', $responseBodyContent, $letterboxdIdMatches);
        if (empty($letterboxdIdMatches[1]) === true) {
            throw new RuntimeException('Could not find letterboxd id on page: ' . $letterboxdDiaryUri);
        }

        return $letterboxdIdMatches[1];
    }

    public function scrapeTmdbIdByLetterboxdId(string $letterboxdId) : int
    {
        if (empty($this->letterboxdIdToTmdbIdCache[$letterboxdId]) === false) {
            return $this->letterboxdIdToTmdbIdCache[$letterboxdId];
        }

        $movieUrl = self::BASE_URL . $letterboxdId;

        $response = $this->request($movieUrl);
        $responseBodyContent = $response->getBody()->getContents();

        preg_match('/data-tmdb-id=\"(\d+)\"/', $responseBodyContent, $tmdbIdMatches);
        if (empty($tmdbIdMatches[1]) === true) {
            preg_match('/film_id=\"(\d+)\"/', $responseBodyContent, $tmdbIdMatches);
            if (empty($tmdbIdMatches[1]) === true) {
                throw new RuntimeException('Could not find tmdb id on page: ' . $movieUrl);
            }
        }

        $tmdbId = (int)$tmdbIdMatches[1];

        $this->letterboxdIdToTmdbIdCache[$letterboxdId] = $tmdbId;

        return $tmdbId;
    }

    private function request(string $url) : ResponseInterface
    {
        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; ++$redirects) {
            $response = $this->httpClient->request('GET', $url);
            if (in_array($response->getStatusCode(), [301, 302, 303, 307, 308], true) === false
                || $response->hasHeader('Location') === false) {
                return $response;
            }

            $url = (string)UriResolver::resolve(Utils::uriFor($url), Utils::uriFor($response->getHeaderLine('Location')));
        }

        throw new RuntimeException('Too many Letterboxd redirects.');
    }
}
