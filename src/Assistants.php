<?php

namespace Coresmart\DetermlyAssistant;

use Coresmart\DetermlyAssistant\Exceptions\RegistrationConflict;
use Coresmart\DetermlyAssistant\Tools\AssistantTool;
use Coresmart\DetermlyAssistant\Tools\OpenPage;
use Coresmart\DetermlyAssistant\Tools\ReadHelp;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;

/**
 * Builds agents from the registry for one user in one scope: only the agents
 * they may use, and only the tools they may use, so a view-only user's model
 * never even sees a tool that changes data.
 */
class Assistants
{
    public function __construct(
        private Registry $registry,
        private Container $container,
        private Gate $gate,
        private Models $models,
    ) {}

    /**
     * Whether the assistant is switched on and some agent has a provider that
     * is set up. Without one the chat button stays hidden instead of failing
     * on the first question.
     */
    public function enabled(): bool
    {
        if (! config('determly-assistant.enabled')) {
            return false;
        }

        return $this->models->ready((string) config('determly-assistant.provider'))
            || collect($this->registry->agents())->contains(fn (AgentProfile $agent) => $this->ready($agent));
    }

    /**
     * Whether the provider the agent runs on is set up.
     */
    public function ready(AgentProfile $agent): bool
    {
        return $this->modelFor($agent) !== null;
    }

    /**
     * What an agent runs on. For a plugin's agent the tenant's choice and the
     * app's config for that plugin come before what its profile says. Null
     * when the provider isn't set up.
     */
    public function modelFor(AgentProfile $agent): ?ModelChoice
    {
        $plugin = $this->registry->pluginOf($agent->key());

        if ($plugin !== null) {
            if ($chosen = $this->models->chosen(Models::CHAT, $plugin)) {
                return $chosen;
            }

            if ($this->models->isConfigured(Models::CHAT, $plugin)) {
                return $this->models->default(Models::CHAT, $plugin);
            }
        }

        // The app's model belongs to the app's provider, so an agent at
        // another one doesn't get it.
        if ($agent->provider() !== null && $agent->provider() !== config('determly-assistant.provider')) {
            return $this->models->ready($agent->provider()) ? new ModelChoice($agent->provider(), $agent->model()) : null;
        }

        $default = $this->models->default(Models::CHAT);

        return $default === null || $agent->model() === null ? $default : new ModelChoice($default->provider, $agent->model());
    }

    /**
     * The agents this user may use here, default agent first.
     *
     * @return list<AgentProfile>
     */
    public function available(Authenticatable $user, Scope $scope): array
    {
        $agents = array_values(array_filter(
            $this->registry->agents(),
            fn (AgentProfile $agent) => $this->ready($agent) && $this->allows($user, $agent->ability(), $scope),
        ));

        $default = $this->registry->defaultAgent();

        usort($agents, fn (AgentProfile $a, AgentProfile $b) => ($b->key() === $default) <=> ($a->key() === $default));

        return $agents;
    }

    /**
     * The agent a request asked for (or the default), if this user may use it.
     */
    public function resolve(?string $key, Authenticatable $user, Scope $scope): ?AgentProfile
    {
        $agent = $this->registry->find($key ?? $this->registry->defaultAgent() ?? '');

        return $agent !== null && $this->ready($agent) && $this->allows($user, $agent->ability(), $scope) ? $agent : null;
    }

    public function make(AgentProfile $agent, Scope $scope, Authenticatable $user, ?string $page = null): AssistantAgent
    {
        $tools = $this->tools($agent, $scope, $user);

        return new AssistantAgent(
            $agent,
            $scope,
            $tools,
            $this->registry->contextFor($agent->key(), $scope, array_map(fn (AssistantTool $tool) => $tool::class, $tools)),
            $page,
        );
    }

    /**
     * The agent's tools this user may use, built-in tools included.
     *
     * @return list<AssistantTool>
     *
     * @throws RegistrationConflict When two tools share a name, in local and test runs.
     */
    public function tools(AgentProfile $agent, Scope $scope, ?Authenticatable $user = null): array
    {
        $classes = $this->registry->toolsFor($agent->key());

        if ($this->registry->pageResolvers() !== []) {
            $classes[] = OpenPage::class;
        }

        if ($this->registry->helpSources() !== []) {
            $classes[] = ReadHelp::class;
        }

        $owners = $this->registry->toolOwners();
        $tools = [];

        foreach (array_unique($classes) as $class) {
            /** @var AssistantTool $tool */
            $tool = $this->container->make($class);

            if (isset($owners[$class])) {
                $tool->prefixWith($owners[$class]);

                if (! str_starts_with($tool->name(), "{$owners[$class]}__")) {
                    $this->registry->conflict("{$class} is named {$tool->name()}. A tool of the \"{$owners[$class]}\" plugin must start with {$owners[$class]}__.");

                    continue;
                }
            }

            $name = $tool->name();

            if (isset($tools[$name])) {
                $this->registry->conflict("Two assistant tools for the {$agent->key()} agent are named {$name}: ".$tools[$name]::class." and {$class}. Give a package's tools a \$prefix, or register them in an AssistantPlugin.");

                continue;
            }

            $tools[$name] = $tool;
        }

        return array_values(array_filter(
            $tools,
            fn (AssistantTool $tool) => $user === null || ($this->allows($user, $tool->ability(), $scope) && $this->canWork($tool, $owners[$tool::class] ?? null)),
        ));
    }

    /**
     * A tool that needs an AI job nothing here can do is not offered.
     */
    private function canWork(AssistantTool $tool, ?string $plugin): bool
    {
        foreach ($tool->jobs() as $job) {
            if ($this->models->for($job, $plugin) === null) {
                return false;
            }
        }

        return true;
    }

    private function allows(Authenticatable $user, ?string $ability, Scope $scope): bool
    {
        return $ability === null || $this->gate->forUser($user)->allows($ability, [$scope]);
    }
}
