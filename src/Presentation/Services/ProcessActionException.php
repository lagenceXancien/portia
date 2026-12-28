<?php

declare(strict_types=1);

namespace Presentation\Services;

use RuntimeException;

/**
 * An action that cannot leave as it stands (plan « 4 correctifs », 28/12): a value missing, out of date, cut or
 * unreadable, or a call whose outcome nobody knows. Says which field and which step, never a value.
 */
final class ProcessActionException extends RuntimeException
{
    /** The call may have run: neither done nor failed, a person looks in the application first. */
    public const UNCERTAIN = 'uncertain';

    /** @param array{field?:string,name?:string,from?:string,step?:string,expected?:string} $about */
    public function __construct(public readonly string $kind, public readonly array $about = [], string $message = '')
    {
        parent::__construct($message !== '' ? $message : $this->sentence());
    }

    /** Why, in the language in use. */
    public function sentence(): string
    {
        $step = (string) ($this->about['step'] ?? '');
        $said = [
            ':name' => (string) ($this->about['name'] ?? ''), ':field' => (string) ($this->about['field'] ?? ''),
            ':step' => $step, ':expected' => (string) ($this->about['expected'] ?? ''),
        ];

        return match ($this->kind) {
            'missing' => $step === ''
                ? __('“:name” was not given at launch. Nothing was sent.', $said)
                : __('The step “:step” did not give “:name”. Nothing was sent.', $said),
            'cut' => $step === ''
                ? __('“:name” is too long to be sent whole. Nothing was sent.', $said)
                : __('“:name”, given by the step “:step”, is too long to be sent whole. Nothing was sent.', $said),
            'unknown' => __('No step gives “:name”, written in the field “:field”. Correct this field.', $said),
            'required' => __('The field “:field” is required and empty. Nothing was sent.', $said),
            'type' => __('The field “:field” expects :expected. Nothing was sent.', $said),
            default => $this->getMessage(),
        };
    }

    /** The same stop, with the value and the step it comes from. */
    public function from(array $origin): self
    {
        return new self($this->kind, $this->about + $origin);
    }

    /** The same stop, told in another language. */
    public function told(string $sentence): self
    {
        return new self($this->kind, $this->about, $sentence);
    }
}
