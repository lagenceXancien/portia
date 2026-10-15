<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\ComposePromptCommand;
use Ai\Domain\Completion\TextCompletionServiceInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Easy\Container\Attributes\Inject;
use Ai\Infrastructure\Utils\PromptInstructions;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

/**
 * Writes, or rewrites, the prompt sitting in a generator's composer.
 *
 * Nothing is persisted: an enhanced prompt is not a generation, and does not
 * belong in the library. The credit spend is still recorded, because
 * BillingService::consume() dispatches CreditUsageEvent.
 */
class ComposePromptCommandHandler
{
    /** Used until an operator picks one on the Utilities settings page. */
    private const DEFAULT_MODEL = 'openrouter/openai/gpt-6-luna';

    public function __construct(
        private AiServiceFactoryInterface $factory,
        private WorkspaceRepositoryInterface $wsRepo,
        private BillingService $billing,

        #[Inject('option.features.prompt_composer.model')]
        private string $model = self::DEFAULT_MODEL,

        #[Inject('option.billing.charge_for_prompt_composer')]
        private bool $chargeForPrompts = true,
    ) {}

    public function handle(ComposePromptCommand $cmd): string
    {
        $ws = $cmd->workspace instanceof WorkspaceEntity
            ? $cmd->workspace
            : $this->wsRepo->ofId($cmd->workspace);

        $model = new Model($this->model ?: self::DEFAULT_MODEL);

        $this->billing->assertCanConsume($ws, $model);

        $tool = $cmd->tool === PromptInstructions::TOOL_VIDEO
            ? PromptInstructions::TOOL_VIDEO
            : PromptInstructions::TOOL_IMAGE;

        if ($cmd->mode === ComposePromptCommand::MODE_GENERATE) {
            $instructions = PromptInstructions::generate($tool);
            $input = 'Write a prompt.';
        } else {
            $instructions = PromptInstructions::enhance($tool);
            $input = (string) $cmd->prompt;
        }

        /** @var TextCompletionServiceInterface $service */
        $service = $this->factory->create(
            TextCompletionServiceInterface::class,
            $model
        );

        $resp = $service->complete($model, $instructions, $input, 400);

        // complete() already zeroes the cost for bring-your-own-key
        // workspaces; this switch is the operator's separate choice not to
        // bill for prompt composing at all.
        $cost = $this->chargeForPrompts ? $resp->cost : new CreditCount(0);

        $this->billing->consume($ws, $cost, $model);

        return trim($resp->text, " \n\r\t\"");
    }
}
