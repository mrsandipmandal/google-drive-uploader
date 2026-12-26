<?php

namespace Open\GoogleDrive\Laravel;

use Illuminate\Support\ServiceProvider;
use Open\GoogleDrive\GoogleDriveService;

class GoogleDriveServiceProvider extends ServiceProvider
{
    /**
     * Register the GoogleDriveService singleton and merge default configuration.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/google-drive.php', 'google-drive');

        $this->app->singleton(GoogleDriveService::class, function ($app) {
            $config = $app['config']->get('google-drive', []);

            $service = new GoogleDriveService(
                (string) ($config['credentials_path'] ?? ''),
                $config['token_path'] ?? null,
                $config['signing_secret'] ?? null
            );

            if (isset($config['metadata_cache_ttl'])) {
                $service->setMetadataCacheTtl((int) $config['metadata_cache_ttl']);
            }

            return $service;
        });

        $this->app->alias(GoogleDriveService::class, 'google-drive');
    }

    /**
     * Publish the package configuration file when running in console.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../../config/google-drive.php' => config_path('google-drive.php'),
            ], 'google-drive-config');
        }
    }
}
