# coresmart/determly-assistant

The in-app AI assistant for Coresmart's Laravel apps (RouteSnap, DelivIQ and
their packages). The agent runs in Laravel on the [Laravel AI SDK](https://laravel.com/docs/ai-sdk);
[Persona](https://persona-chat.dev) only draws the chat.

- **Named agents.** An app registers one agent per audience (a dispatcher now,
  a driver or customer agent later), each with its own instructions, tools,
  model and permission.
- **Changes need approval.** A tool that changes data shows the user an
  approval card and only runs once they approve. Invalid calls are never put
  to the user.
- **One registry.** The app and every package plug in tools, instruction
  sections, pages and help articles the same way.
- **Permissions are Gate abilities.** A user never gets an agent or tool they
  may not use, so the model never sees it.
- **Scopes.** Conversations, limits and prompts are kept per scope (a
  workspace, a store), and the package never knows what a scope is.
- **Chat panel.** A React dock beside the page, so maps and tables stay visible.
  A user who may use more than one agent picks one at the top; each agent keeps
  its own conversation.

Install: see [INSTALL.md](INSTALL.md). Source available, all rights reserved:
see [LICENSE](LICENSE).

## How it fits together

| Part | Where | What it does |
| --- | --- | --- |
| Host | `Contracts\Host` (the app implements it) | The current `Scope`, and who owns a conversation for a user in it. |
| Registry | `Registry` | Agents, tools, instruction sections, pages, help sources. |
| Agents | `AgentProfile` (the app extends it) | Key, name, instructions, ability, model, panel text. |
| Builder | `Assistants` | Picks the agents and tools a user may use and builds the `AssistantAgent`. |
| Endpoints | `DetermlyAssistant::routes()` | `POST assistant/stream` and `POST assistant/approvals`, inside the app's own route group. |
| Stream | `Streaming\PersonaStreamProtocol` | Laravel AI stream events as Persona's SSE events, approval cards included. |
| Limits | `UsageLimiter`, `throttle:determly-assistant` | A daily token budget per scope and a per-user rate limit. |
| Panel | `resources/js` | `AssistantProvider` (or `InertiaAssistantProvider`), `AssistantButton`, `AssistantDock`. |
| Events | `Events\ChangeApplied` | Fired after an approved change runs. |

## Plugging in

```php
use Coresmart\DetermlyAssistant\Registry;

public function boot(Registry $registry): void
{
    $registry->agent(new DispatcherAgent);

    // Tools for one agent, or Registry::ALL for every agent.
    $registry->tool('dispatcher', ListJobs::class, MoveJobs::class);

    // Extra instructions, in order after the agent's own.
    $registry->context('dispatcher', 'routing-rules', fn (Scope $scope) => 'Never ...', order: 50);

    // What open_page can open, and what read_help can read.
    $registry->pages(new AppPages);
    $registry->help(new HelpCentre);
}
```

A package's tools set a prefix so they never clash with the app's:

```php
class NoticeLog extends AssistantTool
{
    protected ?string $prefix = 'messaging'; // the model sees messaging__notice_log
}
```

A package that offers tools only `suggest`s this one, and registers when it
is installed:

```php
// The package's service provider, boot():
if (class_exists(\Coresmart\DetermlyAssistant\Registry::class)) {
    app(\Coresmart\DetermlyAssistant\Registry::class)->tool(Registry::ALL, NoticeLog::class);
}
```

### Tools

```php
class ListThings extends AssistantTool              // reads
{
    public function title(): ?string { return 'Looked up things'; }
    public function ability(): ?string { return 'things.view'; }
    public function description(): Stringable|string { return '...'; }
    public function schema(JsonSchema $schema): array { return [...]; }
    protected function run(Request $request): array { return [...]; }
}

class AddThing extends AssistantAction              // changes, after approval
{
    protected function rules(): array { return [...]; }
    protected function summary(array $data): string { return "Add {$data['name']}."; }
    protected function perform(array $data): array { /* same code as the screen */ return ['done' => true]; }
}
```

Errors are safe: validation errors go back to the model as "Not done: ...",
anything else is reported and the model only gets a plain message.

## Testing

```bash
composer install
vendor/bin/phpunit
vendor/bin/pint
```

In an app, fake the agent like any Laravel AI agent:
`AssistantAgent::fake(['Answer.', new ToolCall('call_1', 'add_thing', [...])])`.
