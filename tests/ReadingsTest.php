<?php

declare(strict_types=1);

namespace Midnite81\AnglianWater\Tests;

use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Midnite81\AnglianWater\Exceptions\InvalidResponse;
use Midnite81\AnglianWater\Exceptions\RequestFailed;
use Midnite81\AnglianWater\Responses\HourlyReading;
use Midnite81\AnglianWater\Responses\UsageCosts;

it('returns all 24 hourly records without shifting the timestamps, and fetches the matching day of costs', function (): void {
    $records = [];
    foreach (range(23, 0) as $hour) {
        $records[] = ['meters' => [[
            'meter_serial_number' => 'DEMO01',
            'read_at' => sprintf('2026-01-15T%02d:00:00', $hour),
            'consumption' => $hour,
            'read' => '123.456',
        ]]];
    }
    $http = new MockMyAccount(
        MockMyAccount::token(),
        MockMyAccount::json(['result' => ['records' => $records]]),
        MockMyAccount::json(['result' => ['water_cost' => '0.57', 'sewerage_cost' => 0.49]]),
    );
    $client = $http->client();
    $client->refresh('saved');
    $date = new DateTimeImmutable('2026-01-15 13:30:00');
    $readings = $client->hourlyReadings('000123', $date);
    $costs = $client->costs('000123', $date);
    $usagePath = $http->requests[1]->getUri()->getPath();
    $costPath = $http->requests[2]->getUri()->getPath();

    expect($readings)->toHaveCount(24)
        ->and($readings[0])->toBeInstanceOf(HourlyReading::class)
        ->and($readings[0]->readAt->format('H:i'))->toBe('00:00')
        ->and($readings[0]->litres)->toBe(0.0)
        ->and($readings[23]->readAt->format('H:i'))->toBe('23:00')
        ->and($readings[23]->meterSerialNumber)->toBe('DEMO01')
        ->and($readings[23]->meterReadingCubicMetres)->toBe(123.456)
        ->and(array_sum(array_column($readings, 'litres')))->toBe(276.0)
        ->and($costs)->toBeInstanceOf(UsageCosts::class)
        ->and($costs->waterPence)->toBe(57)
        ->and($costs->seweragePence)->toBe(49)
        ->and($costs->totalPence())->toBe(106)
        ->and($usagePath)->toMatch('#^/myaccount/v1/accounts/[a-f0-9]+/usage/smartmeter/frequency/10$#')
        ->and($costPath)->toMatch('#^/myaccount/v1/accounts/[a-f0-9]+/cost/usage/smart$#')
        ->and(explode('/', $usagePath)[4])->not->toBe(explode('/', $costPath)[4])
        ->and($http->query(2))->toBe([
            'frequency' => '10', 'start' => '2026-01-15T00:00:00', 'end' => '2026-01-15T23:00:00',
        ]);
});

it('keeps the cost date range intact with HTML query separators', function (): void {
    $http = new MockMyAccount(MockMyAccount::token(), MockMyAccount::json(['water_cost' => '0.57']));
    $client = $http->client();
    $client->refresh('saved');

    $previous = ini_set('arg_separator.output', '&amp;');
    try {
        $client->costs('000123', new DateTimeImmutable('2026-01-15'));
    } finally {
        ini_set('arg_separator.output', $previous);
    }

    expect($http->query(1))->toBe([
        'frequency' => '10', 'start' => '2026-01-15T00:00:00', 'end' => '2026-01-15T23:00:00',
    ]);
});

it('selects the London date and preserves separate meters, blank hours and zero readings', function (): void {
    $first = ['meter_serial_number' => 'A', 'read_at' => '2026-06-30T23:00:00Z', 'consumption' => 0];
    $other = ['meter_serial_number' => 'B', 'read_at' => '2026-07-01T00:00:00', 'consumption' => '0.25'];
    $rows = [
        ['meters' => [$first, $other]],
        ['meters' => [$first]],
        ['meters' => [array_replace($first, ['read_at' => '2026-07-01T03:00:00+01:00', 'consumption' => 5])]],
        ['meters' => [array_replace($first, ['read_at' => '2026-07-01T23:00:00Z'])]],
    ];
    $http = new MockMyAccount(MockMyAccount::token(), MockMyAccount::json(['result' => $rows]));
    $client = $http->client();
    $client->refresh('mock');
    $readings = $client->hourlyReadings('001', new DateTimeImmutable('2026-07-01'));

    expect($readings)->toHaveCount(3)
        ->and($readings[0]->readAt->format('Y-m-d H:i P'))->toBe('2026-07-01 00:00 +01:00')
        ->and($readings[0]->meterReadingCubicMetres)->toBeNull()
        ->and($readings[1]->meterSerialNumber)->toBe('B')
        ->and($readings[1]->litres)->toBe(0.25)
        ->and($readings[2]->readAt->format('H:i'))->toBe('03:00');
});

it('rejects duplicate readings with conflicting cumulative values in either order', function (array $first, array $second): void {
    $meter = ['meter_serial_number' => 'A', 'read_at' => '2026-01-01T00:00:00Z', 'consumption' => 7];
    $http = new MockMyAccount(MockMyAccount::token(), MockMyAccount::json(['records' => [
        ['meters' => [$meter + $first]],
        ['meters' => [$meter + $second]],
    ]]));
    $client = $http->client();
    $client->refresh('mock');

    expect(fn () => $client->hourlyReadings('001'))
        ->toThrow(InvalidResponse::class, 'Conflicting readings for the same meter and timestamp.');
})->with([
    'zero then missing' => [['read' => 0], []],
    'missing then zero' => [[], ['read' => 0]],
    'explicit null then decimal zero' => [['read' => null], ['read' => '0.000']],
    'different non-zero values' => [['read' => 1], ['read' => 2]],
]);

it('deduplicates equivalent numeric volumes and preserves a cumulative zero', function (): void {
    $meter = ['meter_serial_number' => 'A', 'read_at' => '2026-01-01T00:00:00Z'];
    $http = new MockMyAccount(MockMyAccount::token(), MockMyAccount::json(['records' => [
        ['meters' => [$meter + ['consumption' => 7, 'read' => 0]]],
        ['meters' => [$meter + ['consumption' => '7.00', 'read' => '0.000']]],
    ]]));
    $client = $http->client();
    $client->refresh('mock');
    $readings = $client->hourlyReadings('001');

    expect($readings)->toHaveCount(1)
        ->and($readings[0]->litres)->toBe(7.0)
        ->and($readings[0]->meterReadingCubicMetres)->toBe(0.0);
});

it('checks meter details only on the requested UK date', function (array $invalid): void {
    $response = MockMyAccount::json(['records' => [
        ['meters' => [['read_at' => '2026-06-02T23:00:00Z'] + $invalid]],
        ['meters' => [['read_at' => '2026-06-02T22:00:00Z', 'meter_serial_number' => 'A', 'consumption' => 7]]],
    ]]);
    $http = new MockMyAccount(MockMyAccount::token(), $response, $response, $response);
    $client = $http->client();
    $client->refresh('mock');
    $readings = $client->hourlyReadings('001', new DateTimeImmutable('2026-06-02'));

    expect($readings)->toHaveCount(1)
        ->and($readings[0]->litres)->toBe(7.0)
        ->and($readings[0]->readAt->format('Y-m-d H:i'))->toBe('2026-06-02 23:00')
        ->and(fn () => $client->hourlyReadings('001', new DateTimeImmutable('2026-06-03')))->toThrow(InvalidResponse::class)
        ->and(fn () => $client->hourlyReadings('001'))->toThrow(InvalidResponse::class);
})->with([
    'missing consumption' => [['meter_serial_number' => 'A', 'consumption' => null]],
    'missing serial number' => [['consumption' => 1]],
    'invalid cumulative reading' => [['meter_serial_number' => 'A', 'consumption' => 1, 'read' => 'unknown']],
]);

it('rejects an unreadable timestamp even when filtering by day', function (): void {
    $http = new MockMyAccount(MockMyAccount::token(), MockMyAccount::json(['records' => [
        ['meters' => [['read_at' => 'unknown', 'meter_serial_number' => 'A', 'consumption' => 7]]],
    ]]));
    $client = $http->client();
    $client->refresh('mock');

    expect(fn () => $client->hourlyReadings('001', new DateTimeImmutable('2026-06-02')))
        ->toThrow(InvalidResponse::class, 'Invalid reading timestamp.');
});

it('keeps both occurrences of 01:00 at the end of British Summer Time', function (): void {
    $http = new MockMyAccount(MockMyAccount::token(), MockMyAccount::json(['records' => [
        ['meters' => [['meter_serial_number' => 'A', 'read_at' => '2026-10-25T01:00:00Z', 'consumption' => 3]]],
        ['meters' => [['meter_serial_number' => 'A', 'read_at' => '2026-10-25T00:00:00Z', 'consumption' => 5]]],
    ]]));
    $client = $http->client();
    $client->refresh('mock');
    $readings = $client->hourlyReadings('001');

    expect($readings)->toHaveCount(2)
        ->and($readings[0]->readAt->format('H:i P'))->toBe('01:00 +01:00')
        ->and($readings[1]->readAt->format('H:i P'))->toBe('01:00 +00:00');
});

it('requires an offset for missing or repeated UK clock times', function (string $timestamp): void {
    $http = new MockMyAccount(MockMyAccount::token(), MockMyAccount::json(['records' => [
        ['meters' => [['meter_serial_number' => 'A', 'read_at' => $timestamp, 'consumption' => 3]]],
    ]]));
    $client = $http->client();
    $client->refresh('mock');

    expect(fn () => $client->hourlyReadings('001'))->toThrow(InvalidResponse::class);
})->with([
    'start of spring gap' => '2026-03-29T01:00:00',
    'end of spring gap' => '2026-03-29 01:59:59.999',
    'start of autumn overlap' => '2026-10-25T01:00',
    'end of autumn overlap' => '2026-10-25T01:59:59',
]);

it('keeps unambiguous times and respects explicit offsets at UK clock changes', function (string $timestamp, string $expected): void {
    $http = new MockMyAccount(MockMyAccount::token(), MockMyAccount::json(['records' => [
        ['meters' => [['meter_serial_number' => 'A', 'read_at' => $timestamp, 'consumption' => 3]]],
    ]]));
    $client = $http->client();
    $client->refresh('mock');
    $readings = $client->hourlyReadings('001');

    expect($readings)->toHaveCount(1)
        ->and($readings[0]->readAt->format('Y-m-d H:i P'))->toBe($expected);
})->with([
    'before spring' => ['2026-03-29T00:59', '2026-03-29 00:59 +00:00'],
    'after spring' => ['2026-03-29 02:00', '2026-03-29 02:00 +01:00'],
    'spring UTC' => ['2026-03-29T01:00:00Z', '2026-03-29 02:00 +01:00'],
    'before autumn' => ['2026-10-25T00:59', '2026-10-25 00:59 +01:00'],
    'after autumn' => ['2026-10-25T02:00', '2026-10-25 02:00 +00:00'],
    'first autumn hour' => ['2026-10-25T01:30:00+01:00', '2026-10-25 01:30 +01:00'],
    'second autumn hour' => ['2026-10-25T01:30:00+0000', '2026-10-25 01:30 +00:00'],
]);

it('reports unavailable hours as an empty list without requesting any charges', function (): void {
    $http = new MockMyAccount(MockMyAccount::token(), MockMyAccount::json(['result' => ['records' => []]]));
    $client = $http->client();
    $client->refresh('mock');

    expect($client->hourlyReadings('001'))->toBe([])
        ->and($http->requests)->toHaveCount(2);
});

it('rejects JSON objects in place of reading lists', function (string $json): void {
    $http = new MockMyAccount(MockMyAccount::token(), new Response(200, [], $json));
    $client = $http->client();
    $client->refresh('saved');

    expect(fn () => $client->hourlyReadings('001'))->toThrow(InvalidResponse::class);
})->with([
    'bare object' => '{}',
    'empty result object' => '{"result":{}}',
    'empty records object' => '{"result":{"records":{}}}',
    'empty meters object' => '{"records":[{"meters":{}}]}',
    'numeric record keys' => '{"records":{"0":{"meters":[]}}}',
    'numeric meter keys' => '{"records":[{"meters":{"0":{"meter_serial_number":"A","read_at":"2026-01-02T12:00:00Z","consumption":1}}}]}',
]);

it('accepts genuine empty lists across supported hourly response formats', function (string $json): void {
    $http = new MockMyAccount(MockMyAccount::token(), new Response(200, [], $json));
    $client = $http->client();
    $client->refresh('saved');

    expect($client->hourlyReadings('001'))->toBe([]);
})->with(['[]', '{"result":[]}', '{"records":[]}', '{"result":{"records":[{"meters":[]}]}}']);

it('rejects missing, malformed or conflicting readings instead of reporting fabricated consumption', function (array $rows): void {
    $http = new MockMyAccount(MockMyAccount::token(), MockMyAccount::json(['result' => ['records' => $rows]]));
    $client = $http->client();
    $client->refresh('mock');

    expect(fn () => $client->hourlyReadings('001'))->toThrow(InvalidResponse::class);
})->with([
    'missing meters' => [[[]]],
    'missing volume' => [[['meters' => [['meter_serial_number' => 'A', 'read_at' => '2026-01-01T00:00:00']]]]],
    'invalid date' => [[['meters' => [['meter_serial_number' => 'A', 'read_at' => '2026-02-31T00:00:00', 'consumption' => 20]]]]],
    'conflicting readings' => [[['meters' => [
        ['meter_serial_number' => 'A', 'read_at' => '2026-01-01T00:00:00', 'consumption' => 7],
        ['meter_serial_number' => 'A', 'read_at' => '2026-01-01T00:00:00', 'consumption' => 8],
    ]]]],
]);

it('distinguishes zero charges from a missing component', function (): void {
    $http = new MockMyAccount(
        MockMyAccount::token(), MockMyAccount::json(['result' => ['water_cost' => 0]]),
        MockMyAccount::json(['result' => ['water_cost' => 0, 'sewerage_cost' => 0]]),
    );
    $client = $http->client();
    $client->refresh('mock');
    $day = new DateTimeImmutable('2026-02-01');
    $partial = $client->costs('001', $day);
    $free = $client->costs('001', $day);

    expect($partial->waterPence)->toBe(0)
        ->and($partial->seweragePence)->toBeNull()
        ->and($partial->totalPence())->toBeNull()
        ->and($free->totalPence())->toBe(0);
});

it('fails clearly when a request is refused or a response is invalid', function (Response $response, string $exception): void {
    $http = new MockMyAccount(MockMyAccount::token(), $response);
    $client = $http->client();
    $client->refresh('mock');

    expect(fn () => $client->costs('001', new DateTimeImmutable('2026-02-01')))->toThrow($exception)
        ->and($http->requests)->toHaveCount(2);
})->with([
    'rate limited' => [new Response(429), RequestFailed::class],
    'access denied' => [new Response(403), RequestFailed::class],
    'unavailable' => [new Response(500), RequestFailed::class],
    'unexpected redirect' => [new Response(302, ['Location' => 'https://example.test']), RequestFailed::class],
    'non-JSON' => [new Response(200, [], '<html></html>'), InvalidResponse::class],
    'errors in success response' => [MockMyAccount::json(['result' => ['errors' => [['code' => 1]]]]), InvalidResponse::class],
    'invalid amount' => [MockMyAccount::json(['result' => ['water_cost' => 'unknown']]), InvalidResponse::class],
    'no amounts' => [MockMyAccount::json(['result' => []]), InvalidResponse::class],
]);

it('rejects an empty account number before making any requests', function (): void {
    $http = new MockMyAccount;

    expect(fn () => $http->client()->hourlyReadings(' '))->toThrow(InvalidArgumentException::class)
        ->and($http->requests)->toBeEmpty();
});
