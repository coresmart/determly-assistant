<?php

namespace Coresmart\DetermlyAssistant\Tests;

use Coresmart\DetermlyAssistant\AssistantAgent;
use Coresmart\DetermlyAssistant\AssistantPlugin;
use Coresmart\DetermlyAssistant\Assistants;
use Coresmart\DetermlyAssistant\Contracts\Host;
use Coresmart\DetermlyAssistant\DetermlyAssistant;
use Coresmart\DetermlyAssistant\Exceptions\Refused;
use Coresmart\DetermlyAssistant\Exceptions\RegistrationConflict;
use Coresmart\DetermlyAssistant\Registry;
use Coresmart\DetermlyAssistant\Scope;
use Coresmart\DetermlyAssistant\Testing\ChecksAssistantPlugins;
use Coresmart\DetermlyAssistant\Tests\Fixtures\AddThing;
use Coresmart\DetermlyAssistant\Tests\Fixtures\ClerkAgent;
use Coresmart\DetermlyAssistant\Tests\Fixtures\CountThings;
use Coresmart\DetermlyAssistant\Tests\Fixtures\Manual;
use Coresmart\DetermlyAssistant\Tests\Fixtures\Shop\ShopAgent;
use Coresmart\DetermlyAssistant\Tests\Fixtures\Shop\ShopPlugin;
use Coresmart\DetermlyAssistant\Tests\Fixtures\Thing;
use Coresmart\DetermlyAssistant\Tests\Fixtures\ThingPages;
use Coresmart\DetermlyAssistant\Tests\Fixtures\User;
use Coresmart\DetermlyAssistant\Tools\OpenPage;
use Coresmart\DetermlyAssistant\Tools\ReadHelp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Tools\Request as ToolRequest;

class PluginTest extends TestCase
{
    use ChecksAssistantPlugins, RefreshDatabase;

    private Registry $registry;

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define('manage', fn (User $user) => $user->role === 'manager');

        $this->registry = app(Registry::class);
    }

    private function production(): void
    {
        config(['determly-assistant.strict' => false]);
        Exceptions::fake();
    }

    private function instructions(string $agent, User $user): string
    {
        $assistants = app(Assistants::class);

        return (string) $assistants->make($this->registry->find($agent), app(Host::class)->scope(), $user)->instructions();
    }

    /**
     * @return list<string>
     */
    private function toolNames(string $agent): array
    {
        return array_map(fn ($tool) => $tool->name(), app(Assistants::class)->tools($this->registry->find($agent), new Scope('a', 'A')));
    }

    /**
     * A plugin with the given parts.
     *
     * @param  array<string, mixed>  $parts
     */
    private function plugin(string $key, array $parts = []): AssistantPlugin
    {
        return new class($key, $parts) extends AssistantPlugin
        {
            public function __construct(private string $key, private array $parts) {}

            public function key(): string
            {
                return $this->key;
            }

            public function tools(): array
            {
                return $this->parts['tools'] ?? [];
            }

            public function agents(): array
            {
                return $this->parts['agents'] ?? [];
            }

            public function routes(): array
            {
                return $this->parts['routes'] ?? [];
            }
        };
    }

    public function test_a_plugins_names_all_carry_its_key(): void
    {
        $this->registry->agent(new ClerkAgent)->tool('clerk', CountThings::class);
        $this->registry->plugin(new ShopPlugin);

        // The app's own count_things stays beside the plugin's.
        $this->assertSame(['count_things', 'shop__count_things', 'shop__add_thing', 'open_page', 'read_help'], $this->toolNames('clerk'));
        $this->assertSame(['shop.thing', 'shop.elsewhere'], array_keys($this->registry->pageMap()));

        $thing = Thing::query()->create(['scope' => 'tenant:acme', 'name' => 'Box']);
        $page = json_decode((string) app(OpenPage::class)->handle(new ToolRequest(['page' => 'shop.thing', 'id' => $thing->id])), true);
        $this->assertSame("/things/{$thing->id}", $page['navigate']);

        $slug = $this->registry->articles()[0]['slug'];
        $this->assertStringStartsWith('shop.', $slug);
        $this->assertSame($slug, json_decode((string) app(ReadHelp::class)->handle(new ToolRequest(['slug' => $slug])), true)['slug']);
    }

    public function test_plugin_tools_go_to_its_own_agent_and_the_default_one_unless_the_app_says_otherwise(): void
    {
        $this->registry->plugin(new ShopPlugin);
        $this->assertNull($this->registry->defaultAgent());

        $this->registry->agent(new ClerkAgent, new ShopAgent('driver'));
        $with = fn (): array => array_values(array_filter(['clerk', 'driver', 'shop'], fn ($agent) => in_array(AddThing::class, $this->registry->toolsFor($agent), true)));

        $this->assertSame('clerk', $this->registry->defaultAgent());
        $this->assertSame(['clerk', 'shop'], $with());

        config(['determly-assistant.plugins.shop.agents' => ['driver']]);
        $this->assertSame(['driver', 'shop'], $with());

        config(['determly-assistant.plugins.shop.agents' => []]);
        $this->assertSame(['shop'], $with());

        config(['determly-assistant.plugins.shop.agents' => ['*']]);
        $this->assertSame(['clerk', 'driver', 'shop'], $with());

        config(['determly-assistant.plugins.shop.except' => [AddThing::class]]);
        $this->assertSame([], $with());

        config(['determly-assistant.plugins.shop.enabled' => false]);
        $this->assertSame([], $this->registry->toolsFor('shop'));
        $this->assertNull($this->registry->find('shop'));
        $this->assertSame([], $this->registry->pageResolvers());
    }

    public function test_a_plugins_instructions_only_reach_users_who_get_its_tools(): void
    {
        $this->registry->agent(new ClerkAgent);
        $this->registry->plugin(new ShopPlugin);
        $this->assertStringContainsString('Shop rules for Acme.', $this->instructions('clerk', $this->user()));

        // Only the tool this user may not use is left.
        config(['determly-assistant.plugins.shop.except' => [Fixtures\Shop\CountThings::class]]);
        $this->assertStringNotContainsString('Shop rules', $this->instructions('clerk', $this->user()));
        $this->assertStringContainsString('Shop rules', $this->instructions('clerk', $this->user('manager')));
    }

    public function test_the_plugins_agent_answers_on_its_pages(): void
    {
        $this->registry->agent(new ClerkAgent);
        $this->registry->plugin(new ShopPlugin);
        $user = $this->user();
        $props = function () use ($user): array {
            $props = DetermlyAssistant::props($user);

            return [$props['current'], array_column($props['agents'], 'key')];
        };
        Route::get('/{tenant}/shop', $props)->name('shop.index');
        Route::get('/{tenant}/home', $props)->name('home');

        $this->actingAs($user)->getJson('/acme/shop')->assertExactJson(['shop', ['clerk', 'shop']]);
        $this->actingAs($user)->getJson('/acme/home')->assertExactJson(['clerk', ['clerk', 'shop']]);
    }

    public function test_an_agent_can_have_its_own_provider(): void
    {
        config([
            'determly-assistant.model' => 'app-model',
            'ai.providers.own' => ['driver' => 'openai-compatible', 'url' => 'http://localhost:1234/v1', 'models' => ['text' => ['default' => 'own-model']]],
        ]);
        $this->registry->agent(new ClerkAgent, new ShopAgent('driver', 'own'), new ShopAgent('lost', 'missing'));
        AssistantAgent::fake(['Hi.', 'Hi.']);
        $ask = fn (string $agent) => $this->actingAs($this->user())->post('/acme/assistant/stream', ['message' => "Hi {$agent}", 'agent' => $agent]);

        $ask('clerk')->assertOk()->streamedContent();
        $ask('driver')->assertOk()->streamedContent();
        AssistantAgent::assertPrompted(fn (AgentPrompt $prompt) => $prompt->prompt === 'Hi clerk' && $prompt->provider->name() === 'openrouter' && $prompt->model === 'app-model');
        // The app's model belongs to the app's provider.
        AssistantAgent::assertPrompted(fn (AgentPrompt $prompt) => $prompt->prompt === 'Hi driver' && $prompt->provider->name() === 'own' && $prompt->model === 'own-model');

        // An agent whose provider isn't set up is not offered; one that is keeps the assistant on.
        $ask('lost')->assertNotFound();
        config(['ai.providers.openrouter.key' => null]);
        $this->assertSame(['driver'], array_column(DetermlyAssistant::props($this->user())['agents'], 'key'));
    }

    public function test_conflicts_stop_local_runs(): void
    {
        $this->registry->agent(new ClerkAgent);
        $this->registry->plugin(new ShopPlugin, new ShopPlugin);
        $this->registry->context('*', 'tone', 'Be kind.');

        $clashes = [
            'plugins have the key "shop"' => fn () => $this->registry->plugin($this->plugin('shop')),
            'has the key "My Shop"' => fn () => $this->registry->plugin($this->plugin('My Shop')),
            'agents have the key "clerk"' => fn () => $this->registry->agent(new ShopAgent('clerk')),
            'key "tone"' => fn () => $this->registry->context('*', 'tone', 'Be brief.'),
        ];

        foreach ($clashes as $message => $clash) {
            try {
                $clash();
                $this->fail("No conflict for: {$message}");
            } catch (RegistrationConflict $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->registry->plugin($this->plugin('cafe', ['agents' => [new ShopAgent('barista')]]));
        $this->expectExceptionMessage('must be "cafe" or start with "cafe."');
        $this->registry->agents();
    }

    public function test_in_production_the_first_registration_stays_and_the_page_still_loads(): void
    {
        $this->production();
        $this->registry->agent(new ClerkAgent)->tool('clerk', CountThings::class, Fixtures\Shop\CountThings::class);
        $this->registry->agent(new ShopAgent('clerk'));
        $this->registry->context('*', 'tone', 'Be kind.')->context('*', 'tone', 'Be brief.');
        $this->registry->pages(new ThingPages, new ThingPages);
        $this->registry->help(new Manual, new Manual);

        DetermlyAssistant::props($this->user());
        $props = DetermlyAssistant::props($this->user());

        $this->assertSame('Shop clerk', $props['agents'][0]['name']);
        $this->assertSame(['count_things', 'open_page', 'read_help'], $this->toolNames('clerk'));
        $this->assertSame(['Be kind.'], $this->registry->contextFor('clerk', new Scope('a', 'A')));
        $this->assertCount(2, $this->registry->pageMap());
        $this->registry->articles();
        $this->assertCount(6, $this->registry->conflicts());
        Exceptions::assertReportedCount(6);
    }

    public function test_an_app_can_replace_a_plugins_agent(): void
    {
        $this->registry->replaceAgent($own = new class extends ShopAgent {});
        $this->registry->plugin(new ShopPlugin);

        $this->assertSame($own, $this->registry->find('shop'));
        $this->assertContains(AddThing::class, $this->registry->toolsFor('shop'));

        $this->registry->context('shop', 'a', 'Old')->replaceContext('shop', 'a', 'New');
        $this->assertSame('New', $this->registry->contextFor('shop', new Scope('a', 'A'))[0]);
    }

    public function test_the_check_command_lists_every_problem(): void
    {
        $this->registry->agent(new ClerkAgent);
        $this->registry->plugin(new ShopPlugin);
        $this->artisan('assistant:check')->expectsOutputToContain('No problems found.')->assertSuccessful();

        $this->registry->tool('clerk', CountThings::class, Fixtures\Messaging\CountThings::class);
        $this->registry->plugin($this->plugin('cafe', ['routes' => ['cafe.*']]));
        config([
            'determly-assistant.default_agent' => 'nobody',
            'determly-assistant.plugins' => ['shpo' => [], 'shop' => ['agents' => ['clark'], 'except' => ['Nope']]],
        ]);

        $this->artisan('assistant:check')
            ->expectsOutputToContain('are named count_things')
            ->expectsOutputToContain('"cafe" plugin names routes but has no agent')
            ->expectsOutputToContain('default_agent is "nobody"')
            ->expectsOutputToContain('plugins has "shpo"')
            ->expectsOutputToContain('names "clark"')
            ->expectsOutputToContain('except names Nope')
            ->assertFailed();
    }

    public function test_packages_can_check_their_plugin(): void
    {
        $this->assertAssistantPlugin(new ShopPlugin);
    }

    public function test_a_call_refused_without_a_card_never_runs(): void
    {
        $tool = new class extends AddThing
        {
            public bool $full = true;

            protected function check(array $data): void
            {
                if ($this->full) {
                    throw new Refused('The shelf is full.');
                }
            }
        };
        $request = new ToolRequest(['name' => 'Box']);
        $call = fn () => json_decode((string) $tool->handle($request), true);

        $this->assertNull($tool->shouldRequestApproval($request));
        // There is room again, but the user was never asked.
        $tool->full = false;
        $this->assertSame(['error' => 'Not done: The shelf is full.'], $call());
        $this->assertSame(0, Thing::query()->count());

        $this->assertNotNull($tool->shouldRequestApproval($request));
        // It filled up while the card was open.
        $tool->full = true;
        $this->assertSame(['error' => 'Not done: The shelf is full.'], $call());

        $tool->full = false;
        $this->assertTrue($call()['done']);
    }
}
