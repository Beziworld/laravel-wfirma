# Laravel wFirma

Klient API [wFirma](https://wfirma.pl) dla Laravela: faktury, korekty, pro formy, status KSeF, PDF, wysyłka e-mail,
płatności, kontrahenci, towary i webhooki, z uwierzytelnianiem kluczami API i formatem JSON. Pakiet sam buduje i rozpakowuje numerycznie kluczowany JSON wFirmy.

[English documentation](README.md)

## Instalacja

```bash
composer require beziworld/laravel-wfirma
```

```dotenv
WFIRMA_ACCESS_KEY=access-key        # Ustawienia > Bezpieczeństwo > Aplikacje > Klucze API
WFIRMA_SECRET_KEY=secret-key
WFIRMA_APP_KEY=app-key              # wydawany przez wFirmę dla integracji
WFIRMA_COMPANY_ID=123456            # gdy użytkownik ma kilka firm
```

## Wystawienie faktury

```php
use Beziworld\WFirma\Data\InvoiceContent;
use Beziworld\WFirma\Data\InvoiceRequest;
use Beziworld\WFirma\Facades\WFirma;

$faktura = WFirma::createInvoice(new InvoiceRequest(
    contractor: ['name' => 'ACME Sp. z o.o.', 'nip' => '5261040828', 'zip' => '00-001', 'city' => 'Warszawa'],
    contents: [new InvoiceContent('Konsultacje', price: 1000.00, count: 2)],
    paymentDate: now()->addDays(14),
));

WFirma::sendInvoice($faktura->id, 'faktury@acme.pl');
$pdf = WFirma::pdf($faktura->id);
```

## KSeF

wFirma sama wysyła wystawione faktury sprzedaży do KSeF, gdy użytkownik API ma włączoną integrację (PRZYCHODY »
KSEF I INTEGRACJE) i aktywną autoryzację w KSeF. API nie ma akcji wysyłki do KSeF ani pobrania UPO, więc stan
odczytuje się z faktury:

```php
$faktura = WFirma::ksefStatus($faktura->id);

$faktura->isInKsef();        // true, gdy KSeF nadał numer
$faktura->ksefNumber;        // ksef_reference_number
$faktura->ksefStatus;        // ksef_status
$faktura->ksefRegisteredAt;  // ksef_registration_date
```

Faktury robocze (`normal_draft`, `bill_draft`, `margin_draft`) nie trafiają do KSeF.

## Korekty i pro formy

```php
use Beziworld\WFirma\Data\CorrectionRequest;

WFirma::createCorrection(new CorrectionRequest(
    invoiceId: $faktura->id,
    contents: [new InvoiceContent('Konsultacje', price: 800.00, count: 2, parentId: 19630727)],
    reason: 'Zmiana ceny',
));

WFirma::createProforma(new InvoiceRequest(contractor: 55, contents: [...]));
```

Pozycje nieprzekazane pozostają bez zmian; pozycji nie da się usunąć, tylko skorygować. API nie zamienia pro formy
w fakturę VAT, więc fakturę wystawia się przez `createInvoice()`.

## Płatności i edycja

```php
WFirma::addPayment($faktura->id, 2500.00, now(), 'transfer');
WFirma::findPayments(['Payment.date ge' => '2026-11-01']);
WFirma::updateInvoice($faktura->id, ['description' => 'Zamówienie 1001']);
```

## Webhooki

wFirma wywołuje adres przy zdarzeniach `invoice/add`, `payments/add`, `warehouse_good/change_state` oraz
`invoice_ksefs/change_state`. Żądania nie są podpisywane, dlatego trasa pakietu przyjmuje tylko żądania z tajnym
tokenem (`WFIRMA_WEBHOOKS_ENABLED=true`, `WFIRMA_WEBHOOK_SECRET=długi-losowy-ciąg`).

```php
WFirma::createWebhook('invoice_ksefs/change_state');   // rejestruje route('wfirma.webhook') z tokenem
```

Zdarzenia Laravela: `WebhookReceived` i `KsefStatusChanged`. wFirma nie dokumentuje treści webhooka, dlatego
zdarzenia przekazują ją w postaci otrzymanej; aktualny stan odczytasz przez `WFirma::ksefStatus($id)`.

## Wyszukiwanie

```php
WFirma::findInvoices(['Invoice.paymentstate' => 'unpaid', 'Invoice.date ge' => '2026-11-01']);
WFirma::findContractors(['Contractor.nip' => '5261040828']);
```

## Testy w aplikacji

`WFirma::fake()` podmienia odpowiedzi wFirmy na przygotowane, więc w testach działa prawdziwy klient i obiekty
danych, bez połączenia z siecią. Asercje widzą tylko zapytania wysłane do wFirmy.

```php
use Beziworld\WFirma\Facades\WFirma;

WFirma::fake();                                          // faktury, PDF, e-mail, płatności, webhooki
WFirma::fake(['invoices/get/*' => [...]]);               // nadpisanie dowolnej akcji modułu

WFirma::assertInvoiceCreated(fn (array $faktura) => $faktura['id_external'] === 'order-1001');
WFirma::assertCorrectionCreated(1234);
WFirma::assertInvoiceSent(1234, 'faktury@acme.pl');
WFirma::assertSentCount(3);
WFirma::assertNothingSent();
```

## Niezawodność i diagnostyka

- **Ponawianie:** błędy połączenia, HTTP 429 i 5xx akcji tylko do odczytu (`find`, `get`, `download`) są ponawiane
  z rosnącym opóźnieniem (`WFIRMA_RETRY_ATTEMPTS=3`, `WFIRMA_RETRY_SLEEP=200` ms, `1` wyłącza). Wystawienie faktury
  lub korekty, wysyłka e-mail, dodanie płatności lub webhooka i usuwanie nigdy nie są ponawiane, bo wFirma nie
  obsługuje kluczy idempotencji.
- **Logi:** `WFIRMA_LOG_CHANNEL` wskazuje kanał logów, do którego trafia metoda, URL, status i czas każdego
  zapytania. Treść, nagłówki i klucze API nigdy nie są logowane.
- **Sprawdzenie połączenia:** `php artisan wfirma:ping` weryfikuje dane dostępowe wyszukaniem faktur (tylko odczyt).
- **About:** `php artisan about` pokazuje obecność danych dostępowych i firmy, trasę webhooków i kanał logów.

## Autor

Pakiet tworzy i rozwija **Kamil Ćwiertnia**, [beziworld.eu](https://beziworld.eu), [biuro@beziworld.eu](mailto:biuro@beziworld.eu).
Potrzebujesz integracji fakturowania? Zapraszam do kontaktu przez [beziworld.eu](https://beziworld.eu).

## Licencja

MIT. Pakiet nie jest powiązany z wFirma.
