<?php

namespace Coresmart\DetermlyAssistant;

use Closure;
use Coresmart\DetermlyAssistant\Contracts\HelpSource;
use Coresmart\DetermlyAssistant\Contracts\PageResolver;
use Coresmart\DetermlyAssistant\Tools\AssistantTool;
use InvalidArgumentException;

/**
 * Everything the assistant is built from. The host app and each package fill
 * it from their service provider's boot():
 *
 *     $registry = app(Registry::class);
 *     $registry->agent(new DispatcherAgent);
 *     $registry->tool('dispatcher', ListJobs::class, MoveJobs::class);
 *     $registry->tool('*', NoticeLog::class);                 // every agent
 *     $registry->context('*', 'messaging', fn (Scope $s) => '...');
 *     $registry->pages(new RouteSnapPages);
 *     $registry->help(new HelpCentre);
 *
 * "*" means every agent, including ones registered later.
 */
class Registry
{
    public const ALL = '*';

    /** @var array<string, AgentProfile> */
    private array $agents = [];

    /** @var array<string, list<class-string<AssistantTool>>> */
    private array $tools = [];

    /** @var array<string, array<string, array{text: Closure|string, order: int}>> */
    private array $context = [];

    /** @var list<PageResolver> */
    private array $pages = [];

    /** @var list<HelpSource> */
    private array $help = [];

    public function agent(AgentProfile ...$agents): self
    {
        foreach ($agents as $agent) {
            $this->agents[$agent->key()] = $agent;
        }

        return $this;
    }

    /**
     * @param  class-string<AssistantTool>  ...$tools
     */
    public function tool(string $agent, string ...$tools): self
    {
        foreach ($tools as $tool) {
            if (! is_subclass_of($tool, AssistantTool::class)) {
                throw new InvalidArgumentException("{$tool} must extend ".AssistantTool::class.'.');
            }

            $this->tools[$agent][] = $tool;
        }

        return $this;
    }

    /**
     * A section of the agent's instructions. Sections are added in order
     * (lowest first) after the agent's own instructions. A second section with
     * the same key replaces the first.
     *
     * @param  Closure(Scope): string|string  $text
     */
    public function context(string $agent, string $key, Closure|string $text, int $order = 100): self
    {
        $this->context[$agent][$key] = ['text' => $text, 'order' => $order];

        return $this;
    }

    public function pages(PageResolver ...$resolvers): self
    {
        array_push($this->pages, ...$resolvers);

        return $this;
    }

    public function help(HelpSource ...$sources): self
    {
        array_push($this->help, ...$sources);

        return $this;
    }

    /**
     * @return array<string, AgentProfile>
     */
    public function agents(): array
    {
        return $this->agents;
    }

    public function find(string $agent): ?AgentProfile
    {
        return $this->agents[$agent] ?? null;
    }

    /**
     * @return list<class-string<AssistantTool>>
     */
    public function toolsFor(string $agent): array
    {
        return array_values(array_unique([...$this->tools[self::ALL] ?? [], ...$this->tools[$agent] ?? []]));
    }

    /**
     * The context sections for an agent, in order.
     *
     * @return list<string>
     */
    public function contextFor(string $agent, Scope $scope): array
    {
        $sections = [...$this->context[self::ALL] ?? [], ...$this->context[$agent] ?? []];

        uasort($sections, fn (array $a, array $b) => $a['order'] <=> $b['order']);

        return array_values(array_filter(array_map(
            fn (array $section) => trim($section['text'] instanceof Closure ? (string) ($section['text'])($scope) : $section['text']),
            $sections,
        )));
    }

    /**
     * @return list<PageResolver>
     */
    public function pageResolvers(): array
    {
        return $this->pages;
    }

    /**
     * @return list<HelpSource>
     */
    public function helpSources(): array
    {
        return $this->help;
    }
}
