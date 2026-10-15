<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Intelligence;

use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Watch\Application\Intelligence\WatchPromptCatalog;
use Watch\Domain\Intelligence\WatchAnalysisRequest;
use Watch\Domain\Intelligence\WatchAnalysisResult;
use Watch\Domain\Intelligence\WatchClaimCandidate;
use Watch\Domain\Intelligence\WatchSignalExtractorInterface;

final class AiServiceFactoryWatchSignalExtractor implements
    WatchSignalExtractorInterface
{
    private WatchAiCompletionGateway $completion;
    private WatchSignalPayloadParser $parser;

    public function __construct(
        AiServiceFactoryInterface $factory,
        private WatchPromptCatalog $prompts,
    ) {
        $this->completion = new WatchAiCompletionGateway($factory);
        $this->parser = new WatchSignalPayloadParser(
            new WatchJsonPayloadDecoder(),
        );
    }

    public function extract(
        WatchAnalysisRequest $request,
        Model $model,
    ): WatchAnalysisResult {
        $result = $this->completion->generate(
            $model,
            [
                'prompt' => $this->prompts->extraction($request),
                'temperature' => 0,
                'max_tokens' => 3000,
            ],
            'The configured AI service cannot analyze watch documents.',
        );

        return new WatchAnalysisResult(
            $this->parse($result->content, $request->document->text),
            credits: $result->credits,
            promptVersion: WatchPromptCatalog::EXTRACT_VERSION,
            schemaVersion: WatchPromptCatalog::SCHEMA_VERSION,
        );
    }

    /** @return list<WatchClaimCandidate> */
    public function parse(string $json, string $sourceText): array
    {
        return $this->parser->parse($json, $sourceText);
    }
}
