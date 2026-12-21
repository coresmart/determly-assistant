## coresmart/determly-assistant (the in-app AI assistant)

The app's AI chat runs on this package: named agents built from one registry, tools that ask the user before they change anything, and a Persona chat panel. The app and every package plug in through `Coresmart\DetermlyAssistant\Registry`; never build a second chat or call a model provider directly for it.

### Rules

- Register from a service provider's `boot()`: `app(Registry::class)->agent(...)`, `->tool($agentKey, ...)`, `->context($agentKey, $key, $text)`, `->pages(...)`, `->help(...)`. `Registry::ALL` (`'*'`) targets every agent.
- A tool that reads extends `Coresmart\DetermlyAssistant\Tools\AssistantTool` and implements `run()`. A tool that changes data extends `AssistantAction` and implements `rules()`, `summary()` and `perform()`; it always shows an approval card. Never make a changing tool extend `AssistantTool`.
- `perform()` calls the same code the app's screens use (actions, services), never writes models directly in a way the screens would not. Return `['done' => true, ...]` when the change went through.
- Tools only see the current scope: use `$this->scope()` and the app's tenant scoping. Leave contact details and secrets out of results; they go to the model provider.
- Give every tool that needs a permission an `ability()` (a Gate ability). Users without it never get the tool. Give an agent an `ability()` when only some users may use it.
- A package's tools set `protected ?string $prefix = 'packagekey';` so their names (`packagekey__tool_name`) never clash with the app's. Two tools with one name throw.
- A package that offers tools only `suggest`s this package in composer.json and registers when `class_exists(Registry::class)`.
- Domain rules (what the app is, what the agent must never do) go in the agent's `instructions()` or a `context()` section, never in this package.
- Test with `AssistantAgent::fake([...])`, `new ToolCall(...)` for tool calls, and `$tool->handle(new Laravel\Ai\Tools\Request([...]))` for one tool.
