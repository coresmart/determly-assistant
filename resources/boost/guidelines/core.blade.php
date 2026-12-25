## coresmart/determly-assistant (the in-app AI assistant)

The app's AI chat runs on this package: named agents built from one registry, tools that ask the user before they change anything, and a Persona chat panel. The app and every package plug in through `Coresmart\DetermlyAssistant\Registry`; never build a second chat or call a model provider directly for it.

### Rules

- A package registers one `Coresmart\DetermlyAssistant\AssistantPlugin` from its service provider's `boot()`: `app(Registry::class)->plugin(new MediaPlugin)`. The plugin's key is put in front of its tools (`media__find_media`), pages (`media.library`) and help slugs, so write them without it. Its agents' keys are the plugin's key or start with it and a dot.
- The app registers its own parts from a service provider's `boot()`: `app(Registry::class)->agent(...)`, `->tool($agentKey, ...)`, `->context($agentKey, $key, $text)`, `->pages(...)`, `->help(...)`. `Registry::ALL` (`'*'`) targets every agent.
- A tool that reads extends `Coresmart\DetermlyAssistant\Tools\AssistantTool` and implements `run()`. A tool that changes data extends `AssistantAction` and implements `rules()`, `summary()` and `perform()`; it always shows an approval card. Never make a changing tool extend `AssistantTool`.
- `perform()` calls the same code the app's screens use (actions, services), never writes models directly in a way the screens would not. Return `['done' => true, ...]` when the change went through.
- Tools only see the current scope: use `$this->scope()` and the app's tenant scoping. Leave contact details and secrets out of results; they go to the model provider.
- Give every tool that needs a permission an `ability()` (a Gate ability). Users without it never get the tool. Give an agent an `ability()` when only some users may use it.
- What a package may do in this app is set in `config('determly-assistant.plugins.{key}')`: `enabled`, `agents` (which agents get its tools), `except` (tools to leave out) and `models`. Never edit the package for that.
- Two registrations of one name throw locally and are reported in production. To change a package's agent or an instruction section on purpose, use `replaceAgent()` or `replaceContext()`. Run `php artisan assistant:check` after changing any of this.
- Checks that rules can't express go in an action's `check()`: throw `Coresmart\DetermlyAssistant\Exceptions\Refused` with a message for the user.
- A tool that calls a model itself lists the job in `jobs()` (`Models::READING`, `IMAGES`, `AUDIO`), gets the provider and model from `$this->model($job)`, and counts what it uses: `$this->usage()->record($this->scope(), $response->usage)` for text, `$this->usage()->spend($this->scope(), UsageLimiter::IMAGES, fn () => ...)` for images and audio. Never hard-code a provider or model, and never build a second limit.
- An agent that needs another AI provider returns its `config/ai.php` name from `provider()`.
- A package that offers tools only `suggest`s this package in composer.json and registers when `class_exists(Registry::class)`.
- Domain rules (what the app is, what the agent must never do) go in the agent's `instructions()` or a `context()` section, never in this package.
- Test with `AssistantAgent::fake([...])`, `new ToolCall(...)` for tool calls, and `$tool->handle(new Laravel\Ai\Tools\Request([...]))` for one tool. A package tests its plugin with the `Testing\ChecksAssistantPlugins` trait: `$this->assertAssistantPlugin(new MediaPlugin)`.
