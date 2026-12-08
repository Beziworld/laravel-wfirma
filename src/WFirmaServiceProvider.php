<?php

declare(strict_types=1);

namespace Beziworld\WFirma;

use Beziworld\WFirma\Console\PingCommand;
use Composer\InstalledVersions;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * Registers the wFirma client, the webhook route, the console command and
 * the "about" section.
 */
final class WFirmaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/wfirma.php', 'wfirma');

        $this->app->singleton(WFirmaConfig::class, static function (Application $app): WFirmaConfig {
            /** @var array<string, mixed> $config */
            $config = $app->make(Config::class)->get('wfirma', []);

            return WFirmaConfig::fromArray($config);
        });

        $this->app->singleton(WFirmaClient::class, static function (Application $app): WFirmaClient {
            $config = $app->make(WFirmaConfig::class);

            $logger = $config->logChannel === null ? null : $app->make('log')->channel($config->logChannel);

            return new WFirmaClient(
                $app->make(HttpFactory::class),
                $config,
                $logger instanceof LoggerInterface ? $logger : null,
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/wfirma.php' => $this->app->configPath('wfirma.php')], 'wfirma-config');
            $this->commands([PingCommand::class]);
            $this->registerAboutSection();
        }

        if ((bool) $this->app->make(Config::class)->get('wfirma.webhooks.enabled', false)) {
            $this->loadRoutesFrom(__DIR__ . '/../routes/wfirma.php');
        }
    }

    /**
     * Adds a "wFirma" section to "php artisan about" without revealing any credential.
     */
    private function registerAboutSection(): void
    {
        if (! class_exists(AboutCommand::class)) {
            return;
        }

        AboutCommand::add('wFirma', function (): array {
            $config = $this->app->make(Config::class);
            $configured = static fn(string $key): bool => is_string($value = $config->get($key)) && trim($value) !== '';

            return [
                'Version' => InstalledVersions::isInstalled('beziworld/laravel-wfirma')
                    ? (string) InstalledVersions::getPrettyVersion('beziworld/laravel-wfirma')
                    : 'unknown',
                'Credentials' => $configured('wfirma.access_key') && $configured('wfirma.secret_key') && $configured('wfirma.app_key')
                    ? '<fg=green;options=bold>CONFIGURED</>'
                    : '<fg=yellow;options=bold>MISSING</>',
                'Company' => $configured('wfirma.company_id') || is_int($config->get('wfirma.company_id')) ? 'CONFIGURED' : 'default',
                'Webhooks' => (bool) $config->get('wfirma.webhooks.enabled', false)
                    ? '/' . ltrim((string) $config->get('wfirma.webhooks.path', 'wfirma/webhook'), '/')
                        . ($configured('wfirma.webhooks.secret') ? '' : ' (secret MISSING)')
                    : 'disabled',
                'Log channel' => is_string($channel = $config->get('wfirma.log.channel')) && $channel !== '' ? $channel : 'none',
            ];
        });
    }
}
