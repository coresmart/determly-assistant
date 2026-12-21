<?php

namespace Coresmart\DetermlyAssistant\Http;

use Coresmart\DetermlyAssistant\AgentProfile;
use Coresmart\DetermlyAssistant\AssistantAgent;
use Coresmart\DetermlyAssistant\Assistants;
use Coresmart\DetermlyAssistant\Contracts\Host;
use Coresmart\DetermlyAssistant\Enums\Decision as DecisionChoice;
use Coresmart\DetermlyAssistant\Scope;
use Coresmart\DetermlyAssistant\Streaming\PersonaStreamProtocol;
use Coresmart\DetermlyAssistant\Tools\AssistantTool;
use Coresmart\DetermlyAssistant\UsageLimiter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Laravel\Ai\Approvals\Decision;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Contracts\ResolvesPendingApprovals;
use Laravel\Ai\Contracts\VerifiesConversationOwnership;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Responses\Data\TextUsage;
use Symfony\Component\HttpFoundation\Response;

/**
 * The chat panel's backend. Persona posts each turn to stream(); the agent
 * runs on the configured provider and streams back as SSE.
 *
 * A conversation belongs to the host's participant for this user in this
 * scope, so it never follows the user into another scope.
 *
 * A change the agent proposes pauses the run. The user's Approve or Decline
 * comes to decide(), which resumes the same run.
 */
class AssistantController extends Controller
{
    public function __construct(
        private Assistants $assistants,
        private Host $host,
        private UsageLimiter $limiter,
        private ConversationStore $store,
    ) {}

    public function stream(Request $request): Response
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:4000'],
            'conversation_id' => ['nullable', 'string', 'max:36'],
            'agent' => ['nullable', 'string', 'max:60'],
            'page' => ['nullable', 'string', 'max:120'],
        ]);

        [$scope, $profile] = $this->context($request, $data['agent'] ?? null);

        if ($this->limiter->exceeded($scope)) {
            return $this->limitReached();
        }

        $participant = $this->host->participant($request->user(), $scope);
        $conversationId = $data['conversation_id'] ?? null;

        // Someone else's conversation, or another scope's: start a new one instead.
        if ($conversationId !== null && ! $this->owns($conversationId, $participant)) {
            $conversationId = null;
        }

        $agent = $this->assistants->make($profile, $scope, $request->user(), $data['page'] ?? null)
            ->continueOrStart($conversationId, as: $participant);

        return $this->respond($request, $agent, $data['message']);
    }

    /**
     * Approve or decline a change the agent is waiting on, then carry on the
     * paused run (the change runs only when approved).
     */
    public function decide(Request $request): Response
    {
        $data = $request->validate([
            'conversation_id' => ['required', 'string', 'max:36'],
            'approval_id' => ['required', 'string', 'max:255'],
            'decision' => ['required', Rule::enum(DecisionChoice::class)],
            'agent' => ['nullable', 'string', 'max:60'],
            'page' => ['nullable', 'string', 'max:120'],
        ]);

        [$scope, $profile] = $this->context($request, $data['agent'] ?? null);
        $participant = $this->host->participant($request->user(), $scope);

        abort_unless($this->owns($data['conversation_id'], $participant), 404);

        $pending = $this->store instanceof ResolvesPendingApprovals
            ? collect($this->store->pendingApprovalsFor($data['conversation_id']))
            : collect();

        // Already answered (another tab, a double click) or replaced by a newer question.
        if (! $pending->contains(fn (PendingApproval $approval) => $approval->id === $data['approval_id'])) {
            return response()->json([
                'message' => 'This change was already answered.',
                'code' => 'APPROVAL_ALREADY_RESOLVED',
            ], 409);
        }

        if ($this->limiter->exceeded($scope)) {
            return $this->limitReached();
        }

        $decisions = Decisions::from([
            $data['approval_id'] => DecisionChoice::from($data['decision']) === DecisionChoice::Approved
                ? Decision::approve()
                : Decision::reject('The user declined this change. Do not retry it; ask what they would like instead.'),
            // One change at a time: anything else waiting was never shown for a decision.
            '*' => Decision::reject('Not run: only one change can be approved at a time. Ask the user about it again if it is still needed.'),
        ]);

        $agent = $this->assistants->make($profile, $scope, $request->user(), $data['page'] ?? null)
            ->continue($data['conversation_id'], as: $participant);

        return $this->respond($request, $agent, $decisions);
    }

    /**
     * @return array{Scope, AgentProfile}
     */
    private function context(Request $request, ?string $agent): array
    {
        abort_unless($this->assistants->enabled(), 404);

        $scope = $this->host->scope();
        abort_if($scope === null, 404);

        $profile = $this->assistants->resolve($agent, $request->user(), $scope);
        abort_if($profile === null, 404);

        return [$scope, $profile];
    }

    private function respond(Request $request, AssistantAgent $agent, string|Decisions $prompt): Response
    {
        $model = $agent->profile->model() ?? config('determly-assistant.model');

        return $agent
            ->stream($prompt, provider: config('determly-assistant.provider'), model: $model ?: null)
            ->usingProtocol(new PersonaStreamProtocol(
                fn (TextUsage $usage) => $this->limiter->record($agent->scope, $usage),
                array_map(fn (AssistantTool $tool) => $tool->name(), $agent->changeTools()),
                $agent->profile->key(),
                $agent->profile->name(),
            ))
            ->toResponse($request);
    }

    private function limitReached(): Response
    {
        return response()->json([
            'message' => 'The assistant allowance for today has been used. It resets at midnight.',
        ], 429);
    }

    private function owns(string $conversationId, Model $participant): bool
    {
        return $this->store instanceof VerifiesConversationOwnership && $this->store->conversationBelongsTo(
            $conversationId,
            Conversation::participantType($participant),
            Conversation::participantKey($participant),
        );
    }
}
