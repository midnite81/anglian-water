<?php

declare(strict_types=1);

namespace Midnite81\AnglianWater\Auth;

use GuzzleHttp\Cookie\CookieJar;
use Midnite81\AnglianWater\Api\Transport;
use Midnite81\AnglianWater\Exceptions\AuthenticationFailed;
use Midnite81\AnglianWater\Exceptions\ConsentRequired;
use Midnite81\AnglianWater\Exceptions\RequestFailed;
use Midnite81\AnglianWater\Exceptions\VerificationRequired;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;

/** @internal */
final readonly class Authenticator
{
    private const string ORIGIN = 'https://login.myaccount.anglianwater.co.uk';

    private const string SIGN_IN = self::ORIGIN.'/CustomerOnlineJourney.onmicrosoft.com/B2C_1A_SIGNUPORSIGNIN';

    private const string TOKEN = 'https://customeronlinejourney.b2clogin.com/customeronlinejourney.onmicrosoft.com/B2C_1A_SIGNUPORSIGNIN/oauth2/v2.0/token';

    private const string CLIENT_ID = '7bba5f84-a1eb-4e58-9940-677a3d35598a';

    private const string CALLBACK = 'uk.co.anglianwater.myaccount://oauth';

    private const string POLICY = 'B2C_1A_SignUpOrSignIn';

    public function __construct(private Transport $http) {}

    /** @param  (callable(): string)|null  $verificationCode */
    public function login(
        #[SensitiveParameter] string $username,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] ?callable $verificationCode,
    ): Session {
        $cookies = new CookieJar;
        $verifier = self::base64Url(random_bytes(48));
        $state = bin2hex(random_bytes(24));
        $url = self::SIGN_IN.'/oauth2/v2.0/authorize?'.http_build_query([
            'client_id' => self::CLIENT_ID,
            'response_type' => 'code',
            'redirect_uri' => self::CALLBACK,
            'code_challenge' => self::base64Url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            'state' => $state,
            'device_type' => 'desktop',
            'platform' => 'web',
            'application_version' => '1.117.0',
            'ui_locales' => 'en',
            'scope' => 'https://customeronlinejourney.onmicrosoft.com/myaccount/api/access_as_user openid offline_access',
            'login_hint' => $username,
        ], '', '&', PHP_QUERY_RFC3986);

        $page = $this->http->send($url, cookies: $cookies);
        if ($page->getStatusCode() === 200) {
            $settings = self::settings((string) $page->getBody());
            $transaction = $settings['transId'] ?? null;
            if (! is_string($transaction) || $transaction === '') {
                throw new AuthenticationFailed('MyAccount did not start a sign-in transaction.');
            }

            $page = $this->submit($cookies, $transaction, $settings['csrf'], $url, [
                'email' => $username,
                'password' => $password,
            ]);

            if ($page->getStatusCode() === 200) {
                $page = $this->verify($cookies, $transaction, $page, $verificationCode);
            }
        }

        return $this->exchange([
            'grant_type' => 'authorization_code',
            'redirect_uri' => self::CALLBACK,
            'code' => self::authorisationCode($page, $state),
            'code_verifier' => $verifier,
        ]);
    }

    public function refresh(#[SensitiveParameter] string $refreshToken): Session
    {
        return $this->exchange(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);
    }

    /** @param  array<string, string>  $fields */
    private function submit(
        #[SensitiveParameter] CookieJar $cookies,
        #[SensitiveParameter] string $transaction,
        #[SensitiveParameter] string $csrf,
        #[SensitiveParameter] string $referer,
        #[SensitiveParameter] array $fields,
    ): ResponseInterface {
        $query = ['tx' => $transaction, 'p' => self::POLICY];
        $response = $this->http->send(
            self::SIGN_IN.'/SelfAsserted?'.http_build_query($query, '', '&'),
            ['Origin' => self::ORIGIN, 'Referer' => $referer, 'X-CSRF-TOKEN' => $csrf],
            ['request_type' => 'RESPONSE'] + $fields,
            $cookies,
        );

        $isVerification = isset($fields['verificationCode']);
        $status = $response->getStatusCode();
        if ($status === 200) {
            $status = (int) (Transport::json($response)->status ?? 0);
        }
        if ($status !== 200) {
            throw new AuthenticationFailed(
                $isVerification ? 'MyAccount rejected the verification code.' : 'MyAccount rejected the sign-in request.',
                $status,
            );
        }

        $step = $isVerification ? 'SelfAsserted' : 'CombinedSigninAndSignup';
        $query['csrf_token'] = $csrf;
        if (! $isVerification) {
            $query['rememberMe'] = 'true';
        }

        return $this->http->send(self::SIGN_IN.'/api/'.$step.'/confirmed?'.http_build_query($query, '', '&'), cookies: $cookies);
    }

    /** @param  (callable(): string)|null  $verificationCode */
    private function verify(
        #[SensitiveParameter] CookieJar $cookies,
        #[SensitiveParameter] string $transaction,
        #[SensitiveParameter] ResponseInterface $response,
        #[SensitiveParameter] ?callable $verificationCode,
    ): ResponseInterface {
        $html = (string) $response->getBody();
        if (str_contains($html, 'extension_termsOfUseConsentChoice')) {
            throw new ConsentRequired('Review the terms in MyAccount before signing in again.');
        }
        if (! preg_match('/"ID"\s*:\s*"verificationCode"|2fa[_-]login[_-]challenge\.html/i', $html)) {
            throw new AuthenticationFailed('MyAccount returned an unexpected sign-in page.');
        }
        if ($verificationCode === null) {
            throw new VerificationRequired('Supply a verification code callback when calling login().');
        }

        $csrf = self::settings($html)['csrf'];
        if (! preg_match('/"ID"\s*:\s*"readonlyEmail"[^}]*?"PRE"\s*:\s*("[^"]+")/i', $html, $email)) {
            throw new AuthenticationFailed('MyAccount did not supply a verification address.');
        }
        $address = json_decode($email[1], true);
        if (! is_string($address) || $address === '') {
            throw new AuthenticationFailed('Invalid verification address.');
        }

        $code = $verificationCode();
        if (! is_string($code) || trim($code) === '') {
            throw new VerificationRequired('A verification code is required.');
        }

        $referer = self::SIGN_IN.'/api/CombinedSigninAndSignup/confirmed?'.http_build_query([
            'rememberMe' => 'false', 'csrf_token' => $csrf, 'tx' => $transaction, 'p' => self::POLICY,
        ], '', '&');

        return $this->submit($cookies, $transaction, $csrf, $referer, [
            'readonlyEmail' => $address,
            'verificationCode' => trim($code),
        ]);
    }

    /** @return array{csrf: string, transId?: string} */
    private static function settings(#[SensitiveParameter] string $html): array
    {
        if (preg_match('/\bvar\s+SETTINGS\s*=\s*(\{.*?\})\s*;/s', $html, $match)) {
            $settings = json_decode($match[1], true);
            if (is_array($settings) && is_string($settings['csrf'] ?? null) && $settings['csrf'] !== '') {
                return $settings;
            }
        }

        throw new AuthenticationFailed('MyAccount sign-in settings were unavailable.');
    }

    private static function authorisationCode(
        #[SensitiveParameter] ResponseInterface $response,
        #[SensitiveParameter] string $state,
    ): string {
        $location = $response->getHeaderLine('Location');
        [$uri, $query] = array_pad(explode('?', $location, 2), 2, '');
        if ($response->getStatusCode() !== 302 || rtrim($uri, '/') !== self::CALLBACK) {
            throw new AuthenticationFailed('Unexpected MyAccount sign-in redirect.', $response->getStatusCode());
        }

        parse_str($query, $params);
        if (($params['state'] ?? null) !== $state || ! is_string($params['code'] ?? null) || $params['code'] === '') {
            throw new AuthenticationFailed('The sign-in response did not match the request.');
        }

        return $params['code'];
    }

    /** @param  array<string, string>  $grant */
    private function exchange(#[SensitiveParameter] array $grant): Session
    {
        $response = $this->http->send(self::TOKEN, form: ['client_id' => self::CLIENT_ID] + $grant);
        $status = $response->getStatusCode();
        if ($status === 408 || $status === 429 || $status >= 500) {
            throw new RequestFailed('The MyAccount token service is temporarily unavailable.', $status);
        }
        if ($status !== 200) {
            throw new AuthenticationFailed('MyAccount rejected the token request.', $status);
        }

        return Session::fromResponse((array) Transport::json($response), $grant['refresh_token'] ?? null);
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
