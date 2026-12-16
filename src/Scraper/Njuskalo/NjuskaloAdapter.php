<?php

declare(strict_types=1);

namespace App\Scraper\Njuskalo;

use App\Entity\LocationPrecision;
use App\Entity\SourcePlace;
use App\Scraper\Deadline;
use App\Scraper\DetailAdapterInterface;
use App\Scraper\DetailData;
use App\Scraper\Exception\SourceBlockedException;
use App\Scraper\LabelParser;
use App\Scraper\ListingData;
use App\Scraper\Njuskalo\Json\Ad;
use App\Scraper\Njuskalo\Json\DetailDocument;
use App\Scraper\Njuskalo\Json\Included;
use App\Scraper\Njuskalo\Json\ListDocument;
use App\Scraper\Njuskalo\Json\ResourceId;
use App\Scraper\Njuskalo\Json\Token;
use App\Scraper\ParsedPage;
use App\Scraper\PlaceRef;
use App\Scraper\RawResponse;
use App\Scraper\Source;
use App\Scraper\SourceAdapterInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\JsonStreamer\Exception\ExceptionInterface as JsonStreamerException;
use Symfony\Component\JsonStreamer\StreamReaderInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\TypeInfo\Type;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The API of Njuškalo's Android app, as docs/sources/njuskalo.md describes it: an anonymous token, then ad-browse
 * for the list and classified-page for the detail.
 */
#[AsTaggedItem(Source::Njuskalo->value)]
final class NjuskaloAdapter implements SourceAdapterInterface, DetailAdapterInterface
{
    private const string API = 'https://iapi.njuskalo.hr/ccapi';
    private const int PAGE_SIZE = 30;
    private const int FLATS_FOR_RENT = 10920;
    /** The version of the app (7.21.0g) whose requests these are. */
    private const string APP_VERSION = '10005613';
    private const string USER_AGENT = 'Dalvik/2.1.0 (Linux; U; Android 14; Pixel 7 Build/UQ1A.240205.004)';
    private const int SECONDS_BEFORE_TOKEN_EXPIRY = 300;
    private const int TIMEOUT = 30;
    private const array SHOWN_FROM_COLUMNS = ['Lokacija', 'Broj soba', 'Kat', 'Stambena površina', 'Iznos mjesečnog najma', 'Ulica', 'Šifra oglasa', 'Šifra objekta', 'Oglas objavljen', 'Do isteka još', 'Oglas prikazan', 'Oglas spremljen'];

    /** @param StreamReaderInterface<covariant array<string, mixed>> $reader */
    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly StreamReaderInterface $reader,
        private readonly CacheItemPoolInterface $cache,
        #[Target('njuskalo_request')]
        private readonly RateLimiterFactoryInterface $njuskaloRequestLimiter,
        #[Autowire('%env(NJUSKALO_CLIENT_ID)%')]
        private readonly string $clientId,
        #[Autowire('%env(NJUSKALO_CLIENT_SECRET)%')]
        private readonly string $clientSecret,
        #[Autowire('%kernel.secret%')]
        private readonly string $kernelSecret,
        private readonly ClockInterface $clock,
    ) {
    }

    public function fetchPage(SourcePlace $place, int $page): RawResponse
    {
        $id = $place->externalId ?? throw new \InvalidArgumentException('A Njuškalo place has an id.');
        $url = self::API.'/v4/ad-browse?'.http_build_query([
            'page' => ['limit' => self::PAGE_SIZE, 'offset' => ($page - 1) * self::PAGE_SIZE],
            'filter' => ['mainCategoryId' => self::FLATS_FOR_RENT, 'locationIds' => $id],
            'sort' => 'new',
            'include' => 'adListItems.image.variations,badges,category,mainImage.browseVariation,user',
        ]);

        return $this->get($url);
    }

    public function fetchDetail(string $externalId, string $url, \DateTimeImmutable $deadline): RawResponse
    {
        return $this->get(self::API.'/v2/classified-page/'.$externalId.'?include=360View', $deadline);
    }

    public function parse(RawResponse $response, SourcePlace $place): ParsedPage
    {
        $type = $response->headers['content-type'][0] ?? '';
        if (200 !== $response->status || !str_contains($type, 'json') || 1 === preg_match('/captcha|perfdrive/i', $response->body)) {
            throw new SourceBlockedException(\sprintf('HTTP %d, %s', $response->status, '' === $type ? 'no content type' : $type));
        }
        /** @var ListDocument $document */
        $document = $this->reader->read($response->body, Type::object(ListDocument::class));
        $included = [];
        foreach ($document->included as $resource) {
            $included[$resource->type.' '.$resource->id] = $resource;
        }
        $listings = $skipped = [];
        foreach ($document->data as $ad) {
            try {
                $listings[] = self::toListingData($ad, $included, $place);
            } catch (\Throwable $e) {
                $skipped[] = \sprintf('ad %s: %s', $ad->id, $e->getMessage());
            }
        }

        return new ParsedPage($listings, null === $document->links->next, $skipped);
    }

    /**
     * Only a state that the app's code knows is gone (docs/sources/njuskalo.md). No sample has a 404, so a 404
     * is not known to be gone either.
     */
    public function parseDetail(RawResponse $response, string $externalId): DetailData
    {
        $type = $response->headers['content-type'][0] ?? '';
        if (!str_contains($type, 'json') || 1 === preg_match('/captcha|perfdrive/i', $response->body) || \in_array($response->status, [401, 403, 429], true)) {
            throw new SourceBlockedException(\sprintf('HTTP %d, %s', $response->status, '' === $type ? 'no content type' : $type));
        }
        if (200 !== $response->status) {
            throw new \UnexpectedValueException(\sprintf('HTTP %d is not a known answer to a detail request.', $response->status));
        }
        /** @var DetailDocument $document */
        $document = $this->reader->read($response->body, Type::object(DetailDocument::class));
        if ($document->data->id !== $externalId) {
            throw new \UnexpectedValueException(\sprintf('The response is the detail of ad %s.', $document->data->id));
        }
        $gone = match ($state = $document->data->attributes->state) {
            'active' => false,
            'inactive', 'sold', 'deleted' => true,
            default => throw new \UnexpectedValueException(\sprintf('The ad is in the unknown state "%s".', $state)),
        };
        $included = [];
        foreach ($document->included as $resource) {
            $included[$resource->type.' '.$resource->id] = $resource;
        }
        $text = static fn (?ResourceId $id): string => trim($included['text-display-element '.$id?->id]->attributes->label ?? '');
        $attributes = [];
        $rooms = null;
        foreach ($document->included as $resource) {
            if ('key-value-display-element' !== $resource->type) {
                continue;
            }
            $label = rtrim($text($resource->relationships->key['data'] ?? null), ':');
            $value = $text($resource->relationships->value['data'] ?? null);
            if ('Broj soba' === $label) {
                $rooms = LabelParser::parseRooms($value);
            }
            // A vertical group has "• Name" lines, its flags, and "• Name: value" lines. Such a line is an attribute
            // of its own, because two groups are labelled "Grijanje:" and the second holds the bathrooms.
            $vertical = 'vertical' === $resource->attributes->contentMode;
            foreach ($vertical ? explode("\n", $value) : [$value] as $line) {
                $pair = $vertical ? explode(': ', trim(ltrim(trim($line), '•')), 2) : [$line];
                [$name, $line] = 2 === \count($pair) ? $pair : [$label, $pair[0]];
                if ('' !== $line && !\in_array($name, self::SHOWN_FROM_COLUMNS, true)) {
                    $attributes[$resource->id.' '.$name]['label'] = $name;
                    $attributes[$resource->id.' '.$name]['values'][] = $line;
                }
            }
        }
        $photos = [];
        foreach ($included['media-gallery-display-element gallery-'.$externalId]->relationships->mediaItems['data'] ?? [] as $id) {
            $media = $included['mediaItem '.$id->id]->attributes ?? null;
            if (isset($media->mediaType, $media->href) && 'image' === $media->mediaType) {
                $photos[] = $media->href;
            }
        }
        $map = $included['map-classified-list-item '.$externalId]->attributes ?? null;
        $point = $map->coordinates ?? null;
        $point = null !== $point && ListingData::isInCroatia($point->lat, $point->lng) ? $point : null;
        $description = trim($included['text-display-element expandable-text-1']->attributes->label ?? '');

        return new DetailData(
            externalId: $externalId,
            description: '' === $description ? null : $description,
            photos: $photos,
            attributes: array_values($attributes),
            rooms: $rooms,
            lat: $point?->lat,
            lon: $point?->lng,
            precision: null === $point ? null : (false === ($map->isApproximateLocationOnMap ?? null) ? LocationPrecision::Exact : LocationPrecision::Approximate),
            gone: $gone,
        );
    }

    /** @param array<string, Included> $included by "type id" */
    private static function toListingData(Ad $ad, array $included, SourcePlace $searched): ListingData
    {
        $attributes = $ad->attributes;
        $related = static fn (?ResourceId $id): ?Included => null === $id ? null : $included[$id->type.' '.$id->id] ?? null;
        $area = $rooms = $floor = null;
        foreach ($attributes->highlights as $highlight) {
            match ($highlight->id) {
                'livingArea' => $area = LabelParser::parseArea($highlight->label),
                'roomCount' => $rooms = LabelParser::parseRooms($highlight->label),
                default => null,
            };
        }
        foreach ($attributes->abstract as $line) {
            $floor ??= LabelParser::parseFloor($line->value);
        }
        // `location` is the two lowest levels of the site's tree, by name. The second name can hold " - " itself
        // ("Vrbani - Trešnjevka - Jug"), the first never did in 294 names.
        $names = array_reverse(explode(' - ', $attributes->location, 2));
        if (2 === \count($names) && 1 === $searched->depth() && $names[0] !== $searched->name) {
            throw new \UnexpectedValueException('The ad is not in the place that was searched.');
        }
        $places = [];
        foreach (\array_slice($names, 2 === \count($names) ? $searched->depth() : 0) as $name) {
            $places[] = new PlaceRef(null, $name);
        }
        $price = null === $attributes->price ? null : (int) round($attributes->price);
        $image = $related($ad->relationships->mainImage['data'] ?? null);

        return new ListingData(
            externalId: $ad->id,
            url: $attributes->webUrl,
            title: $attributes->title,
            places: $places,
            priceEur: $attributes->isPriceOnRequest || $attributes->hidePrice || $price <= 1 ? null : $price,
            previousPriceEur: null,
            areaM2: $area > 1 ? $area : null,
            rooms: $rooms ?? LabelParser::parseRoomsInTitle($attributes->title),
            floor: $floor[0] ?? null,
            floorTo: $floor[1] ?? null,
            lat: null,
            lon: null,
            precision: null,
            privateSeller: $related($ad->relationships->user['data'] ?? null)?->attributes->isAdOwnerResidentialSeller ?? false,
            photoUrl: null === $image ? null : $related($image->relationships->browseVariation['data'] ?? null)?->attributes->url,
            publishedAt: $attributes->firstCreatedAt,
            bumpedAt: $attributes->createdAt,
            // "new" sorts by createdAt with no paid ad out of order.
            promoted: false,
        );
    }

    private function get(string $url, ?\DateTimeImmutable $deadline = null): RawResponse
    {
        $response = $this->send('GET', $url, [
            'Authorization' => 'Bearer '.$this->accessToken($deadline),
            'Accept' => 'application/vnd.api+json',
            'Content-Type' => 'application/vnd.api+json',
            'X-Client-Application-Version' => self::APP_VERSION,
        ], deadline: $deadline);
        if (401 === $response->getStatusCode()) {
            $this->cache->deleteItem('njuskalo.token');
        }

        return new RawResponse($url, $response->getStatusCode(), $response->getHeaders(false), $response->getContent(false));
    }

    private function accessToken(?\DateTimeImmutable $deadline): string
    {
        $cached = $this->cache->getItem('njuskalo.token');
        if ($cached->isHit() && \is_string($token = $cached->get())) {
            return $token;
        }
        if ('' === $this->clientId || '' === $this->clientSecret) {
            throw new \LogicException('NJUSKALO_CLIENT_ID and NJUSKALO_CLIENT_SECRET are not set.');
        }
        $response = $this->send('POST', self::API.'/v2/token', [
            'Authorization' => 'Basic '.base64_encode($this->clientId.':'.$this->clientSecret),
            'Accept' => 'application/json',
            'Content-Type' => 'application/x-www-form-urlencoded;charset=UTF-8',
        ], 'grant_type=client_credentials', $deadline);
        $token = null;
        if (200 === $response->getStatusCode()) {
            try {
                /** @var Token $token */
                $token = $this->reader->read($response->getContent(false), Type::object(Token::class));
            } catch (JsonStreamerException) {
            }
        }
        if (!isset($token->accessToken, $token->expiresIn)) {
            throw new SourceBlockedException(\sprintf('The token request got HTTP %d, %s.', $response->getStatusCode(), $response->getHeaders(false)['content-type'][0] ?? 'no content type'));
        }
        $this->cache->save($cached->set($token->accessToken)->expiresAfter($token->expiresIn - self::SECONDS_BEFORE_TOKEN_EXPIRY));

        return $token->accessToken;
    }

    /**
     * Sends what the app sends with every request, and the cookies of the earlier responses: the app keeps them.
     *
     * @param array<string, string> $headers
     */
    private function send(string $method, string $url, array $headers, ?string $body = null, ?\DateTimeImmutable $deadline = null): ResponseInterface
    {
        $deadlineOptions = Deadline::waitForLimiter($this->njuskaloRequestLimiter->create(), $this->clock, $deadline, self::TIMEOUT);
        $jar = $this->cache->getItem('njuskalo.cookies');
        /** @var array<string, string> $cookies */
        $cookies = $jar->isHit() ? $jar->get() : [];
        // The app sends the Android ID. One made-up value per installation, the same in every run.
        $headers['X-Fingerprint'] = substr(hash('sha256', 'njuskalo-fingerprint '.$this->kernelSecret), 0, 16);
        $headers['User-Agent'] = self::USER_AGENT;
        if ([] !== $cookies) {
            $headers['Cookie'] = implode('; ', array_map(static fn (string $name, string $value): string => $name.'='.$value, array_keys($cookies), $cookies));
        }
        $response = $this->client->request($method, $url, ['headers' => $headers, 'max_redirects' => 0, 'timeout' => self::TIMEOUT] + $deadlineOptions + (null === $body ? [] : ['body' => $body]));
        foreach ($response->getHeaders(false)['set-cookie'] ?? [] as $setCookie) {
            if (1 === preg_match('/^([^=;\s]+)=([^;]*)/', $setCookie, $m)) {
                $cookies[$m[1]] = $m[2];
            }
        }
        $this->cache->save($jar->set($cookies)->expiresAfter(6 * 3600));

        return $response;
    }
}
