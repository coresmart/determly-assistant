<?php

namespace Coresmart\DetermlyAssistant\Tests;

use Coresmart\DetermlyAssistant\Assistants;
use Coresmart\DetermlyAssistant\Contracts\Host;
use Coresmart\DetermlyAssistant\ModelChoice;
use Coresmart\DetermlyAssistant\Models;
use Coresmart\DetermlyAssistant\PluginChecker;
use Coresmart\DetermlyAssistant\Registry;
use Coresmart\DetermlyAssistant\Scope;
use Coresmart\DetermlyAssistant\Tests\Fixtures\ClerkAgent;
use Coresmart\DetermlyAssistant\Tests\Fixtures\Shop\DrawThing;
use Coresmart\DetermlyAssistant\Tests\Fixtures\Shop\ShopAgent;
use Coresmart\DetermlyAssistant\Tests\Fixtures\Shop\ShopPlugin;
use Coresmart\DetermlyAssistant\UsageLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use InvalidArgumentException;
use Laravel\Ai\Image;
use Laravel\Ai\Tools\Request;
use RuntimeException;

class ModelsTest extends TestCase
{
    use RefreshDatabase;

    private ShopPlugin $plugin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['determly-assistant.model' => 'chat-model', 'ai.providers.openai.key' => null, 'ai.providers.gemini.key' => null]);
        app(Registry::class)->agent(new ClerkAgent)->plugin($this->plugin = new ShopPlugin(draws: true));
    }

    /**
     * @return array{0: string, 1: string|null}|null
     */
    private function pick(string $job, ?string $plugin = 'shop'): ?array
    {
        return $this->pair(app(Models::class)->for($job, $plugin));
    }

    private function pair(?ModelChoice $choice): ?array
    {
        return $choice === null ? null : [$choice->provider, $choice->model];
    }

    public function test_an_app_with_one_provider_needs_no_setup(): void
    {
        $this->assertSame(['openrouter', 'chat-model'], $this->pick(Models::CHAT));
        $this->assertSame(['openrouter', 'chat-model'], $this->pick(Models::READING));
        // The chat model can't make images.
        $this->assertSame(['openrouter', null], $this->pick(Models::IMAGES));

        config(['ai.providers.gemini.key' => 'key']);
        $this->assertSame(['gemini', null], $this->pick(Models::IMAGES));

        $this->expectException(InvalidArgumentException::class);
        $this->pick('dancing');
    }

    public function test_the_tenants_choice_wins_then_the_plugins_config_then_the_apps(): void
    {
        config(['ai.providers.gemini.key' => 'key', 'determly-assistant.models.images' => ['provider' => 'openrouter', 'model' => 'app-image']]);
        $this->assertSame(['openrouter', 'app-image'], $this->pick(Models::IMAGES));

        config(['determly-assistant.plugins.shop.models.images' => ['model' => 'shop-image']]);
        $this->assertSame(['openrouter', 'shop-image'], $this->pick(Models::IMAGES));
        $this->assertSame(['openrouter', 'app-image'], $this->pick(Models::IMAGES, null));

        // Another provider doesn't get the app's model.
        config(['determly-assistant.plugins.shop.models.images' => ['provider' => 'gemini']]);
        $this->assertSame(['gemini', null], $this->pick(Models::IMAGES));

        $this->plugin->chosen = ['images' => ['provider' => 'openrouter', 'model' => 'tenant-image']];
        $this->assertSame(['openrouter', 'tenant-image'], $this->pick(Models::IMAGES));

        // A tenant's provider that lost its key is skipped.
        $this->plugin->chosen = ['images' => ['provider' => 'openai', 'model' => 'gone']];
        $this->assertSame(['gemini', null], $this->pick(Models::IMAGES));

        // The app's own choice that can't do the job turns it off.
        config(['ai.providers.anthropic.key' => 'key', 'determly-assistant.plugins.shop.models.images' => ['provider' => 'anthropic']]);
        $this->assertNull($this->pick(Models::IMAGES));
    }

    public function test_options_are_the_providers_that_can_do_the_job(): void
    {
        config(['ai.providers.anthropic.key' => 'key']);
        $this->assertEqualsCanonicalizing(['openrouter', 'anthropic'], app(Models::class)->options(Models::READING));
        $this->assertSame(['openrouter'], app(Models::class)->options(Models::IMAGES));

        // Ollama needs no key, so it only counts once the app names it.
        config(['determly-assistant.plugins.shop.models.reading.provider' => 'ollama']);
        $this->assertNotContains('ollama', app(Models::class)->options(Models::READING));
        $this->assertContains('ollama', app(Models::class)->options(Models::READING, 'shop'));
    }

    public function test_a_plugins_agent_follows_the_same_order(): void
    {
        config(['ai.providers.gemini.key' => 'key']);
        $on = fn (string $agent): ?array => $this->pair(app(Assistants::class)->modelFor(app(Registry::class)->find($agent)));
        app(Registry::class)->replaceAgent(new ShopAgent('shop', 'gemini'));

        $this->assertSame(['openrouter', 'chat-model'], $on('clerk'));
        $this->assertSame(['gemini', null], $on('shop'));

        config(['determly-assistant.plugins.shop.models.chat.model' => 'shop-chat']);
        $this->assertSame(['openrouter', 'shop-chat'], $on('shop'));

        $this->plugin->chosen = ['chat' => ['provider' => 'gemini', 'model' => 'tenant-chat']];
        $this->assertSame(['gemini', 'tenant-chat'], $on('shop'));
        $this->assertSame(['openrouter', 'chat-model'], $on('clerk'));
    }

    public function test_a_tool_whose_job_nothing_can_do_is_not_offered(): void
    {
        $names = fn (): array => array_map(
            fn ($tool) => $tool->name(),
            app(Assistants::class)->tools(new ClerkAgent, app(Host::class)->scope(), $this->user()),
        );
        $this->assertContains('shop__draw_thing', $names());

        config(['determly-assistant.plugins.shop.models.images.provider' => 'missing']);
        $this->assertNotContains('shop__draw_thing', $names());
        $this->assertSame('Not done: Making images is not set up in this app.', $this->draw()['error']);
    }

    public function test_images_are_counted_per_scope_and_failures_are_given_back(): void
    {
        config(['determly-assistant.daily_limits.images' => 1]);
        Exceptions::fake();
        $limiter = app(UsageLimiter::class);
        $scope = app(Host::class)->scope();

        Image::fake(fn () => throw new RuntimeException('down'));
        $this->assertArrayHasKey('error', $this->draw());
        $this->assertSame(0, $limiter->used($scope, UsageLimiter::IMAGES));

        Image::fake();
        $limiter->ensure($scope, UsageLimiter::IMAGES);
        $this->assertTrue($this->draw()['drawn']);
        $this->assertSame("Not done: Today's limit of 1 AI images has been reached. It resets at midnight.", $this->draw()['error']);
        $this->assertSame(1, $limiter->used($scope, UsageLimiter::IMAGES));

        $this->assertFalse($limiter->exceeded(new Scope('tenant:other', 'Other'), UsageLimiter::IMAGES));
        $this->assertSame(0, $limiter->used($scope));

        $this->expectExceptionMessage('limit of 1 AI images');
        $limiter->ensure($scope, UsageLimiter::IMAGES);
    }

    public function test_the_check_finds_a_job_that_does_not_exist(): void
    {
        config(['determly-assistant.plugins.shop.models' => ['pictures' => []]]);

        $this->assertStringContainsString('"pictures", which is not an AI job', implode("\n", app(PluginChecker::class)->problems()));
    }

    /**
     * @return array<string, mixed>
     */
    private function draw(): array
    {
        return json_decode((string) app(DrawThing::class)->prefixWith('shop')->handle(new Request([])), true);
    }
}
