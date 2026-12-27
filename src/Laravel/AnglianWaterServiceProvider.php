<?php

declare(strict_types=1);

namespace Midnite81\AnglianWater\Laravel;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use Midnite81\AnglianWater\AnglianWaterClient;

final class AnglianWaterServiceProvider extends ServiceProvider
{
    private const string CONFIG = __DIR__.'/../../config/anglian-water.php';

    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG, 'anglian-water');

        $this->app->scoped(AnglianWaterClient::class, static function (Container $app): AnglianWaterClient {
            $config = $app->make('config');

            return new AnglianWaterClient(
                username: $config->get('anglian-water.username'),
                password: $config->get('anglian-water.password'),
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                self::CONFIG => $this->app->configPath('anglian-water.php'),
            ], 'anglian-water-config');
        }
    }
}
