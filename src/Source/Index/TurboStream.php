<?php

declare(strict_types=1);

namespace App\Source\Index;

/**
 * Reads the "turbo-stream" format of React Router's single fetch, as decode() of the npm package turbo-stream 2.4 does
 * (dist/unflatten.js). The first line is one flat JSON array, and the value at index 0 is the result. An object is
 * {"_<index of the key>": <index of the value>}, an array lists the indexes of its items, and an array that starts
 * with a string is a typed value. Each later line settles a promise: "P<id>:" resolves it, "E<id>:" rejects it, and
 * its values continue the indexes of the lines before it.
 *
 * PHP has no Date, Map, Set or Promise, so a date is an ISO 8601 string in UTC, a Map or a Set is an array, and a
 * promise is its value, or null while it is not settled. An error is ['__error' => message, 'type' => name], and
 * the value of a plugin, such as React Router's SingleFetchRedirect, is ['__plugin' => name, 'args' => list].
 */
final class TurboStream
{
    private const array SPECIAL = [-1 => null, -2 => \NAN, -3 => -\INF, -4 => -0.0, -5 => null, -6 => \INF, -7 => null];

    /** @var list<mixed> the values of every line, in one list as the indexes count them */
    private array $values = [];
    /** @var array<int, int> by promise id: the index of its value, or of its error */
    private array $settled = [];
    /** @var array<int, mixed> */
    private array $hydrated = [];

    private function __construct()
    {
    }

    /** @throws \UnexpectedValueException|\JsonException when the body is not a turbo-stream */
    public static function decode(string $body): mixed
    {
        $stream = new self();
        $lines = array_values(array_filter(explode("\n", $body), static fn (string $line): bool => '' !== $line));
        // @phpstan-ignore app.json (a line is a flat list of values that point to each other by index: no class can type it)
        $root = $stream->append(json_decode($lines[0] ?? throw new \UnexpectedValueException('The turbo-stream is empty.'), true, flags: \JSON_THROW_ON_ERROR));
        foreach (\array_slice($lines, 1) as $line) {
            if (1 !== preg_match('/^[PE](\d+):(.+)$/s', $line, $match)) {
                throw new \UnexpectedValueException(\sprintf('A turbo-stream line starts with "%s".', substr($line, 0, 20)));
            }
            // @phpstan-ignore app.json (as the first line)
            $stream->settled[(int) $match[1]] = $stream->append(json_decode($match[2], true, flags: \JSON_THROW_ON_ERROR));
        }

        return $stream->hydrate($root);
    }

    /** Adds the values of a line. Returns the index of its first value, or the special value that the line is. */
    private function append(mixed $line): int
    {
        if (\is_int($line) && $line < 0) {
            return $line;
        }
        if (!\is_array($line) || [] === $line || !array_is_list($line)) {
            throw new \UnexpectedValueException('A turbo-stream line is not a list of values.');
        }
        $first = \count($this->values);
        array_push($this->values, ...$line);

        return $first;
    }

    private function hydrate(mixed $index): mixed
    {
        if (!\is_int($index)) {
            throw new \UnexpectedValueException('A turbo-stream reference is not an integer.');
        }
        if ($index < 0) {
            return \array_key_exists($index, self::SPECIAL) ? self::SPECIAL[$index] : throw new \UnexpectedValueException("No special value $index.");
        }
        if (\array_key_exists($index, $this->hydrated)) {
            return $this->hydrated[$index];
        }
        if (!\array_key_exists($index, $this->values)) {
            throw new \UnexpectedValueException("No turbo-stream value at $index.");
        }
        $value = $this->values[$index];
        // A value that contains itself: a PHP array cannot, so the inner reference is null.
        $this->hydrated[$index] = null;

        return $this->hydrated[$index] = match (true) {
            !\is_array($value), [] === $value => $value,
            array_is_list($value) && \is_string($value[0]) => $this->typed($value[0], \array_slice($value, 1)),
            array_is_list($value) => array_map($this->hydrate(...), $value),
            default => $this->object($value),
        };
    }

    /** @param list<mixed> $args */
    private function typed(string $type, array $args): mixed
    {
        return match ($type) {
            'D' => self::date($args[0] ?? null),
            'B', 'U', 'Y' => $args[0] ?? null,
            'R' => \sprintf('/%s/%s', self::string($args[0] ?? null), self::string($args[1] ?? '')),
            'S' => array_map($this->hydrate(...), $args),
            'M' => $this->map($args),
            'N' => \is_array($args[0] ?? null) ? $this->object($args[0]) : throw new \UnexpectedValueException('A null-prototype object is not an object.'),
            'P' => $this->promise($args[0] ?? null),
            'Z' => $this->hydrate($args[0] ?? null),
            'E' => ['__error' => $args[0] ?? null, 'type' => $args[1] ?? null],
            default => ['__plugin' => $type, 'args' => array_map($this->hydrate(...), $args)],
        };
    }

    /**
     * @param array<mixed> $object
     *
     * @return array<mixed>
     */
    private function object(array $object): array
    {
        $hydrated = [];
        foreach ($object as $key => $value) {
            $hydrated[self::key($this->hydrate((int) substr((string) $key, 1)))] = $this->hydrate($value);
        }

        return $hydrated;
    }

    /**
     * @param list<mixed> $pairs a key, its value, the next key...
     *
     * @return array<mixed>
     */
    private function map(array $pairs): array
    {
        $map = [];
        foreach (array_chunk($pairs, 2) as [$key, $value]) {
            $map[self::key($this->hydrate($key))] = $this->hydrate($value);
        }

        return $map;
    }

    /** A rejected promise is its error: turbo-stream sends every rejection as an Error. */
    private function promise(mixed $id): mixed
    {
        return \is_int($id) && isset($this->settled[$id]) ? $this->hydrate($this->settled[$id]) : null;
    }

    /** @param mixed $ms milliseconds since 1970, as JavaScript's Date.getTime() */
    private static function date(mixed $ms): string
    {
        if (!\is_int($ms) && !\is_float($ms)) {
            throw new \UnexpectedValueException('A turbo-stream date is not a number.');
        }

        return new \DateTimeImmutable('@'.\sprintf('%.3F', $ms / 1000))->format('Y-m-d\TH:i:s.v\Z');
    }

    private static function key(mixed $key): string
    {
        return \is_scalar($key) ? (string) $key : throw new \UnexpectedValueException('A turbo-stream key is not a scalar.');
    }

    private static function string(mixed $value): string
    {
        return \is_string($value) ? $value : throw new \UnexpectedValueException('A turbo-stream value is not a string.');
    }
}
