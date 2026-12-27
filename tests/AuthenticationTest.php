<?php

declare(strict_types=1);

namespace Midnite81\AnglianWater\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Midnite81\AnglianWater\AnglianWaterClient;
use Midnite81\AnglianWater\Exceptions\AuthenticationFailed;
use Midnite81\AnglianWater\Exceptions\ConsentRequired;
use Midnite81\AnglianWater\Exceptions\InvalidResponse;
use Midnite81\AnglianWater\Exceptions\RequestFailed;
use Midnite81\AnglianWater\Exceptions\VerificationRequired;
use Psr\Http\Message\RequestInterface;

it('signs in with fresh PKCE, preserves cookies and lists only active accounts', function (): void {
    $http = new MockMyAccount(
        MockMyAccount::settings(),
        MockMyAccount::json(['status' => '200']),
        MockMyAccount::redirect(),
        MockMyAccount::token(),
        MockMyAccount::json(['result' => [
            'active' => [['account_number' => '001230'], ['account_number' => 2468]],
            'inactive' => [['account_number' => '456']],
        ]]),
    );
    $client = $http->client();
    $client->login(static fn (): never => throw new \LogicException('Unexpected verification prompt.'));
    $numbers = $client->accountNumbers();
    [$open, $submit, $confirm, $exchange, $accounts] = $http->requests;
    $verifier = $http->form(3)['code_verifier'];
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    expect($numbers)->toBe(['001230', '2468'])
        ->and($client->refreshToken())->toBe('initial-token')
        ->and($open->getUri()->getHost())->toBe('login.myaccount.anglianwater.co.uk')
        ->and($http->query(0)['login_hint'])->toBe('demo+user@example.test')
        ->and($http->query(0)['code_challenge_method'])->toBe('S256')
        ->and($http->query(0)['code_challenge'])->toBe($challenge)
        ->and(strlen($verifier))->toBeBetween(43, 128)
        ->and($submit->getMethod())->toBe('POST')
        ->and($submit->getHeaderLine('Cookie'))->toBe('flow=test-cookie')
        ->and($submit->getHeaderLine('X-CSRF-TOKEN'))->toBe('first')
        ->and($http->query(1)['tx'])->toBe('StateProperties=a+b==')
        ->and($http->form(1)['password'])->toBe('sample&=+secret')
        ->and($confirm->getUri()->getPath())->toEndWith('/CombinedSigninAndSignup/confirmed')
        ->and($exchange->getUri()->getHost())->toBe('customeronlinejourney.b2clogin.com')
        ->and($exchange->hasHeader('Cookie'))->toBeFalse()
        ->and($http->form(3)['code'])->toBe('returned+code')
        ->and($http->form(3)['grant_type'])->toBe('authorization_code')
        ->and($accounts->getMethod())->toBe('GET')
        ->and($accounts->getUri()->getHost())->toBe('apims-waf.awis.systems')
        ->and($accounts->getUri()->getPath())->toMatch('#^/myaccount/v1/businesspartners/[0-9a-f]+/associatedaccounts$#')
        ->and($accounts->getHeaderLine('Authorization'))->toStartWith('Bearer header.')
        ->and($accounts->hasHeader('Ocp-Apim-Subscription-Key'))->toBeTrue()
        ->and($accounts->hasHeader('Cookie'))->toBeFalse();
});

it('rejects JSON objects in place of an active account list', function (string $json): void {
    $http = new MockMyAccount(MockMyAccount::token(), new Response(200, [], $json));
    $client = $http->client();
    $client->refresh('saved');

    expect(fn () => $client->accountNumbers())->toThrow(InvalidResponse::class);
})->with([
    'empty object' => '{"result":{"active":{}}}',
    'numeric keys' => '{"result":{"active":{"0":{"account_number":"001"}}}}',
]);

it('completes a verification challenge in the same transaction with the new CSRF token', function (): void {
    $http = new MockMyAccount(
        MockMyAccount::settings(), MockMyAccount::json(['status' => 200]),
        MockMyAccount::challenge(), MockMyAccount::json(['status' => 200]),
        MockMyAccount::redirect(), MockMyAccount::token(),
    );
    $client = $http->client();
    $client->login(static fn (): string => '001234');

    expect($client->refreshToken())->toBe('initial-token')
        ->and($http->form(3))->toBe([
            'request_type' => 'RESPONSE',
            'readonlyEmail' => 'demo+user@example.test',
            'verificationCode' => '001234',
        ])
        ->and($http->requests[3]->getHeaderLine('X-CSRF-TOKEN'))->toBe('second')
        ->and($http->requests[3]->getHeaderLine('Cookie'))->toBe('flow=test-cookie')
        ->and($http->query(3)['tx'])->toBe($http->query(1)['tx'])
        ->and($http->requests[4]->getUri()->getPath())->toEndWith('/SelfAsserted/confirmed');
});

it('keeps sign-in and verification parameters intact with HTML query separators', function (): void {
    $http = new MockMyAccount(
        MockMyAccount::settings(), MockMyAccount::json(['status' => 200]),
        MockMyAccount::challenge(), MockMyAccount::json(['status' => 200]),
        MockMyAccount::redirect(), MockMyAccount::token(),
    );
    $previous = ini_set('arg_separator.output', '&amp;');
    try {
        $http->client()->login(static fn (): string => '001234');
    } finally {
        ini_set('arg_separator.output', $previous);
    }

    $referer = $http->requests[3]->getHeaderLine('Referer');
    parse_str(parse_url($referer, PHP_URL_QUERY), $refererQuery);
    $transaction = ['tx' => 'StateProperties=a+b==', 'p' => 'B2C_1A_SignUpOrSignIn'];

    expect($http->query(1))->toBe($transaction)
        ->and($http->query(2))->toBe($transaction + ['csrf_token' => 'first', 'rememberMe' => 'true'])
        ->and($http->query(3))->toBe($transaction)
        ->and($refererQuery)->toMatchArray($transaction + ['rememberMe' => 'false', 'csrf_token' => 'second'])
        ->and($http->query(4))->toBe($transaction + ['csrf_token' => 'second']);
});

it('stops when user action is needed', function (Response $page, string $exception): void {
    $http = new MockMyAccount(MockMyAccount::settings(), MockMyAccount::json(['status' => 200]), $page);
    $client = $http->client();

    expect(fn () => $client->login())->toThrow($exception)
        ->and($client->refreshToken())->toBeNull()
        ->and($http->requests)->toHaveCount(3);
})->with([
    'verification code' => [MockMyAccount::challenge(), VerificationRequired::class],
    'updated terms' => [new Response(200, [], '{"ID":"extension_termsOfUseConsentChoice","IS_REQ":true}'), ConsentRequired::class],
    'unknown challenge' => [new Response(200, [], 'Unexpected sign-in screen'), AuthenticationFailed::class],
]);

it('rejects invalid redirect targets and state before exchanging a code', function (string $url): void {
    $http = new MockMyAccount(new Response(302, ['Location' => $url]));

    expect(fn () => $http->client()->login())->toThrow(AuthenticationFailed::class)
        ->and($http->requests)->toHaveCount(1);
})->with([
    'https://example.test/?code=untrusted',
    'uk.co.anglianwater.myaccount://oauth?code=x&state=wrong',
    'uk.co.anglianwater.myaccount://oauth?code=x',
]);

it('does not retain an earlier login or expose a rejected password or response', function (): void {
    $http = new MockMyAccount(
        MockMyAccount::token(), MockMyAccount::settings(),
        MockMyAccount::json(['status' => '400', 'message' => 'private failure detail']),
    );
    $client = $http->client();
    $client->refresh('previous-token');

    expect(fn () => $client->login())->toThrow(AuthenticationFailed::class, 'MyAccount rejected the sign-in request.')
        ->and($client->refreshToken())->toBeNull()
        ->and(fn () => $client->accountNumbers())->toThrow(AuthenticationFailed::class)
        ->and($http->requests)->toHaveCount(3);
});

it('never issues a request without suitable credentials', function (): void {
    $http = new MockMyAccount;
    $client = new AnglianWaterClient(httpClient: $http);

    expect(fn () => $client->login())->toThrow(InvalidArgumentException::class)
        ->and(fn () => $client->refresh(' '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $client->accountNumbers())->toThrow(AuthenticationFailed::class)
        ->and($http->requests)->toBeEmpty();
});

it('rejects unusable token responses', function (array $token): void {
    $http = new MockMyAccount(MockMyAccount::json($token));

    expect(fn () => $http->client()->refresh('sample'))->toThrow(AuthenticationFailed::class);
})->with([
    'no token' => [[]],
    'invalid claims' => [['access_token' => 'x.bad.x', 'expires_in' => 3600]],
    'missing partner' => [['access_token' => 'x.e30.x', 'expires_in' => 3600]],
    'expired' => [['access_token' => 'x.e30.x', 'expires_in' => 0]],
]);

it('renews an expired session before the first account request and uses the rotated tokens', function (): void {
    $http = new MockMyAccount(
        MockMyAccount::token('rotated', 'v2'),
        MockMyAccount::json(['result' => ['active' => [['account_number' => '001230']]]]),
    );
    $client = $http->clientWithExpiredSession('saved-token');

    expect($client->accountNumbers())->toBe(['001230'])
        ->and($http->requests)->toHaveCount(2)
        ->and($http->requests[0]->getMethod())->toBe('POST')
        ->and($http->form(0)['grant_type'])->toBe('refresh_token')
        ->and($http->form(0)['refresh_token'])->toBe('saved-token')
        ->and($http->requests[1]->getMethod())->toBe('GET')
        ->and($http->requests[1]->getHeaderLine('Authorization'))->toEndWith('.v2')
        ->and($client->refreshToken())->toBe('rotated');
});

it('clears an expired session without a refresh token before making any request', function (): void {
    $http = new MockMyAccount;
    $client = $http->clientWithExpiredSession(null);

    expect(fn () => $client->accountNumbers())->toThrow(AuthenticationFailed::class, 'Your MyAccount session has expired.')
        ->and($client->refreshToken())->toBeNull()
        ->and(fn () => $client->accountNumbers())->toThrow(AuthenticationFailed::class, 'Call login() or refresh()')
        ->and($http->requests)->toBeEmpty();
});

it('clears an expired session when renewal is rejected without sending an account request', function (): void {
    $http = new MockMyAccount(new Response(400, [], '{"error":"invalid_grant"}'));
    $client = $http->clientWithExpiredSession('rejected');

    expect(fn () => $client->accountNumbers())->toThrow(AuthenticationFailed::class, 'MyAccount rejected the token request.')
        ->and($client->refreshToken())->toBeNull()
        ->and(fn () => $client->accountNumbers())->toThrow(AuthenticationFailed::class, 'Call login() or refresh()')
        ->and($http->requests)->toHaveCount(1)
        ->and($http->form(0)['refresh_token'])->toBe('rejected');
});

it('rotates the refresh token, retries a rejected read once and does not resubmit credentials', function (): void {
    $http = new MockMyAccount(MockMyAccount::token(), new Response(401),
        MockMyAccount::token('rotated', 'v2'), MockMyAccount::json(['result' => ['active' => []]]));
    $client = $http->client();
    $client->refresh('saved-token');

    expect($client->accountNumbers())->toBe([])
        ->and($client->refreshToken())->toBe('rotated')
        ->and($http->form(0)['refresh_token'])->toBe('saved-token')
        ->and($http->form(2)['refresh_token'])->toBe('initial-token')
        ->and($http->form(2)['grant_type'])->toBe('refresh_token')
        ->and($http->requests[3]->getHeaderLine('Authorization'))->toEndWith('.v2')
        ->and($http->requests)->toHaveCount(4);
});

it('keeps the saved token when a new refresh token is absent and stops after a second 401', function (): void {
    $http = new MockMyAccount(MockMyAccount::token(null), new Response(401),
        MockMyAccount::token(null), new Response(401));
    $client = $http->client();
    $client->refresh('saved-token');

    expect($client->refreshToken())->toBe('saved-token')
        ->and(fn () => $client->accountNumbers())->toThrow(AuthenticationFailed::class)
        ->and($http->requests)->toHaveCount(4)
        ->and($client->refreshToken())->toBeNull();
});

it('preserves the rotated token across an interrupted renewal and retries on the next read', function (int $status): void {
    $failure = $status === 0
        ? static fn (MockMyAccount $http, RequestInterface $request): never => throw new ConnectException('Connection interrupted', $request)
        : new Response($status);
    $http = new MockMyAccount(
        MockMyAccount::token('rotated'),
        new Response(401),
        $failure,
        MockMyAccount::token('renewed', 'v2'),
        MockMyAccount::json(['result' => ['active' => [['account_number' => '001']]]]),
    );
    $client = $http->client();
    $client->refresh('saved');

    expect(fn () => $client->accountNumbers())->toThrow(RequestFailed::class)
        ->and($client->refreshToken())->toBe('rotated')
        ->and($http->requests)->toHaveCount(3)
        ->and($client->accountNumbers())->toBe(['001'])
        ->and($http->form(3)['refresh_token'])->toBe('rotated')
        ->and($http->requests[4]->getHeaderLine('Authorization'))->toEndWith('.v2')
        ->and($client->refreshToken())->toBe('renewed')
        ->and($http->requests)->toHaveCount(5);
})->with(['connection failure' => 0, 'timeout' => 408, 'throttled' => 429, 'service outage' => 503]);

it('discards a rejected refresh token without attempting any more reads', function (): void {
    $http = new MockMyAccount(MockMyAccount::token(), new Response(401), new Response(400, [], '{"error":"invalid_grant"}'));
    $client = $http->client();
    $client->refresh('saved');

    expect(fn () => $client->accountNumbers())->toThrow(AuthenticationFailed::class)
        ->and($client->refreshToken())->toBeNull()
        ->and(fn () => $client->accountNumbers())->toThrow(AuthenticationFailed::class)
        ->and($http->requests)->toHaveCount(3);
});

it('clears a pending refresh when a new sign-in starts', function (): void {
    $http = new MockMyAccount(new Response(503), MockMyAccount::settings(), MockMyAccount::json(['status' => 400]));
    $client = $http->client();

    expect(fn () => $client->refresh('pending'))->toThrow(RequestFailed::class)
        ->and($client->refreshToken())->toBe('pending')
        ->and(fn () => $client->login())->toThrow(AuthenticationFailed::class)
        ->and($client->refreshToken())->toBeNull()
        ->and(fn () => $client->accountNumbers())->toThrow(AuthenticationFailed::class)
        ->and($http->requests)->toHaveCount(3);
});

it('does not pass credential-bearing transport messages to the caller', function (): void {
    $http = new MockMyAccount(static function (MockMyAccount $http, RequestInterface $request): never {
        throw new ConnectException('Do not expose this value', $request);
    });

    expect(fn () => $http->client()->login())->toThrow(RequestFailed::class, 'Could not reach Anglian Water.');
});
