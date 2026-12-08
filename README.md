# Laravel wFirma

[![tests](https://github.com/beziworld/laravel-wfirma/actions/workflows/tests.yml/badge.svg)](https://github.com/beziworld/laravel-wfirma/actions/workflows/tests.yml)
[![Latest Version](https://img.shields.io/packagist/v/beziworld/laravel-wfirma.svg)](https://packagist.org/packages/beziworld/laravel-wfirma)
[![License](https://img.shields.io/packagist/l/beziworld/laravel-wfirma.svg)](LICENSE.md)

[wFirma](https://wfirma.pl) API client for Laravel: invoices, corrections, pro forma invoices, KSeF status, PDF,
e-mail delivery, payments, contractors, goods and webhooks, with API key authentication and JSON. The client builds and unwraps wFirma's numerically keyed JSON for you.

[Polska wersja dokumentacji](README.pl.md)

## Installation

```bash
composer require beziworld/laravel-wfirma
php artisan vendor:publish --tag=wfirma-config   # optional
```

```dotenv
WFIRMA_ACCESS_KEY=your-access-key   # Settings > Security > Applications > API keys
WFIRMA_SECRET_KEY=your-secret-key
WFIRMA_APP_KEY=your-app-key         # issued by wFirma for your integration
WFIRMA_COMPANY_ID=123456            # required when the user has more than one company
```

## Issue an invoice

```php
use Beziworld\WFirma\Data\InvoiceContent;
use Beziworld\WFirma\Data\InvoiceRequest;
use Beziworld\WFirma\Facades\WFirma;

$invoice = WFirma::createInvoice(new InvoiceRequest(
    contractor: [
        'name' => 'ACME Sp. z o.o.', 'nip' => '5261040828',
        'street' => 'Prosta 1', 'zip' => '00-001', 'city' => 'Warszawa', 'email' => 'faktury@acme.pl',
    ],                                                // or an existing contractor id
    contents: [
        new InvoiceContent('Consulting', price: 1000.00, count: 2),
        new InvoiceContent('Training', price: 500.00, vat: 'zw'),
    ],
    paymentDate: now()->addDays(14),
    priceType: 'netto',                               // prices are net; "brutto" for gross prices
    attributes: ['id_external' => $order->number],
));

$invoice->fullNumber;   // "FV 1/11/2026"
$invoice->total;        // "2500.00"

WFirma::sendInvoice($invoice->id, 'faktury@acme.pl', 'Your invoice');
$pdf = WFirma::pdf($invoice->id);
```

## KSeF

wFirma submits issued sales invoices to KSeF on its own when the KSeF integration is enabled for the API user
(wFirma: Income > KSeF and integrations) and the user has an active KSeF authorisation. The API offers no action
that sends an invoice or returns the UPO; read the state back instead:

```php
$invoice = WFirma::ksefStatus($invoice->id);   // same as WFirma::invoice()

$invoice->isInKsef();          // true once KSeF assigned a number
$invoice->ksefNumber;          // ksef_reference_number
$invoice->ksefStatus;          // ksef_status code
$invoice->ksefRegisteredAt;    // ksef_registration_date
```

Drafts (`type: 'normal_draft'`, `'bill_draft'`, `'margin_draft'`) are not sent to KSeF; `$invoice->isDraft()`.
To be notified of status changes, register the `invoice_ksefs/change_state` webhook (see below).

## Corrections and pro forma invoices

```php
use Beziworld\WFirma\Data\CorrectionRequest;

$correction = WFirma::createCorrection(new CorrectionRequest(
    invoiceId: $invoice->id,
    contents: [
        new InvoiceContent('Consulting', price: 800.00, count: 2, parentId: 19630727), // corrects that line
        new InvoiceContent('Extra hour', price: 100.00),                             // adds a line
    ],
    reason: 'Price change',
));

$proforma = WFirma::createProforma(new InvoiceRequest(contractor: 55, contents: [...]));
$proforma->isProforma();
```

Lines that are not passed stay unchanged; lines cannot be removed, only corrected. For a second correction use the
line ids of the latest correction. The API does not convert a pro forma into a VAT invoice; issue the VAT invoice
with `createInvoice()`.

## Payments and edits

```php
WFirma::addPayment($invoice->id, 2500.00, now(), 'transfer');
WFirma::findPayments(['Payment.date ge' => '2026-11-01']);
WFirma::updateInvoice($invoice->id, ['description' => 'Order 1001']);
```

## Webhooks

wFirma calls a URL on `invoice/add`, `payments/add`, `warehouse_good/change_state` and `invoice_ksefs/change_state`.
It does not sign the requests, so the package route accepts only requests carrying your secret token:

```dotenv
WFIRMA_WEBHOOKS_ENABLED=true
WFIRMA_WEBHOOK_SECRET=a-long-random-string
```

```php
WFirma::createWebhook('invoice_ksefs/change_state');   // registers route('wfirma.webhook') with the token
WFirma::webhooks();
WFirma::deleteWebhook($id);
```

Listen to `Beziworld\WFirma\Events\WebhookReceived` (`$event->event`, `$event->payload`, `$event->body`) and
`Beziworld\WFirma\Events\KsefStatusChanged`. wFirma does not document the payload, so the events carry it as
received; call `WFirma::ksefStatus($id)` to read the authoritative state. The route (`POST|GET /wfirma/webhook`,
`WFIRMA_WEBHOOK_PATH`) answers with the `OK` status wFirma expects. Exclude it from CSRF protection if it runs under
the `web` middleware group; the token travels in the query string, so keep it out of access logs.

## Search

```php
// conditions are combined with AND; "field operator" keys select other operators (ne, gt, lt, ge, le, like, in)
$result = WFirma::findInvoices(['Invoice.paymentstate' => 'unpaid', 'Invoice.date ge' => '2026-11-01'], page: 1, limit: 50);
$result['items'];   // list<Invoice>
$result['total'];

WFirma::findContractors(['Contractor.nip' => '5261040828']);
WFirma::findGoods(['Good.code' => 'SKU-1']);
WFirma::createContractor(['name' => 'ACME', 'nip' => '5261040828']);
```

Any other module is available through `WFirma::call($module, $action, $id, $body)`; the body uses wFirma's
structure, e.g. `['payments' => ['0' => ['payment' => [...]]]]`.

## Exceptions

`ApiException` exposes the wFirma status through `statusCode()` (`ERROR`, `AUTH`, `ACCESS DENIED`, `NOT FOUND`,
`COMPANY ID REQUIRED`, ...), the field validation messages through `errors()` (also from nested contractor and
lines) and `isLimitExceeded()` for request or time limits. wFirma does not publish exact limits and recommends
running large batches at night.

## Testing your application

`WFirma::fake()` replaces wFirma responses with canned ones, so the real client and data objects run in your tests
without network access. Assertions see only requests sent to wFirma.

```php
use Beziworld\WFirma\Facades\WFirma;

WFirma::fake();                                                    // invoices, PDF, e-mail, payments, webhooks
WFirma::fake(['invoices/get/*' => ['invoices' => ['0' => ['invoice' => ['id' => '1', 'ksef_reference_number' => 'KSEF-1']]],
    'status' => ['code' => 'OK']]]);                               // override any module/action

$this->post('/checkout', [...]);

WFirma::assertInvoiceCreated(fn (array $invoice) => $invoice['id_external'] === 'order-1001');
WFirma::assertCorrectionCreated(1234, fn (array $correction) => $correction['description'] === 'Price change');
WFirma::assertInvoiceSent(1234, 'faktury@acme.pl');
WFirma::assertSent(fn (Illuminate\Http\Client\Request $request) => str_contains($request->url(), '/payments/add'));
WFirma::assertSentCount(3);
WFirma::assertNothingSent();
```

## Reliability and diagnostics

- **Retries:** connection errors, HTTP 429 and 5xx responses of read-only actions (`find`, `get`, `download`) are
  retried with an exponential delay (`WFIRMA_RETRY_ATTEMPTS=3`, `WFIRMA_RETRY_SLEEP=200` ms, `1` disables it).
  Issuing invoices and corrections, sending e-mails, adding payments and webhooks and deleting are never retried,
  because wFirma has no idempotency key.
- **Logging:** set `WFIRMA_LOG_CHANNEL` to a log channel to record the method, URL, status and duration of every
  request. Bodies, headers and API keys are never logged.
- **Health check:** `php artisan wfirma:ping` verifies the credentials with a read-only invoice search.
- **About:** `php artisan about` shows whether credentials and the company are set, the webhook route and the log
  channel.

## Development

```bash
composer install
composer ci   # pint --test, phpstan (level 8), pest
```

## Author

Created and maintained by **Kamil Ćwiertnia**, [beziworld.eu](https://beziworld.eu).

- E-mail: [biuro@beziworld.eu](mailto:biuro@beziworld.eu)
- Issues: [GitHub issues](https://github.com/beziworld/laravel-wfirma/issues)

Need an invoicing integration? Get in touch through [beziworld.eu](https://beziworld.eu).

### Other packages by the author

[laravel-fakturownia](https://github.com/beziworld/laravel-fakturownia) ·
[laravel-infakt](https://github.com/beziworld/laravel-infakt) ·
[laravel-company-data](https://github.com/beziworld/laravel-company-data) ·
[laravel-nbp](https://github.com/beziworld/laravel-nbp)

## License

MIT. See [LICENSE.md](LICENSE.md). This package is not affiliated with wFirma.
