<?php

namespace Coresmart\DetermlyAssistant\Console;

use Coresmart\DetermlyAssistant\PluginChecker;
use Coresmart\DetermlyAssistant\Registry;
use Illuminate\Console\Command;

/**
 * For CI: fails when two packages clash or the config names something that
 * doesn't exist.
 */
class CheckCommand extends Command
{
    protected $signature = 'assistant:check';

    protected $description = 'List the assistant\'s agents and plugins, and fail on name conflicts';

    public function handle(Registry $registry, PluginChecker $checker): int
    {
        // Collect every conflict instead of stopping at the first.
        config(['determly-assistant.strict' => false]);

        $problems = $checker->problems();
        $rows = [];

        foreach ($registry->agents() as $key => $agent) {
            $rows[] = [$key === $registry->defaultAgent() ? "{$key} (default)" : $key, $agent->name(), $agent::class, count($registry->toolsFor($key))];
        }

        $this->table(['Agent', 'Name', 'Class', 'Tools'], $rows);
        $this->line('Plugins: '.(implode(', ', array_keys($registry->plugins())) ?: 'none'));

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        if ($problems === []) {
            $this->info('No problems found.');
        }

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
