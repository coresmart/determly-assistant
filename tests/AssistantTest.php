<?php

namespace Coresmart\DetermlyAssistant\Tests;

use Coresmart\DetermlyAssistant\AssistantAgent;
use Coresmart\DetermlyAssistant\Assistants;
use Coresmart\DetermlyAssistant\DetermlyAssistant;
use Coresmart\DetermlyAssistant\Events\ChangeApplied;
use Coresmart\DetermlyAssistant\Registry;
use Coresmart\DetermlyAssistant\Scope;
use Coresmart\DetermlyAssistant\Tests\Fixtures\AddThing;
use Coresmart\DetermlyAssistant\Tests\Fixtures\ClerkAgent;
use Coresmart\DetermlyAssistant\Tests\Fixtures\CountThings;
use Coresmart\DetermlyAssistant\Tests\Fixtures\ManagerAgent;
use Coresmart\DetermlyAssistant\Tests\Fixtures\Manual;
use Coresmart\DetermlyAssistant\Tests\Fixtures\Messaging\CountThings as ClashingCountThings;
use Coresmart\DetermlyAssistant\Tests\Fixtures\Messaging\NoticeLog;
use Coresmart\DetermlyAssistant\Tests\Fixtures\Thing;
use Coresmart\DetermlyAssistant\Tests\Fixtures\ThingPages;
use Coresmart\DetermlyAssistant\Tests\Fixtures\User;
use Coresmart\DetermlyAssistant\Tools\OpenPage;
use Coresmart\DetermlyAssistant\Tools\ReadHelp;
use Coresmart\DetermlyAssistant\UsageLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request as ToolRequest;
use LogicException;

class AssistantTest extends TestCase
{
    use RefreshDatabase;

    private Registry $registry;

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define('manage', fn (User $user) => $user->role === 'manager');

        $this->registry = app(Registry::class);
        $this->registry->agent(new ClerkAgent, new ManagerAgent);
        $this->registry->tool('clerk', CountThings::class, AddThing::class);
        $this->registry->tool(Registry::ALL, NoticeLog::class);
    }

    private function scope(): Scope
    {
        return new Scope('tenant:acme', 'Acme', 'America/New_York', 'store');
    }

    /**
     * @return list<string>
     */
    private function toolNames(string $agent, ?User $user): array
    {
        $assistants = app(Assistants::class);

        return array_map(fn ($tool) => $tool->name(), $assistants->tools($this->registry->find($agent), $this->scope(), $user));
    }

    public function test_it_streams_an_answer_in_personas_format_and_keeps_the_conversation(): void
    {
        AssistantAgent::fake(['You have no things yet.']);
        $user = $this->user();

        $response = $this->actingAs($user)->post('/acme/assistant/stream', ['message' => 'How many things?', 'page' => 'things/index']);

        $response->assertOk();
        $this->assertStringStartsWith('text/event-stream', $response->headers->get('Content-Type'));
        $this->assertSame('no', $response->headers->get('X-Accel-Buffering'));

        $events = $this->events($response->streamedContent());
        $this->assertSame('execution_start', $events[0]['type']);
        $this->assertSame('clerk', $events[0]['agentId']);
        $this->assertSame('Shop clerk', $events[0]['agentName']);
        $this->assertSame('You have no things yet.', collect($events)->where('type', 'text_delta')->pluck('delta')->implode(''));

        $complete = end($events);
        $this->assertSame('execution_complete', $complete['type']);
        $this->assertTrue($complete['success']);
        $this->assertNotEmpty($complete['conversationId']);

        $this->assertDatabaseHas('agent_conversations', [
            'id' => $complete['conversationId'],
            'participant_type' => $user->getMorphClass(),
            'participant_id' => $user->id,
        ]);
    }

    public function test_someone_elses_conversation_is_not_continued(): void
    {
        AssistantAgent::fake(['First.', 'Second.']);
        $owner = $this->user();

        $first = $this->events($this->actingAs($owner)->post('/acme/assistant/stream', ['message' => 'Hi'])->streamedContent());
        $conversationId = end($first)['conversationId'];

        $second = $this->events($this->actingAs($this->user())
            ->post('/acme/assistant/stream', ['message' => 'Hi', 'conversation_id' => $conversationId])
            ->streamedContent());

        $this->assertNotSame($conversationId, end($second)['conversationId']);
    }

    public function test_the_endpoints_are_closed_when_switched_off_without_a_key_or_outside_a_scope(): void
    {
        $user = $this->user();

        config(['determly-assistant.enabled' => false]);
        $this->actingAs($user)->postJson('/acme/assistant/stream', ['message' => 'Hi'])->assertNotFound();
        $this->assertFalse(DetermlyAssistant::props($user)['enabled']);

        config(['determly-assistant.enabled' => true, 'ai.providers.openrouter.key' => null]);
        $this->actingAs($user)->postJson('/acme/assistant/stream', ['message' => 'Hi'])->assertNotFound();

        config(['ai.providers.openrouter.key' => 'test-key']);
        $this->actingAs($user)->postJson('/none/assistant/stream', ['message' => 'Hi'])->assertNotFound();
    }

    public function test_an_agent_needs_its_ability(): void
    {
        AssistantAgent::fake(['Hello manager.']);

        $this->actingAs($this->user())->postJson('/acme/assistant/stream', ['message' => 'Hi', 'agent' => 'manager'])->assertNotFound();
        $this->actingAs($this->user('manager'))->post('/acme/assistant/stream', ['message' => 'Hi', 'agent' => 'manager'])->assertOk();
        $this->actingAs($this->user())->postJson('/acme/assistant/stream', ['message' => 'Hi', 'agent' => 'nobody'])->assertNotFound();
    }

    public function test_tools_a_user_may_not_use_are_left_out(): void
    {
        $this->assertSame(['messaging__notice_log', 'count_things'], $this->toolNames('clerk', $this->user()));
        $this->assertSame(['messaging__notice_log', 'count_things', 'add_thing'], $this->toolNames('clerk', $this->user('manager')));
        // "*" tools reach every agent.
        $this->assertSame(['messaging__notice_log'], $this->toolNames('manager', $this->user('manager')));
    }

    public function test_two_tools_with_one_name_fail_loudly(): void
    {
        $this->registry->tool('clerk', ClashingCountThings::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('named count_things');

        $this->toolNames('clerk', null);
    }

    public function test_props_describe_the_agents_and_tools_this_user_may_use(): void
    {
        $props = DetermlyAssistant::props($this->user());

        $this->assertTrue($props['enabled']);
        $this->assertSame('tenant:acme', $props['scope']);
        $this->assertSame(['clerk'], array_column($props['agents'], 'key'));
        $this->assertSame(['count_things' => 'Counted things'], $props['agents'][0]['tools']);
        $this->assertSame([], $props['agents'][0]['changes']);
        $this->assertSame('Ask about things', $props['agents'][0]['panel']['title']);

        $manager = DetermlyAssistant::props($this->user('manager'));
        $this->assertSame(['clerk', 'manager'], array_column($manager['agents'], 'key'));
        $this->assertSame(['add_thing'], $manager['agents'][0]['changes']);

        config(['determly-assistant.default_agent' => 'manager']);
        $this->assertSame(['manager', 'clerk'], array_column(DetermlyAssistant::props($this->user('manager'))['agents'], 'key'));
    }

    public function test_instructions_carry_the_agent_the_shared_rules_and_context_in_order(): void
    {
        $this->registry->context(Registry::ALL, 'late', 'Late section.', 200);
        $this->registry->context('clerk', 'early', fn (Scope $scope) => "Early section for {$scope->name}.", 10);
        $this->registry->context('manager', 'other', 'Not for the clerk.');

        $agent = app(Assistants::class)->make($this->registry->find('clerk'), $this->scope(), $this->user('manager'), 'things/index');
        $text = (string) $agent->instructions();

        $this->assertStringStartsWith('You help shop staff keep track of things.', $text);
        $this->assertStringContainsString('the store "Acme"', $text);
        $this->assertStringContainsString('in America/New_York', $text);
        $this->assertStringContainsString('on the "things/index" page', $text);
        $this->assertStringContainsString('These tools make changes: add_thing.', $text);
        $this->assertLessThan(strpos($text, 'Late section.'), strpos($text, 'Early section for Acme.'));
        $this->assertStringNotContainsString('Not for the clerk.', $text);

        $readOnly = (string) app(Assistants::class)->make($this->registry->find('clerk'), $this->scope(), $this->user())->instructions();
        $this->assertStringContainsString('You cannot change anything', $readOnly);
    }

    public function test_a_change_waits_for_approval_runs_once_and_announces_itself(): void
    {
        Event::fake([ChangeApplied::class]);
        AssistantAgent::fake([
            new ToolCall('call_1', 'add_thing', ['name' => 'Lamp']),
            'Added the lamp.',
        ]);
        $manager = $this->user('manager');

        $first = $this->events($this->actingAs($manager)->post('/acme/assistant/stream', ['message' => 'Add a lamp'])->streamedContent());

        $approval = collect($first)->firstWhere('type', 'approval_start');
        $this->assertSame('call_1', $approval['approvalId']);
        $this->assertSame('Add a thing called Lamp.', $approval['description']);
        $this->assertNotContains('tool_start', array_column($first, 'type'));
        $this->assertSame(0, Thing::query()->count());

        $conversationId = end($first)['conversationId'];

        // Someone else can't answer it.
        $this->actingAs($this->user('manager'))
            ->postJson('/acme/assistant/approvals', ['conversation_id' => $conversationId, 'approval_id' => 'call_1', 'decision' => 'approved'])
            ->assertNotFound();

        $second = $this->events($this->actingAs($manager)
            ->post('/acme/assistant/approvals', ['conversation_id' => $conversationId, 'approval_id' => 'call_1', 'decision' => 'approved'])
            ->assertOk()
            ->streamedContent());

        $this->assertSame('Lamp', Thing::query()->sole()->name);
        $this->assertSame('tenant:acme', Thing::query()->sole()->scope);
        $this->assertContains('tool_start', array_column($second, 'type'));
        $this->assertTrue(collect($second)->firstWhere('type', 'tool_complete')['result']['done']);
        Event::assertDispatched(ChangeApplied::class, fn (ChangeApplied $event) => $event->tool === 'add_thing'
            && $event->scope->key === 'tenant:acme'
            && $event->arguments === ['name' => 'Lamp']);

        $this->actingAs($manager)
            ->postJson('/acme/assistant/approvals', ['conversation_id' => $conversationId, 'approval_id' => 'call_1', 'decision' => 'approved'])
            ->assertStatus(409)
            ->assertJson(['code' => 'APPROVAL_ALREADY_RESOLVED']);

        $this->assertSame(1, Thing::query()->count());
    }

    public function test_a_declined_change_does_not_run(): void
    {
        AssistantAgent::fake([
            new ToolCall('call_1', 'add_thing', ['name' => 'Lamp']),
            'Okay, I left it.',
        ]);
        $manager = $this->user('manager');

        $first = $this->events($this->actingAs($manager)->post('/acme/assistant/stream', ['message' => 'Add a lamp'])->streamedContent());

        $this->actingAs($manager)
            ->post('/acme/assistant/approvals', ['conversation_id' => end($first)['conversationId'], 'approval_id' => 'call_1', 'decision' => 'denied'])
            ->assertOk()
            ->streamedContent();

        $this->assertSame(0, Thing::query()->count());

        $this->actingAs($manager)
            ->postJson('/acme/assistant/approvals', ['conversation_id' => end($first)['conversationId'], 'approval_id' => 'call_1', 'decision' => 'maybe'])
            ->assertUnprocessable();
    }

    public function test_an_invalid_change_is_not_put_to_the_user(): void
    {
        $tool = app(AddThing::class);

        $this->assertNull($tool->shouldRequestApproval(new ToolRequest(['name' => str_repeat('x', 30)])));
        $this->assertSame('Add a thing called Lamp.', $tool->shouldRequestApproval(new ToolRequest(['name' => 'Lamp']))?->reason);
        $this->assertStringContainsString('Not done:', (string) $tool->handle(new ToolRequest(['name' => str_repeat('x', 30)])));
    }

    public function test_a_failing_tool_tells_the_model_nothing_about_the_failure(): void
    {
        $result = (string) app(CountThings::class)->handle(new ToolRequest(['explode' => true]));

        $this->assertStringNotContainsString('SQLSTATE', $result);
        $this->assertStringContainsString('could not be checked', $result);
    }

    public function test_the_daily_allowance_stops_new_questions(): void
    {
        app(UsageLimiter::class)->record($this->scope(), new TextUsage(800, 300));

        $this->actingAs($this->user())
            ->postJson('/acme/assistant/stream', ['message' => 'Hi'])
            ->assertStatus(429);

        // Another scope has its own allowance.
        AssistantAgent::fake(['Hi.']);
        $this->actingAs($this->user())->post('/globex/assistant/stream', ['message' => 'Hi'])->assertOk();
    }

    public function test_open_page_follows_registered_pages_and_only_same_site_paths(): void
    {
        $this->registry->pages(new ThingPages);
        $thing = Thing::query()->create(['scope' => 'tenant:acme', 'name' => 'Lamp']);
        $tool = app(OpenPage::class);

        $this->assertContains('open_page', $this->toolNames('clerk', $this->user()));
        $this->assertSame(['opened' => true, 'navigate' => "/things/{$thing->id}"], json_decode((string) $tool->handle(new ToolRequest(['page' => 'thing', 'id' => (string) $thing->id])), true));
        $this->assertArrayHasKey('error', json_decode((string) $tool->handle(new ToolRequest(['page' => 'thing', 'id' => '999'])), true));
        $this->assertArrayHasKey('error', json_decode((string) $tool->handle(new ToolRequest(['page' => 'elsewhere'])), true));
    }

    public function test_read_help_lists_and_reads_registered_articles(): void
    {
        $this->assertNotContains('read_help', $this->toolNames('clerk', $this->user()));

        $this->registry->help(new Manual);
        $tool = app(ReadHelp::class);

        $this->assertContains('read_help', $this->toolNames('clerk', $this->user()));
        $this->assertSame('adding-things', json_decode((string) $tool->handle(new ToolRequest([])), true)['articles'][0]['slug']);
        $this->assertSame('Click Add.', json_decode((string) $tool->handle(new ToolRequest(['slug' => 'adding-things'])), true)['text']);
        $this->assertArrayHasKey('error', json_decode((string) $tool->handle(new ToolRequest(['slug' => 'nope'])), true));
    }
}
