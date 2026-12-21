<?php

namespace Coresmart\DetermlyAssistant\Tests;

use Coresmart\DetermlyAssistant\Contracts\Host;
use Coresmart\DetermlyAssistant\DetermlyAssistant;
use Coresmart\DetermlyAssistant\DetermlyAssistantServiceProvider;
use Coresmart\DetermlyAssistant\Tests\Fixtures\TestHost;
use Coresmart\DetermlyAssistant\Tests\Fixtures\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\AiServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [AiServiceProvider::class, DetermlyAssistantServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('determly-assistant.provider', 'openrouter');
        $app['config']->set('ai.providers.openrouter', ['driver' => 'openrouter', 'key' => 'test-key']);
        $app['config']->set('determly-assistant.daily_token_limit', 1000);
        $app->singleton(Host::class, TestHost::class);
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('role', 20)->default('member');
        });
        Schema::create('things', function (Blueprint $table) {
            $table->id();
            $table->string('scope');
            $table->string('name');
        });
        $this->loadMigrationsFrom(__DIR__.'/../vendor/laravel/ai/database/migrations');
    }

    protected function defineRoutes($router): void
    {
        Route::middleware('web')->prefix('{tenant}')->group(fn () => DetermlyAssistant::routes());
    }

    protected function user(string $role = 'member'): User
    {
        return User::query()->create(['name' => 'Dana', 'role' => $role]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function events(string $body): array
    {
        return collect(explode("\n\n", trim($body)))
            ->map(fn (string $frame) => json_decode(substr($frame, strlen('data: ')), true))
            ->filter()
            ->values()
            ->all();
    }
}
