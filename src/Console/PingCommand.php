<?php

declare(strict_types=1);

namespace Beziworld\WFirma\Console;

use Beziworld\WFirma\Exceptions\WFirmaException;
use Beziworld\WFirma\WFirmaClient;
use Illuminate\Console\Command;

/**
 * Verifies the credentials with a read-only request that lists one invoice.
 */
final class PingCommand extends Command
{
    /** @var string */
    protected $signature = 'wfirma:ping';

    /** @var string */
    protected $description = 'Check the wFirma credentials and connection with a read-only request';

    public function handle(): int
    {
        try {
            $client = $this->laravel->make(WFirmaClient::class);
            $result = $client->findInvoices(limit: 1);
        } catch (WFirmaException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Connected to wFirma%s: %d invoices available.',
            $client->config()->companyId !== null ? ' (company ' . $client->config()->companyId . ')' : '',
            $result['total'],
        ));

        return self::SUCCESS;
    }
}
