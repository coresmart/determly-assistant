<?php

namespace Coresmart\DetermlyAssistant;

/**
 * One named agent: who it is, what it knows and who may use it. An app
 * registers one per audience (a dispatcher now; a driver or customer agent
 * later), each with its own tools:
 *
 *     $registry->agent(new DispatcherAgent);
 *     $registry->tool('dispatcher', ListJobs::class, MoveJobs::class);
 */
abstract class AgentProfile
{
    /**
     * Stable key, used in URLs, storage and tool registration ("dispatcher").
     */
    abstract public function key(): string;

    /**
     * The name the user sees ("RouteSnap assistant").
     */
    abstract public function name(): string;

    /**
     * What this agent is for and the domain rules it must follow. The
     * package adds the shared rules (use the tools, never invent, one change
     * at a time), the date and time, the page and any context sections.
     */
    abstract public function instructions(Scope $scope): string;

    /**
     * The ability (Laravel Gate) a user needs to use this agent, or null for
     * every signed-in user in the scope.
     */
    public function ability(): ?string
    {
        return null;
    }

    /**
     * The provider this agent runs on, a name from config/ai.php, or null for
     * config('determly-assistant.provider'). It can be a server of your own
     * with the openai-compatible driver.
     */
    public function provider(): ?string
    {
        return null;
    }

    /**
     * Model id at the provider. Null uses config('determly-assistant.model'),
     * or the provider's default when this agent has its own provider.
     */
    public function model(): ?string
    {
        return null;
    }

    /**
     * Model calls per question, tool calls included, or null for the config.
     */
    public function maxSteps(): ?int
    {
        return null;
    }

    /**
     * Text for the chat panel. Every key is optional.
     *
     * @return array{title?: string, subtitle?: string, placeholder?: string, notice?: string, starters?: list<string>}
     */
    public function panel(Scope $scope): array
    {
        return [];
    }
}
