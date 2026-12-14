<?php

declare(strict_types=1);

namespace App\Command;

use App\Archive\ResponseArchive;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('app:archive:purge', 'Delete the bodies of archived responses older than the retention, and keep their rows')]
final readonly class PurgeArchiveCommand
{
    public function __construct(
        private ResponseArchive $archive,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $io->success(\sprintf('%d response bodies purged.', $this->archive->purge($this->clock->now())));

        return Command::SUCCESS;
    }
}
