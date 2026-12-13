<?php

declare(strict_types=1);

namespace App\Source;

/**
 * A value somewhere in a decoded response. Reading it as a type either gives that type or throws with the path,
 * so a parser says what it expects and a changed format names the field that changed.
 */
final readonly class Node
{
    public function __construct(
        private mixed $value,
        private string $path = '$',
    ) {
    }

    /** The value under these keys. A missing key gives a node that is null. */
    public function at(string|int ...$keys): self
    {
        $value = $this->value;
        foreach ($keys as $key) {
            $value = \is_array($value) ? $value[$key] ?? null : null;
        }

        return new self($value, $this->path.'.'.implode('.', $keys));
    }

    public function isNull(): bool
    {
        return null === $this->value;
    }

    public function string(): string
    {
        return \is_string($this->value) ? $this->value : throw $this->not('a string');
    }

    public function stringOrNull(): ?string
    {
        return null === $this->value ? null : $this->string();
    }

    public function bool(): bool
    {
        return \is_bool($this->value) ? $this->value : throw $this->not('a boolean');
    }

    /** A number, also when the site sends it as text: "64.5", "64.5 m²". */
    public function number(): float
    {
        return match (true) {
            \is_int($this->value), \is_float($this->value) => (float) $this->value,
            \is_string($this->value) && is_numeric(strtok($this->value, ' ')) => (float) $this->value,
            default => throw $this->not('a number'),
        };
    }

    /** An id, which one site sends as a number and another as text. */
    public function id(): string
    {
        return \is_int($this->value) || \is_string($this->value) && '' !== $this->value ? (string) $this->value : throw $this->not('an id');
    }

    /** For an error message: the value when it is short and plain, its type when it is not. Never throws. */
    public function describe(): string
    {
        return \is_int($this->value) || \is_string($this->value) && \strlen($this->value) < 40 ? (string) $this->value : get_debug_type($this->value);
    }

    /** @return list<self> */
    public function items(): array
    {
        if (!\is_array($this->value)) {
            throw $this->not('a list');
        }
        $items = [];
        foreach ($this->value as $key => $item) {
            $items[] = new self($item, $this->path.'.'.$key);
        }

        return $items;
    }

    private function not(string $what): \UnexpectedValueException
    {
        return new \UnexpectedValueException(\sprintf('%s is %s, not %s.', $this->path, get_debug_type($this->value), $what));
    }
}
