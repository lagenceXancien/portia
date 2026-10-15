<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Intelligence;

use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Override;
use Watch\Application\Intelligence\WatchPromptCatalog;
use Watch\Domain\Intelligence\CorroboratedWatchSignal;
use Watch\Domain\Intelligence\WatchSignalArticle;
use Watch\Domain\Intelligence\WatchSignalEditorInterface;

final class AiServiceFactoryWatchSignalEditor implements
    WatchSignalEditorInterface
{
    private WatchAiCompletionGateway $completion;
    private WatchArticlePayloadParser $parser;

    public function __construct(
        AiServiceFactoryInterface $factory,
        private WatchPromptCatalog $prompts,
    ) {
        $this->completion = new WatchAiCompletionGateway($factory);
        $this->parser = new WatchArticlePayloadParser(
            new WatchJsonPayloadDecoder(),
        );
    }

    #[Override]
    public function editorialize(
        CorroboratedWatchSignal $signal,
        string $topic,
        ?string $objective,
        Model $model,
        string $language = 'fr',
    ): WatchSignalArticle {
        // An index title can support an announcement, not several paragraphs
        // about its consequences. Keep the verified claim and its citation.
        if (mb_strlen(trim($signal->sourceQuote)) < 120) {
            return new WatchSignalArticle($signal->claim, '', '', [], '',
                promptVersion: WatchPromptCatalog::EDITORIALIZE_VERSION,
                schemaVersion: WatchPromptCatalog::ARTICLE_SCHEMA_VERSION);
        }
        $result = $this->completion->generate(
            $model,
            [
                'prompt' => $this->prompts->article(
                    $signal,
                    $topic,
                    $objective,
                    $language,
                ),
                'temperature' => 0.3,
                'max_tokens' => 1400,
            ],
            'The configured AI service cannot write a watch article.',
        );
        $payload = $this->parsePayload($result->content);

        return new WatchSignalArticle(
            $payload['headline'],
            $payload['summary'],
            $payload['analysis'],
            $payload['takeaways'],
            $payload['so_what'],
            credits: $result->credits,
            promptVersion: WatchPromptCatalog::EDITORIALIZE_VERSION,
            schemaVersion: WatchPromptCatalog::ARTICLE_SCHEMA_VERSION,
        );
    }

    /**
     * @return array{
     *     headline:string,summary:string,analysis:string,
     *     takeaways:list<string>,so_what:string
     * }
     */
    public function parsePayload(string $json): array
    {
        return $this->parser->parse($json);
    }
}
