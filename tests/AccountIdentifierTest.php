<?php

declare(strict_types=1);

namespace Midnite81\AnglianWater\Tests;

use DateTimeImmutable;
use LogicException;
use Midnite81\AnglianWater\Api\AccountIdentifier;
use Psr\Http\Message\RequestInterface;
use ReflectionClassConstant;

it('preserves partner and account numbers in encrypted MyAccount request paths', function (string $accountNumber): void {
    $http = new MockMyAccount(
        MockMyAccount::token(),
        MockMyAccount::json(['active' => [['account_number' => $accountNumber]]]),
        MockMyAccount::json(['records' => []]),
        MockMyAccount::json(['water_cost' => '0.10']),
    );
    $client = $http->client();
    $client->refresh('saved-token');
    [$account] = $client->accountNumbers();
    $client->hourlyReadings($account);
    $client->costs($account, new DateTimeImmutable('2026-01-15'));

    [, $accounts, $readings, $costs] = $http->requests;
    expect(decodedRequestIdentifier($accounts))->toBe('000001')
        ->and(decodedRequestIdentifier($readings))->toBe($accountNumber)
        ->and(decodedRequestIdentifier($costs))->toBe($accountNumber);
})->with([
    'leading zeroes' => '001230',
    'exactly one cipher block' => '0012345678901234',
]);

/** Read the wire format independently of the encoder, sharing only the protocol passphrase. */
function decodedRequestIdentifier(RequestInterface $request): string
{
    $identifier = explode('/', $request->getUri()->getPath())[4];
    $base64 = hex2bin($identifier);
    $payload = $base64 === false ? false : base64_decode($base64, true);
    if ($payload === false || strlen($payload) < 48 || strlen($payload) % 16 !== 0) {
        throw new LogicException('Expected a 16-byte salt, a 16-byte IV and padded ciphertext.');
    }

    $salt = substr($payload, 0, 16);
    $iv = substr($payload, 16, 16);
    $ciphertext = substr($payload, 32);
    $passphrase = (new ReflectionClassConstant(AccountIdentifier::class, 'PASSPHRASE'))->getValue();
    $key = openssl_pbkdf2($passphrase, $salt, 32, 100, 'sha1');
    $decoded = $key === false ? false : openssl_decrypt($ciphertext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
    if ($decoded === false) {
        throw new LogicException('The MyAccount request identifier could not be decrypted.');
    }

    return $decoded;
}
