<?php

declare(strict_types=1);

namespace App\Command;

use App\Archive\UnreadableBodyException;
use App\Import\ReparseScope;
use App\Import\ResponseParser;
use App\Repository\FetchResponseRepository;
use App\Scraper\Exception\SourceBlockedException;
use App\Scraper\ParsedPage;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\ServicesResetterInterface;

#[AsCommand('app:responses:parse', 'Parse archived responses again, in the order they were fetched, and update the listings from them')]
final readonly class ParseResponsesCommand
{
    public function __construct(
        private FetchResponseRepository $responses,
        private ResponseParser $parser,
        private ClockInterface $clock,
        private ServicesResetterInterface $resetter,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('The responses that were never parsed')] bool $pending = false,
        #[Option('The responses that the parser failed on, wholly or for some listings')] bool $failed = false,
        #[Option('Every response')] bool $all = false,
    ): int {
        $scope = match ([$pending, $failed, $all]) {
            [true, false, false] => ReparseScope::Pending,
            [false, true, false] => ReparseScope::Failed,
            [false, false, true] => ReparseScope::All,
            default => null,
        };
        if (null === $scope) {
            $io->error('Give one of --pending, --failed and --all.');

            return Command::INVALID;
        }

        $parsed = $skipped = 0;
        $errors = [];
        foreach ($io->progressIterate($this->responses->findToReparse($scope)) as $response) {
            if (null !== $response['purgedAt']) {
                ++$skipped;
                continue;
            }
            try {
                $result = $this->parser->parse($this->responses->find($response['id']) ?? throw new \LogicException(), $this->clock->now());
                if (!$result instanceof ParsedPage) {
                    $errors[$response['id']] = $result->error;
                } elseif ([] !== $result->skipped) {
                    $errors[$response['id']] = implode("\n", $result->skipped);
                } else {
                    ++$parsed;
                }
            } catch (SourceBlockedException|UnreadableBodyException $e) {
                $errors[$response['id']] = $e::class.': '.$e->getMessage();
            }
            // As messenger:consume does between messages. Without it every flush checks all the listings loaded so far, and
            // the debug mode keeps every query.
            $this->resetter->reset();
        }

        $summary = \sprintf('%d parsed, %d failed, %d skipped because retention removed their body.', $parsed, \count($errors), $skipped);
        if ([] !== $errors) {
            $io->listing(array_map(static fn (int $id, string $error): string => "$id: $error", array_keys($errors), $errors));
            $io->error($summary);

            return Command::FAILURE;
        }
        $io->success($summary);

        return Command::SUCCESS;
    }
}
