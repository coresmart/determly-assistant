<?php

namespace Coresmart\DetermlyAssistant;

use Coresmart\DetermlyAssistant\Tools\AssistantTool;
use Coresmart\DetermlyAssistant\Tools\OpenPage;
use Coresmart\DetermlyAssistant\Tools\ReadHelp;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use LogicException;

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
    ) {}

    /**
     * Whether the assistant is switched on and its provider has a key.
     * Without a key the chat button stays hidden instead of failing on the
     * first question.
     */
    public function enabled(): bool
    {
        $provider = (string) config('determly-assistant.provider');

        return (bool) config('determly-assistant.enabled')
            && $provider !== ''
            && filled(config("ai.providers.{$provider}.key"));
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
            fn (AgentProfile $agent) => $this->allows($user, $agent->ability(), $scope),
        ));

        $default = $this->defaultKey();

        usort($agents, fn (AgentProfile $a, AgentProfile $b) => ($b->key() === $default) <=> ($a->key() === $default));

        return $agents;
    }

    /**
     * The agent a request asked for (or the default), if this user may use it.
     */
    public function resolve(?string $key, Authenticatable $user, Scope $scope): ?AgentProfile
    {
        $agent = $this->registry->find($key ?? $this->defaultKey() ?? '');

        return $agent !== null && $this->allows($user, $agent->ability(), $scope) ? $agent : null;
    }

    public function make(AgentProfile $agent, Scope $scope, Authenticatable $user, ?string $page = null): AssistantAgent
    {
        return new AssistantAgent(
            $agent,
            $scope,
            $this->tools($agent, $scope, $user),
            $this->registry->contextFor($agent->key(), $scope),
            $page,
        );
    }

    /**
     * The agent's tools this user may use, built-in tools included.
     *
     * @return list<AssistantTool>
     *
     * @throws LogicException When two tools share a name.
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

        $tools = [];

        foreach (array_unique($classes) as $class) {
            /** @var AssistantTool $tool */
            $tool = $this->container->make($class);
            $name = $tool->name();

            if (isset($tools[$name])) {
                throw new LogicException("Two assistant tools for the {$agent->key()} agent are named {$name}: ".$tools[$name]::class." and {$class}. Give a package's tools a \$prefix.");
            }

            $tools[$name] = $tool;
        }

        return array_values(array_filter(
            $tools,
            fn (AssistantTool $tool) => $user === null || $this->allows($user, $tool->ability(), $scope),
        ));
    }

    private function allows(Authenticatable $user, ?string $ability, Scope $scope): bool
    {
        return $ability === null || $this->gate->forUser($user)->allows($ability, [$scope]);
    }

    private function defaultKey(): ?string
    {
        $configured = config('determly-assistant.default_agent');

        return is_string($configured) && $configured !== ''
            ? $configured
            : (array_key_first($this->registry->agents()));
    }
}
