<?php

namespace Coresmart\DetermlyAssistant\Tools;

use Coresmart\DetermlyAssistant\Events\ChangeApplied;
use Coresmart\DetermlyAssistant\Exceptions\Refused;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Tools\Request;
use Throwable;

/**
 * A tool that changes data. Every call pauses the run and the chat shows an
 * approval card with summary(); it runs only once the user clicks Approve.
 *
 * Arguments are validated before asking, so nobody is asked to approve a
 * change the app would refuse: an invalid call returns its errors to the
 * model straight away instead. Checks that rules can't express go in check().
 *
 * perform() should call the same code the app's own screens use, so
 * validation, history and broadcasts behave the same. Return `done => true`
 * when the change went through: the chat panel then reloads the page.
 */
abstract class AssistantAction extends AssistantTool implements Approvable
{
    use InteractsWithApprovals;

    /**
     * Why calls were refused without asking the user, by their arguments.
     * Such a call must never run, even if what stopped it is gone by then.
     *
     * @var array<string, string>
     */
    private array $refused = [];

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

    /**
     * Checks the rules can't express, made before the user is asked and again
     * before the change runs. Throw Refused to turn the call down.
     *
     * @param  array<string, mixed>  $data  Validated arguments.
     */
    protected function check(array $data): void {}

    protected function needsApproval(Request $request): Approval|bool
    {
        $call = $this->callKey($request);
        unset($this->refused[$call]);

        try {
            $data = $this->validated($request);
            $this->check($data);

            return Approval::required($this->summary($data));
        } catch (ValidationException $e) {
            $this->refused[$call] = implode(' ', $e->validator->errors()->all());
        } catch (Throwable $e) {
            $this->refused[$call] = $this->refusal($e) ?? throw $e;
        }

        return false;
    }

    protected function run(Request $request): array
    {
        if (isset($this->refused[$call = $this->callKey($request)])) {
            throw new Refused($this->refused[$call]);
        }

        $data = $this->validated($request);
        $this->check($data);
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

    private function callKey(Request $request): string
    {
        return md5((string) json_encode($request->all()));
    }
}
