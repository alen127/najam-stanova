<?php

declare(strict_types=1);

namespace App\Scraper\Oglasnik;

use App\Entity\SourcePlace;
use App\Scraper\DetailData;
use App\Scraper\Exception\SourceBlockedException;
use App\Scraper\LabelParser;
use App\Scraper\ListingData;
use App\Scraper\Oglasnik\Json\Ad;
use App\Scraper\Oglasnik\Json\Param;
use App\Scraper\ParsedPage;
use App\Scraper\PlaceRef;
use App\Scraper\RawResponse;
use App\Scraper\Source;
use App\Scraper\SourceAdapterInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\JsonStreamer\StreamReaderInterface;
use Symfony\Component\TypeInfo\Type;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsTaggedItem(Source::Oglasnik->value)]
final class OglasnikAdapter implements SourceAdapterInterface
{
    private const int PAGE_SIZE = 100;
    private const int PLACE_FILTER = 4;
    /** Firefox ESR 153, supported until its successor in 2027 (https://endoflife.date/firefox). A browser past its end of life looks like a bot. */
    private const string USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64; rv:153.0) Gecko/20100101 Firefox/153.0';
    private const array SHOWN_FROM_COLUMNS = ['re_flat_room_number', 're_total_area', 're_floor_number'];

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
            'headers' => ['User-Agent' => self::USER_AGENT, 'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', 'Accept-Language' => 'hr-HR,hr;q=0.8,en-US;q=0.5,en;q=0.3'],
            'max_redirects' => 0,
            'timeout' => 30,
        ]);

        return new RawResponse($url, $response->getStatusCode(), $response->getHeaders(false), $response->getContent(false));
    }

    public function parse(RawResponse $response, SourcePlace $place): ParsedPage
    {
        if (200 !== $response->status) {
            throw new SourceBlockedException('HTTP '.$response->status);
        }
        // The data is in React "flight" chunks, each a JavaScript string literal.
        $flight = '';
        foreach (\array_slice(explode('self.__next_f.push([1,"', $response->body), 1) as $part) {
            /** @var string $chunk */
            $chunk = $this->reader->read('"'.substr($part, 0, (int) strpos($part, '"])')).'"', Type::string());
            $flight .= $chunk;
        }
        preg_match_all('#href="(/stanovi-najam/[^"]*-oglas-(\d+))"#', $response->body, $links);
        $urls = array_combine($links[2], $links[1]);

        $listings = $details = $skipped = [];
        for ($at = 0; false !== $start = strpos($flight, '"ad":{"id":', $at); $at = $end) {
            $end = self::endOfObject($flight, $start + 5);
            try {
                /** @var Ad $ad */
                $ad = $this->reader->read(substr($flight, $start + 5, $end - $start - 5), Type::object(Ad::class));
                $listing = $this->toListingData($ad, $urls[$ad->id] ?? throw new \UnexpectedValueException('No link to the ad in the page.'), $place);
                $details[] = self::toDetailData($ad, $flight);
                $listings[] = $listing;
            } catch (\Throwable $e) {
                $skipped[] = \sprintf('ad at byte %d: %s', $start, $e->getMessage());
            }
        }
        if ([] === $listings && [] === $skipped) {
            throw new \UnexpectedValueException('No "ad" object in the page.');
        }
        preg_match('/"total":(\d+)/', $flight, $total);
        parse_str((string) parse_url($response->url, \PHP_URL_QUERY), $query);
        $page = is_numeric($query['page'] ?? null) ? (int) $query['page'] : 1;

        return new ParsedPage($listings, $page * self::PAGE_SIZE >= (int) ($total[1] ?? 0), $skipped, $details);
    }

    private static function toDetailData(Ad $ad, string $flight): DetailData
    {
        $description = $ad->description;
        if (1 === preg_match('/^\$([0-9a-f]+)$/', $description, $id)) {
            if (1 !== preg_match('/\n'.$id[1].':T([0-9a-f]+),/', $flight, $row, \PREG_OFFSET_CAPTURE)) {
                throw new \UnexpectedValueException('No text row '.$id[1].' in the page.');
            }
            $description = substr($flight, $row[0][1] + \strlen($row[0][0]), (int) hexdec($row[1][0]));
        }
        $attributes = [];
        foreach ($ad->details as $group) {
            foreach ($group->params as $param) {
                $value = self::paramText($param);
                if (null !== $value && str_starts_with($param->slug, 're_') && !\in_array($param->slug, self::SHOWN_FROM_COLUMNS, true)) {
                    $attributes[$param->slug]['label'] ??= $param->name;
                    $attributes[$param->slug]['values'][] = $value;
                }
            }
        }
        $photos = [];
        foreach ($ad->media as $media) {
            // The host of a path such as "/v2/repository/images/..." is not known: the last photo of 2 ads in 10,085.
            if (str_starts_with($media->fullscreen, 'https://')) {
                $photos[] = $media->fullscreen;
            }
        }

        return new DetailData(
            externalId: (string) $ad->id,
            description: '' === trim($description) ? null : trim($description),
            photos: $photos,
            attributes: array_values($attributes),
        );
    }

    private static function paramText(Param $param): ?string
    {
        $text = ltrim($param->formattedText ?? $param->value, ',');

        return match (true) {
            \in_array($text, ['', 'none', '[object Object]'], true) => null,
            'CHECKBOX' === $param->typeId && '1' === $text => 'Da',
            'DATE' === $param->typeId => preg_replace('/^(\d{4})-(\d\d)-(\d\d)$/', '$3.$2.$1.', $text),
            're_energy_certificate' === $param->slug && 1 === preg_match('/^[a-g](\+|_plus)*$/i', $text) => strtoupper(str_replace('_plus', '+', $text)),
            default => $text,
        };
    }

    private function toListingData(Ad $ad, string $path, SourcePlace $searched): ListingData
    {
        $params = [];
        foreach ($ad->details as $group) {
            foreach ($group->params as $param) {
                $params[$param->slug] = $param->value;
            }
        }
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
        $area = isset($params['re_total_area']) ? LabelParser::parseArea($params['re_total_area']) : null;
        $floor = isset($params['re_floor_number']) ? LabelParser::parseFloor($params['re_floor_number']) : null;

        return new ListingData(
            externalId: (string) $ad->id,
            url: 'https://oglasnik.hr'.$path,
            title: $ad->title,
            places: $places,
            priceEur: $ad->price->value > 1 ? $ad->price->value : null,
            previousPriceEur: null,
            areaM2: $area > 1 ? $area : null,
            rooms: isset($params['re_flat_room_number']) ? LabelParser::parseRooms($params['re_flat_room_number']) : null,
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
            promoted: 'osnovni' !== $ad->product,
        );
    }

    private static function endOfObject(string $json, int $start): int
    {
        $depth = 0;
        for ($i = $start, $length = \strlen($json); $i < $length; ++$i) {
            if ('"' === $json[$i]) {
                for (++$i; '"' !== $json[$i]; ++$i) {
                    if ('\\' === $json[$i]) {
                        ++$i;
                    }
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
