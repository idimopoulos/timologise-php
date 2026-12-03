<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Contract;

/**
 * Checks an answer against the spec's response schema for its operation and
 * status: types, required properties, const/enum, items, nested objects,
 * $ref/allOf/anyOf. Not formats or lengths.
 *
 * A violation reads "<where>: <what>", where <where> is the component schema
 * and property path (InvoiceResource.series_id) or, inside an inline schema,
 * "<METHOD template status>/<path>". Known gaps between spec and instance are
 * matched against <where> (fnmatch) and left out.
 */
final class ResponseValidator
{
    /**
     * Where the instance (and so the fake) answers otherwise than the spec says,
     * each checked against the API code. A gap fixed upstream fails
     * FakeApiContractTest::testTheGapsListedAreStillGaps.
     */
    public const GAPS = [
        // InvoiceResource: the generator typed these from PHPDoc it could not read.
        'InvoiceResource.series_id' => 'an integer, typed string',
        'InvoiceResource.customer_id' => 'an integer or null, typed string',
        'InvoiceResource.cancellable' => 'a boolean, typed string',
        'InvoiceResource.buyer_reference' => 'null on most documents, typed string',
        'InvoiceResource.uid' => 'null until transmitted, typed string',
        'InvoiceResource.authentication_code' => 'null until transmitted, typed string',
        'InvoiceResource.qr_url' => 'null until transmitted, typed string',
        'InvoiceResource.lines.*' => 'each line is an object, typed array',
        'SeriesResource.next_number' => 'an integer (SeriesNumberAllocator::peek), typed string',
        // Conflicts: the document travels as an object, typed array.
        '* 409/invoice' => 'the document is an object, typed array',
        // not_issuable lists its problems; the spec says string.
        'POST /invoices/{invoice}/issue 422/problems' => 'a list of sentences, typed string',
        // GET /licence: can_issue is a boolean, typed string.
        'GET /licence 200/data/can_issue' => 'a boolean, typed string',
    ];

    /**
     * Statuses the instance answers that operations do not document, and the
     * shape each has instead.
     */
    public const UNDOCUMENTED_STATUSES = [
        403 => 'message', // owner-only routes (series writes): Laravel's own {message}
        404 => 'any',     // a missing model ({message}) or no such route ({error})
        405 => 'error',   // ApiFallbackController: method_not_allowed
        422 => 'error',   // customers/lookup: invalid_vat_number has its own code
    ];

    public function __construct(private readonly OpenApi $spec, private readonly bool $applyGaps = true)
    {
    }

    /**
     * @return list<string> Violations, gaps left out.
     */
    public function validate(string $method, string $path, int $status, string $body): array
    {
        $template = $this->spec->template($method, $path);

        if ($status === 204) {
            return $body === '' ? [] : ["{$method} {$path} 204: a 204 has no body"];
        }

        $decoded = json_decode($body, true);

        if (!is_array($decoded)) {
            return ["{$method} {$path} {$status}: not a JSON object"];
        }

        if ($template === null) {
            return $this->envelope($decoded, 'any', "{$method} {$path} {$status} (no such operation)");
        }

        $operation = "{$method} {$template} {$status}";
        $responses = $this->spec->operation($method, $template)['responses'] ?? [];
        $response = is_array($responses) ? ($responses[(string) $status] ?? $responses[$status] ?? null) : null;

        if ($response === null) {
            if ($status === 429) {
                return $this->envelope($decoded, 'error', $operation);
            }

            $kind = self::UNDOCUMENTED_STATUSES[$status] ?? null;

            return $kind === null
                ? ["{$operation}: the spec documents no {$status} for this operation"]
                : $this->envelope($decoded, $kind, $operation);
        }

        $response = $this->spec->resolve($response);
        $content = $response['content'] ?? null;
        $json = is_array($content) ? ($content['application/json'] ?? null) : null;
        $schema = is_array($json) ? ($json['schema'] ?? null) : null;

        // An undocumented code on a documented status (invalid_vat_number on 422).
        if ($status === 422 && $template === '/customers/lookup' && (is_array($decoded['error'] ?? null) && ($decoded['error']['code'] ?? null) === 'invalid_vat_number')) {
            return $this->envelope($decoded, 'error', $operation);
        }

        $violations = [];
        $this->check($decoded, $schema, $operation, '', $violations);

        if (!$this->applyGaps) {
            return $violations;
        }

        return array_values(array_filter($violations, static function (string $v): bool {
            $where = explode(': ', $v, 2)[0];

            foreach (array_keys(self::GAPS) as $gap) {
                if (fnmatch($gap, $where)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * @param array<mixed> $decoded
     *
     * @return list<string>
     */
    private function envelope(array $decoded, string $kind, string $where): array
    {
        $error = $decoded['error'] ?? null;
        $isError = is_array($error) && is_string($error['code'] ?? null) && is_string($error['detail'] ?? null);
        $isMessage = is_string($decoded['message'] ?? null);

        return match ($kind) {
            'error' => $isError ? [] : ["{$where}: not {error: {code, detail}}"],
            'message' => $isMessage ? [] : ["{$where}: not {message}"],
            default => $isError || $isMessage ? [] : ["{$where}: neither {error} nor {message}"],
        };
    }

    /**
     * @param list<string> $violations
     */
    private function check(mixed $value, mixed $schema, string $context, string $path, array &$violations): void
    {
        if (!is_array($schema)) {
            return;
        }

        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            $this->check($value, $this->spec->resolve($schema), basename($schema['$ref']), '', $violations);

            return;
        }

        $where = self::where($context, $path);

        foreach ((array) ($schema['allOf'] ?? []) as $part) {
            $this->check($value, $part, $context, $path, $violations);
        }

        foreach (['anyOf', 'oneOf'] as $keyword) {
            if (!isset($schema[$keyword]) || !is_array($schema[$keyword])) {
                continue;
            }

            $best = null;

            foreach ($schema[$keyword] as $branch) {
                $found = [];
                $this->check($value, $branch, $context, $path, $found);

                if ($found === []) {
                    $best = [];
                    break;
                }

                $best = $best === null || count($found) < count($best) ? $found : $best;
            }

            array_push($violations, ...($best ?? []));
        }

        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            $violations[] = "{$where}: is " . json_encode($value) . ', not ' . json_encode($schema['const']);

            return;
        }

        if (isset($schema['enum']) && is_array($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            $violations[] = "{$where}: " . json_encode($value) . ' is not one of ' . json_encode($schema['enum']);

            return;
        }

        $types = $schema['type'] ?? null;

        if ($types !== null) {
            $types = (array) $types;

            if (!$this->hasType($value, $types)) {
                $violations[] = "{$where}: is " . get_debug_type($value) . ', not ' . implode('|', array_map(static fn (mixed $t): string => is_string($t) ? $t : '?', $types));

                return;
            }
        }

        if (is_array($value) && (isset($schema['properties']) || isset($schema['required']))) {
            foreach ((array) ($schema['required'] ?? []) as $required) {
                if (is_string($required) && !array_key_exists($required, $value)) {
                    $violations[] = self::where($context, $path . '.' . $required) . ': is required and missing';
                }
            }

            foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
                if (array_key_exists($name, $value)) {
                    $this->check($value[$name], $property, $context, $path . '.' . $name, $violations);
                }
            }
        }

        if (is_array($value) && isset($schema['additionalProperties']) && is_array($schema['additionalProperties'])) {
            foreach ($value as $name => $item) {
                if (!isset(((array) ($schema['properties'] ?? []))[$name])) {
                    $this->check($item, $schema['additionalProperties'], $context, $path . '.' . $name, $violations);
                }
            }
        }

        if (is_array($value) && array_is_list($value) && isset($schema['items'])) {
            foreach ($value as $item) {
                $this->check($item, $schema['items'], $context, $path . '.*', $violations);
            }
        }
    }

    /**
     * "InvoiceResource.series_id" inside a component, "GET /licence 200/data/can_issue" inline.
     */
    private static function where(string $context, string $path): string
    {
        if (!str_contains($context, ' ')) {
            return $context . $path;
        }

        return $path === '' ? $context : $context . '/' . str_replace('.', '/', ltrim($path, '.'));
    }

    /**
     * @param array<mixed> $types
     */
    private function hasType(mixed $value, array $types): bool
    {
        foreach ($types as $type) {
            $ok = match ($type) {
                'null' => $value === null,
                'boolean' => is_bool($value),
                'integer' => is_int($value),
                'number' => is_int($value) || is_float($value),
                'string' => is_string($value),
                // JSON's [] and {} both decode to an empty PHP array.
                'array' => is_array($value) && array_is_list($value),
                'object' => is_array($value) && ($value === [] || !array_is_list($value)),
                default => true,
            };

            if ($ok) {
                return true;
            }
        }

        return false;
    }
}
