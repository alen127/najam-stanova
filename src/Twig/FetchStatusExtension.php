<?php

declare(strict_types=1);

namespace App\Twig;

use App\Fetch\RunOutcome;
use App\Repository\FetchRunRepository;
use App\Source\DetailAdapterInterface;
use App\Source\Source;
use App\Source\SourceAdapterInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceProviderInterface;
use Twig\Attribute\AsTwigFunction;

final readonly class FetchStatusExtension
{
    public function __construct(
        private FetchRunRepository $runs,
        private ClockInterface $clock,
        /** @var ServiceProviderInterface<SourceAdapterInterface> by the value of their Source */
        #[AutowireLocator(SourceAdapterInterface::class)]
        private ServiceProviderInterface $adapters,
    ) {
    }

    /** @return list<array{source: Source, age: string, warnings: list<string>}> */
    #[AsTwigFunction('fetch_statuses')]
    public function statuses(): array
    {
        $now = $this->clock->now();
        $rows = $this->runs->statusBySource($now);
        $statuses = [];
        foreach (Source::cases() as $source) {
            $row = $rows[$source->value] ?? null;
            $warnings = match ($row['latest'] ?? null) {
                RunOutcome::Blocked->value => ['Izvor je blokirao dohvat oglasa.'],
                RunOutcome::Failed->value => ['Zadnji dohvat oglasa nije uspio.'],
                default => [],
            };
            $last = $row['last_ok'] ?? null;
            if (null === $last) {
                $age = 'bez podataka';
                $warnings[] = 'Još nema uspješnog dohvata oglasa.';
            } else {
                $seconds = $now->getTimestamp() - self::timestamp($last);
                $age = self::age($seconds);
                if ($seconds > 7200) {
                    $warnings[] = 'Oglasi nisu ažurirani više od 2 sata.';
                }
            }
            if (($row['stalled'] ?? 0) > 0) {
                $warnings[] = 'Dohvat nije završen već više od 2 sata.';
            }
            $blocked = $row['blocked_at'] ?? null;
            if (null !== $blocked && $this->adapters->get($source->value) instanceof DetailAdapterInterface) {
                $remaining = self::timestamp($blocked) + 3600 - $now->getTimestamp();
                if ($remaining > 0) {
                    $warnings[] = \sprintf('Dohvat detalja pauziran je još %d min.', ceil($remaining / 60));
                }
            }
            $statuses[] = ['source' => $source, 'age' => $age, 'warnings' => $warnings];
        }

        return $statuses;
    }

    private static function timestamp(string $utc): int
    {
        return new \DateTimeImmutable($utc, new \DateTimeZone('UTC'))->getTimestamp();
    }

    private static function age(int $seconds): string
    {
        $minutes = intdiv($seconds, 60);
        if ($minutes < 1) {
            return 'upravo';
        }
        if ($minutes < 60) {
            return "prije $minutes min";
        }

        return \sprintf('prije %d h %02d min', intdiv($minutes, 60), $minutes % 60);
    }
}
