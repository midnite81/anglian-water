<?php

declare(strict_types=1);

namespace Midnite81\AnglianWater\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Psr7\Request;
use JsonException;
use Midnite81\AnglianWater\Exceptions\InvalidResponse;
use Midnite81\AnglianWater\Exceptions\RequestFailed;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use stdClass;

/** @internal */
final readonly class Transport
{
    private ClientInterface $client;

    public function __construct(?ClientInterface $client)
    {
        $this->client = $client ?? new Client(['timeout' => 30, 'connect_timeout' => 5]);
    }

    /**
     * PSR-18 returns redirects as responses. Only the sign-in flow needs cookies.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, string>|null  $form
     */
    public function send(
        #[SensitiveParameter] string $url,
        #[SensitiveParameter] array $headers = [],
        #[SensitiveParameter] ?array $form = null,
        #[SensitiveParameter] ?CookieJar $cookies = null,
    ): ResponseInterface {
        $body = null;
        if ($form !== null) {
            $headers['Content-Type'] = 'application/x-www-form-urlencoded; charset=UTF-8';
            $body = http_build_query($form, '', '&');
        }

        $request = new Request($form === null ? 'GET' : 'POST', $url, $headers, $body);
        $request = $cookies?->withCookieHeader($request) ?? $request;

        try {
            $response = $this->client->sendRequest($request);
        } catch (ClientExceptionInterface) {
            // Transport exceptions can retain the full credential-bearing request.
            throw new RequestFailed('Could not reach Anglian Water.');
        }

        $cookies?->extractCookies($request, $response);

        return $response;
    }

    /** @return list<mixed>|stdClass */
    public static function json(#[SensitiveParameter] ResponseInterface $response): array|stdClass
    {
        try {
            $json = json_decode((string) $response->getBody(), false, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new InvalidResponse('Anglian Water returned invalid JSON.');
        }

        if (! is_array($json) && ! $json instanceof stdClass) {
            throw new InvalidResponse('Expected a JSON object or list from Anglian Water.');
        }

        return $json;
    }
}
