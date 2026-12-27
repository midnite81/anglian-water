<?php

declare(strict_types=1);

namespace Midnite81\AnglianWater;

use DateTimeInterface;
use InvalidArgumentException;
use Midnite81\AnglianWater\Api\AccountIdentifier;
use Midnite81\AnglianWater\Api\Transport;
use Midnite81\AnglianWater\Auth\Authenticator;
use Midnite81\AnglianWater\Auth\Session;
use Midnite81\AnglianWater\Exceptions\AuthenticationFailed;
use Midnite81\AnglianWater\Exceptions\InvalidResponse;
use Midnite81\AnglianWater\Exceptions\RequestFailed;
use Midnite81\AnglianWater\Responses\HourlyReading;
use Midnite81\AnglianWater\Responses\UsageCosts;
use Psr\Http\Client\ClientInterface;
use SensitiveParameter;
use SensitiveParameterValue;
use stdClass;

final class AnglianWaterClient
{
    private const string BASE_URL = 'https://apims-waf.awis.systems/myaccount/v1/';

    private const string SUBSCRIPTION_KEY = 'adbc43b29a87404cbc297fe6d7a3d10e';

    private const string HOURLY = '10';

    private readonly Transport $http;

    private readonly Authenticator $authenticator;

    private readonly SensitiveParameterValue $credentials;

    private ?Session $session = null;

    private ?SensitiveParameterValue $pendingRefreshToken = null;

    /**
     * Leave credentials empty when starting with a saved refresh token.
     */
    public function __construct(
        #[SensitiveParameter] ?string $username = null,
        #[SensitiveParameter] ?string $password = null,
        ?ClientInterface $httpClient = null,
    ) {
        $this->credentials = new SensitiveParameterValue([$username, $password]);
        $this->http = new Transport($httpClient);
        $this->authenticator = new Authenticator($this->http);
    }

    /**
     * The callback is only invoked if MyAccount challenges the sign-in.
     *
     * @param  (callable(): string)|null  $verificationCode
     */
    public function login(#[SensitiveParameter] ?callable $verificationCode = null): void
    {
        $this->session = null;
        $this->pendingRefreshToken = null;
        [$username, $password] = $this->credentials->getValue();
        if (trim((string) $username) === '' || $password === null || $password === '') {
            throw new InvalidArgumentException('Provide a MyAccount username and password to sign in.');
        }

        $this->session = $this->authenticator->login(trim($username), $password, $verificationCode);
    }

    public function refresh(#[SensitiveParameter] string $refreshToken): void
    {
        $this->session = null;
        $this->pendingRefreshToken = null;
        if (trim($refreshToken) === '') {
            throw new InvalidArgumentException('A refresh token is required.');
        }

        try {
            $this->session = $this->authenticator->refresh($refreshToken);
        } catch (RequestFailed $exception) {
            $this->pendingRefreshToken = new SensitiveParameterValue($refreshToken);

            throw $exception;
        }
    }

    public function refreshToken(): ?string
    {
        return $this->session?->refreshToken ?? $this->pendingRefreshToken?->getValue();
    }

    /** @return list<string> Active account numbers, preserving any leading zeroes. */
    public function accountNumbers(): array
    {
        $partner = AccountIdentifier::encode($this->currentSession()->businessPartnerNumber);
        $result = $this->get('businesspartners/'.$partner.'/associatedaccounts');
        $accounts = $result->active ?? null;
        if (! is_array($accounts)) {
            throw new InvalidResponse('Missing active MyAccount accounts.');
        }

        $numbers = [];
        foreach ($accounts as $account) {
            $number = $account->account_number ?? null;
            if ((! is_string($number) && ! is_int($number)) || trim((string) $number) === '') {
                throw new InvalidResponse('An active account is missing its number.');
            }
            $numbers[] = (string) $number;
        }

        return $numbers;
    }

    /**
     * Optionally filter the returned window to a single UK calendar date.
     *
     * @return list<HourlyReading>
     */
    public function hourlyReadings(#[SensitiveParameter] string $accountNumber, ?DateTimeInterface $date = null): array
    {
        $path = 'accounts/'.AccountIdentifier::encode($accountNumber).'/usage/smartmeter/frequency/'.self::HOURLY;

        return HourlyReading::fromResult($this->get($path), $date?->format('Y-m-d'));
    }

    /**
     * Get the account's usage charges for one UK calendar date.
     */
    public function costs(#[SensitiveParameter] string $accountNumber, DateTimeInterface $date): UsageCosts
    {
        $day = $date->format('Y-m-d');
        $path = 'accounts/'.AccountIdentifier::encode($accountNumber).'/cost/usage/smart?'.http_build_query([
            'frequency' => self::HOURLY,
            'start' => $day.'T00:00:00',
            'end' => $day.'T23:00:00',
        ], '', '&');

        return UsageCosts::fromResult((array) $this->get($path));
    }

    private function currentSession(): Session
    {
        if ($this->pendingRefreshToken !== null) {
            $this->renew();
        }

        if ($this->session === null) {
            throw new AuthenticationFailed('Call login() or refresh() before requesting readings.');
        }

        if ($this->session->expiresAt <= time()) {
            $this->renew();
        }

        return $this->session;
    }

    private function renew(): void
    {
        $refresh = $this->refreshToken();
        if ($refresh === null) {
            $this->session = null;
            throw new AuthenticationFailed('Your MyAccount session has expired. Sign in again.');
        }

        $this->refresh($refresh);
    }

    /** @return list<mixed>|stdClass */
    private function get(#[SensitiveParameter] string $path, bool $retry = true): array|stdClass
    {
        $session = $this->currentSession();
        $response = $this->http->send(self::BASE_URL.$path, [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer '.$session->accessToken,
            'Ocp-Apim-Subscription-Key' => self::SUBSCRIPTION_KEY,
        ]);

        $status = $response->getStatusCode();
        if ($status === 401) {
            if ($retry && $session->refreshToken !== null) {
                $this->renew();

                return $this->get($path, false);
            }

            $this->session = null;
            throw new AuthenticationFailed('MyAccount rejected the session.', $status);
        }
        if ($status !== 200) {
            throw new RequestFailed("MyAccount request failed with HTTP {$status}.", $status);
        }

        $payload = Transport::json($response);
        $result = $payload instanceof stdClass && property_exists($payload, 'result') ? $payload->result : $payload;
        if ((! is_array($result) && ! $result instanceof stdClass) || ! empty($result->errors) || ! empty($payload->errors)) {
            throw new InvalidResponse('MyAccount did not return a successful result.');
        }

        return $result;
    }

    /** @return array{authenticated: bool} */
    public function __debugInfo(): array
    {
        return ['authenticated' => $this->session !== null];
    }
}
