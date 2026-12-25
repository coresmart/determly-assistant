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
- **One plugin per package.** A package hands over its tools, agent,
  instructions, pages and help in one class, under one key. Names can't clash,
  and the app decides what each package may do.
- **Permissions are Gate abilities.** A user never gets an agent or tool they
  may not use, so the model never sees it.
- **Scopes.** Conversations, limits and prompts are kept per scope (a
  workspace, a store), and the package never knows what a scope is.
- **Chat panel.** A React dock beside the page, so maps and tables stay visible.

Install: see [INSTALL.md](INSTALL.md). Source available, all rights reserved:
see [LICENSE](LICENSE).

## How it fits together

| Part | Where | What it does |
| --- | --- | --- |
| Host | `Contracts\Host` (the app implements it) | The current `Scope`, and who owns a conversation for a user in it. |
| Registry | `Registry` | Plugins, agents, tools, instruction sections, pages, help sources, and the conflicts between them. |
| Plugins | `AssistantPlugin` (a package extends it) | Everything one package offers, under one key. |
| Agents | `AgentProfile` (the app or a package extends it) | Key, name, instructions, ability, provider, model, panel text. |
| Builder | `Assistants` | Picks the agents and tools a user may use and builds the `AssistantAgent`. |
| Endpoints | `DetermlyAssistant::routes()` | `POST assistant/stream` and `POST assistant/approvals`, inside the app's own route group. |
| Stream | `Streaming\PersonaStreamProtocol` | Laravel AI stream events as Persona's SSE events, approval cards included. |
| Models | `Models` | The provider and model for each job, so packages never choose one. |
| Limits | `UsageLimiter`, `throttle:determly-assistant` | Daily allowances per scope for tokens, images and audio, and a per-user rate limit. |
| Panel | `resources/js` | `AssistantProvider` (or `InertiaAssistantProvider`), `AssistantButton`, `AssistantDock`. |
| Events | `Events\ChangeApplied` | Fired after an approved change runs. |

## Plugging in a package

A package declares everything in one class. It only `suggest`s this package in
its composer.json, and registers when it is installed:

```php
class MediaPlugin extends AssistantPlugin
{
    public function key(): string { return 'media'; }

    public function tools(): array { return [FindMedia::class, TrashMedia::class]; }

    // Everything below is optional.
    public function agents(): array { return [new MediaAgent]; }

    public function instructions(Scope $scope): ?string { return 'Find a file before changing it.'; }

    public function pages(): array { return [new LibraryPages]; }

    public function help(): array { return [new MediaHelp]; }

    public function routes(): array { return ['determly-media.*']; } // where MediaAgent answers
}

// The package's service provider, boot():
if (class_exists(\Coresmart\DetermlyAssistant\Registry::class)) {
    $this->app->make(\Coresmart\DetermlyAssistant\Registry::class)->plugin(new MediaPlugin);
}
```

The rules:

| Subject | Rule |
| --- | --- |
| Key | One per package: lowercase letters, digits and single underscores, at most 20 characters. |
| Names | Tools become `media__find_media`, pages `media.library`, help articles `media.uploading`. The package writes them without the key. |
| Agents | Their keys are `media`, or start with `media.`. The first one is the main one. |
| Who gets the tools | The package's own agents and the app's default agent. |
| Instructions | Go to the same agents, when the user gets at least one of the tools. |
| Pages | On the package's `routes()` the panel shows its main agent, elsewhere the default one. An agent that is answering, or that opened the page, stays. |
| Default agent | A package's agent is never the default unless the app's config names it. |

Test it in the package:

```php
use Coresmart\DetermlyAssistant\Testing\ChecksAssistantPlugins;

$this->assertAssistantPlugin(new MediaPlugin);
```

### The app has the last word

```php
// config/determly-assistant.php
'default_agent' => 'dispatcher',

'plugins' => [
    'media' => [
        'enabled' => true,
        'agents' => ['dispatcher', 'driver'], // besides its own; ['*'] for all, [] for none
        'except' => [TrashMedia::class],
        'models' => ['images' => ['provider' => 'openai', 'model' => '...']],
    ],
],
```

To use your own version of a package's agent, extend it and call
`$registry->replaceAgent(new MyMediaAgent)`.

### Models

Packages ask for a job, never for a provider:

| Job | For | Used when nothing is set |
| --- | --- | --- |
| `chat` | A plugin's agent | The assistant's provider and model |
| `reading` | Text, documents and images read inside a tool | The assistant's provider and model, then `ai.default` |
| `images` | Making and editing images | `ai.default_for_images`, then the assistant's provider |
| `audio` | Turning audio into text | `ai.default_for_transcription`, then the assistant's provider |

The first of these that is set wins:

1. The tenant's choice, when the package has a screen for it
   (`AssistantPlugin::chosenModels()`; `Models::options()` lists the providers
   to offer). It is skipped when its provider is no longer set up.
2. `plugins.{key}.models.{job}` in the app's config.
3. For `chat`, the agent's own `provider()` and `model()`. For the other jobs,
   `models.{job}` in the app's config, or `AI_ASSISTANT_READING_PROVIDER`,
   `AI_ASSISTANT_IMAGE_PROVIDER` and `AI_ASSISTANT_AUDIO_PROVIDER` with their
   `_MODEL` twins.
4. The last column of the table.

When the app itself names a provider that can't do the job, the job is off
until that is fixed. A tool that needs it is not offered.

### Daily limits

Every package counts in one place, per scope and day: `daily_token_limit` for
tokens, `daily_limits.images` for AI images (`AI_ASSISTANT_DAILY_IMAGES`, 50)
and `daily_limits.audio` for audio files (`AI_ASSISTANT_DAILY_AUDIO`, 50).
`0` is no limit.

### Name conflicts

Two registrations of one name are never settled silently. In the `local` and
`testing` environments a `RegistrationConflict` names both classes. In
production the first one stays, the problem is reported at most once an hour,
and the page still loads (`AI_ASSISTANT_STRICT` changes this).

Run `php artisan assistant:check` in CI. It lists the agents and plugins, and
fails on a conflict, a tool that can't be built, or a name in the config that
matches nothing.

## Plugging in the app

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

One agent can't have two instruction sections with the same key. Use
`replaceContext()` to change one.

### A tool that calls a model itself

It asks for the model and counts what it uses:

```php
class DescribeThing extends AssistantTool
{
    public function jobs(): array { return [Models::READING]; } // only offered where this can be done

    protected function run(Request $request): array
    {
        $model = $this->model(Models::READING);
        $response = (new ThingReader)->prompt('...', provider: $model->provider, model: $model->model);
        $this->usage()->record($this->scope(), $response->usage);

        return ['description' => $response->text];
    }
}
```

Images and audio are counted by piece, and given back when the call fails:

```php
$image = $this->usage()->spend($this->scope(), UsageLimiter::IMAGES,
    fn () => Image::of($prompt)->generate($model->provider, $model->model));
```

In an action, also call `$this->usage()->ensure($this->scope(), UsageLimiter::IMAGES)`
in `check()`, so nobody approves an image that can't be made.

### An agent with its own provider

An agent runs on the app's provider and model unless its profile says
otherwise. The provider is a name from `config/ai.php`, which can be a server
of your own (`'driver' => 'openai-compatible'` with a `url`):

```php
public function provider(): ?string { return 'local'; }
public function model(): ?string { return 'my-model'; }
```

An agent whose provider isn't set up is not offered.

### More than one agent

When a user may use several agents, the panel's header lets them switch, and
each agent keeps its own conversation. A button of your own can open one:

```tsx
const { selectAgent, setOpen } = useAssistant();
// selectAgent('media'); setOpen(true);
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
    protected function check(array $data): void { /* optional: throw new Refused('The shelf is full.') */ }
    protected function perform(array $data): array { /* same code as the screen */ return ['done' => true]; }
}
```

Errors are safe: validation errors and the message of a `Refused` exception go
back to the model as "Not done: ...". Anything else is reported and the model
only gets a plain message. `check()` runs before the user is asked and again
before the change; a call it turned down without asking never runs. To pass on
the messages of your package's own exceptions, override `refusal()`.

## Testing

```bash
composer install
vendor/bin/phpunit
vendor/bin/pint
```

In an app, fake the agent like any Laravel AI agent:
`AssistantAgent::fake(['Answer.', new ToolCall('call_1', 'add_thing', [...])])`.
