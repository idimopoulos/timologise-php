<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Support;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use TimologiseOnline\Client\TimologiseClient;
use TimologiseOnline\Testing\FakeApi;
use TimologiseOnline\Tests\Contract\OpenApi;
use TimologiseOnline\Tests\Contract\ResponseValidator;

/**
 * A FakeApi, a TimologiseClient wired to it, and every answer the fake gives
 * held to the pinned spec: tests assert `violations` is empty.
 */
final class FakeHarness
{
    public readonly FakeApi $fake;

    public readonly TimologiseClient $client;

    /** @var list<string> */
    public array $violations = [];

    /** @var list<string> Violations before the known gaps are left out. */
    public array $raw = [];

    /** @var list<string> "METHOD template status" of every answer. */
    public array $answered = [];

    private static ?ResponseValidator $validator = null;

    private static ?ResponseValidator $strict = null;

    private static ?OpenApi $spec = null;

    public function __construct(?FakeApi $fake = null, string $token = FakeApi::TOKEN)
    {
        $this->fake = $fake ?? new FakeApi();
        $factory = new Psr17Factory();
        $inner = $this->fake->psr18($factory, $factory);
        $harness = $this;

        $checked = new class ($inner, $harness) implements ClientInterface {
            public function __construct(private readonly ClientInterface $inner, private readonly FakeHarness $harness)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $response = $this->inner->sendRequest($request);
                $body = (string) $response->getBody();
                $response->getBody()->rewind();
                $this->harness->check($request->getMethod(), $request->getUri()->getPath(), $response->getStatusCode(), $body);

                return $response;
            }
        };

        $this->client = new TimologiseClient('https://fake.timologise.online', $token, $checked, $factory, $factory);
    }

    public static function spec(): OpenApi
    {
        return self::$spec ??= new OpenApi(__DIR__ . '/../fixtures/openapi.json');
    }

    /**
     * Calls the fake directly (with the owner's key unless headers say otherwise) and checks the answer.
     *
     * @param array<string, mixed>  $query
     * @param array<string, string> $headers
     *
     * @return array{0: int, 1: array<string, string>, 2: string, 3: array<mixed>}
     */
    public function call(string $method, string $path, mixed $body = null, array $query = [], ?array $headers = null): array
    {
        [$status, $answerHeaders, $answer] = $this->fake->handle(
            $method,
            '/api/v1' . $path,
            $query,
            $headers ?? ['Authorization' => 'Bearer ' . FakeApi::TOKEN],
            $body === null ? null : (string) json_encode($body),
        );

        if ($status !== 0) {
            $this->check($method, '/api/v1' . $path, $status, $answer);
        }

        $decoded = json_decode($answer, true);

        return [$status, $answerHeaders, $answer, is_array($decoded) ? $decoded : []];
    }

    public function check(string $method, string $path, int $status, string $body): void
    {
        $path = (string) preg_replace('#^/api/v1#', '', $path);
        self::$validator ??= new ResponseValidator(self::spec());
        self::$strict ??= new ResponseValidator(self::spec(), false);

        foreach (self::$validator->validate($method, $path, $status, $body) as $violation) {
            $this->violations[] = $violation;
        }

        foreach (self::$strict->validate($method, $path, $status, $body) as $violation) {
            $this->raw[] = $violation;
        }

        $template = self::spec()->template($method, $path) ?? $path;
        $this->answered[] = "{$method} {$template} {$status}";
    }

    /**
     * A value deep in decoded JSON: at($body, 'error.code').
     */
    public static function at(mixed $data, string $path): mixed
    {
        foreach (explode('.', $path) as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }

            $data = $data[$key];
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public static function draft(int $series, ?int $customer = null, string $reference = 'test:order-1'): array
    {
        $draft = [
            'series_id' => $series,
            'external_reference' => $reference,
            'lines' => [['description' => 'Βιβλίο', 'quantity' => 2, 'measurement_unit' => 1, 'unit_price' => '10.00', 'vat_category' => 1]],
        ];

        return $customer === null ? $draft : $draft + ['customer_id' => $customer];
    }
}
