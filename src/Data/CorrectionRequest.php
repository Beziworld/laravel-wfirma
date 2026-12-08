<?php

declare(strict_types=1);

namespace Beziworld\WFirma\Data;

use DateTimeInterface;
use InvalidArgumentException;

/**
 * Input of invoices/add for a correction ("correction" document type).
 *
 * Lines with a parentId correct the line of the corrected invoice (or of its
 * latest correction) with that id; lines without one are added. Lines that
 * are not passed stay unchanged, and lines cannot be removed, only corrected
 * to zero.
 */
final readonly class CorrectionRequest
{
    /**
     * @param int $invoiceId Id of the corrected invoice.
     * @param list<InvoiceContent> $contents
     * @param string|null $reason Reason of the correction, printed on the document.
     * @param int|array<string, mixed>|null $contractor Existing contractor id or inline data.
     * @param array<string, mixed> $attributes Other fields, e.g. ['paymentdate' => '2026-12-31', 'id_external' => 'rma-1'].
     */
    public function __construct(
        public int $invoiceId,
        public array $contents,
        public ?string $reason = null,
        public int|array|null $contractor = null,
        public ?DateTimeInterface $date = null,
        public array $attributes = [],
    ) {
        if ($invoiceId <= 0) {
            throw new InvalidArgumentException('A correction needs the id of the corrected invoice.');
        }

        if ($contents === []) {
            throw new InvalidArgumentException('A correction needs at least one corrected or added line.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $contents = [];

        foreach ($this->contents as $index => $content) {
            $contents[(string) $index] = ['invoicecontent' => $content->toArray()];
        }

        $correction = array_filter([
            'contractor' => is_int($this->contractor) ? ['id' => $this->contractor] : $this->contractor,
            'type' => 'correction',
            'parent_id' => $this->invoiceId,
            'date' => $this->date?->format('Y-m-d'),
            'description' => $this->reason,
            'invoicecontents' => $contents,
        ], static fn(mixed $value): bool => $value !== null);

        return $correction + $this->attributes;
    }
}
