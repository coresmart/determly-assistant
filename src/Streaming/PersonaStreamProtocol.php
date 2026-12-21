<?php

namespace Coresmart\DetermlyAssistant\Streaming;

use Generator;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\TextEnd;
use Laravel\Ai\Streaming\Events\TextStart;
use Laravel\Ai\Streaming\Events\ToolApprovalRequest;
use Laravel\Ai\Streaming\Events\ToolCall;
use Laravel\Ai\Streaming\Events\ToolResult;
use Laravel\Ai\Streaming\Protocols\StreamProtocol;

/**
 * Streams a Laravel AI agent response as the SSE events the Persona chat
 * widget (@runtypelabs/persona) understands natively: execution_start,
 * text_start/text_delta/text_complete, tool_start/tool_complete and
 * execution_complete. Tool calls then show as tool rows in the panel.
 *
 * execution_start and execution_complete also carry the conversation id, so
 * the browser can continue the same conversation on the next turn.
 *
 * When the run pauses for a tool that needs approval, each pending call
 * becomes an approval_start event, which Persona shows as an approval card
 * (Approve / Decline). Those tools' own rows are held back until they really
 * run, so a change waiting for approval never shows as a spinning tool.
 */
class PersonaStreamProtocol extends StreamProtocol
{
    /** @var (callable(TextUsage): void)|null */
    private $onUsage;

    /**
     * @param  (callable(TextUsage): void)|null  $onUsage  Called once with the run's combined token usage.
     * @param  list<string>  $gatedTools  Tools that ask for approval (their tool_start waits for the result).
     * @param  string  $agentId  The agent's key, sent to the panel.
     * @param  string  $agentName  The agent's name, sent to the panel.
     */
    public function __construct(
        ?callable $onUsage = null,
        private array $gatedTools = [],
        private string $agentId = 'assistant',
        private string $agentName = 'Assistant',
    ) {
        $this->onUsage = $onUsage;
    }

    protected function parts(StreamableAgentResponse $response): Generator
    {
        $this->started = true;
        $this->errored = false;
        $executionId = $response->invocationId;
        $usage = new TextUsage;
        $toolNames = [];

        yield [
            'type' => 'execution_start',
            'kind' => 'agent',
            'executionId' => $executionId,
            'agentId' => $this->agentId,
            'agentName' => $this->agentName,
            'conversationId' => $response->conversationId,
        ];

        foreach ($response as $event) {
            if ($event instanceof ToolCall && in_array($event->toolCall->name, $this->gatedTools, true)) {
                $toolNames[$event->toolCall->id] = $event->toolCall->name;

                continue;
            }

            if ($event instanceof ToolApprovalRequest) {
                foreach ($event->pendingApprovals as $approval) {
                    yield ['executionId' => $executionId, ...$this->approvalStart($approval)];
                }

                continue;
            }

            if ($event instanceof ToolResult && in_array($toolNames[$event->toolResult->id] ?? $event->toolResult->name, $this->gatedTools, true)) {
                // A declined change already shows as declined on its approval card.
                if ($event->denied) {
                    continue;
                }

                yield [
                    'executionId' => $executionId,
                    'type' => 'tool_start',
                    'toolCallId' => $event->toolResult->id,
                    'toolName' => $event->toolResult->name,
                    'parameters' => $event->toolResult->arguments,
                ];
            }

            $part = match (true) {
                $event instanceof TextStart => ['type' => 'text_start', 'id' => $event->messageId],
                $event instanceof TextDelta => ['type' => 'text_delta', 'id' => $event->messageId, 'delta' => $event->delta],
                $event instanceof TextEnd => ['type' => 'text_complete', 'id' => $event->messageId],
                $event instanceof ToolCall => [
                    'type' => 'tool_start',
                    'toolCallId' => $event->toolCall->id,
                    'toolName' => $toolNames[$event->toolCall->id] = $event->toolCall->name,
                    'parameters' => $event->toolCall->arguments,
                ],
                $event instanceof ToolResult => [
                    'type' => 'tool_complete',
                    'toolCallId' => $event->toolResult->id,
                    'toolName' => $toolNames[$event->toolResult->id] ?? $event->toolResult->name,
                    'success' => $event->successful && ! $event->denied,
                    'result' => $this->decode($event->toolResult->result),
                    'error' => $event->error,
                ],
                $event instanceof Error => ['type' => 'execution_error', 'error' => 'The assistant could not answer. Please try again.'],
                default => null,
            };

            if ($event instanceof Error) {
                $this->errored = true;
            }

            if ($event instanceof StreamEnd) {
                $usage = $usage->add($event->usage);
            }

            if ($part !== null) {
                yield ['executionId' => $executionId, ...$part];
            }
        }

        if ($this->onUsage !== null) {
            ($this->onUsage)($usage);
        }

        yield [
            'type' => 'execution_complete',
            'kind' => 'agent',
            'executionId' => $executionId,
            'success' => ! $this->errored,
            'conversationId' => $response->conversationId,
        ];
    }

    protected function maskedErrorParts(): Generator
    {
        yield ['type' => 'execution_error', 'error' => 'The assistant could not answer. Please try again.'];
        yield ['type' => 'execution_complete', 'kind' => 'agent', 'success' => false];
    }

    protected function headers(): array
    {
        // Without X-Accel-Buffering nginx (Forge) holds every event until the run ends.
        return [...parent::headers(), 'X-Accel-Buffering' => 'no'];
    }

    /**
     * @return array<string, mixed>
     */
    private function approvalStart(PendingApproval $approval): array
    {
        return [
            'type' => 'approval_start',
            'approvalId' => $approval->id,
            'toolCallId' => $approval->id,
            'toolName' => $approval->tool,
            'description' => $approval->reason ?? 'The assistant wants to make a change.',
            'parameters' => $approval->arguments,
        ];
    }

    private function decode(mixed $result): mixed
    {
        if (is_string($result)) {
            $decoded = json_decode($result, true);

            return json_last_error() === JSON_ERROR_NONE ? $decoded : $result;
        }

        return $result;
    }
}
