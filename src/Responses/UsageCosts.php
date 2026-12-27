<?php

declare(strict_types=1);

namespace Midnite81\AnglianWater\Responses;

use Midnite81\AnglianWater\Exceptions\InvalidResponse;
use SensitiveParameter;

final readonly class UsageCosts
{
    private function __construct(
        public ?int $waterPence,
        public ?int $seweragePence,
    ) {}

    /**
     * A missing component is unknown, even if the other component is zero.
     */
    public function totalPence(): ?int
    {
        if ($this->waterPence === null || $this->seweragePence === null) {
            return null;
        }

        return $this->waterPence + $this->seweragePence;
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $result
     */
    public static function fromResult(#[SensitiveParameter] array $result): self
    {
        if (! isset($result['water_cost']) && ! isset($result['sewerage_cost'])) {
            throw new InvalidResponse('No usage charges were returned.');
        }

        return new self(
            self::pence($result['water_cost'] ?? null),
            self::pence($result['sewerage_cost'] ?? null),
        );
    }

    private static function pence(mixed $pounds): ?int
    {
        if ($pounds === null) {
            return null;
        }
        if (! is_numeric($pounds) || ! is_finite((float) $pounds) || abs((float) $pounds) >= PHP_INT_MAX / 200) {
            throw new InvalidResponse('Invalid usage charge.');
        }

        return (int) round((float) $pounds * 100);
    }
}
