<?php

namespace Coresmart\DetermlyAssistant;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Laravel\Ai\Responses\Data\TextUsage;

/**
 * A daily token budget per scope, counted in the scope's own day, so one
 * busy tenant can't run up the model bill for everyone.
 */
class UsageLimiter
{
    public function limit(): int
    {
        return max(0, (int) config('determly-assistant.daily_token_limit', 0));
    }

    public function used(Scope $scope): int
    {
        return (int) Cache::get($this->key($scope), 0);
    }

    public function exceeded(Scope $scope): bool
    {
        return $this->limit() > 0 && $this->used($scope) >= $this->limit();
    }

    public function record(Scope $scope, TextUsage $usage): void
    {
        $tokens = $usage->inputTokens + $usage->outputTokens;

        if ($tokens <= 0) {
            return;
        }

        $key = $this->key($scope);

        Cache::add($key, 0, now()->addDays(2));
        Cache::increment($key, $tokens);
    }

    private function key(Scope $scope): string
    {
        $day = CarbonImmutable::now($scope->timezone)->toDateString();

        return "determly-assistant:tokens:{$scope->key}:{$day}";
    }
}
