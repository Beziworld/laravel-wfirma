<?php

declare(strict_types=1);

namespace Beziworld\WFirma\Http\Controllers;

use Beziworld\WFirma\Events\KsefStatusChanged;
use Beziworld\WFirma\Events\WebhookReceived;
use Beziworld\WFirma\WFirmaClient;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;

/**
 * Receives wFirma webhook requests.
 *
 * wFirma does not sign webhook requests, so every registered URL carries a
 * secret token (see WFirmaClient::webhookUrl()) that is compared in constant
 * time. Accepted requests are answered with the "OK" status code that wFirma
 * expects from the receiver.
 */
final class WebhookController
{
    public function __construct(
        private readonly Config $config,
        private readonly Dispatcher $events,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $secret = $this->config->get('wfirma.webhooks.secret');
        $token = $request->query('token');

        if (! is_string($secret) || $secret === '' || ! is_string($token) || ! hash_equals($secret, $token)) {
            $this->logger->warning('Rejected wFirma webhook: invalid token', ['ip' => $request->ip()]);

            return new JsonResponse(['status' => ['code' => 'ACCESS DENIED']], 403);
        }

        $event = $request->query('event');

        if (! is_string($event) || ! in_array($event, WFirmaClient::WEBHOOK_EVENTS, true)) {
            $this->logger->warning('Rejected wFirma webhook: unknown event', ['ip' => $request->ip()]);

            return new JsonResponse(['status' => ['code' => 'INPUT ERROR']], 400);
        }

        $body = $request->getContent();
        $decoded = json_decode($body, true);
        $payload = is_array($decoded) ? $decoded : $request->except(['token', 'event']);

        $this->events->dispatch(new WebhookReceived($event, $payload, $body));

        if ($event === 'invoice_ksefs/change_state') {
            $this->events->dispatch(new KsefStatusChanged($payload, $body));
        }

        return new JsonResponse(['status' => ['code' => 'OK']]);
    }
}
