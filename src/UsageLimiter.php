<?php

namespace Coresmart\DetermlyAssistant;

use Carbon\CarbonImmutable;
use Coresmart\DetermlyAssistant\Exceptions\Refused;
use Illuminate\Support\Facades\Cache;
use Laravel\Ai\Responses\Data\TextUsage;
use Throwable;

/**
 * Daily allowances per scope, counted in the scope's own day, so one busy
 * tenant can't run up the model bill for everyone. Every package counts here:
 *
 * tokens   what the chat, and any model call inside a tool, uses
 * images   images made or edited with AI
 * audio    audio files listened to
 *
 * Images and audio cost far more than their tokens say, so they are counted
 * by piece, before the call, and given back when it fails.
 */
class UsageLimiter
{
    public const TOKENS = 'tokens';

    public const IMAGES = 'images';

    public const AUDIO = 'audio';

    private const NOUNS = [self::IMAGES => 'AI images', self::AUDIO => 'audio files'];

    /**
     * The allowance per day; 0 is no limit.
     */
    public function limit(string $kind = self::TOKENS): int
    {
        return max(0, (int) config($kind === self::TOKENS ? 'determly-assistant.daily_token_limit' : "determly-assistant.daily_limits.{$kind}", 0));
    }

    public function used(Scope $scope, string $kind = self::TOKENS): int
    {
        return (int) Cache::get($this->key($scope, $kind), 0);
    }

    public function exceeded(Scope $scope, string $kind = self::TOKENS): bool
    {
        return $this->limit($kind) > 0 && $this->used($scope, $kind) >= $this->limit($kind);
    }

    public function record(Scope $scope, TextUsage $usage): void
    {
        $this->add($scope, self::TOKENS, $usage->inputTokens + $usage->outputTokens);
    }

    /**
     * Refuse when today's allowance is used up. Call it in a tool's check(),
     * so nobody is asked to approve what can't be done.
     *
     * @throws Refused
     */
    public function ensure(Scope $scope, string $kind): void
    {
        if ($this->exceeded($scope, $kind)) {
            throw $this->refused($kind);
        }
    }

    /**
     * Make one image or listen to one file, within today's allowance.
     *
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     *
     * @throws Refused
     */
    public function spend(Scope $scope, string $kind, callable $call): mixed
    {
        // Counted first, so requests at the same moment can't go past the
        // limit together.
        $used = $this->add($scope, $kind, 1);

        if ($this->limit($kind) > 0 && $used > $this->limit($kind)) {
            Cache::decrement($this->key($scope, $kind));

            throw $this->refused($kind);
        }

        try {
            return $call();
        } catch (Throwable $e) {
            Cache::decrement($this->key($scope, $kind));

            throw $e;
        }
    }

    private function add(Scope $scope, string $kind, int $amount): int
    {
        if ($amount <= 0) {
            return $this->used($scope, $kind);
        }

        $key = $this->key($scope, $kind);
        Cache::add($key, 0, now()->addDays(2));

        return (int) Cache::increment($key, $amount);
    }

    private function refused(string $kind): Refused
    {
        return new Refused("Today's limit of {$this->limit($kind)} ".(self::NOUNS[$kind] ?? $kind).' has been reached. It resets at midnight.');
    }

    private function key(Scope $scope, string $kind): string
    {
        $day = CarbonImmutable::now($scope->timezone)->toDateString();

        return "determly-assistant:{$kind}:{$scope->key}:{$day}";
    }
}
