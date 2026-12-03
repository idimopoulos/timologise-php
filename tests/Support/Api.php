<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Support;

use Nyholm\Psr7\Factory\Psr17Factory;
use TimologiseOnline\Client\TimologiseClient;

/**
 * Builds clients and the bodies the instance answers with.
 */
final class Api
{
    public static function client(FakeHttpClient $http, string $token = 'secret-key', string $url = 'https://acme.timologise.online'): TimologiseClient
    {
        $factory = new Psr17Factory();

        return new TimologiseClient($url, $token, $http, $factory, $factory);
    }

    /**
     * An InvoiceResource.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    public static function invoice(array $overrides = []): array
    {
        return $overrides + [
            'id' => 41,
            'state' => 'draft',
            'number' => null,
            'invoice_type' => '11.1',
            'series_code' => 'ΑΛΠ',
            'external_reference' => 'wc:shop.example:order-1',
            'issue_date' => null,
            'mark' => null,
            'held_by_provider' => false,
            'correctable' => false,
            'transmission_failure' => null,
            'correlated_invoice_id' => null,
            'total_value' => '124.00',
            'share_url' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function transmitted(int $id = 41, string $number = '17', string $mark = '400001234567890'): array
    {
        return self::invoice(['id' => $id, 'state' => 'transmitted', 'number' => $number, 'mark' => $mark, 'issue_date' => '2026-12-03']);
    }

    /**
     * A 409 carrying the document.
     *
     * @param array<string, mixed> $invoice
     *
     * @return array<string, mixed>
     */
    public static function conflict(string $code, array $invoice, string $detail = 'Refused.'): array
    {
        return ['error' => ['code' => $code, 'detail' => $detail], 'invoice' => $invoice];
    }

    /**
     * @return array<string, mixed>
     */
    public static function error(string $code, string $detail = 'Refused.'): array
    {
        return ['error' => ['code' => $code, 'detail' => $detail]];
    }
}
