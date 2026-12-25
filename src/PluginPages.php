<?php

namespace Coresmart\DetermlyAssistant;

use Coresmart\DetermlyAssistant\Contracts\PageResolver;

/**
 * A plugin's pages with the plugin's key in front of theirs.
 *
 * @internal
 */
final readonly class PluginPages implements PageResolver
{
    public function __construct(private string $plugin, public PageResolver $resolver) {}

    public function pages(): array
    {
        $pages = [];

        foreach ($this->resolver->pages() as $key => $about) {
            $pages["{$this->plugin}.{$key}"] = $about;
        }

        return $pages;
    }

    public function resolve(string $page, array $arguments, Scope $scope): ?string
    {
        return $this->resolver->resolve(substr($page, strlen($this->plugin) + 1), $arguments, $scope);
    }
}
