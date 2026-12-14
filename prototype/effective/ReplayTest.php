<?php

declare(strict_types=1);

namespace App\Tests\Replay;

use App\Entity\FetchResponse;
use App\Entity\Listing;
use App\Entity\ListingDetail;
use App\Entity\SourcePlace;
use App\Listing\Effective;
use App\Source\DetailData;
use App\Tests\Factory\FetchResponseFactory;
use App\Tests\Factory\ListingDataFactory;
use App\Tests\Factory\SourcePlaceFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * One listing, two list responses and one detail response, applied in every order that a replay can take, and
 * then the detail response parsed again by a changed parser that leaves rooms empty (Index's studio rule).
 */
final class ReplayTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private SourcePlace $place;
    /** @var array<string, FetchResponse> */
    private array $responses;
    private int $listingId;

    /** @return iterable<string, list<string>> */
    public static function orders(): iterable
    {
        foreach ([['D1', 'L2', 'L1'], ['D1', 'L1', 'L2'], ['L2', 'D1', 'L1'], ['L2', 'L1', 'D1'], ['L1', 'D1', 'L2'], ['L1', 'L2', 'D1']] as $order) {
            yield 'L1 then '.implode(', ', $order) => $order;
        }
    }

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->place = SourcePlaceFactory::createOne();
        foreach (['L1' => '10:00', 'D1' => '11:00', 'L2' => '12:00'] as $name => $time) {
            $this->responses[$name] = FetchResponseFactory::createOne(['fetchedAt' => new \DateTimeImmutable("2026-12-13 $time UTC")]);
        }
    }

    #[DataProvider('orders')]
    public function testTheReaderGetsTheSameValuesInEveryOrder(string ...$order): void
    {
        $this->apply('L1');
        foreach ($order as $response) {
            $this->apply($response);
        }
        self::assertSame(['rooms' => 3.0, 'floor' => 5.0], $this->effective(), 'after all three: the detail wins for rooms and floor');

        $this->apply('D1 v2');
        self::assertSame(['rooms' => 2.5, 'floor' => 5.0], $this->effective(), 'after the detail parser changed: rooms fall back to the latest list');
    }

    private function apply(string $name): void
    {
        $place = $this->em->find(SourcePlace::class, $this->place->id);
        $listing = isset($this->listingId) ? $this->em->find(Listing::class, $this->listingId) : null;
        $response = $this->em->find(FetchResponse::class, $this->responses[substr($name, 0, 2)]->id);
        \assert(null !== $place && null !== $response);
        if (str_starts_with($name, 'L')) {
            $data = ListingDataFactory::createOne(['externalId' => 'X', 'rooms' => 'L1' === $name ? 2.0 : 2.5, 'floor' => 'L1' === $name ? 3.0 : null, 'floorTo' => 'L1' === $name ? 3.0 : null]);
            null === $listing ? $this->em->persist($listing = new Listing($place, $data, $response)) : $listing->observe($place, $data, $response);
        } else {
            \assert(null !== $listing);
            $data = new DetailData(rooms: 'D1' === $name ? 3.0 : null, floor: 5.0, floorTo: 5.0);
            if (method_exists($listing, 'observeDetail')) {
                $listing->observeDetail($data, $response);
            } else {
                $detail = $this->em->getRepository(ListingDetail::class)->findOneBy(['listing' => $listing]);
                null === $detail ? $this->em->persist(new ListingDetail($listing, $data, $response)) : $detail->observe($data, $response);
            }
        }
        $this->em->flush();
        $this->listingId = $listing->id ?? throw new \LogicException();
        $this->em->clear();
    }

    /** @return array{rooms: mixed, floor: mixed} */
    private function effective(): array
    {
        $connection = $this->em->getConnection();
        $row = match (true) {
            class_exists('App\Entity\ListingEffective') => $connection->fetchAssociative('SELECT rooms, floor FROM listing_effective WHERE id = ?', [$this->listingId]),
            class_exists(Effective::class) => $this->em->createQuery('SELECT '.Effective::ROOMS.' AS rooms, '.Effective::FLOOR.' AS floor FROM '.Listing::class.' l'.(class_exists(ListingDetail::class) ? ' LEFT JOIN '.ListingDetail::class.' d WITH d.listing = l' : '').' WHERE l.id = :id')->setParameter('id', $this->listingId)->getSingleResult(),
            default => $connection->fetchAssociative('SELECT rooms, floor FROM listing WHERE id = ?', [$this->listingId]),
        };
        \assert(\is_array($row));

        return ['rooms' => $row['rooms'], 'floor' => $row['floor']];
    }
}
