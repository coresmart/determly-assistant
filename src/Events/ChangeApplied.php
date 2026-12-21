<?php

namespace Coresmart\DetermlyAssistant\Events;

use Coresmart\DetermlyAssistant\Scope;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An approved change ran. Listen for it to broadcast, audit or refresh.
 */
final class ChangeApplied
{
    use Dispatchable;

    /**
     * @param  array<string, mixed>  $arguments  The validated arguments.
     * @param  array<string, mixed>  $result  What the tool returned.
     */
    public function __construct(
        public readonly string $tool,
        public readonly Scope $scope,
        public readonly array $arguments,
        public readonly array $result,
    ) {}
}
