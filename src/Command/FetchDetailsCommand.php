<?php

declare(strict_types=1);

namespace App\Command;

use App\Fetch\DetailFetcher;
use App\Fetch\RunOutcome;
use App\Repository\SourcePlaceRepository;
use App\Source\Source;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

#[AsCommand('app:fetch:details', 'Fetch the details of the new listings of a city from a site, each at most once')]
final readonly class FetchDetailsCommand
{
    public function __construct(
        private SourcePlaceRepository $places,
        private DetailFetcher $fetcher,
        private LockFactory $locks,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The site')] Source $source,
        #[Argument('The city, by its name, such as "zagreb"')] string $city,
        #[Option('The most details to ask for')] int $limit = 1,
        #[Option('The time by which every request ends, any date that DateTimeImmutable reads')] string $until = '+1 hour',
    ): int {
        if ($limit < 1) {
            $io->error('--limit must be 1 or more.');

            return Command::INVALID;
        }
        try {
            $deadline = $this->clock->now()->modify($until);
        } catch (\DateMalformedStringException $e) {
            $io->error(\sprintf('--until: %s', $e->getMessage()));

            return Command::INVALID;
        }
        $place = $this->places->findWatched($source, $city);
        if (null === $place) {
            $io->error(\sprintf('No watched %s place for the city "%s". app:locations:seed creates them.', $source->value, $city));

            return Command::FAILURE;
        }
        // The lock of app:fetch: a list run and a detail run of one place never overlap.
        $lock = $this->locks->createLock(\sprintf('app:fetch:%d', $place->id));
        if (!$lock->acquire()) {
            $io->error(\sprintf('Another run of %s is fetching %s.', $source->value, $place->name));

            return Command::FAILURE;
        }
        try {
            $run = $this->fetcher->fetchNew($place, $limit, $deadline);
        } finally {
            $lock->release();
        }

        if (null === $run) {
            $io->success(\sprintf('No detail request due for %s %s.', $source->value, $place->name));

            return Command::SUCCESS;
        }
        $summary = \sprintf('Run %d of %s %s: %s.', $run->id, $source->value, $place->name, $run->outcome?->value);
        if (\in_array($run->outcome, [RunOutcome::Blocked, RunOutcome::Failed], true)) {
            $io->error([$summary, (string) $run->error]);

            return Command::FAILURE;
        }
        $io->success(null === $run->error ? $summary : [$summary, $run->error]);

        return Command::SUCCESS;
    }
}
