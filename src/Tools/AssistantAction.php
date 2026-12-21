<?php

namespace Coresmart\DetermlyAssistant\Tools;

use Coresmart\DetermlyAssistant\Events\ChangeApplied;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Tools\Request;

/**
 * A tool that changes data. Every call pauses the run and the chat shows an
 * approval card with summary(); it runs only once the user clicks Approve.
 *
 * Arguments are validated before asking, so nobody is asked to approve a
 * change the app would refuse: an invalid call returns its errors to the
 * model straight away instead.
 *
 * perform() should call the same code the app's own screens use, so
 * validation, history and broadcasts behave the same. Return `done => true`
 * when the change went through: the chat panel then reloads the page.
 */
abstract class AssistantAction extends AssistantTool implements Approvable
{
    use InteractsWithApprovals;

    /**
     * @return array<string, mixed>
     */
    abstract protected function rules(): array;

    /**
     * The approval card's text: what will change, in the user's words.
     *
     * @param  array<string, mixed>  $data  Validated arguments.
     */
    abstract protected function summary(array $data): string;

    /**
     * @param  array<string, mixed>  $data  Validated arguments.
     * @return array<string, mixed>
     */
    abstract protected function perform(array $data): array;

    protected function needsApproval(Request $request): Approval|bool
    {
        try {
            return Approval::required($this->summary($this->validated($request)));
        } catch (ValidationException) {
            return false;
        }
    }

    protected function run(Request $request): array
    {
        $data = $this->validated($request);
        $result = $this->perform($data);

        if (($result['done'] ?? false) === true) {
            ChangeApplied::dispatch($this->name(), $this->scope(), $data, $result);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    protected function validated(Request $request): array
    {
        return Validator::make($request->all(), $this->rules())->validate();
    }
}
