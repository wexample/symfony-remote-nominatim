<?php

namespace Wexample\SymfonyRemoteNominatim\Service;

use RuntimeException;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\PhpRemote\Class\RemoteStatus;
use Wexample\PhpRemote\Interface\RateLimiterInterface;
use Wexample\SymfonyGeo\Class\GeoPoint;
use Wexample\SymfonyGeo\Interface\GeocoderInterface;
use Wexample\SymfonyGeo\Interface\PostalAddressInterface;
use Wexample\SymfonyRemote\Class\AbstractHttpRemote;
use Wexample\SymfonyRemoteNominatim\Exception\NominatimException;

/**
 * symfony-geo's geocoder backed by Nominatim, OpenStreetMap's: a self-hosted
 * instance, or the public one within its usage policy (one request a second, a
 * user agent that says who asks). The address is sent as a structured query,
 * field by field, and the best match is kept. Its health (GET /status) is checked
 * as a remote.
 *
 * Against the public instance, requests wait their turn on the rate limiter,
 * one a second for every process of the app; a self-hosted one is asked as
 * fast as it answers.
 *
 * A service out of reach, or refusing the search, raises a NominatimException;
 * asked without its URL, a RemoteNotConfiguredException.
 */
class NominatimClient extends AbstractHttpRemote implements GeocoderInterface
{
    public const string KEY = 'nominatim';

    public const string PUBLIC_HOST = 'nominatim.openstreetmap.org';

    /**
     * How long an address no match was found for is not asked again. Short:
     * the address is likely being corrected, and a new spelling is a new
     * question anyway.
     */
    public const int UNPLACED_TTL = 3600;

    /**
     * @param RateLimiterInterface|null $rateLimiter the public instance's quota, left aside for any other
     */
    public function __construct(
        HttpClientInterface $httpClient,
        private readonly ?string $baseUrl = null,
        string $userAgent = 'wexample-symfony-remote-nominatim',
        private readonly ?string $email = null,
        private readonly ?CacheInterface $cache = null,
        ?RateLimiterInterface $rateLimiter = null,
        ClientOptions $options = new ClientOptions(),
    ) {
        parent::__construct(
            $httpClient,
            $options,
            ['User-Agent' => $userAgent],
            // Told apart when the client is built rather than the container: the URL is most often an environment variable.
            self::PUBLIC_HOST === parse_url((string) $baseUrl, PHP_URL_HOST) ? $rateLimiter : null,
        );
    }

    public function getKey(): string
    {
        return self::KEY;
    }

    public function getLabel(): string
    {
        return 'Nominatim';
    }

    protected function probe(): RemoteStatus
    {
        // A Nominatim still importing its data answers, but with a non-zero status.
        return $this->ask('/status', ['format' => 'json'], static fn (ResponseInterface $response): RemoteStatus => 200 === $response->getStatusCode() && 0 === ($response->toArray(false)['status'] ?? null)
            ? RemoteStatus::up()
            : RemoteStatus::down('HTTP '.$response->getStatusCode().': '.$response->getContent(false)));
    }

    protected function getUnconfiguredReason(): ?string
    {
        return '' === (string) $this->baseUrl ? 'No Nominatim URL (wexample_symfony_remote_nominatim.url).' : null;
    }

    protected function createException(
        string $message,
        ?Throwable $previous = null
    ): RuntimeException {
        return new NominatimException($message, $previous);
    }

    public function geocode(PostalAddressInterface $address): ?GeoPoint
    {
        $query = array_filter([
            'street' => trim(strtok((string) $address->getPostalAddress(), "\r\n") ?: ''),
            'postalcode' => $address->getPostCode(),
            'city' => $address->getCity(),
            'countrycodes' => strtolower((string) $address->getCountry()?->getIsoAlpha2Code()),
        ]);

        // A country alone is no address: it would pin the middle of the country.
        if ([] === array_diff_key($query, ['countrycodes' => true])) {
            return null;
        }

        if (null === $this->cache) {
            return $this->search($query);
        }

        // Only what found no match is kept: a point found is written on the
        // address, which is not asked again. An address that cannot be placed
        // would otherwise be asked at each save, a second of the public
        // instance's quota every time.
        return $this->cache->get(
            'wexample_remote_nominatim_'.hash('xxh128', $this->baseUrl."\0".json_encode($query)),
            function (ItemInterface $item, bool &$save) use ($query): ?GeoPoint {
                $point = $this->search($query);

                if (null === $point) {
                    $item->expiresAfter(self::UNPLACED_TTL);
                } else {
                    $save = false;
                }

                return $point;
            }
        );
    }

    /**
     * @param array<string, string> $query
     */
    private function search(array $query): ?GeoPoint
    {
        return $this->ask('/search', [...$query, 'format' => 'jsonv2', 'limit' => 1], static function (ResponseInterface $response): ?GeoPoint {
            if (200 !== $response->getStatusCode()) {
                throw new NominatimException('Nominatim refused the search (HTTP '.$response->getStatusCode().'): '.$response->getContent(false));
            }

            $match = $response->toArray()[0] ?? null;

            return $match ? new GeoPoint((float) $match['lat'], (float) $match['lon']) : null;
        });
    }

    /**
     * @template T
     *
     * @param array<string, mixed>           $query
     * @param callable(ResponseInterface): T $read
     *
     * @return T
     */
    private function ask(
        string $path,
        array $query,
        callable $read
    ): mixed {
        $this->assertConfigured();

        return $this->request('GET', rtrim((string) $this->baseUrl, '/').$path, [
            'query' => array_filter([...$query, 'email' => $this->email]),
        ], $read);
    }
}
