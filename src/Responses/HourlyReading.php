<?php

declare(strict_types=1);

namespace Midnite81\AnglianWater\Responses;

use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeZone;
use Midnite81\AnglianWater\Exceptions\InvalidResponse;
use SensitiveParameter;
use stdClass;

final readonly class HourlyReading
{
    private function __construct(
        public string $meterSerialNumber,
        public DateTimeImmutable $readAt,
        public float $litres,
        public ?float $meterReadingCubicMetres,
    ) {}

    /**
     * @internal
     *
     * @param  list<mixed>|stdClass  $result
     * @return list<self>
     */
    public static function fromResult(#[SensitiveParameter] array|stdClass $result, ?string $day): array
    {
        $records = $result instanceof stdClass ? ($result->records ?? null) : $result;
        if (! is_array($records) || ! array_is_list($records)) {
            throw new InvalidResponse('Expected a list of hourly readings.');
        }

        $zone = new DateTimeZone('Europe/London');
        $readings = [];
        foreach ($records as $record) {
            $meters = $record->meters ?? null;
            if (! is_array($meters)) {
                throw new InvalidResponse('Expected a list of meters in each reading.');
            }

            foreach ($meters as $meter) {
                if (! $meter instanceof stdClass) {
                    throw new InvalidResponse('Invalid meter record.');
                }
                $readAt = self::parseTimestamp($meter->read_at ?? null, $zone);
                if ($day !== null && $readAt->format('Y-m-d') !== $day) {
                    continue;
                }

                $reading = self::fromMeter($meter, $readAt);
                $key = $reading->meterSerialNumber.'@'.$reading->readAt->format('U.u');
                if (isset($readings[$key]) && ! $readings[$key]->hasSameVolumes($reading)) {
                    throw new InvalidResponse('Conflicting readings for the same meter and timestamp.');
                }
                $readings[$key] = $reading;
            }
        }

        usort($readings, static fn (self $a, self $b): int => $a->readAt <=> $b->readAt);

        return $readings;
    }

    private function hasSameVolumes(self $other): bool
    {
        return $this->litres === $other->litres
            && $this->meterReadingCubicMetres === $other->meterReadingCubicMetres;
    }

    private static function fromMeter(#[SensitiveParameter] stdClass $meter, DateTimeImmutable $readAt): self
    {
        $serial = $meter->meter_serial_number ?? null;
        if ((! is_string($serial) && ! is_int($serial)) || trim((string) $serial) === '') {
            throw new InvalidResponse('Missing meter serial number.');
        }

        return new self(
            (string) $serial,
            $readAt,
            self::volume($meter->consumption ?? null),
            isset($meter->read) ? self::volume($meter->read) : null,
        );
    }

    private static function parseTimestamp(#[SensitiveParameter] mixed $timestamp, DateTimeZone $zone): DateTimeImmutable
    {
        if (! is_string($timestamp) || ! preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?$/D', $timestamp)) {
            throw new InvalidResponse('Invalid reading timestamp.');
        }

        try {
            $readAt = new DateTimeImmutable($timestamp, $zone);
        } catch (DateMalformedStringException) {
            throw new InvalidResponse('Invalid reading timestamp.');
        }
        if (DateTimeImmutable::getLastErrors() !== false) {
            throw new InvalidResponse('Invalid reading timestamp.');
        }
        if ($readAt->getTimezone()->getName() === $zone->getName()) {
            self::validateLocalTime($timestamp, $readAt);
        }

        return $readAt->setTimezone($zone);
    }

    /**
     * PHP moves missing local times forward and chooses one offset for repeated times.
     * At the UK autumn change two instants an hour apart have the same clock time.
     */
    private static function validateLocalTime(string $timestamp, DateTimeImmutable $readAt): void
    {
        $localTime = str_replace('T', ' ', substr($timestamp, 0, 16));
        if ($readAt->format('Y-m-d H:i') !== $localTime) {
            throw new InvalidResponse('The reading falls in a missing UK clock hour without a UTC offset.');
        }

        foreach ([-3600, 3600] as $seconds) {
            $other = $readAt->setTimestamp($readAt->getTimestamp() + $seconds);
            if ($other->format('Y-m-d H:i') === $localTime) {
                throw new InvalidResponse('The reading falls in a repeated UK clock hour without a UTC offset.');
            }
        }
    }

    private static function volume(mixed $value): float
    {
        if (! is_numeric($value) || ! is_finite((float) $value)) {
            throw new InvalidResponse('Missing or invalid meter volume.');
        }

        return (float) $value;
    }
}
