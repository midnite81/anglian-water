<?php

declare(strict_types=1);

namespace Midnite81\AnglianWater\Auth;

use JsonException;
use Midnite81\AnglianWater\Exceptions\AuthenticationFailed;
use SensitiveParameter;

/** @internal */
final readonly class Session
{
    private function __construct(
        #[SensitiveParameter] public string $accessToken,
        #[SensitiveParameter] public ?string $refreshToken,
        #[SensitiveParameter] public string $businessPartnerNumber,
        public int $expiresAt,
    ) {}

    /**
     * Read the account routing claim only from the token endpoint's own response.
     * Access decisions are made by MyAccount, never from these local claims.
     *
     * @param  array<string, mixed>  $response
     */
    public static function fromResponse(
        #[SensitiveParameter] array $response,
        #[SensitiveParameter] ?string $previousRefreshToken = null,
    ): self {
        $access = $response['access_token'] ?? null;
        $refresh = $response['refresh_token'] ?? $previousRefreshToken;
        $lifetime = filter_var($response['expires_in'] ?? null, FILTER_VALIDATE_INT);
        if (! is_string($access) || substr_count($access, '.') !== 2 || ! is_int($lifetime) || $lifetime <= 0
            || ($refresh !== null && (! is_string($refresh) || $refresh === ''))) {
            throw new AuthenticationFailed('The token response was incomplete.');
        }

        $payload = base64_decode(strtr(explode('.', $access)[1], '-_', '+/'), true);
        try {
            $claims = json_decode($payload ?: '{}', true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new AuthenticationFailed('Could not read the MyAccount token.');
        }

        $partner = $claims['extension_business_partner_number'] ?? null;
        if ((! is_string($partner) && ! is_int($partner)) || trim((string) $partner) === '') {
            throw new AuthenticationFailed('The token did not identify a business partner.');
        }

        return new self($access, $refresh, (string) $partner, time() + $lifetime);
    }

    /** @return array{expiresAt: int} */
    public function __debugInfo(): array
    {
        return ['expiresAt' => $this->expiresAt];
    }
}
