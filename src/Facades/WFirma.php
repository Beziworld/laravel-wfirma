<?php

declare(strict_types=1);

namespace Beziworld\WFirma\Facades;

use Beziworld\WFirma\Testing\WFirmaFake;
use Beziworld\WFirma\WFirmaClient;
use Beziworld\WFirma\WFirmaConfig;
use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \Beziworld\WFirma\Data\Invoice createInvoice(\Beziworld\WFirma\Data\InvoiceRequest $request)
 * @method static \Beziworld\WFirma\Data\Invoice createProforma(\Beziworld\WFirma\Data\InvoiceRequest $request)
 * @method static \Beziworld\WFirma\Data\Invoice createCorrection(\Beziworld\WFirma\Data\CorrectionRequest $request)
 * @method static \Beziworld\WFirma\Data\Invoice updateInvoice(int $id, array<string, mixed> $fields)
 * @method static \Beziworld\WFirma\Data\Invoice ksefStatus(int $id)
 * @method static \Beziworld\WFirma\Data\Invoice invoice(int $id)
 * @method static array{items: list<\Beziworld\WFirma\Data\Invoice>, total: int} findInvoices(array<string, scalar> $conditions = [], int $page = 1, int $limit = 20, string $orderBy = 'Invoice.id', string $direction = 'desc')
 * @method static void deleteInvoice(int $id)
 * @method static string pdf(int $id, string $page = 'invoice')
 * @method static void sendInvoice(int $id, string $email, ?string $subject = null, ?string $body = null)
 * @method static array<array-key, mixed> createContractor(array<string, mixed> $contractor)
 * @method static list<array<array-key, mixed>> findContractors(array<string, scalar> $conditions = [], int $page = 1, int $limit = 20)
 * @method static list<array<array-key, mixed>> findGoods(array<string, scalar> $conditions = [], int $page = 1, int $limit = 20)
 * @method static array<array-key, mixed> addPayment(int $invoiceId, float $value, ?\DateTimeInterface $date = null, ?string $paymentMethod = null)
 * @method static list<array<array-key, mixed>> findPayments(array<string, scalar> $conditions = [], int $page = 1, int $limit = 20)
 * @method static array<array-key, mixed> createWebhook(string $event, ?string $url = null, string $dataType = 'json')
 * @method static list<array<array-key, mixed>> webhooks(int $page = 1, int $limit = 20)
 * @method static void deleteWebhook(int $id)
 * @method static string webhookUrl(string $event)
 * @method static array<array-key, mixed> call(string $module, string $action, ?int $id = null, ?array<array-key, mixed> $body = null)
 * @method static \Beziworld\WFirma\WFirmaConfig config()
 *
 * @see WFirmaClient
 */
final class WFirma extends Facade
{
    /**
     * Replaces wFirma HTTP responses with canned ones for the current test.
     *
     * @param array<string, mixed> $responses Overrides keyed by a module/action pattern, see WFirmaFake::fake().
     */
    public static function fake(array $responses = []): WFirmaFake
    {
        /** @var array<string, array<array-key, mixed>|\GuzzleHttp\Promise\PromiseInterface|\Illuminate\Http\Client\Response|(Closure(\Illuminate\Http\Client\Request): mixed)> $responses */
        return self::testDouble()->fake($responses);
    }

    /**
     * @param (Closure(\Illuminate\Http\Client\Request): bool)|null $callback
     */
    public static function assertSent(?Closure $callback = null): void
    {
        self::testDouble()->assertSent($callback);
    }

    /**
     * @param (Closure(\Illuminate\Http\Client\Request): bool)|null $callback
     */
    public static function assertNotSent(?Closure $callback = null): void
    {
        self::testDouble()->assertNotSent($callback);
    }

    public static function assertSentCount(int $count): void
    {
        self::testDouble()->assertSentCount($count);
    }

    public static function assertNothingSent(): void
    {
        self::testDouble()->assertNothingSent();
    }

    /**
     * @param (Closure(array<array-key, mixed>): bool)|null $callback
     */
    public static function assertInvoiceCreated(?Closure $callback = null): void
    {
        self::testDouble()->assertInvoiceCreated($callback);
    }

    /**
     * @param (Closure(array<array-key, mixed>): bool)|null $callback
     */
    public static function assertCorrectionCreated(int $invoiceId, ?Closure $callback = null): void
    {
        self::testDouble()->assertCorrectionCreated($invoiceId, $callback);
    }

    public static function assertInvoiceSent(int $invoiceId, ?string $email = null): void
    {
        self::testDouble()->assertInvoiceSent($invoiceId, $email);
    }

    protected static function getFacadeAccessor(): string
    {
        return WFirmaClient::class;
    }

    private static function testDouble(): WFirmaFake
    {
        $app = static::getFacadeApplication();
        $configured = $app?->make(Config::class)->get('wfirma.base_url');
        $hosts = [WFirmaConfig::DEFAULT_URL];

        if (is_string($configured) && trim($configured) !== '' && rtrim(trim($configured), '/') !== WFirmaConfig::DEFAULT_URL) {
            $hosts[] = rtrim(trim($configured), '/');
        }

        return new WFirmaFake($app?->make(HttpFactory::class) ?? new HttpFactory(), $hosts);
    }
}
