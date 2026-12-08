<?php

declare(strict_types=1);

use Beziworld\WFirma\Data\CorrectionRequest;
use Beziworld\WFirma\Data\InvoiceContent;
use Beziworld\WFirma\Data\InvoiceRequest;
use Beziworld\WFirma\Events\KsefStatusChanged;
use Beziworld\WFirma\Events\WebhookReceived;
use Beziworld\WFirma\Exceptions\InvalidConfiguration;
use Beziworld\WFirma\Facades\WFirma;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

const WF_KSEF_INVOICE = [
    'id' => '1234', 'fullnumber' => 'FV 1/11/2026', 'type' => 'normal', 'paymentstate' => 'unpaid', 'total' => '246.00',
    'ksef_status' => 'ok', 'ksef_reference_number' => '5261040828-20261104-0100A1B2C3D4-E5', 'ksef_registration_date' => '2026-11-04 10:15:00',
];

function wfOk(string $module, string $record, array $data): array
{
    return [$module => ['0' => [$record => $data]], 'status' => ['code' => 'OK']];
}

it('reads the ksef state of an invoice', function (): void {
    Http::fake([WFIRMA . '/invoices/get/1234*' => Http::response(wfOk('invoices', 'invoice', WF_KSEF_INVOICE))]);

    $invoice = WFirma::ksefStatus(1234);

    expect($invoice->isInKsef())->toBeTrue()
        ->and($invoice->ksefStatus)->toBe('ok')
        ->and($invoice->ksefNumber)->toBe('5261040828-20261104-0100A1B2C3D4-E5')
        ->and($invoice->ksefRegisteredAt?->format('Y-m-d H:i'))->toBe('2026-11-04 10:15')
        ->and($invoice->isDraft())->toBeFalse();
});

it('treats empty ksef fields as not submitted', function (): void {
    $invoice = Beziworld\WFirma\Data\Invoice::fromArray(['id' => '1', 'type' => 'normal_draft', 'ksef_reference_number' => '', 'ksef_registration_date' => '0000-00-00 00:00:00']);

    expect($invoice->isInKsef())->toBeFalse()
        ->and($invoice->ksefRegisteredAt)->toBeNull()
        ->and($invoice->isDraft())->toBeTrue();
});

it('issues a correction with corrected and added lines', function (): void {
    Http::fake([WFIRMA . '/invoices/add*' => Http::response(wfOk('invoices', 'invoice', ['id' => '1300', 'type' => 'correction', 'parent_id' => '1234', 'fullnumber' => 'FK 1/11/2026']))]);

    $correction = WFirma::createCorrection(new CorrectionRequest(
        invoiceId: 1234,
        contents: [new InvoiceContent('Usługa', 80.0, parentId: 19630727), new InvoiceContent('Rabat', -10.0)],
        reason: 'Zmiana ceny',
        date: new DateTimeImmutable('2026-11-20'),
    ));

    expect($correction->isCorrection())->toBeTrue()
        ->and($correction->parentId)->toBe(1234);

    Http::assertSent(fn(Request $request): bool => $request->body() === '{"invoices":{"0":{"invoice":{"type":"correction","parent_id":1234,"date":"2026-11-20","description":"Zmiana ceny","invoicecontents":{"0":{"invoicecontent":{"parent_id":19630727,"name":"Usługa","unit":"szt.","count":"1.00","price":"80.00","vat":"23"}},"1":{"invoicecontent":{"name":"Rabat","unit":"szt.","count":"1.00","price":"-10.00","vat":"23"}}}}}}}');
});

it('validates correction requests', function (): void {
    expect(fn() => new CorrectionRequest(0, [new InvoiceContent('x', 1)]))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new CorrectionRequest(1, []))->toThrow(InvalidArgumentException::class)
        ->and((new CorrectionRequest(1, [new InvoiceContent('x', 1)], contractor: 5))->toArray()['contractor'])->toBe(['id' => 5]);
});

it('creates pro forma invoices', function (): void {
    WFirma::fake(['invoices/add' => wfOk('invoices', 'invoice', ['id' => '9', 'type' => 'proforma'])]);

    $proforma = WFirma::createProforma(new InvoiceRequest(55, [new InvoiceContent('x', 10)]));
    WFirma::createProforma(new InvoiceRequest(55, [new InvoiceContent('x', 10)], type: 'bill'));

    expect($proforma->isProforma())->toBeTrue();
    WFirma::assertInvoiceCreated(fn(array $invoice): bool => $invoice['type'] === 'proforma');
    WFirma::assertInvoiceCreated(fn(array $invoice): bool => $invoice['type'] === 'proforma_bill');
});

it('updates invoices and registers payments', function (): void {
    WFirma::fake();

    WFirma::updateInvoice(1234, ['description' => 'Nowy opis']);
    $payment = WFirma::addPayment(1234, 246, new DateTimeImmutable('2026-12-02'), 'transfer');

    expect($payment['id'])->toBe('1825983')
        ->and(WFirma::findPayments(['Payment.date ge' => '2026-12-01']))->toBe([]);

    WFirma::assertSent(fn(Request $request): bool => str_contains($request->url(), '/invoices/edit/1234')
        && $request->body() === '{"invoices":{"0":{"invoice":{"description":"Nowy opis"}}}}');
    WFirma::assertSent(fn(Request $request): bool => str_contains($request->url(), '/payments/add')
        && $request->body() === '{"payments":{"0":{"payment":{"object_name":"invoice","object_id":1234,"value":"246.00","date":"2026-12-02","payment_method":"transfer"}}}}');
});

it('manages webhooks with a tokenised package url', function (): void {
    WFirma::fake();

    $webhook = WFirma::createWebhook('invoice_ksefs/change_state');
    WFirma::webhooks();
    WFirma::deleteWebhook(77);

    expect($webhook['id'])->toBe('77');

    WFirma::assertSent(function (Request $request): bool {
        $hook = json_decode($request->body(), true)['webhooks']['0']['webhook'] ?? null;

        return str_contains($request->url(), '/webhooks/add')
            && $hook['event'] === 'invoice_ksefs/change_state'
            && $hook['data_type'] === 'json'
            && str_contains($hook['url'], '/wfirma/webhook?')
            && str_contains($hook['url'], 'token=hook-secret');
    });
    WFirma::assertSent(fn(Request $request): bool => str_contains($request->url(), '/webhooks/delete/77'));
});

it('rejects unknown webhook events and a missing secret', function (): void {
    config()->set('wfirma.webhooks.secret', null);
    app()->forgetInstance(Beziworld\WFirma\WFirmaConfig::class);
    app()->forgetInstance(Beziworld\WFirma\WFirmaClient::class);
    WFirma::clearResolvedInstances();

    expect(fn() => WFirma::createWebhook('invoice/delete', 'https://example.com'))->toThrow(InvalidArgumentException::class)
        ->and(fn() => WFirma::webhookUrl('invoice/add'))->toThrow(InvalidConfiguration::class, 'WFIRMA_WEBHOOK_SECRET');
});

describe('webhook route', function (): void {
    beforeEach(function (): void {
        Event::fake();
    });

    it('dispatches events for authentic requests', function (): void {
        $this->postJson('/wfirma/webhook?event=invoice_ksefs/change_state&token=hook-secret', ['invoice' => ['id' => 1234]])
            ->assertOk()
            ->assertExactJson(['status' => ['code' => 'OK']]);

        Event::assertDispatched(WebhookReceived::class, fn(WebhookReceived $event): bool => $event->event === 'invoice_ksefs/change_state'
            && $event->payload === ['invoice' => ['id' => 1234]]);
        Event::assertDispatched(KsefStatusChanged::class, fn(KsefStatusChanged $event): bool => $event->payload['invoice']['id'] === 1234);
    });

    it('accepts non-json bodies', function (): void {
        $this->call('POST', '/wfirma/webhook?event=invoice/add&token=hook-secret', [], [], [], ['CONTENT_TYPE' => 'application/xml'], '<api><invoices/></api>')
            ->assertOk();

        Event::assertDispatched(WebhookReceived::class, fn(WebhookReceived $event): bool => $event->body === '<api><invoices/></api>' && $event->payload === []);
        Event::assertNotDispatched(KsefStatusChanged::class);
    });

    it('rejects a wrong token and unknown events', function (): void {
        $this->postJson('/wfirma/webhook?event=invoice/add&token=wrong', [])->assertForbidden();
        $this->postJson('/wfirma/webhook?event=invoice/add', [])->assertForbidden();
        $this->postJson('/wfirma/webhook?event=other&token=hook-secret', [])->assertStatus(400);

        Event::assertNotDispatched(WebhookReceived::class);
    });
});
