<?php

namespace Coresmart\DetermlyAssistant;

use Carbon\CarbonImmutable;
use Coresmart\DetermlyAssistant\Tools\AssistantAction;
use Coresmart\DetermlyAssistant\Tools\AssistantTool;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * The running agent for one profile in one scope. Build it with
 * Assistants::make(), which picks the tools this user may use.
 *
 * In tests, fake it like any Laravel AI agent: AssistantAgent::fake([...]).
 */
class AssistantAgent implements Agent, Conversational, HasTools
{
    use Promptable, RemembersConversations;

    /**
     * @param  list<AssistantTool>  $agentTools
     * @param  list<string>  $context
     */
    public function __construct(
        public readonly AgentProfile $profile,
        public readonly Scope $scope,
        private readonly array $agentTools,
        private readonly array $context = [],
        private readonly ?string $page = null,
    ) {}

    public function instructions(): Stringable|string
    {
        $now = CarbonImmutable::now($this->scope->timezone);
        $names = array_map(fn (AssistantTool $tool) => $tool->name(), $this->agentTools);
        $changes = array_map(fn (AssistantTool $tool) => $tool->name(), $this->changeTools());

        $rules = [
            'Use the tools to look things up. Never invent records, numbers or reasons; if a tool doesn\'t give it, say you don\'t know.',
            "Only this {$this->scope->noun}'s data exists for you.",
            'If a tool returns an error, explain it plainly.',
        ];

        if ($changes !== []) {
            $rules[] = 'These tools make changes: '.implode(', ', $changes).'. Each one shows the user an approval card and only runs if they approve. '
                .'Look up the ids you need first, then call the tool directly; don\'t ask "shall I?" in text, the card asks. '
                .'Propose one change at a time and wait for the result before the next. If a change is declined, don\'t retry it; ask what they would like instead.';
        } else {
            $rules[] = 'You cannot change anything; explain where in the app the user can do it.';
        }

        if (in_array('open_page', $names, true)) {
            $rules[] = 'Use open_page to show the user a page beside the chat when they ask to see something, or after a change so they can check it.';
        }

        if (in_array('read_help', $names, true)) {
            $rules[] = 'For how-to questions, check the help articles with read_help first.';
        }

        $rules[] = 'Be brief and practical. Lead with the answer, then the few facts that support it. Use short lists for several items.';

        $page = $this->page ? " The user is on the \"{$this->page}\" page." : '';

        return implode("\n\n", array_filter([
            trim($this->profile->instructions($this->scope)),
            "You are working in the {$this->scope->noun} \"{$this->scope->name}\". Today is {$now->format('l, Y-m-d')} and it is {$now->format('H:i')} in {$this->scope->timezone}. Use this timezone for every date and time.{$page}",
            "Rules:\n- ".implode("\n- ", $rules),
            ...$this->context,
        ]));
    }

    /**
     * @return list<AssistantTool>
     */
    public function tools(): iterable
    {
        return $this->agentTools;
    }

    /**
     * The tools that change data and wait for the user's approval.
     *
     * @return list<AssistantAction>
     */
    public function changeTools(): array
    {
        return array_values(array_filter($this->agentTools, fn (AssistantTool $tool) => $tool instanceof AssistantAction));
    }

    public function maxSteps(): int
    {
        return max(1, $this->profile->maxSteps() ?? (int) config('determly-assistant.max_steps', 8));
    }

    protected function maxConversationMessages(): int
    {
        return max(2, (int) config('determly-assistant.max_conversation_messages', 40));
    }
}
