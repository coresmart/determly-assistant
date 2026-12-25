<?php

namespace Coresmart\DetermlyAssistant;

use Coresmart\DetermlyAssistant\Tools\AssistantTool;
use Illuminate\Contracts\Container\Container;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Throwable;

/**
 * Finds what would go wrong with the registered agents and plugins before a
 * user does. Used by `php artisan assistant:check` and by packages' tests
 * (Testing\ChecksAssistantPlugins).
 */
class PluginChecker
{
    public function __construct(
        private Registry $registry,
        private Assistants $assistants,
        private Container $container,
    ) {}

    /**
     * Everything registered in this app, its config included.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];
        $agents = $this->collect($problems, fn () => $this->registry->agents()) ?? [];

        foreach ($agents as $agent) {
            $this->collect($problems, fn () => $this->assistants->tools($agent, new Scope('check', 'Check')));
        }

        $this->collect($problems, fn () => $this->registry->pageMap());
        $this->collect($problems, fn () => $this->registry->articles());

        foreach ($this->collect($problems, fn () => $this->registry->plugins()) ?? [] as $plugin) {
            array_push($problems, ...$this->plugin($plugin));
        }

        return array_values(array_unique([...$this->registry->conflicts(), ...$problems, ...$this->config(array_keys($agents))]));
    }

    /**
     * One plugin on its own.
     *
     * @return list<string>
     */
    public function plugin(AssistantPlugin $plugin): array
    {
        $problems = [];
        $names = [];

        foreach ($plugin->tools() as $class) {
            if (! is_subclass_of($class, AssistantTool::class)) {
                $problems[] = "{$class}, a tool of the \"{$plugin->key()}\" plugin, must extend ".AssistantTool::class.'.';

                continue;
            }

            try {
                /** @var AssistantTool $tool */
                $tool = $this->container->make($class);
                $name = $tool->prefixWith($plugin->key())->name();
                $tool->schema(new JsonSchemaTypeFactory);

                if (trim((string) $tool->description()) === '') {
                    $problems[] = "{$class} has no description, so the model can't tell when to use it.";
                }
            } catch (Throwable $e) {
                $problems[] = "{$class} can't be used: {$e->getMessage()}";

                continue;
            }

            foreach (array_diff($tool->jobs(), Models::JOBS) as $job) {
                $problems[] = "{$class} needs the AI job \"{$job}\", which doesn't exist. Use one of: ".implode(', ', Models::JOBS).'.';
            }

            // What providers accept as a tool name.
            if (preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $name) !== 1) {
                $problems[] = "{$class} is named {$name}. Use at most 64 letters, digits, underscores and dashes.";
            }

            if (! str_starts_with($name, "{$plugin->key()}__")) {
                $problems[] = "{$class} is named {$name}. A tool of the \"{$plugin->key()}\" plugin must start with {$plugin->key()}__.";
            }

            if (isset($names[$name])) {
                $problems[] = "Two tools of the \"{$plugin->key()}\" plugin are named {$name}: {$names[$name]} and {$class}.";
            }

            $names[$name] = $class;
        }

        if ($plugin->routes() !== [] && $plugin->agents() === []) {
            $problems[] = "The \"{$plugin->key()}\" plugin names routes but has no agent to answer on them.";
        }

        return $problems;
    }

    /**
     * Names in the app's config that match nothing, such as a typing mistake.
     *
     * @param  list<string>  $agents
     * @return list<string>
     */
    private function config(array $agents): array
    {
        $problems = [];
        $default = $this->registry->defaultAgent();

        if ($default !== null && ! in_array($default, $agents, true)) {
            $problems[] = "determly-assistant.default_agent is \"{$default}\", but no agent has that key.";
        }

        foreach ((array) config('determly-assistant.plugins', []) as $key => $options) {
            if (! in_array($key, $this->registry->pluginKeys(), true)) {
                $problems[] = "determly-assistant.plugins has \"{$key}\", but no plugin has that key.";

                continue;
            }

            foreach (array_diff((array) ($options['agents'] ?? []), [Registry::ALL, ...$agents]) as $agent) {
                $problems[] = "determly-assistant.plugins.{$key}.agents names \"{$agent}\", but no agent has that key.";
            }

            foreach (array_diff(array_keys((array) ($options['models'] ?? [])), Models::JOBS) as $job) {
                $problems[] = "determly-assistant.plugins.{$key}.models has \"{$job}\", which is not an AI job. Use one of: ".implode(', ', Models::JOBS).'.';
            }

            $tools = ($this->registry->plugins()[$key] ?? null)?->tools();

            foreach ($tools === null ? [] : array_diff((array) ($options['except'] ?? []), $tools) as $tool) {
                $problems[] = "determly-assistant.plugins.{$key}.except names {$tool}, which is not one of its tools.";
            }
        }

        return $problems;
    }

    /**
     * @template T
     *
     * @param  list<string>  $problems
     * @param  callable(): T  $build
     * @return T|null
     */
    private function collect(array &$problems, callable $build): mixed
    {
        try {
            return $build();
        } catch (Throwable $e) {
            $problems[] = $e->getMessage();

            return null;
        }
    }
}
