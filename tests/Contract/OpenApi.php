<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Contract;

use RuntimeException;

/**
 * Just enough of an OpenAPI 3.1 reader to hold the client to the pinned spec.
 */
final class OpenApi
{
    /** @var array<string, mixed> */
    private array $spec;

    public function __construct(string $file)
    {
        $spec = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

        if (!is_array($spec)) {
            throw new RuntimeException('Not a spec: ' . $file);
        }

        /** @var array<string, mixed> $spec */
        $this->spec = $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    public function paths(): array
    {
        return self::map($this->spec['paths'] ?? null);
    }

    /**
     * The template ("/invoices/{invoice}") a concrete path is an instance of,
     * among those that have the method.
     */
    public function template(string $method, string $path): ?string
    {
        foreach ($this->paths() as $template => $operations) {
            $pattern = '#^' . preg_replace('#\\\\\{[^/]+?\\\\\}#', '[^/]+', preg_quote($template, '#')) . '$#';

            if (preg_match($pattern, $path) === 1 && isset(self::map($operations)[strtolower($method)])) {
                return $template;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function operation(string $method, string $template): array
    {
        return self::map(self::map($this->paths()[$template] ?? null)[strtolower($method)] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    public function resolve(mixed $schema): array
    {
        $schema = self::map($schema);

        while (isset($schema['$ref']) && is_string($schema['$ref'])) {
            $node = $this->spec;

            foreach (explode('/', substr($schema['$ref'], 2)) as $part) {
                $node = self::map($node[$part] ?? null);
            }

            $schema = $node;
        }

        return $schema;
    }

    /**
     * An object schema's properties and required list, with allOf merged and
     * anyOf/oneOf taken as the union of their branches.
     *
     * @return array{properties: array<string, mixed>, required: list<string>}
     */
    public function shape(mixed $schema): array
    {
        $schema = $this->resolve($schema);
        $properties = self::map($schema['properties'] ?? null);
        $required = array_values(array_filter((array) ($schema['required'] ?? []), 'is_string'));

        foreach ((array) ($schema['allOf'] ?? []) as $part) {
            $inner = $this->shape($part);
            $properties += $inner['properties'];
            $required = array_merge($required, $inner['required']);
        }

        foreach (array_merge((array) ($schema['anyOf'] ?? []), (array) ($schema['oneOf'] ?? [])) as $branch) {
            $properties += $this->shape($branch)['properties'];
        }

        return ['properties' => $properties, 'required' => array_values(array_unique($required))];
    }

    /**
     * The first success response: its status and its JSON schema.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function success(string $method, string $template): array
    {
        $responses = self::map($this->operation($method, $template)['responses'] ?? null);
        ksort($responses);

        foreach ($responses as $status => $response) {
            if ((int) $status >= 200 && (int) $status < 300) {
                $response = $this->resolve($response);
                $schema = self::map(self::map(self::map($response['content'] ?? null)['application/json'] ?? null)['schema'] ?? null);

                return [(int) $status, $schema];
            }
        }

        throw new RuntimeException("No success response for {$method} {$template}");
    }

    /**
     * @return array<string, mixed>|null The request body schema, or null when the operation takes none.
     */
    public function requestBody(string $method, string $template): ?array
    {
        $body = $this->operation($method, $template)['requestBody'] ?? null;

        if (!is_array($body)) {
            return null;
        }

        return self::map(self::map(self::map($body['content'] ?? null)['application/json'] ?? null)['schema'] ?? null);
    }

    public function bodyRequired(string $method, string $template): bool
    {
        return (self::map($this->operation($method, $template)['requestBody'] ?? null)['required'] ?? false) === true;
    }

    /**
     * @return list<string>
     */
    public function queryParameters(string $method, string $template): array
    {
        $names = [];

        foreach ((array) ($this->operation($method, $template)['parameters'] ?? []) as $parameter) {
            $parameter = $this->resolve($parameter);

            if (($parameter['in'] ?? null) === 'query' && is_string($parameter['name'] ?? null)) {
                $names[] = $parameter['name'];
            }
        }

        return $names;
    }

    /**
     * The `error.code` values an operation's refusals document.
     *
     * @return list<string>
     */
    public function errorCodes(string $method, string $template): array
    {
        $codes = [];
        $this->collectCodes($this->operation($method, $template)['responses'] ?? [], $codes);

        return array_values(array_unique($codes));
    }

    /**
     * The status an operation answers a given error code with, if it documents it.
     */
    public function statusFor(string $method, string $template, string $code): ?int
    {
        $responses = self::map($this->operation($method, $template)['responses'] ?? null);

        foreach ($responses as $status => $response) {
            $codes = [];
            $this->collectCodes($response, $codes);

            if (in_array($code, $codes, true)) {
                return (int) $status;
            }
        }

        return null;
    }

    /**
     * Every `error.code` anywhere in the spec.
     *
     * @return list<string>
     */
    public function allErrorCodes(): array
    {
        $codes = [];
        $this->collectCodes($this->spec, $codes);

        return array_values(array_unique($codes));
    }

    /**
     * @param list<string> $codes
     */
    private function collectCodes(mixed $node, array &$codes): void
    {
        if (!is_array($node)) {
            return;
        }

        if (isset($node['$ref']) && is_string($node['$ref']) && str_starts_with($node['$ref'], '#/components/responses/')) {
            $node = $this->resolve($node);
        }

        $error = self::map(self::map($node['properties'] ?? null)['error'] ?? null);
        $code = self::map(self::map($error['properties'] ?? null)['code'] ?? null);

        foreach (array_merge(isset($code['const']) ? [$code['const']] : [], (array) ($code['enum'] ?? [])) as $value) {
            if (is_string($value)) {
                $codes[] = $value;
            }
        }

        foreach ($node as $child) {
            $this->collectCodes($child, $codes);
        }
    }

    /**
     * A value that satisfies the schema, every declared property filled in.
     */
    public function example(mixed $schema, int $depth = 0): mixed
    {
        $schema = $this->resolve($schema);

        if ($depth > 8) {
            return null;
        }

        if (isset($schema['allOf']) && is_array($schema['allOf'])) {
            $merged = [];

            foreach ($schema['allOf'] as $part) {
                $value = $this->example($part, $depth + 1);
                $merged = is_array($value) ? $value + $merged : $merged;
            }

            return $merged;
        }

        foreach (['anyOf', 'oneOf'] as $keyword) {
            if (isset($schema[$keyword]) && is_array($schema[$keyword]) && $schema[$keyword] !== []) {
                foreach ($schema[$keyword] as $branch) {
                    if (($this->resolve($branch)['type'] ?? null) !== 'null') {
                        return $this->example($branch, $depth + 1);
                    }
                }
            }
        }

        if (array_key_exists('const', $schema)) {
            return $schema['const'];
        }

        if (isset($schema['enum']) && is_array($schema['enum'])) {
            foreach ($schema['enum'] as $value) {
                if ($value !== null) {
                    return $value;
                }
            }
        }

        $type = $schema['type'] ?? (isset($schema['properties']) ? 'object' : null);

        if (is_array($type)) {
            $type = array_values(array_filter($type, static fn (mixed $t): bool => $t !== 'null'))[0] ?? 'null';
        }

        return match ($type) {
            'object' => $this->objectExample($schema, $depth),
            'array' => isset($schema['items']) && $this->resolve($schema['items']) !== []
                ? [$this->example($schema['items'], $depth + 1)]
                : [],
            'integer' => 1,
            'number' => 1.5,
            'boolean' => true,
            'string' => 'string',
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function objectExample(array $schema, int $depth): array
    {
        $object = [];

        foreach (self::map($schema['properties'] ?? null) as $name => $property) {
            $object[$name] = $this->example($property, $depth + 1);
        }

        return $object;
    }
}
