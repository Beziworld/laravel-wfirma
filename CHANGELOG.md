# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.1.0] - 2026-12-08

### Added

- KSeF state readback: `ksefStatus()`, `Invoice::$ksefNumber`, `$ksefRegisteredAt`, `isInKsef()`, `isDraft()`.
- Correction invoices (`createCorrection()`, `CorrectionRequest`, `InvoiceContent::$parentId`) and
  `createProforma()`.
- `updateInvoice()`, `addPayment()` and `findPayments()`.
- Webhooks: `createWebhook()`, `webhooks()`, `deleteWebhook()`, a token-protected route and the `WebhookReceived`
  and `KsefStatusChanged` events.
- `WFirma::fake()` with `assertSent()`, `assertNotSent()`, `assertSentCount()`, `assertNothingSent()`,
  `assertInvoiceCreated()`, `assertCorrectionCreated()` and `assertInvoiceSent()` for application tests.
- Retries of connection errors, HTTP 429 and 5xx responses of read-only actions with an exponential delay
  (`wfirma.retry`).
- Optional request logging to a log channel without bodies or credentials (`wfirma.log.channel`).
- `wfirma:ping` command and a wFirma section in `php artisan about`.

## [1.0.0] - 2026-11-04

### Added

- Initial release.
