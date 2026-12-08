<?php

declare(strict_types=1);

namespace Beziworld\WFirma\Events;

/**
 * Dispatched when wFirma reports a change of the KSeF processing status of an invoice.
 *
 * Read the current status and KSeF number with WFirma::ksefStatus() when the
 * payload does not carry them in the expected form.
 */
final readonly class KsefStatusChanged
{
    /**
     * @param array<array-key, mixed> $payload
     */
    public function __construct(
        public array $payload,
        public string $body,
    ) {}
}
