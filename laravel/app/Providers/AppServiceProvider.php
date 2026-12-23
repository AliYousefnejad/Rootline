<?php

namespace App\Providers;

use App\Modules\Fix\DockerSandbox;
use App\Modules\Fix\Sandbox;
use App\Support\Settings;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Sandbox::class, fn ($app, array $with) => new DockerSandbox(
            $with['image'], config('rootline.fixes.run_timeout'), config('rootline.fixes.docker'),
        ));
    }

    /** Finds a mistake in the channel settings before the first error arrives. */
    public function boot(): void
    {
        $names = Settings::channelNames();
        if ($names !== array_unique($names)) {
            throw new RuntimeException('Two notification channels in config/rootline.php have the same name');
        }
        array_walk($names, fn (string $name) => Settings::channel($name));
    }
}
