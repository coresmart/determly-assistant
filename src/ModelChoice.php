<?php

namespace Coresmart\DetermlyAssistant;

/**
 * A provider from config/ai.php and a model id at it. A null model is the
 * provider's default.
 */
final readonly class ModelChoice
{
    public function __construct(public string $provider, public ?string $model = null) {}
}
