<?php

declare(strict_types=1);

namespace App\Source\Njuskalo;

use App\Entity\SourcePlace;
use App\Source\Labels;
use App\Source\ListingData;
use App\Source\ParsedPage;
use App\Source\PlaceRef;
use App\Source\RawResponse;
use App\Source\Source;
use App\Source\SourceAdapter;
use App\Source\SourceBlocked;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\JsonStreamer\Exception\ExceptionInterface as JsonStreamerException;
use Symfony\Component\JsonStreamer\StreamReaderInterface;
use Symfony\Component\TypeInfo\Type;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The API of Njuškalo's Android app, as docs/sources/njuskalo.md describes it: an anonymous token, then ad-browse.
 * The token response is a credential and is never returned, so it never reaches the archive.
 */
#[AsTaggedItem(Source::Njuskalo->value)]
final class NjuskaloAdapter implements SourceAdapter
{
    private const string API = 'https://iapi.njuskalo.hr/ccapi';
    private const int PAGE_SIZE = 30;
    private const int FLATS_FOR_RENT = 10920;
    /** The version of the app (7.21.0g) whose requests these are. */
    private const string APP_VERSION = '10005613';
    private const string USER_AGENT = 'Dalvik/2.1.0 (Linux; U; Android 14; Pixel 7 Build/UQ1A.240205.004)';
    /** The API shares ShieldSquare with the website, which blocks at 2 to 3 requests a minute. */
    private const int SECONDS_BETWEEN_REQUESTS = 30;
    /** The token lasts 6 hours. A new one is asked for this long before it ends. */
    private const int TOKEN_MARGIN = 300;

    /** When the last response came, in seconds. */
    private ?float $lastRequestAt = null;

    /** @param StreamReaderInterface<covariant array<string, mixed>> $reader */
    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly StreamReaderInterface $reader,
        private readonly CacheItemPoolInterface $cache,
        private readonly ClockInterface $clock,
        #[Autowire('%env(NJUSKALO_CLIENT_ID)%')]
        private readonly string $clientId,
        #[Autowire('%env(NJUSKALO_CLIENT_SECRET)%')]
        private readonly string $clientSecret,
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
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
        $response = $this->send('GET', $url, [
            'Authorization' => 'Bearer '.$this->token(),
            'Accept' => 'application/vnd.api+json',
            'Content-Type' => 'application/vnd.api+json',
            'X-Client-Application-Version' => self::APP_VERSION,
        ]);
        // The site no longer takes the token. parse() reports the response as a block, and the next run asks for a new one.
        if (401 === $response->getStatusCode()) {
            $this->cache->deleteItem('njuskalo.token');
        }

        return new RawResponse($url, $response->getStatusCode(), $response->getHeaders(false), $response->getContent(false));
    }

    public function parse(RawResponse $response, SourcePlace $place): ParsedPage
    {
        $type = $response->headers['content-type'][0] ?? '';
        if (200 !== $response->status || !str_contains($type, 'json') || 1 === preg_match('/captcha|perfdrive/i', $response->body)) {
            throw new SourceBlocked(\sprintf('HTTP %d, %s', $response->status, '' === $type ? 'no content type' : $type));
        }
        /** @var Page $document */
        $document = $this->reader->read($response->body, Type::object(Page::class));
        $included = [];
        foreach ($document->included as $resource) {
            $included[$resource->type.' '.$resource->id] = $resource;
        }
        $items = $skipped = [];
        foreach ($document->data as $ad) {
            try {
                $items[] = self::item($ad, $included, $place);
            } catch (\Throwable $e) {
                $skipped[] = \sprintf('ad %s: %s', $ad->id, $e->getMessage());
            }
        }

        return new ParsedPage($items, null === $document->links->next, $skipped);
    }

    /** @param array<string, Included> $included by "type id" */
    private static function item(Ad $ad, array $included, SourcePlace $searched): ListingData
    {
        $attributes = $ad->attributes;
        $related = static fn (?ResourceId $id): ?Included => null === $id ? null : $included[$id->type.' '.$id->id] ?? null;
        $area = $rooms = $floor = null;
        foreach ($attributes->highlights as $highlight) {
            match ($highlight->id) {
                'livingArea' => $area = Labels::area($highlight->label),
                // "Soba: 2-2.5" or "Soba: 4+", on the cards of a few agencies.
                'roomCount' => $rooms = Labels::rooms($highlight->label),
                default => null,
            };
        }
        foreach ($attributes->abstract as $line) {
            $floor ??= Labels::floor($line->value);
        }
        // `location` is the two lowest levels of the site's tree, by name. The second name can hold " - " itself
        // ("Vrbani - Trešnjevka - Jug"), the first never did in 294 names. Below a county both names are ours to
        // keep, below a city only the settlement.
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
            // Without a room count on the card, the title is the only source, and a guess. The detail has "Broj soba".
            rooms: $rooms ?? Labels::roomsInTitle($attributes->title),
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

    /** The cached token, or a new one when it ends within TOKEN_MARGIN: at most one token request in 6 hours. */
    private function token(): string
    {
        $item = $this->cache->getItem('njuskalo.token');
        if ($item->isHit() && \is_string($token = $item->get())) {
            return $token;
        }
        if ('' === $this->clientId || '' === $this->clientSecret) {
            throw new \LogicException('NJUSKALO_CLIENT_ID and NJUSKALO_CLIENT_SECRET are not set.');
        }
        $response = $this->send('POST', self::API.'/v2/token', [
            'Authorization' => 'Basic '.base64_encode($this->clientId.':'.$this->clientSecret),
            'Accept' => 'application/json',
            'Content-Type' => 'application/x-www-form-urlencoded;charset=UTF-8',
        ], 'grant_type=client_credentials');
        $token = null;
        if (200 === $response->getStatusCode()) {
            try {
                /** @var Token $token */
                $token = $this->reader->read($response->getContent(false), Type::object(Token::class));
            } catch (JsonStreamerException) {
            }
        }
        if (!isset($token->accessToken, $token->expiresIn)) {
            throw new SourceBlocked(\sprintf('The token request got HTTP %d, %s.', $response->getStatusCode(), $response->getHeaders(false)['content-type'][0] ?? 'no content type'));
        }
        $this->cache->save($item->set($token->accessToken)->expiresAfter($token->expiresIn - self::TOKEN_MARGIN));

        return $token->accessToken;
    }

    /**
     * Sends what the app sends with every request, and the cookies of the earlier responses: the app keeps them.
     *
     * @param array<string, string> $headers
     */
    private function send(string $method, string $url, array $headers, ?string $body = null): ResponseInterface
    {
        if (null !== $this->lastRequestAt) {
            $this->clock->sleep(max(0.0, $this->lastRequestAt + self::SECONDS_BETWEEN_REQUESTS - self::seconds($this->clock->now())));
        }
        $jar = $this->cache->getItem('njuskalo.cookies');
        /** @var array<string, string> $cookies */
        $cookies = $jar->isHit() && \is_array($jar->get()) ? $jar->get() : [];
        // The app sends the Android ID. One made-up value per installation, the same in every run.
        $headers['X-Fingerprint'] = substr(hash('sha256', 'njuskalo-fingerprint '.$this->secret), 0, 16);
        $headers['User-Agent'] = self::USER_AGENT;
        if ([] !== $cookies) {
            $headers['Cookie'] = implode('; ', array_map(static fn (string $name, string $value): string => $name.'='.$value, array_keys($cookies), $cookies));
        }
        $response = $this->client->request($method, $url, ['headers' => $headers, 'max_redirects' => 0, 'timeout' => 30] + (null === $body ? [] : ['body' => $body]));
        foreach ($response->getHeaders(false)['set-cookie'] ?? [] as $setCookie) {
            if (1 === preg_match('/^([^=;\s]+)=([^;]*)/', $setCookie, $m)) {
                $cookies[$m[1]] = $m[2];
            }
        }
        $this->lastRequestAt = self::seconds($this->clock->now());
        $this->cache->save($jar->set($cookies)->expiresAfter(6 * 3600));

        return $response;
    }

    private static function seconds(\DateTimeImmutable $time): float
    {
        return (float) $time->format('U.u');
    }
}
