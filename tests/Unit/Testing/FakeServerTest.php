<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Unit\Testing;

use PHPUnit\Framework\TestCase;
use TimologiseOnline\Testing\FakeApi;
use TimologiseOnline\Tests\Support\FakeHarness;

/**
 * bin/fake-api under `php -S`, over real HTTP: what a ddev/Behat setup runs.
 */
final class FakeServerTest extends TestCase
{
    /** @var resource|null */
    private $process = null;

    private string $state = '';

    private string $base = '';

    protected function setUp(): void
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0');

        if ($socket === false) {
            self::markTestSkipped('Cannot bind a local port.');
        }

        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $this->state = (string) tempnam(sys_get_temp_dir(), 'fake-server');
        $this->base = 'http://' . $name;

        $process = proc_open(
            [PHP_BINARY, '-S', $name, __DIR__ . '/../../../bin/fake-api'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['TIMOLOGISE_FAKE_STATE' => $this->state, 'TIMOLOGISE_FAKE_TOKEN' => 'server-token'],
        );

        if ($process === false) {
            self::markTestSkipped('Cannot start php -S.');
        }

        $this->process = $process;

        for ($i = 0; $i < 50; $i++) {
            $probe = @fsockopen('127.0.0.1', (int) substr($name, strrpos($name, ':') + 1));

            if ($probe !== false) {
                fclose($probe);

                return;
            }

            usleep(100_000);
        }

        self::markTestSkipped('php -S did not start.');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }

        @unlink($this->state);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{0: int, 1: array<mixed>, 2: list<string>}
     */
    private function http(string $method, string $path, ?string $body = null, array $headers = []): array
    {
        $lines = ['Content-Type: application/json'];

        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        $answer = file_get_contents($this->base . $path, false, stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $lines),
            'content' => $body ?? '',
            'ignore_errors' => true,
        ]]));
        /** @var list<string> $responseHeaders */
        $responseHeaders = $http_response_header;
        preg_match('#^HTTP/\S+ (\d+)#', $responseHeaders[0] ?? '', $m);
        $decoded = json_decode((string) $answer, true);

        return [(int) ($m[1] ?? 0), is_array($decoded) ? $decoded : [], $responseHeaders];
    }

    public function testTheServerIssuesAndKeepsItsStateInTheFile(): void
    {
        $auth = ['Authorization' => 'Bearer server-token'];

        self::assertSame(401, $this->http('GET', '/api/v1/licence')[0]);
        self::assertSame(401, $this->http('GET', '/api/v1/licence', null, ['Authorization' => 'Bearer ' . FakeApi::TOKEN])[0], 'The token comes from the environment.');

        $draft = '{"series_id":7,"external_reference":"s:1","lines":[{"description":"x","quantity":1,"measurement_unit":1,"unit_price":"5.00","vat_category":1}]}';
        [$status, $created] = $this->http('POST', '/api/v1/invoices', $draft, $auth);
        self::assertSame(201, $status);
        $id = FakeHarness::at($created, 'data.id');
        self::assertIsInt($id);

        [$status, $held] = $this->http('POST', "/api/v1/invoices/{$id}/issue", null, $auth + ['X-Fake-Scenario' => 'held']);
        self::assertSame(409, $status);
        self::assertTrue(FakeHarness::at($held, 'invoice.held_by_provider'));

        [$status, $collected] = $this->http('POST', "/api/v1/invoices/{$id}/collect", null, $auth);
        self::assertSame(200, $status);
        self::assertSame('transmitted', FakeHarness::at($collected, 'data.state'));

        self::assertStringContainsString('"transmitted"', (string) file_get_contents($this->state));
    }

    public function testTheControlEndpointsAndUnreachable(): void
    {
        $auth = ['Authorization' => 'Bearer server-token'];

        self::assertSame(200, $this->http('POST', '/_fake/scenario', '{"scenario":"unreachable","any_call":true}')[0]);
        [$status, $body, $headers] = $this->http('GET', '/api/v1/licence', null, $auth);
        self::assertSame(502, $status);
        self::assertSame([], $body, 'Not JSON, as a proxy in front of a dead instance answers.');
        self::assertNotEmpty(preg_grep('#^Content-Type: text/html#i', $headers));

        $this->http('POST', '/_fake/fail-next', '{"code":"too_many_requests","status":429,"retry_after":9}');
        [$status, , $headers] = $this->http('GET', '/api/v1/licence', null, $auth);
        self::assertSame(429, $status);
        self::assertContains('Retry-After: 9', $headers);

        self::assertSame(200, $this->http('POST', '/_fake/reset')[0]);
        self::assertSame([], $this->http('GET', '/_fake/state')[1]['documents'] ?? null);
    }
}
