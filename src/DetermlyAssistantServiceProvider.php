<?php

namespace Coresmart\DetermlyAssistant;

use Coresmart\DetermlyAssistant\Console\CheckCommand;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class DetermlyAssistantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/determly-assistant.php', 'determly-assistant');

        $this->app->singleton(Registry::class);
        $this->app->singleton(UsageLimiter::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/determly-assistant.php' => config_path('determly-assistant.php'),
        ], 'determly-assistant-config');

        if ($this->app->runningInConsole()) {
            $this->commands([CheckCommand::class]);
        }

        // Per user: each turn costs model tokens.
        RateLimiter::for('determly-assistant', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('determly-assistant.rate_limit', 20)))
                ->by('determly-assistant:'.($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });
    }
}
