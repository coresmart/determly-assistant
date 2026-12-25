<?php

namespace Coresmart\DetermlyAssistant;

use Coresmart\DetermlyAssistant\Contracts\HelpSource;
use Coresmart\DetermlyAssistant\Contracts\PageResolver;
use Coresmart\DetermlyAssistant\Tools\AssistantTool;

/**
 * Everything one package gives the assistant, under one key. Register it
 * from the package's service provider:
 *
 *     if (class_exists(Registry::class)) {
 *         $this->app->make(Registry::class)->plugin(new MediaPlugin);
 *     }
 *
 * The key is put in front of the package's names, so they can't clash with
 * another package's: tools become media__find_media, pages media.library and
 * help articles media.uploading. The app has the last word in
 * config('determly-assistant.plugins.{key}').
 *
 * The methods are called when they are needed, not when the plugin is
 * registered, so they may read config.
 */
abstract class AssistantPlugin
{
    /**
     * Unique among packages: lowercase letters, digits and single
     * underscores, at most 20 characters ("media").
     */
    abstract public function key(): string;

    /**
     * The package's tools. They go to its own agents and the app's default
     * agent, unless the app's config names other agents.
     *
     * @return list<class-string<AssistantTool>>
     */
    public function tools(): array
    {
        return [];
    }

    /**
     * The package's own agents, main one first. Their keys are the plugin's
     * key, or start with it and a dot: "media", "media.archivist".
     *
     * @return list<AgentProfile>
     */
    public function agents(): array
    {
        return [];
    }

    /**
     * How to use the package's tools, added to the instructions of every
     * agent that has at least one of them.
     */
    public function instructions(Scope $scope): ?string
    {
        return null;
    }

    /**
     * Pages open_page can open, with keys unique in this package.
     *
     * @return list<PageResolver>
     */
    public function pages(): array
    {
        return [];
    }

    /**
     * Help articles, with slugs unique in this package.
     *
     * @return list<HelpSource>
     */
    public function help(): array
    {
        return [];
    }

    /**
     * Route names of the pages where the package's main agent answers
     * instead of the app's default one. "*" is a wildcard:
     * ['determly-media.*'].
     *
     * @return list<string>
     */
    public function routes(): array
    {
        return [];
    }

    /**
     * The models the current tenant chose for this package, when it has a
     * settings screen for that. They win over the app's config. Use
     * Models::options() to list the providers to choose from.
     *
     * @return array<string, array{provider: string|null, model?: string|null}> By job: chat, reading, images or audio.
     */
    public function chosenModels(): array
    {
        return [];
    }
}
