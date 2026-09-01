<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Custom;

use Ai\Domain\Title\GenerateTitleResponse;
use Ai\Domain\Title\TitleServiceInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Utils\TextProcessor;
use Ai\Infrastructure\Services\CostCalculator;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Override;
use Shared\Infrastructure\Services\ModelRegistry;

class TitleGeneratorService extends AbstractBaseService implements
    TitleServiceInterface
{
    public function __construct(
        private Client $client,
        private CostCalculator $calc,
        private Helper $helper,
        private ModelRegistry $registry,

        #[Inject('option.billing.charge_for_titles')]
        private bool $chargeForTitles = true,
    ) {
        parent::__construct(
            $registry,
            filters: [
                'custom' => true,
                'model.custom' => true,
                'model.type' => 'llm',
            ]
        );
    }

    #[Override]
    public function generateTitle(Content $content, Model $model): GenerateTitleResponse
    {
        $words = TextProcessor::sanitize($content);

        if (empty($words)) {
            $title = new Title();
            return new GenerateTitleResponse($title, new CreditCount(0));
        }

        $body = [
            'messages' => [
                [
                    'role' => 'system',
                    'content' => TextProcessor::getSystemMessage(),
                ],
                [
                    'role' => 'user',
                    'content' => TextProcessor::getUserMessage($words),
                ]
            ]
        ];

        $body = $this->helper->prepareChatCompletionsBody(
            $model,
            $body,
            $this->getModelConfig($model)
        );

        $resp = $this->client->sendRequest($model, 'POST', '/chat/completions', $body);

        $contents = $resp->getBody()->getContents();
        $data = json_decode($contents);

        if (!$this->chargeForTitles) {
            // Cost is not calculated when disabled
            $cost = new CreditCount(0);
        } else {
            $usage = $this->helper->findUsageObject($data);

            $inputCost = $this->calc->calculate(
                $usage->prompt_tokens ?? 0,
                $model,
                CostCalculator::INPUT
            );

            $outputCost = $this->calc->calculate(
                $usage->completion_tokens ?? 0,
                $model,
                CostCalculator::OUTPUT
            );

            $cost = new CreditCount($inputCost->value + $outputCost->value);
        }

        $title = $data->choices[0]->message->content ?? '';
        $title = explode("\n", trim($title))[0];
        $title = trim($title, ' "');

        return new GenerateTitleResponse(
            new Title($title ?: null),
            $cost
        );
    }
}
