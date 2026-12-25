<?php

namespace Coresmart\DetermlyAssistant;

use Closure;
use Coresmart\DetermlyAssistant\Contracts\HelpSource;
use Coresmart\DetermlyAssistant\Contracts\PageResolver;
use Coresmart\DetermlyAssistant\Exceptions\RegistrationConflict;
use Coresmart\DetermlyAssistant\Tools\AssistantTool;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Everything the assistant is built from. A package registers one plugin;
 * the host app registers its own agents and tools. Both do it from a service
 * provider's boot():
 *
 *     $registry = app(Registry::class);
 *     $registry->plugin(new MediaPlugin);                     // a package
 *
 *     $registry->agent(new DispatcherAgent);                  // the app
 *     $registry->tool('dispatcher', ListJobs::class, MoveJobs::class);
 *     $registry->tool('*', Weather::class);                   // every agent
 *     $registry->context('*', 'tone', fn (Scope $s) => '...');
 *     $registry->pages(new RouteSnapPages);
 *     $registry->help(new HelpCentre);
 *
 * "*" means every agent, including ones registered later.
 *
 * Two registrations of one name are never settled silently: see conflict().
 */
class Registry
{
    public const ALL = '*';

    /** @var array<string, AssistantPlugin> */
    private array $plugins = [];

    /** @var array<string, AgentProfile> */
    private array $agents = [];

    /** @var array<string, AgentProfile> */
    private array $replacements = [];

    /** @var array<string, list<class-string<AssistantTool>>> */
    private array $tools = [];

    /** @var array<string, array<string, array{text: Closure|string, order: int}>> */
    private array $context = [];

    /** @var list<PageResolver> */
    private array $pages = [];

    /** @var list<HelpSource> */
    private array $help = [];

    /** @var array<string, string> */
    private array $conflicts = [];

    /**
     * A package's agents, tools, instructions, pages and help, under one key.
     */
    public function plugin(AssistantPlugin ...$plugins): self
    {
        foreach ($plugins as $plugin) {
            $key = $plugin->key();

            if (preg_match('/^[a-z][a-z0-9]*(_[a-z0-9]+)*$/', $key) !== 1 || strlen($key) > 20) {
                $this->conflict($plugin::class." has the key \"{$key}\". Use lowercase letters, digits and single underscores, at most 20 characters.");
            } elseif (isset($this->plugins[$key])) {
                // The same plugin twice changes nothing.
                if ($plugin::class !== $this->plugins[$key]::class) {
                    $this->conflict("Two assistant plugins have the key \"{$key}\": ".$this->plugins[$key]::class.' and '.$plugin::class.'.');
                }
            } else {
                $this->plugins[$key] = $plugin;
            }
        }

        return $this;
    }

    public function agent(AgentProfile ...$agents): self
    {
        foreach ($agents as $agent) {
            $key = $agent->key();

            if (! isset($this->agents[$key])) {
                $this->agents[$key] = $agent;
            } elseif ($agent::class !== $this->agents[$key]::class) {
                $this->conflict($this->agentConflict($this->agents[$key], $agent));
            }
        }

        return $this;
    }

    /**
     * Use this agent instead of the one with the same key, whether that one
     * is registered before or after. For an app that wants its own version
     * of a package's agent.
     */
    public function replaceAgent(AgentProfile $agent): self
    {
        $this->replacements[$agent->key()] = $agent;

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
     * (lowest first) after the agent's own instructions. One agent can't have
     * two sections with the same key; use replaceContext() to change one. A
     * section for one agent wins over a "*" section with the same key.
     *
     * @param  Closure(Scope): string|string  $text
     */
    public function context(string $agent, string $key, Closure|string $text, int $order = 100): self
    {
        if (isset($this->context[$agent][$key])) {
            $this->conflict("Two instruction sections for the \"{$agent}\" agent have the key \"{$key}\". Rename one, or use replaceContext().");

            return $this;
        }

        return $this->replaceContext($agent, $key, $text, $order);
    }

    /**
     * Add a section, in place of the one with the same key if there is one.
     *
     * @param  Closure(Scope): string|string  $text
     */
    public function replaceContext(string $agent, string $key, Closure|string $text, int $order = 100): self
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
     * The plugins the app has not switched off.
     *
     * @return array<string, AssistantPlugin>
     */
    public function plugins(): array
    {
        return array_filter($this->plugins, fn (string $key) => (bool) $this->option($key, 'enabled', true), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Every registered plugin's key, switched off ones included.
     *
     * @return list<string>
     */
    public function pluginKeys(): array
    {
        return array_keys($this->plugins);
    }

    /**
     * The key of the plugin an agent belongs to, or null for the app's own.
     */
    public function pluginOf(string $agent): ?string
    {
        $plugin = explode('.', $agent, 2)[0];

        return isset($this->plugins()[$plugin]) ? $plugin : null;
    }

    /**
     * The app's agents, then the plugins'.
     *
     * @return array<string, AgentProfile>
     */
    public function agents(): array
    {
        $agents = $this->agents;

        foreach ($this->plugins() as $plugin => $definition) {
            foreach ($definition->agents() as $agent) {
                $key = $agent->key();

                if (! self::belongsTo($key, $plugin)) {
                    $this->conflict($agent::class." has the key \"{$key}\". An agent of the \"{$plugin}\" plugin must be \"{$plugin}\" or start with \"{$plugin}.\".");
                } elseif (isset($agents[$key]) && ! isset($this->replacements[$key])) {
                    $this->conflict($this->agentConflict($agents[$key], $agent));
                } else {
                    $agents[$key] = $agent;
                }
            }
        }

        return [...$agents, ...$this->replacements];
    }

    public function find(string $agent): ?AgentProfile
    {
        return $this->agents()[$agent] ?? null;
    }

    /**
     * The agent used when nothing names one: the configured one, or the first
     * the app registered. A package's agent is only the default when the app's
     * config says so.
     */
    public function defaultAgent(): ?string
    {
        $configured = config('determly-assistant.default_agent');

        return is_string($configured) && $configured !== '' ? $configured : array_key_first($this->agents);
    }

    /**
     * The main agent of the plugin whose page this is, or null.
     */
    public function agentForPage(Request $request): ?string
    {
        foreach ($this->plugins() as $plugin) {
            if ($plugin->routes() !== [] && $request->routeIs(...$plugin->routes()) && ($agent = $plugin->agents()[0] ?? null) !== null) {
                return $agent->key();
            }
        }

        return null;
    }

    /**
     * @return list<class-string<AssistantTool>>
     */
    public function toolsFor(string $agent): array
    {
        $tools = [...$this->tools[self::ALL] ?? [], ...$this->tools[$agent] ?? []];

        foreach (array_keys($this->plugins()) as $plugin) {
            if ($this->reaches($plugin, $agent)) {
                array_push($tools, ...$this->pluginTools($plugin));
            }
        }

        return array_values(array_unique($tools));
    }

    /**
     * The tools a plugin offers in this app.
     *
     * @return list<class-string<AssistantTool>>
     */
    public function pluginTools(string $plugin): array
    {
        $except = (array) $this->option($plugin, 'except', []);
        $tools = [];

        foreach (($this->plugins()[$plugin] ?? null)?->tools() ?? [] as $tool) {
            if (! is_subclass_of($tool, AssistantTool::class)) {
                $this->conflict("{$tool}, a tool of the \"{$plugin}\" plugin, must extend ".AssistantTool::class.'.');
            } elseif (! in_array($tool, $except, true)) {
                $tools[] = $tool;
            }
        }

        return $tools;
    }

    /**
     * The key of the plugin each plugin tool comes from.
     *
     * @return array<class-string<AssistantTool>, string>
     */
    public function toolOwners(): array
    {
        $owners = [];

        foreach (array_keys($this->plugins()) as $plugin) {
            foreach ($this->pluginTools($plugin) as $tool) {
                if (isset($owners[$tool]) && $owners[$tool] !== $plugin) {
                    $this->conflict("{$tool} is a tool of two plugins, \"{$owners[$tool]}\" and \"{$plugin}\".");
                }

                $owners[$tool] ??= $plugin;
            }
        }

        return $owners;
    }

    /**
     * The context sections for an agent, in order, then the instructions of
     * the plugins it has.
     *
     * @param  list<class-string<AssistantTool>>|null  $tools  The tools this user gets, so that a plugin whose tools they may not use says nothing. Null for all.
     * @return list<string>
     */
    public function contextFor(string $agent, Scope $scope, ?array $tools = null): array
    {
        $sections = [...$this->context[self::ALL] ?? [], ...$this->context[$agent] ?? []];

        uasort($sections, fn (array $a, array $b) => $a['order'] <=> $b['order']);

        $texts = array_map(
            fn (array $section) => trim($section['text'] instanceof Closure ? (string) ($section['text'])($scope) : $section['text']),
            array_values($sections),
        );

        foreach ($this->plugins() as $key => $plugin) {
            $offered = $this->pluginTools($key);

            if ($this->reaches($key, $agent) && ($tools === null || $offered === [] || array_intersect($offered, $tools) !== [])) {
                $texts[] = trim((string) $plugin->instructions($scope));
            }
        }

        return array_values(array_filter($texts));
    }

    /**
     * @return list<PageResolver>
     */
    public function pageResolvers(): array
    {
        $resolvers = $this->pages;

        foreach ($this->plugins() as $key => $plugin) {
            foreach ($plugin->pages() as $resolver) {
                $resolvers[] = new PluginPages($key, $resolver);
            }
        }

        return $resolvers;
    }

    /**
     * What each page key opens and which resolver owns it.
     *
     * @return array<string, array{about: string, resolver: PageResolver}>
     */
    public function pageMap(): array
    {
        $map = [];

        foreach ($this->pageResolvers() as $resolver) {
            foreach ($resolver->pages() as $key => $about) {
                if (isset($map[$key])) {
                    $this->conflict("Two assistant pages have the key \"{$key}\": in ".self::className($map[$key]['resolver']).' and '.self::className($resolver).'.');

                    continue;
                }

                $map[$key] = ['about' => $about, 'resolver' => $resolver];
            }
        }

        return $map;
    }

    /**
     * @return list<HelpSource>
     */
    public function helpSources(): array
    {
        $sources = $this->help;

        foreach ($this->plugins() as $key => $plugin) {
            foreach ($plugin->help() as $source) {
                $sources[] = new PluginHelp($key, $source);
            }
        }

        return $sources;
    }

    /**
     * Every help article, checked for slugs used twice.
     *
     * @return list<array{slug: string, title: string, summary: string}>
     */
    public function articles(): array
    {
        $articles = [];
        $owners = [];

        foreach ($this->helpSources() as $source) {
            foreach ($source->articles() as $article) {
                $slug = $article['slug'];

                if (isset($owners[$slug])) {
                    $this->conflict("Two help articles have the slug \"{$slug}\": in {$owners[$slug]} and ".self::className($source).'.');

                    continue;
                }

                $owners[$slug] = self::className($source);
                $articles[] = $article;
            }
        }

        return $articles;
    }

    /**
     * Two registrations claim one name. Local and test runs stop here, so the
     * developer sees both classes. In production the first one stays, the
     * problem is reported at most once an hour, and the page still loads.
     *
     * @throws RegistrationConflict
     */
    public function conflict(string $message): void
    {
        $conflict = new RegistrationConflict($message);

        $strict = config('determly-assistant.strict');

        if (blank($strict) ? app()->environment('local', 'testing') : $strict) {
            throw $conflict;
        }

        if (isset($this->conflicts[$message])) {
            return;
        }

        $this->conflicts[$message] = $message;

        // The cache may not be usable yet, such as before the first migration.
        if (rescue(fn () => Cache::add('determly-assistant:conflict:'.md5($message), true, 3600), true, report: false)) {
            report($conflict);
        }
    }

    /**
     * Conflicts met so far, when they are not thrown.
     *
     * @return list<string>
     */
    public function conflicts(): array
    {
        return array_values($this->conflicts);
    }

    /**
     * Does this agent get the plugin's tools? The plugin's own agents always
     * do; the app's config names the others, or else its default agent does.
     */
    private function reaches(string $plugin, string $agent): bool
    {
        if (self::belongsTo($agent, $plugin)) {
            return true;
        }

        $agents = $this->option($plugin, 'agents');

        return $agents === null
            ? $agent === $this->defaultAgent()
            : array_intersect([self::ALL, $agent], (array) $agents) !== [];
    }

    private function option(string $plugin, string $key, mixed $default = null): mixed
    {
        return config("determly-assistant.plugins.{$plugin}.{$key}", $default);
    }

    private static function belongsTo(string $agent, string $plugin): bool
    {
        return $agent === $plugin || str_starts_with($agent, "{$plugin}.");
    }

    private function agentConflict(AgentProfile $first, AgentProfile $second): string
    {
        return "Two assistant agents have the key \"{$first->key()}\": ".$first::class.' and '.$second::class.'. To use your own version of a package\'s agent, register it with replaceAgent().';
    }

    private static function className(PageResolver|HelpSource $source): string
    {
        return match (true) {
            $source instanceof PluginPages => $source->resolver::class,
            $source instanceof PluginHelp => $source->source::class,
            default => $source::class,
        };
    }
}
