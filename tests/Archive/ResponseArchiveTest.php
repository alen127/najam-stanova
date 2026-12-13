<?php

declare(strict_types=1);

namespace App\Tests\Archive;

use App\Doctrine\Managers;
use App\Entity\FetchResponse;
use App\Entity\FetchRun;
use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Source\ArchiveUnreadable;
use App\Source\FetchMode;
use App\Source\RawResponse;
use App\Source\ResponseArchive;
use App\Source\Source;
use App\Tests\Doctrine\TestSchema;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class ResponseArchiveTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private EntityManagerInterface $em;
    private ResponseArchive $archive;
    private string $dir;
    private int $runId;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->archive = self::getContainer()->get(ResponseArchive::class);
        $this->dir = self::getContainer()->getParameter('app.archive.dir');
        new Filesystem()->remove($this->dir);

        TestSchema::recreate($this->em);
        $zagreb = new Location(LocationKind::County, 'Grad Zagreb', 'osm:r226224');
        $place = new SourcePlace(Source::Oglasnik, '7442', 'Grad Zagreb', null, $zagreb, watched: true);
        $run = new FetchRun($place, FetchMode::Newest, 1, new \DateTimeImmutable('2026-12-13 14:59 UTC'));
        array_map($this->em->persist(...), [$zagreb, $place, $run]);
        $this->em->flush();
        $this->runId = $run->id ?? throw new \LogicException();
    }

    public function testAStoredResponseReadsBackByteForByte(): void
    {
        $page = (string) file_get_contents(\dirname(__DIR__, 2).'/prototype/out/cities/zagreb/oglasnik-list.html');
        $raw = new RawResponse('https://www.oglasnik.hr/stanovi-najam?page=1', 200, ['content-type' => ['text/html; charset=utf-8']], $page);

        $response = $this->store($raw, '2026-12-13 15:00 UTC');
        $this->em->clear();
        $read = $this->archive->read($this->find($response));

        self::assertSame([$raw->url, $raw->status, $raw->headers], [$read->url, $read->status, $read->headers]);
        self::assertTrue($page === $read->body, 'The body reads back byte for byte.');
        self::assertTrue($page === gzdecode((string) file_get_contents($this->path('2026-12-13', $page))), 'The file is the body, gzipped.');
    }

    public function testSetCookieIsNotStored(): void
    {
        $response = $this->store(new RawResponse('https://example.invalid/', 200, [
            'content-type' => ['text/html'],
            'Set-Cookie' => ['session=secret; HttpOnly'],
            'set-cookie' => ['tracking=secret'],
        ], 'body'), '2026-12-13 15:00 UTC');

        self::assertSame(['content-type' => ['text/html']], $this->find($response)->headers);
        self::assertSame(0, $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM fetch_response WHERE headers LIKE '%cookie%' OR headers LIKE '%secret%'"));
    }

    public function testOnlyTheOwnerCanReadTheArchive(): void
    {
        new Filesystem()->mkdir($this->dir.'/oglasnik', 0755);

        $this->store(new RawResponse('https://example.invalid/', 200, [], 'body'), '2026-12-13 15:00 UTC');

        $mode = static fn (string $path): string => substr(\sprintf('%o', fileperms($path)), -4);
        self::assertSame('0600', $mode($this->path('2026-12-13', 'body')));
        self::assertSame(['0700', '0700', '0700'], array_map($mode, [$this->dir, $this->dir.'/oglasnik', $this->dir.'/oglasnik/2026-12-13']));
    }

    public function testAFolderUnderPublicIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ResponseArchive(self::getContainer()->get(Managers::class), new Filesystem(), \dirname(__DIR__, 2).'/public/responses', 30);
    }

    public function testADamagedFileIsReplacedWhenItsBodyComesAgain(): void
    {
        new Filesystem()->dumpFile($this->path('2026-12-13', 'body'), (string) gzencode('not that body'));

        $response = $this->store(new RawResponse('https://example.invalid/', 200, [], 'body'), '2026-12-13 15:00 UTC');

        self::assertSame('body', gzdecode((string) file_get_contents($this->path('2026-12-13', 'body'))));
        self::assertSame('body', $this->archive->read($response)->body);
    }

    public function testABodyDamagedAfterStoringCannotBeRead(): void
    {
        $response = $this->store(new RawResponse('https://example.invalid/', 200, [], 'body'), '2026-12-13 15:00 UTC');
        new Filesystem()->dumpFile($this->path('2026-12-13', 'body'), 'damaged');

        $this->expectException(ArchiveUnreadable::class);

        $this->archive->read($response);
    }

    public function testAResponseFetchedAfterMidnightInZagrebIsFiledUnderTheUtcDay(): void
    {
        $response = $this->store(new RawResponse('https://example.invalid/', 200, [], 'night'), '2026-12-15 00:25 Europe/Zagreb');
        $this->em->clear();
        $response = $this->find($response);

        self::assertSame('2026-12-14 23:25:00 UTC', $response->fetchedAt->format('Y-m-d H:i:s T'));
        self::assertFileExists($this->path('2026-12-14', 'night'));
        self::assertSame('night', $this->archive->read($response)->body);
    }

    public function testPurgeRemovesTheBodiesOfOldDaysAndKeepsTheirRows(): void
    {
        $old = $this->store(new RawResponse('https://example.invalid/', 200, [], 'old'), '2026-12-13 15:00 UTC');
        $night = $this->store(new RawResponse('https://example.invalid/', 200, [], 'night'), '2026-12-15 00:25 Europe/Zagreb');
        $kept = $this->store(new RawResponse('https://example.invalid/', 200, [], 'kept'), '2026-12-15 00:10 UTC');

        // 30 days before the start of 14 January is the start of 15 December.
        self::assertSame(2, $this->archive->purge(new \DateTimeImmutable('2027-01-14 12:00 UTC')));
        self::assertSame(0, $this->archive->purge(new \DateTimeImmutable('2027-01-14 12:05 UTC')), 'A second purge finds nothing.');

        $this->em->clear();
        self::assertSame(
            [[$old->id, '2027-01-14 12:00:00'], [$night->id, '2027-01-14 12:00:00'], [$kept->id, null]],
            $this->em->getConnection()->fetchAllNumeric('SELECT id, purged_at FROM fetch_response ORDER BY id'),
        );
        self::assertFileDoesNotExist($this->path('2026-12-13', 'old'));
        self::assertFileDoesNotExist($this->path('2026-12-14', 'night'));
        self::assertSame('kept', $this->archive->read($this->find($kept))->body);
        $this->expectException(ArchiveUnreadable::class);
        $this->archive->read($this->find($old));
    }

    public function testThePurgeCommandUsesTheRetentionOfThirtyDays(): void
    {
        self::mockTime('2027-01-14 12:00 UTC');
        $this->store(new RawResponse('https://example.invalid/', 200, [], 'old'), '2026-12-14 23:59 UTC');
        $this->store(new RawResponse('https://example.invalid/', 200, [], 'new'), '2026-12-15 00:00 UTC');

        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('app:archive:purge'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('1 response bodies purged', $tester->getDisplay());
        self::assertSame([[null], ['2027-01-14 12:00:00']], $this->em->getConnection()->fetchAllNumeric('SELECT purged_at FROM fetch_response ORDER BY fetched_at DESC'));
    }

    private function store(RawResponse $raw, string $fetchedAt): FetchResponse
    {
        return $this->find($this->archive->store($this->runId, $raw, new \DateTimeImmutable($fetchedAt)));
    }

    private function find(FetchResponse|int $response): FetchResponse
    {
        $id = $response instanceof FetchResponse ? $response->id : $response;

        return $this->em->find(FetchResponse::class, $id) ?? throw new \LogicException("No response $id.");
    }

    private function path(string $day, string $body): string
    {
        return \sprintf('%s/oglasnik/%s/%s.gz', $this->dir, $day, hash('sha256', $body));
    }
}
