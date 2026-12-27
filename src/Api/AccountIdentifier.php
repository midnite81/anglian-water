<?php

declare(strict_types=1);

namespace Midnite81\AnglianWater\Api;

use InvalidArgumentException;
use Midnite81\AnglianWater\Exceptions\RequestFailed;
use SensitiveParameter;

/**
 * Encodes account and business partner IDs in the format required by MyAccount.
 * These shared protocol parameters are only for interoperability with this service.
 *
 * @internal
 */
final class AccountIdentifier
{
    private const string PASSPHRASE = 'd8ssmJ1c$qZq441%nC^u0!P!w96K@RdF';

    public static function encode(#[SensitiveParameter] string $id): string
    {
        if (trim($id) === '') {
            throw new InvalidArgumentException('The account identifier cannot be empty.');
        }

        $salt = random_bytes(16);
        $iv = random_bytes(16);
        $key = hash_pbkdf2('sha1', self::PASSPHRASE, $salt, 100, 32, true);
        $ciphertext = openssl_encrypt($id, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($ciphertext === false) {
            throw new RequestFailed('Could not encode the MyAccount identifier.');
        }

        return bin2hex(base64_encode($salt.$iv.$ciphertext));
    }
}
