<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Support;

use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * A PSR-18 client that answers from a queue and remembers what it was asked.
 */
final class FakeHttpClient implements ClientInterface
{
    /** @var list<ResponseInterface|ClientExceptionInterface> */
    private array $queue = [];

    /** @var list<RequestInterface> */
    public array $requests = [];

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    public function answer(int $status, array $body = [], array $headers = []): self
    {
        $json = $body === [] ? '' : json_encode($body, JSON_THROW_ON_ERROR);
        $this->queue[] = new Response($status, ['Content-Type' => 'application/json'] + $headers, $json);

        return $this;
    }

    public function answerRaw(ResponseInterface $response): self
    {
        $this->queue[] = $response;

        return $this;
    }

    public function fail(string $message = 'Connection refused'): self
    {
        $this->queue[] = new class ($message) extends RuntimeException implements ClientExceptionInterface {
        };

        return $this;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $next = array_shift($this->queue);

        if ($next === null) {
            throw new RuntimeException(sprintf('Unexpected request: %s %s', $request->getMethod(), $request->getUri()));
        }

        if ($next instanceof ClientExceptionInterface) {
            throw $next;
        }

        return $next;
    }

    public function last(): RequestInterface
    {
        $last = end($this->requests);

        if ($last === false) {
            throw new RuntimeException('No request was made.');
        }

        return $last;
    }

    /**
     * "METHOD /path" of every request, without the base URL and query.
     *
     * @return list<string>
     */
    public function calls(): array
    {
        return array_map(
            static fn (RequestInterface $r): string => $r->getMethod() . ' ' . substr($r->getUri()->getPath(), strlen('/api/v1')),
            $this->requests,
        );
    }

    public function pending(): int
    {
        return count($this->queue);
    }
}
