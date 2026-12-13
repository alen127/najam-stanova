<?php

declare(strict_types=1);

namespace App\Command;

use App\Doctrine\Managers;
use App\Entity\SourcePlace;
use App\Source\FetchList;
use App\Source\RunOutcome;
use App\Source\Source;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

#[AsCommand('app:fetch', 'Fetch the newest listings of a city from a site, archive every response and save the listings')]
final readonly class FetchCommand
{
    public function __construct(
        private Managers $managers,
        private FetchList $list,
        private LockFactory $locks,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The site')] Source $source,
        #[Argument('The city, by its name, such as "zagreb"')] string $city,
        #[Option('The most pages to fetch')] int $pages = 1,
    ): int {
        if ($pages < 1) {
            $io->error('--pages must be 1 or more.');

            return Command::INVALID;
        }
        $place = $this->watchedPlace($source, $city);
        if (null === $place) {
            $io->error(\sprintf('No watched %s place for the city "%s". app:locations:seed creates them.', $source->value, $city));

            return Command::FAILURE;
        }
        // Two runs of one place at a time would read the same watermark and fetch the same pages twice.
        $lock = $this->locks->createLock(\sprintf('app:fetch:%d', $place->id));
        if (!$lock->acquire()) {
            $io->error(\sprintf('Another run of %s is fetching %s.', $source->value, $place->name));

            return Command::FAILURE;
        }
        try {
            $run = $this->list->newest($place, $pages, static fn (): \DateTimeImmutable => new \DateTimeImmutable());
        } finally {
            $lock->release();
        }

        $summary = \sprintf('Run %d of %s %s: %s, %s.', $run->id, $source->value, $place->name, $run->outcome?->value, null === $run->toPage ? 'no page fetched' : 'pages 1 to '.$run->toPage);
        if (\in_array($run->outcome, [RunOutcome::Blocked, RunOutcome::Failed], true)) {
            $io->error([$summary, (string) $run->error]);

            return Command::FAILURE;
        }
        $io->success($summary);

        return Command::SUCCESS;
    }

    private function watchedPlace(Source $source, string $city): ?SourcePlace
    {
        $places = $this->managers->current()->getRepository(SourcePlace::class)->findBy(['source' => $source, 'watched' => true]);
        foreach ($places as $place) {
            if (mb_strtolower($place->location->name) === mb_strtolower($city)) {
                return $place;
            }
        }

        return null;
    }
}
