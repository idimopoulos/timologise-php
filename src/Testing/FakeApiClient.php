<?php

declare(strict_types=1);

namespace TimologiseOnline\Testing;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * FakeApi as a PSR-18 client: hand it to TimologiseClient instead of Guzzle.
 * Get one from FakeApi::psr18().
 */
final class FakeApiClient implements ClientInterface
{
    public function __construct(
        private readonly FakeApi $api,
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        parse_str($request->getUri()->getQuery(), $query);
        $headers = [];

        foreach (array_keys($request->getHeaders()) as $name) {
            $headers[(string) $name] = $request->getHeaderLine((string) $name);
        }

        $body = (string) $request->getBody();
        /** @var array<string, mixed> $query */
        [$status, $answerHeaders, $answer] = $this->api->handle(
            $request->getMethod(),
            $request->getUri()->getPath(),
            $query,
            $headers,
            $body === '' ? null : $body,
        );

        if ($status === 0) {
            throw new FakeNetworkException($request, 'Connection refused (FakeApi: unreachable).');
        }

        $response = $this->responses->createResponse($status)->withBody($this->streams->createStream($answer));

        foreach ($answerHeaders as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }
}
