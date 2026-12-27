<?php

declare(strict_types=1);

namespace Midnite81\AnglianWater\Tests;

use Closure;
use GuzzleHttp\Psr7\Response;
use LogicException;
use Midnite81\AnglianWater\AnglianWaterClient;
use Midnite81\AnglianWater\Auth\Session;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionClass;
use ReflectionProperty;

final class MockMyAccount implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<ResponseInterface|Closure> */
    private array $responses;

    public function __construct(ResponseInterface|Closure ...$responses)
    {
        $this->responses = $responses;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $next = array_shift($this->responses) ?? throw new LogicException('Unexpected HTTP request.');

        return $next instanceof Closure ? $next($this, $request) : $next;
    }

    /** @return array<string, string> */
    public function query(int $index): array
    {
        parse_str($this->requests[$index]->getUri()->getQuery(), $query);

        return $query;
    }

    /** @return array<string, string> */
    public function form(int $index): array
    {
        parse_str((string) $this->requests[$index]->getBody(), $form);

        return $form;
    }

    public function client(): AnglianWaterClient
    {
        return new AnglianWaterClient('demo+user@example.test', 'sample&=+secret', $this);
    }

    /** Create an expired session without waiting or changing the clock for other tests. */
    public function clientWithExpiredSession(?string $refreshToken): AnglianWaterClient
    {
        $sessionClass = new ReflectionClass(Session::class);
        $session = $sessionClass->newInstanceWithoutConstructor();
        $sessionClass->getConstructor()->invoke($session, 'header.expired.v1', $refreshToken, '000001', 0);

        $client = $this->client();
        (new ReflectionProperty($client, 'session'))->setValue($client, $session);

        return $client;
    }

    public static function settings(): Response
    {
        return new Response(200, ['Set-Cookie' => 'flow=test-cookie; Path=/; Secure; HttpOnly'],
            '<script>var SETTINGS = {"csrf":"first","transId":"StateProperties=a+b=="};</script>');
    }

    public static function challenge(): Response
    {
        return new Response(200, [], '<script>var SETTINGS = {"csrf":"second"};'
            .'var FIELDS = [{"ID":"readonlyEmail","PRE":"demo+user@example.test"},{"ID":"verificationCode"}];</script>');
    }

    public static function redirect(): Closure
    {
        return static fn (self $http): Response => new Response(302, [
            'Location' => 'uk.co.anglianwater.myaccount://oauth?code=returned%2Bcode&state='.$http->query(0)['state'],
        ]);
    }

    /** @param array<array-key, mixed> $body */
    public static function json(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    public static function token(?string $refresh = 'initial-token', string $signature = 'v1'): Response
    {
        $payload = json_encode(['extension_business_partner_number' => '000001'], JSON_THROW_ON_ERROR);
        $claims = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');

        return self::json([
            'access_token' => 'header.'.$claims.'.'.$signature,
            'refresh_token' => $refresh,
            'expires_in' => 3600,
        ]);
    }
}
