<?php

declare(strict_types=1);

use Beziworld\WFirma\Data\CorrectionRequest;
use Beziworld\WFirma\Data\InvoiceContent;
use Beziworld\WFirma\Data\InvoiceRequest;
use Beziworld\WFirma\Exceptions\ApiException;
use Beziworld\WFirma\Facades\WFirma;
use Beziworld\WFirma\Support\HttpLogger;
use Beziworld\WFirma\Support\RetryPolicy;
use Beziworld\WFirma\WFirmaClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\AssertionFailedError;

beforeEach(function (): void {
    config()->set('wfirma.retry.sleep', 1);
});

it('retries transient failures of read-only actions', function (): void {
    Http::fake([WFIRMA . '/invoices/get/1*' => Http::sequence()
        ->push('<html>', 503)
        ->push(['invoices' => ['0' => ['invoice' => ['id' => '1']]], 'status' => ['code' => 'OK']])]);

    expect(WFirma::invoice(1)->id)->toBe(1);

    Http::assertSentCount(2);
});

it('retries pdf downloads and searches', function (): void {
    Http::fake([
        WFIRMA . '/invoices/download/1*' => Http::sequence()->push('', 502)->push('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']),
        WFIRMA . '/invoices/find*' => Http::sequence()->push('', 429)->push(['invoices' => ['parameters' => ['total' => '3']], 'status' => ['code' => 'OK']]),
    ]);

    expect(WFirma::pdf(1))->toBe('%PDF-1.4')
        ->and(WFirma::findInvoices()['total'])->toBe(3);

    Http::assertSentCount(4);
});

it('never retries writes', function (Closure $call): void {
    Http::fake([WFIRMA . '/*' => Http::response('<html>', 503)]);

    expect($call)->toThrow(ApiException::class);

    Http::assertSentCount(1);
})->with([
    'invoice' => [fn() => WFirma::createInvoice(new InvoiceRequest(5, [new InvoiceContent('x', 1)]))],
    'correction' => [fn() => WFirma::createCorrection(new CorrectionRequest(5, [new InvoiceContent('x', 1)]))],
    'e-mail' => [fn() => WFirma::sendInvoice(5, 'jan@example.com')],
    'payment' => [fn() => WFirma::addPayment(5, 10)],
    'webhook' => [fn() => WFirma::createWebhook('invoice/add', 'https://example.com/hook')],
]);

it('does not retry client errors', function (): void {
    Http::fake([WFIRMA . '/*' => Http::response(['status' => ['code' => 'AUTH']], 401)]);

    expect(fn() => WFirma::invoice(1))->toThrow(ApiException::class, 'AUTH');

    Http::assertSentCount(1);
});

it('gives up after the configured attempts', function (): void {
    config()->set('wfirma.retry.attempts', 2);
    Http::fake([WFIRMA . '/*' => Http::response('', 502)]);

    expect(fn() => WFirma::invoice(1))->toThrow(ApiException::class, 'HTTP 502');

    Http::assertSentCount(2);
});

it('can disable retrying', function (): void {
    config()->set('wfirma.retry.attempts', 1);
    Http::fake([WFIRMA . '/*' => Http::response('', 500)]);

    expect(fn() => WFirma::invoice(1))->toThrow(ApiException::class);

    Http::assertSentCount(1);
});

it('retries connection errors and wraps the last one', function (): void {
    Http::fake([WFIRMA . '/*' => fn() => throw new ConnectionException('timed out')]);

    expect(fn() => WFirma::invoice(1))->toThrow(ApiException::class, 'Could not connect to wFirma');
});

it('classifies transient failures', function (): void {
    expect(RetryPolicy::isTransient(new ConnectionException('x')))->toBeTrue()
        ->and(RetryPolicy::isTransient(new RuntimeException('x')))->toBeFalse();
});

it('logs requests to the configured channel without credentials', function (): void {
    config()->set('wfirma.log.channel', 'wfirma-test');
    $logger = Mockery::mock(Psr\Log\LoggerInterface::class);
    $logger->shouldReceive('log')->once()->withArgs(fn(string $level, string $message, array $context): bool => $level === 'info'
        && $message === 'wFirma API request'
        && $context['method'] === 'GET'
        && $context['url'] === WFIRMA . '/invoices/get/1?inputFormat=json&outputFormat=json&company_id=777'
        && $context['status'] === 200
        && is_int($context['duration_ms'])
        && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret'));
    Log::shouldReceive('channel')->with('wfirma-test')->andReturn($logger);
    Http::fake([WFIRMA . '/*' => Http::response(['invoices' => ['0' => ['invoice' => ['id' => '1']]], 'status' => ['code' => 'OK']])]);

    app()->forgetInstance(Beziworld\WFirma\WFirmaConfig::class);
    app()->forgetInstance(WFirmaClient::class);
    WFirma::clearResolvedInstances();

    expect(WFirma::invoice(1)->id)->toBe(1);
});

it('masks credential-like query parameters in logged URLs', function (): void {
    expect(HttpLogger::maskedUrl('https://user:pw@api.test/v1/x?accessKey=abc&page=2&token=t'))
        ->toBe('https://api.test/v1/x?accessKey=***&page=2&token=***')
        ->and(HttpLogger::maskedUrl('https://api.test/v1/x'))->toBe('https://api.test/v1/x');
});

it('adds a section to the about command', function (): void {
    Artisan::call('about', ['--only' => 'wfirma', '--json' => true]);

    $about = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($about['w_firma'])->toMatchArray(['credentials' => 'CONFIGURED', 'company' => 'CONFIGURED', 'webhooks' => '/wfirma/webhook', 'log_channel' => 'none'])
        ->and(json_encode($about, JSON_THROW_ON_ERROR))->not->toContain('hook-secret')->not->toContain('"secret"');
});

it('reports missing credentials in the about command', function (): void {
    config()->set('wfirma.app_key', null);
    config()->set('wfirma.webhooks.secret', null);

    Artisan::call('about', ['--only' => 'wfirma', '--json' => true]);

    expect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['w_firma'])
        ->toMatchArray(['credentials' => 'MISSING', 'webhooks' => '/wfirma/webhook (secret MISSING)']);
});

it('pings the API', function (): void {
    WFirma::fake();

    $this->artisan('wfirma:ping')->expectsOutputToContain('1 invoices available')->assertSuccessful();

    WFirma::assertSent(fn(Request $request): bool => str_contains($request->url(), '/invoices/find') && str_contains($request->body(), '"limit":1'));
});

it('reports a failed ping', function (): void {
    Http::fake([WFIRMA . '/*' => Http::response(['status' => ['code' => 'AUTH']], 401)]);

    $this->artisan('wfirma:ping')->expectsOutputToContain('AUTH')->assertFailed();
});

it('fakes the whole invoicing flow', function (): void {
    WFirma::fake();

    $invoice = WFirma::createInvoice(new InvoiceRequest(55, [new InvoiceContent('Usługa', 200)], attributes: ['id_external' => 'order-7']));
    WFirma::sendInvoice($invoice->id, 'jan@example.com');
    WFirma::createCorrection(new CorrectionRequest($invoice->id, [new InvoiceContent('Usługa', 150, parentId: 1)], 'Rabat'));

    expect($invoice->fullNumber)->toBe('FV 1/12/2026')
        ->and(WFirma::pdf($invoice->id))->toStartWith('%PDF')
        ->and(WFirma::ksefStatus($invoice->id)->isInKsef())->toBeFalse()
        ->and(WFirma::findInvoices()['total'])->toBe(1)
        ->and(WFirma::findContractors()[0]['id'])->toBe('55');

    WFirma::assertInvoiceCreated(fn(array $body): bool => $body['id_external'] === 'order-7');
    WFirma::assertCorrectionCreated(1234, fn(array $body): bool => $body['description'] === 'Rabat');
    WFirma::assertInvoiceSent(1234, 'jan@example.com');
    WFirma::assertSent(fn(Request $request): bool => $request->hasHeader('appKey', 'app'));
    WFirma::assertSentCount(7);
});

it('accepts response overrides', function (): void {
    WFirma::fake(['invoices/get/*' => ['invoices' => ['0' => ['invoice' => ['id' => '1234', 'ksef_reference_number' => 'KSEF-1']]], 'status' => ['code' => 'OK']]]);

    expect(WFirma::ksefStatus(1234)->ksefNumber)->toBe('KSEF-1');
});

it('covers a custom base url', function (): void {
    config()->set('wfirma.base_url', 'https://api-test.wfirma.pl');
    app()->forgetInstance(Beziworld\WFirma\WFirmaConfig::class);
    app()->forgetInstance(WFirmaClient::class);
    WFirma::clearResolvedInstances();
    WFirma::fake();

    expect(WFirma::invoice(1234)->id)->toBe(1234);

    WFirma::assertSentCount(1);
});

it('fails assertions when nothing matches', function (): void {
    WFirma::fake();
    WFirma::assertNothingSent();
    WFirma::assertNotSent();

    expect(fn() => WFirma::assertInvoiceCreated())->toThrow(AssertionFailedError::class)
        ->and(fn() => WFirma::assertCorrectionCreated(1))->toThrow(AssertionFailedError::class)
        ->and(fn() => WFirma::assertInvoiceSent(1))->toThrow(AssertionFailedError::class);
});

it('ignores requests to other services in assertions', function (): void {
    WFirma::fake();
    Http::fake(['https://other.test/*' => Http::response([])]);
    Http::get('https://other.test/ping');

    WFirma::assertNothingSent();
});
