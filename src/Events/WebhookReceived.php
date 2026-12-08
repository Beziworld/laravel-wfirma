<?php

declare(strict_types=1);

namespace Beziworld\WFirma\Events;

/**
 * Dispatched for every authenticated wFirma webhook request.
 */
final readonly class WebhookReceived
{
    /**
     * @param string $event wFirma event, e.g. "invoice/add", "payments/add" or "invoice_ksefs/change_state".
     * @param array<array-key, mixed> $payload Decoded JSON body, or the remaining input fields when the body is not JSON.
     * @param string $body Raw request body, e.g. XML for webhooks registered with the "xml" data type.
     */
    public function __construct(
        public string $event,
        public array $payload,
        public string $body,
    ) {}
}
