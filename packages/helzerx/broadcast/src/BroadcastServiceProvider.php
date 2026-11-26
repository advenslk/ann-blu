<?php

namespace HelzerX\Broadcast;

use HelzerX\Broadcast\Adapters\AdapterRegistry;
use HelzerX\Broadcast\Adapters\FiveMHttpAdapter;
use HelzerX\Broadcast\Adapters\MinecraftPluginAdapter;
use HelzerX\Broadcast\Adapters\RustWebRconAdapter;
use HelzerX\Broadcast\Adapters\SourceRconAdapter;
use HelzerX\Broadcast\Adapters\WingsStdinFallbackAdapter;
use HelzerX\Broadcast\Console\Commands\MaintenanceTickCommand;
use HelzerX\Broadcast\Console\Commands\VerifyHooksCommand;
use HelzerX\Broadcast\Jobs\ExpireStaleDeliveriesJob;
use HelzerX\Broadcast\Jobs\ProcessRepeatingAnnouncementsJob;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class BroadcastServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/helzerx_broadcast.php', 'helzerx_broadcast');

        $this->app->singleton(AdapterRegistry::class, function ($app) {
            $registry = new AdapterRegistry();
            $registry->register($app->make(MinecraftPluginAdapter::class));
            $registry->register($app->make(RustWebRconAdapter::class));
            $registry->register(new SourceRconAdapter('cs2_rcon', 'Counter-Strike 2 (Source RCON)'));
            $registry->register(new SourceRconAdapter('ark_rcon', 'ARK Survival (Source RCON)'));
            $registry->register($app->make(FiveMHttpAdapter::class));
            $registry->register($app->make(WingsStdinFallbackAdapter::class));
            return $registry;
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        $this->loadRoutesFrom(__DIR__ . '/../routes/admin.php');
        $this->loadRoutesFrom(__DIR__ . '/../routes/api.php');
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'helzerx');

        $this->configureRateLimiters();

        if ($this->app->runningInConsole()) {
            $this->commands([
                VerifyHooksCommand::class,
                MaintenanceTickCommand::class,
            ]);

            $this->publishes([
                __DIR__ . '/../config/helzerx_broadcast.php' => config_path('helzerx_broadcast.php'),
            ], 'helzerx-broadcast-config');

            $this->app->booted(function () {
                /** @var Schedule $schedule */
                $schedule = $this->app->make(Schedule::class);
                $schedule->command('helzerx:maintenance-tick')->everyTenSeconds()->withoutOverlapping();
                $schedule->job(new ProcessRepeatingAnnouncementsJob())->everyMinute()->withoutOverlapping();
                $schedule->job(new ExpireStaleDeliveriesJob())->everyMinute()->withoutOverlapping();
            });
        }
    }

    protected function configureRateLimiters(): void
    {
        $limits = config('helzerx_broadcast.rate_limits');

        $keyFn = fn (Request $request) => (string) ($request->attributes->get('hx_key_id') ?: $request->ip());

        RateLimiter::for('hx-plugin-register', fn (Request $r) => Limit::perMinute($limits['register_per_minute'])->by($keyFn($r)));
        RateLimiter::for('hx-plugin-stream', fn (Request $r) => Limit::perMinute($limits['stream_per_minute'])->by($keyFn($r)));
        RateLimiter::for('hx-plugin-poll', fn (Request $r) => Limit::perMinute($limits['poll_per_minute'])->by($keyFn($r)));
        RateLimiter::for('hx-plugin-ack', fn (Request $r) => Limit::perMinute($limits['ack_per_minute'])->by($keyFn($r)));
        RateLimiter::for('hx-plugin-heartbeat', fn (Request $r) => Limit::perMinute($limits['heartbeat_per_minute'])->by($keyFn($r)));
    }
}
