<?php

declare(strict_types=1);

namespace Beziworld\WFirma\Testing;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Assert as PHPUnit;

/**
 * Test double for applications that use the wFirma client.
 *
 * It works at the HTTP layer: it registers canned wFirma responses on the
 * application's HTTP client factory, so the real client and its data objects
 * run unchanged while no request leaves the test. Assertions inspect only the
 * requests sent to the wFirma hosts.
 */
final class WFirmaFake
{
    /**
     * @param list<string> $hosts Base URLs of the wFirma API, e.g. ["https://api2.wfirma.pl"].
     */
    public function __construct(
        private readonly HttpFactory $http,
        private readonly array $hosts,
    ) {}

    /**
     * Registers the canned responses.
     *
     * @param array<string, array<array-key, mixed>|PromiseInterface|Response|(Closure(Request): mixed)> $responses
     *        Overrides keyed by a module/action pattern such as "invoices/get/*" or "invoices/find".
     *        An array becomes a JSON response with HTTP 200 and is returned as given, so include
     *        "status" => ["code" => "OK"] in successful payloads.
     */
    public function fake(array $responses = []): self
    {
        $stubs = [];

        foreach ($responses + self::defaults() as $path => $response) {
            foreach ($this->hosts as $host) {
                $pattern = rtrim($host, '/') . '/' . trim($path, '/*') . '*';

                // Overrides come first, so a default never replaces an override of the same action.
                if (! array_key_exists($pattern, $stubs)) {
                    $stubs[$pattern] = is_array($response) ? HttpFactory::response($response) : $response;
                }
            }
        }

        $this->http->fake($stubs);

        return $this;
    }

    /**
     * Asserts that at least one wFirma request matched the callback.
     *
     * @param (Closure(Request): bool)|null $callback
     */
    public function assertSent(?Closure $callback = null): void
    {
        PHPUnit::assertTrue($this->recorded($callback)->isNotEmpty(), 'No matching wFirma request was sent.');
    }

    /**
     * @param (Closure(Request): bool)|null $callback
     */
    public function assertNotSent(?Closure $callback = null): void
    {
        PHPUnit::assertTrue($this->recorded($callback)->isEmpty(), 'An unexpected wFirma request was sent.');
    }

    public function assertSentCount(int $count): void
    {
        PHPUnit::assertCount($count, $this->recorded(), sprintf('Expected %d wFirma requests, %d were sent.', $count, $this->recorded()->count()));
    }

    public function assertNothingSent(): void
    {
        $this->assertSentCount(0);
    }

    /**
     * Asserts that an invoice (not a correction) was created, optionally matching the invoice record.
     *
     * @param (Closure(array<array-key, mixed>): bool)|null $callback Receives the invoice record, e.g. ['type' => 'normal', ...].
     */
    public function assertInvoiceCreated(?Closure $callback = null): void
    {
        $this->assertSent(static function (Request $request) use ($callback): bool {
            $invoice = self::invoiceRecord($request);

            return $invoice !== null
                && ($invoice['type'] ?? null) !== 'correction'
                && ($callback === null || $callback($invoice));
        });
    }

    /**
     * Asserts that a correction of the invoice was issued, optionally matching the correction record.
     *
     * @param (Closure(array<array-key, mixed>): bool)|null $callback
     */
    public function assertCorrectionCreated(int $invoiceId, ?Closure $callback = null): void
    {
        $this->assertSent(static function (Request $request) use ($invoiceId, $callback): bool {
            $invoice = self::invoiceRecord($request);

            return $invoice !== null
                && ($invoice['type'] ?? null) === 'correction'
                && (int) ($invoice['parent_id'] ?? 0) === $invoiceId
                && ($callback === null || $callback($invoice));
        });
    }

    /**
     * Asserts that the invoice was sent by e-mail, optionally to the given address.
     */
    public function assertInvoiceSent(int $invoiceId, ?string $email = null): void
    {
        $this->assertSent(static fn(Request $request): bool => str_ends_with(self::path($request), '/invoices/send/' . $invoiceId)
            && ($email === null || str_contains($request->body(), json_encode(['name' => 'email', 'value' => $email], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))));
    }

    /**
     * Requests sent to wFirma, optionally filtered by the callback.
     *
     * @param (Closure(Request): bool)|null $callback
     * @return Collection<int, Request>
     */
    public function recorded(?Closure $callback = null): Collection
    {
        $hosts = array_map(static fn(string $url): mixed => parse_url($url, PHP_URL_HOST), $this->hosts);

        return $this->http->recorded()
            ->map(static fn(array $pair): Request => $pair[0])
            ->filter(static fn(Request $request): bool => in_array(parse_url($request->url(), PHP_URL_HOST), $hosts, true)
                && ($callback === null || $callback($request)))
            ->values();
    }

    /**
     * The invoice record of an invoices/add request, or null for any other request.
     *
     * @return array<array-key, mixed>|null
     */
    private static function invoiceRecord(Request $request): ?array
    {
        if (! str_ends_with(self::path($request), '/invoices/add')) {
            return null;
        }

        $body = json_decode($request->body(), true);
        $invoice = is_array($body) ? data_get($body, 'invoices.0.invoice') : null;

        return is_array($invoice) ? $invoice : null;
    }

    private static function path(Request $request): string
    {
        $path = parse_url($request->url(), PHP_URL_PATH);

        return is_string($path) ? rtrim($path, '/') : '';
    }

    /**
     * @return array<string, array<array-key, mixed>|PromiseInterface>
     */
    private static function defaults(): array
    {
        $invoice = [
            'id' => '1234', 'fullnumber' => 'FV 1/12/2026', 'type' => 'normal', 'paymentstate' => 'unpaid',
            'total' => '246.00', 'netto' => '200.00', 'tax' => '46.00', 'currency' => 'PLN',
            'date' => '2026-12-01', 'paymentdate' => '2026-12-15', 'contractor' => ['id' => '55', 'name' => 'ACME Sp. z o.o.'],
            'ksef_status' => '', 'ksef_reference_number' => '', 'ksef_registration_date' => '',
        ];
        $ok = ['code' => 'OK'];

        return [
            'invoices/add' => ['invoices' => ['0' => ['invoice' => $invoice]], 'status' => $ok],
            'invoices/edit' => ['invoices' => ['0' => ['invoice' => $invoice]], 'status' => $ok],
            'invoices/get' => ['invoices' => ['0' => ['invoice' => $invoice]], 'status' => $ok],
            'invoices/find' => ['invoices' => ['0' => ['invoice' => $invoice], 'parameters' => ['limit' => '20', 'page' => '1', 'total' => '1']], 'status' => $ok],
            'invoices/download' => HttpFactory::response('%PDF-1.4 fake', 200, ['Content-Type' => 'application/pdf']),
            'invoices/send' => ['status' => $ok],
            'invoices/delete' => ['status' => $ok],
            'payments/add' => ['payments' => ['0' => ['payment' => ['id' => '1825983', 'object_name' => 'invoice', 'object_id' => '1234', 'value' => '246.00', 'date' => '2026-12-02']]], 'status' => $ok],
            'payments/find' => ['payments' => ['parameters' => ['total' => '0']], 'status' => $ok],
            'contractors/add' => ['contractors' => ['0' => ['contractor' => ['id' => '55', 'name' => 'ACME Sp. z o.o.']]], 'status' => $ok],
            'contractors/find' => ['contractors' => ['0' => ['contractor' => ['id' => '55', 'name' => 'ACME Sp. z o.o.']], 'parameters' => ['total' => '1']], 'status' => $ok],
            'goods/find' => ['goods' => ['parameters' => ['total' => '0']], 'status' => $ok],
            'webhooks/add' => ['webhooks' => ['0' => ['webhook' => ['id' => '77', 'url' => 'https://example.com/wfirma/webhook', 'event' => 'invoice/add', 'data_type' => 'json']]], 'status' => $ok],
            'webhooks/find' => ['webhooks' => ['parameters' => ['total' => '0']], 'status' => $ok],
            'webhooks/delete' => ['status' => $ok],
        ];
    }
}
