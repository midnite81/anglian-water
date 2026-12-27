# Anglian Water for PHP

Read hourly smart meter usage and daily water and sewerage charges from Anglian Water MyAccount. The client works in native PHP and includes an optional Laravel service provider.

I develop and maintain this open-source package as a personal, non-commercial project. You can use it commercially under the [MIT licence](LICENSE).

> **Unofficial integration.** This independent project has no affiliation with, endorsement from or support from Anglian Water. It uses undocumented MyAccount endpoints that can change or stop working without notice. Use it only for accounts you are authorised to access and follow Anglian Water’s terms.

## Data accuracy and liability

Meter readings and costs are for information only. MyAccount data may be delayed, incomplete or inaccurate, and the package may misinterpret readings or miscalculate totals. Usage costs exclude standing charges. Check your official Anglian Water bill for the amount due.

The package is provided “as is” without warranty under the [MIT licence](LICENSE). To the extent permitted by law, the authors and copyright holders accept no liability for losses arising from reliance on these figures. This does not affect your statutory rights.

## Installation

Requires PHP `^8.4` and the OpenSSL extension. Composer installs the HTTP dependencies. Laravel is optional.

Run the following command in your project directory.

```sh
composer require "midnite81/anglian-water:^1.0"
```

## Native PHP

Supply `ANGLIAN_WATER_USER` and `ANGLIAN_WATER_PASS` through the process environment or your application’s secret store. Use your MyAccount email address as the username. The client makes no network requests until you call it.

```php
<?php

declare(strict_types=1);

use Midnite81\AnglianWater\AnglianWaterClient;

require 'vendor/autoload.php';

$client = new AnglianWaterClient(
    username: (string) getenv('ANGLIAN_WATER_USER'),
    password: (string) getenv('ANGLIAN_WATER_PASS'),
);

$client->login();
$accounts = $client->accountNumbers();

if (count($accounts) !== 1) {
    throw new RuntimeException('Select an active account before reading usage.');
}

$account = $accounts[0];
$day = new DateTimeImmutable('yesterday', new DateTimeZone('Europe/London'));
$readings = $client->hourlyReadings($account, $day);

foreach ($readings as $reading) {
    printf("%s   %g L\n", $reading->readAt->format('Y-m-d H:i P'), $reading->litres);
}

$costs = $client->costs($account, $day);
$total = $costs->totalPence();

if ($total !== null) {
    printf("Usage charges for %s   £%.2f\n", $day->format('Y-m-d'), $total / 100);
}
```

`accountNumbers()` returns active account numbers as strings, preserving leading zeroes. If you already know the account number you can pass it directly to `hourlyReadings()` and `costs()` after signing in.

### Verification codes and consent

If MyAccount sometimes asks for a verification code, replace `$client->login()` with a callback. The client invokes it only when challenged. This example is for an interactive CLI.

```php
$client->login(static function (): string {
    fwrite(STDERR, 'Enter the MyAccount verification code > ');

    return trim((string) fgets(STDIN));
});
```

Return the code as a string to preserve leading zeroes. Without a callback a challenge raises `VerificationRequired`. If `ConsentRequired` is raised, review the terms directly in MyAccount before retrying.

### Reusing a session

After signing in, `refreshToken()` returns the current refresh token if one was issued. You can resume the session later without supplying a password.

```php
$client = new AnglianWaterClient();
$client->refresh($savedRefreshToken);

$readings = $client->hourlyReadings($account, $day);
$latestRefreshToken = $client->refreshToken();
```

The client renews expired access tokens in memory and retries a rejected read once on HTTP 401 when a refresh token is available. The service may rotate the token. Save the latest value securely after the last request if you need it for another process. If it expires or is revoked, sign in again. The package does not write credentials, cookies or tokens to disk. Keep tokens, request bodies, cookies and headers out of logs.

If a connection error, HTTP 408, HTTP 429 or a server error interrupts token renewal, the client raises `RequestFailed` and keeps the refresh token. After backing off, repeat the read to retry renewal. If MyAccount rejects the refresh token, the client clears it and raises `AuthenticationFailed`.

## Laravel

Laravel 12 and 13 discover `Midnite81\AnglianWater\Laravel\AnglianWaterServiceProvider` through Composer. Configure `ANGLIAN_WATER_USER` and `ANGLIAN_WATER_PASS` in the application environment. The provider reads `anglian-water.username` and `anglian-water.password` and registers a client scoped to the current request or queue job.

Publishing the configuration is optional.

```sh
php artisan vendor:publish --tag=anglian-water-config
```

Inject the client into a controller, command or job. Resolving it does not sign in. Protect Laravel’s configuration cache because it can contain the configured credentials.

```php
use DateTimeImmutable;
use DateTimeZone;
use Midnite81\AnglianWater\AnglianWaterClient;

final class ReadWaterUsage
{
    public function handle(AnglianWaterClient $client): void
    {
        $client->login();

        $day = new DateTimeImmutable('yesterday', new DateTimeZone('Europe/London'));

        foreach ($client->accountNumbers() as $account) {
            $readings = $client->hourlyReadings($account, $day);
            $costs = $client->costs($account, $day);

            // Store readings by account, meter and timestamp in your application.
        }
    }
}
```

For scheduled jobs, consider resuming a saved session to avoid interactive challenges. If a single job serves multiple MyAccount logins, create a separate client for each login.

## Reading the results

| Method or property | Meaning |
| --- | --- |
| `hourlyReadings($account)` | The available hourly window for all meters on the account, sorted by timestamp. |
| `hourlyReadings($account, $day)` | The same window filtered locally to the supplied calendar date. Older data may be unavailable. |
| `HourlyReading::$readAt` | The provider’s timestamp as a `DateTimeImmutable` in `Europe/London`. Use the offset to distinguish repeated hours. |
| `HourlyReading::$meterSerialNumber` | The meter the reading belongs to. |
| `HourlyReading::$litres` | Consumption in litres for that reading. |
| `HourlyReading::$meterReadingCubicMetres` | Cumulative meter reading in m³ when supplied. |
| `costs($account, $day)` | Account-level usage charges for the day. Request these once per account, even with multiple meters. |
| `UsageCosts::$waterPence` and `UsageCosts::$seweragePence` | Each charge in integer pence. An absent component is `null`. |
| `UsageCosts::totalPence()` | Sum of the two charges, or `null` if either component is missing. Standing charges are excluded. |

Both methods use the date as displayed by the supplied `DateTimeInterface`. Construct dates in `Europe/London` for UK calendar days. The client preserves meter timestamps, including midnight, without shifting the hour.

The client interprets timestamps without an offset as UK local time. If the clocks skip or repeat that time, it raises `InvalidResponse`. Timestamps with an explicit offset or `Z` identify an exact instant and are converted to UK time.

Hourly data requires an eligible smart meter and hourly usage enabled in [MyAccount](https://www.anglianwater.co.uk/global-faq/can-i-view-my-hourly-data-smart-meters). Data can arrive late. An empty or partial day does not establish zero consumption. Check completeness per meter before reporting daily totals and allow for UK clock changes. The client removes identical duplicates and rejects conflicting values at the same meter timestamp.

## Errors and testing

Catch `Midnite81\AnglianWater\Exceptions\AnglianWaterException` for package errors, or handle these subclasses individually.

- `AuthenticationFailed` covers failed sign-in, verification and session renewal. `VerificationRequired` and `ConsentRequired` are more specific subclasses.
- `RequestFailed` covers network failures and unsuccessful API requests. The exception code contains the HTTP status when available. Back off on HTTP 429.
- `InvalidResponse` indicates an unexpected response, missing data or a malformed reading.

Empty credentials and blank account numbers raise `InvalidArgumentException`. Costs are requested separately so a failure to fetch charges does not prevent reading usage.

The constructor accepts an optional PSR-18 `httpClient` for testing. Use a transport that respects redirects as responses. The default Guzzle transport uses a five-second connection timeout and a 30-second request timeout.

```sh
composer install
composer test
composer lint
composer format
```

Pest tests use synthetic data and mocked HTTP responses. They require no Anglian Water account.

## Credits and licence

The MyAccount protocol and shared application parameters are based on the MIT-licensed [pyanglianwater](https://github.com/pantherale0/pyanglianwater) client. The PHP package runs independently of Python. See the [MIT licence](LICENSE) for attribution and licence terms.
