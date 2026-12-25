<?php

namespace Coresmart\DetermlyAssistant;

use Coresmart\DetermlyAssistant\Contracts\HelpSource;

/**
 * A plugin's help articles with the plugin's key in front of their slugs.
 *
 * @internal
 */
final readonly class PluginHelp implements HelpSource
{
    public function __construct(private string $plugin, public HelpSource $source) {}

    public function articles(): array
    {
        return array_map(
            fn (array $article) => [...$article, 'slug' => "{$this->plugin}.{$article['slug']}"],
            $this->source->articles(),
        );
    }

    public function find(string $slug): ?array
    {
        if (! str_starts_with($slug, "{$this->plugin}.")) {
            return null;
        }

        $article = $this->source->find(substr($slug, strlen($this->plugin) + 1));

        return $article === null ? null : [...$article, 'slug' => $slug];
    }
}
