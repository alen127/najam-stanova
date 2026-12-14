<?php

declare(strict_types=1);

namespace App\Source\Oglasnik;

use App\Entity\SourcePlace;
use App\Source\Labels;
use App\Source\ListingData;
use App\Source\ParsedPage;
use App\Source\PlaceRef;
use App\Source\RawResponse;
use App\Source\Source;
use App\Source\SourceAdapter;
use App\Source\SourceBlocked;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\JsonStreamer\StreamReaderInterface;
use Symfony\Component\TypeInfo\Type;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsTaggedItem(Source::Oglasnik->value)]
final class OglasnikAdapter implements SourceAdapter
{
    private const int PAGE_SIZE = 100;
    private const int PLACE_FILTER = 4;
    private const string USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0';

    /** @param StreamReaderInterface<covariant array<string, mixed>> $reader */
    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly StreamReaderInterface $reader,
    ) {
    }

    public function fetchPage(SourcePlace $place, int $page): RawResponse
    {
        $id = $place->externalId ?? throw new \InvalidArgumentException('An Oglasnik place has an id.');
        $query = ['f' => [self::PLACE_FILTER => [$id => 'true']], 'sort' => 'newest'] + ($page > 1 ? ['page' => $page] : []);
        $url = 'https://oglasnik.hr/stanovi-najam?'.http_build_query($query);
        $response = $this->client->request('GET', $url, [
            'headers' => ['User-Agent' => self::USER_AGENT, 'Accept-Language' => 'hr-HR,hr;q=0.9,en;q=0.5'],
            'max_redirects' => 0,
            'timeout' => 30,
        ]);

        return new RawResponse($url, $response->getStatusCode(), $response->getHeaders(false), $response->getContent(false));
    }

    public function parse(RawResponse $response, SourcePlace $place): ParsedPage
    {
        if (200 !== $response->status) {
            throw new SourceBlocked('HTTP '.$response->status);
        }
        // The data is in React "flight" chunks, each a JavaScript string literal.
        $flight = '';
        foreach (\array_slice(explode('self.__next_f.push([1,"', $response->body), 1) as $part) {
            /** @var string $chunk a JSON string literal, or json_decode() throws */
            $chunk = json_decode('"'.substr($part, 0, (int) strpos($part, '"])')).'"', flags: \JSON_THROW_ON_ERROR);
            $flight .= $chunk;
        }
        preg_match_all('#href="(/stanovi-najam/[^"]*-oglas-(\d+))"#', $response->body, $links);
        $urls = array_combine($links[2], $links[1]);

        $items = $skipped = [];
        for ($at = 0; false !== $start = strpos($flight, '"ad":{"id":', $at); $at = $end) {
            $end = self::endOfObject($flight, $start + 5);
            try {
                /** @var Ad $ad */
                $ad = $this->reader->read(substr($flight, $start + 5, $end - $start - 5), Type::object(Ad::class));
                $items[] = $this->item($ad, $urls[$ad->id] ?? throw new \UnexpectedValueException('No link to the ad in the page.'), $place);
            } catch (\Throwable $e) {
                $skipped[] = \sprintf('ad at byte %d: %s', $start, $e->getMessage());
            }
        }
        if ([] === $items && [] === $skipped) {
            throw new \UnexpectedValueException('No "ad" object in the page.');
        }
        preg_match('/"total":(\d+)/', $flight, $total);
        parse_str((string) parse_url($response->url, \PHP_URL_QUERY), $query);
        $page = is_numeric($query['page'] ?? null) ? (int) $query['page'] : 1;

        return new ParsedPage($items, $page * self::PAGE_SIZE >= (int) ($total[1] ?? 0), $skipped);
    }

    private function item(Ad $ad, string $path, SourcePlace $searched): ListingData
    {
        $params = [];
        foreach ($ad->details as $group) {
            foreach ($group->params as $param) {
                $params[$param->slug] = $param->value;
            }
        }
        // `location` is the whole path from the country down, with ids. What follows the searched place is ours to keep.
        $places = null;
        foreach ($ad->location as $location) {
            if (null !== $places) {
                $places[] = new PlaceRef((string) $location->id, $location->name);
            } elseif ((string) $location->id === $searched->externalId) {
                $places = [];
            }
        }
        if (null === $places) {
            throw new \UnexpectedValueException('The ad is not in the place that was searched.');
        }
        $area = isset($params['re_total_area']) ? Labels::area($params['re_total_area']) : null;
        $floor = isset($params['re_floor_number']) ? Labels::floor($params['re_floor_number']) : null;

        return new ListingData(
            externalId: (string) $ad->id,
            url: 'https://oglasnik.hr'.$path,
            title: $ad->title,
            places: $places,
            priceEur: $ad->price->value > 1 ? $ad->price->value : null,
            previousPriceEur: null,
            areaM2: $area > 1 ? $area : null,
            rooms: isset($params['re_flat_room_number']) ? Labels::rooms($params['re_flat_room_number']) : null,
            floor: $floor[0] ?? null,
            floorTo: $floor[1] ?? null,
            lat: null,
            lon: null,
            precision: null,
            privateSeller: 'privatni korisnik' === $ad->user->type,
            photoUrl: ($ad->media[0] ?? null)?->listing,
            // `publish` is not the first publication: it equals `sort_date`, or is some hours before it, also on old ids.
            publishedAt: null,
            bumpedAt: new \DateTimeImmutable('@'.$ad->sortDate),
            // "premium" ads lead the page, out of date order.
            promoted: 'osnovni' !== $ad->product,
        );
    }

    private static function endOfObject(string $json, int $start): int
    {
        $depth = 0;
        for ($i = $start, $length = \strlen($json); $i < $length; ++$i) {
            if ('"' === $json[$i]) {
                for (++$i; '"' !== $json[$i]; ++$i) {
                    '\\' === $json[$i] && ++$i;
                }
            } elseif ('{' === $json[$i]) {
                ++$depth;
            } elseif ('}' === $json[$i] && 0 === --$depth) {
                return $i + 1;
            }
        }

        throw new \UnexpectedValueException('An "ad" object does not end.');
    }
}
