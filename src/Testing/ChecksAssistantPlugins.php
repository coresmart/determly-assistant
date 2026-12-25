<?php

namespace Coresmart\DetermlyAssistant\Testing;

use Coresmart\DetermlyAssistant\AssistantPlugin;
use Coresmart\DetermlyAssistant\PluginChecker;
use Coresmart\DetermlyAssistant\Registry;
use PHPUnit\Framework\Assert;

/**
 * For a package's tests:
 *
 *     public function test_the_plugin_follows_the_rules(): void
 *     {
 *         $this->assertAssistantPlugin(new MediaPlugin);
 *     }
 */
trait ChecksAssistantPlugins
{
    /**
     * The plugin follows the naming rules, its tools can be built, and it
     * fits with everything else registered in this app.
     */
    protected function assertAssistantPlugin(AssistantPlugin $plugin): void
    {
        app(Registry::class)->plugin($plugin);
        $problems = app(PluginChecker::class)->problems();

        Assert::assertSame([], $problems, "The \"{$plugin->key()}\" plugin has problems:\n".implode("\n", $problems));
    }
}
