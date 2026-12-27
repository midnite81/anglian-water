<?php

declare(strict_types=1);

namespace Midnite81\AnglianWater\Tests;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use InvalidArgumentException;
use Midnite81\AnglianWater\AnglianWaterClient;
use Midnite81\AnglianWater\Laravel\AnglianWaterServiceProvider;

it('discovers the Laravel provider, merges configuration and isolates authenticated clients by lifecycle', function (): void {
    $metadata = json_decode(file_get_contents(dirname(__DIR__).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $app = new Container;
    $config = new Repository(['anglian-water' => ['username' => 'fixture@example.test', 'password' => '']]);
    $app->instance('config', $config);
    (new AnglianWaterServiceProvider($app))->register();
    $first = $app->make(AnglianWaterClient::class);
    $sameScope = $app->make(AnglianWaterClient::class);
    $app->forgetScopedInstances();
    $nextScope = $app->make(AnglianWaterClient::class);

    expect($metadata['extra']['laravel']['providers'])->toBe([AnglianWaterServiceProvider::class])
        ->and($config->get('anglian-water.username'))->toBe('fixture@example.test')
        ->and($first)->toBeInstanceOf(AnglianWaterClient::class)
        ->and($sameScope)->toBe($first)
        ->and($nextScope)->not->toBe($first)
        ->and(fn () => $first->login())->toThrow(InvalidArgumentException::class);
});

it('allows the configuration to be published from a console application', function (): void {
    $app = new class extends Container
    {
        public function runningInConsole(): bool
        {
            return true;
        }

        public function configPath(string $path): string
        {
            return '/example/config/'.$path;
        }
    };
    (new AnglianWaterServiceProvider($app))->boot();
    $paths = AnglianWaterServiceProvider::pathsToPublish(AnglianWaterServiceProvider::class, 'anglian-water-config');

    expect(array_values($paths))->toBe(['/example/config/anglian-water.php'])
        ->and(realpath(array_key_first($paths)))->toBe(dirname(__DIR__).'/config/anglian-water.php');
});
