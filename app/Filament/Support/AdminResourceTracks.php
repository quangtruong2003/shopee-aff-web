<?php

namespace App\Filament\Support;

use InvalidArgumentException;

/**
 * A source-owned layout value used by both the native Filament configuration
 * and the pure loading projection. No state, record, policy or schema getter.
 */
final readonly class AdminResourceTracks
{
    private function __construct(
        private int|string|array $base,
        private ?array $edit = null,
    ) {}

    public static function fixed(int|string|array $value): self
    {
        return new self($value);
    }

    /**
     * Match an existing lazy operation-dependent columns/span map. Retain
     * lazy string $operation injection for ready rendering, rather than
     * querying an uninitialized Schema::getOperation() while configuring it.
     *
     * @param  array<string, int|string>  $base
     * @param  array<string, int|string>  $edit
     */
    public static function forEdit(array $base, array $edit): self
    {
        if (array_keys($base) !== array_keys($edit)) {
            throw new InvalidArgumentException('Operation variants must have the same breakpoints.');
        }

        return new self($base, $edit);
    }

    /**
     * Preserve the original scalar form; only a varying native breakpoint
     * uses the existing Filament operation-injection mechanism.
     */
    public function nativeValue(): int|string|array
    {
        if ($this->edit === null) {
            return $this->base;
        }

        $map = [];

        foreach ($this->base as $breakpoint => $base) {
            $edit = $this->edit[$breakpoint];
            $map[$breakpoint] = $base === $edit
                ? $base
                : static fn (string $operation): int|string => $operation === 'edit' ? $edit : $base;
        }

        return $map;
    }

    public function nativeColumnsValue(): int|array
    {
        $value = $this->nativeValue();

        if (is_string($value)) {
            throw new InvalidArgumentException('A span value cannot be used as native columns.');
        }

        return $value;
    }

    /** @return array<string, int> */
    public function projectedColumns(string $purpose): array
    {
        $value = $this->resolve($purpose);

        if (is_string($value)) {
            throw new InvalidArgumentException('A span value cannot be projected as columns.');
        }

        // Filament applies scalar column counts at lg and leaves one default track.
        return is_array($value)
            ? ['default' => 1, ...$value]
            : ['default' => 1, 'lg' => $value];
    }

    /** @return array<string, int|string> */
    public function projectedSpan(string $purpose): array
    {
        $value = $this->resolve($purpose);

        if (is_array($value)) {
            return $value;
        }

        // Native columnSpan(int|string) applies at lg and leaves default
        // at one. Our 'full' scalar intentionally calls columnSpanFull()
        // and is therefore the all-breakpoint exception.
        return $value === 'full'
            ? ['default' => 'full']
            : ['default' => 1, 'lg' => $value];
    }

    private function resolve(string $purpose): int|string|array
    {
        return $purpose === 'edit' && $this->edit !== null ? $this->edit : $this->base;
    }
}
