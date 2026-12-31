<?php

declare(strict_types=1);

namespace Ai\Infrastructure;

use Ai\Application\Services\Context\CompactionSnapshotProviderInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Repositories\ArtifactRepositoryInterface;
use Ai\Domain\Repositories\ConversationCompactionRepositoryInterface;
use Ai\Domain\Repositories\ConversationSummaryRepositoryInterface;
use Ai\Domain\Repositories\LibraryItemFavoriteRepositoryInterface;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Repositories\WebIngestionJobRepositoryInterface;
use Ai\Domain\Repositories\WebMonitorRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Infrastructure\Embedding\FileVectorStore;
use Ai\Infrastructure\Repositories\DoctrineOrm\ArtifactRepository;
use Ai\Infrastructure\Repositories\DoctrineOrm\ConversationCompactionRepository;
use Ai\Infrastructure\Repositories\DoctrineOrm\ConversationSummaryRepository;
use Ai\Infrastructure\Repositories\DoctrineOrm\LibraryItemFavoriteRepository;
use Ai\Infrastructure\Repositories\DoctrineOrm\LibraryItemRepository;
use Ai\Infrastructure\Repositories\DoctrineOrm\WebIngestionJobRepository;
use Ai\Infrastructure\Repositories\DoctrineOrm\WebMonitorRepository;
use Ai\Infrastructure\Services\AiServiceFactory;
use Ai\Infrastructure\Services\DeterministicReleaseMessageService;
use Ai\Infrastructure\Services\DeterministicReleaseTranscriptionService;
use Ai\Infrastructure\Services\OpenAi;
use Ai\Infrastructure\Services\Cohere;
use Ai\Infrastructure\Services\xAi;
use Ai\Infrastructure\Services\FalAi;
use Ai\Infrastructure\Services\ElevenLabs;
use Ai\Infrastructure\Services\Speechify;
use Ai\Infrastructure\Services\Ollama;
use Ai\Infrastructure\Services\Custom;
use Ai\Infrastructure\Services\StabilityAi;
use Ai\Infrastructure\Services\Clipdrop;
use Ai\Infrastructure\Services\Google;
use Ai\Infrastructure\Services\Anthropic;
use Ai\Infrastructure\Services\Azure;
use Ai\Infrastructure\Services\Luma;
use Ai\Infrastructure\Services\Aimlapi;
use Ai\Infrastructure\Services\Tools\AskQuestions;
use Ai\Infrastructure\Services\Tools\CanvasCreate;
use Ai\Infrastructure\Services\Tools\CanvasRead;
use Ai\Infrastructure\Services\Tools\CanvasUpdate;
use Ai\Infrastructure\Services\Tools\ChatHistory;
use Ai\Infrastructure\Services\Tools\EditorDocumentContext;
use Ai\Infrastructure\Services\Tools\EditorDocumentEdit;
use Ai\Infrastructure\Services\Tools\MeetingTranscript;
use Ai\Infrastructure\Services\Tools\SideDiscussionContext;
use Ai\Infrastructure\Services\Tools\KnowledgeBase;
use Ai\Infrastructure\Services\Tools\PickVoice;
use Ai\Infrastructure\Services\Tools\ProposeConversation;
use Ai\Infrastructure\Services\Tools\EmbeddingSearch;
use Ai\Infrastructure\Services\Tools\ForgetMemory;
use Ai\Infrastructure\Services\Tools\GenerateDocument;
use Ai\Infrastructure\Services\Tools\GenerateImage;
use Ai\Infrastructure\Services\Tools\GeneratePdf;
use Ai\Infrastructure\Services\Tools\GenerateSpeech;
use Ai\Infrastructure\Services\Tools\GenerateVideo;
use Ai\Infrastructure\Services\Tools\Transcribe;
use Ai\Infrastructure\Services\Tools\GoogleSearch;
use Ai\Infrastructure\Services\Tools\GetMemory;
use Ai\Infrastructure\Services\Tools\KeyFacts;
use Ai\Infrastructure\Services\Tools\SaveMemory;
use Ai\Infrastructure\Services\Tools\SiteCrawl;
use Ai\Infrastructure\Services\Tools\SiteMap;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Ai\Infrastructure\Services\Tools\WebMonitor;
use Ai\Infrastructure\Services\Tools\WebExtract;
use Ai\Infrastructure\Services\Tools\WebRead;
use Ai\Infrastructure\Services\Tools\WebScrap;
use Ai\Infrastructure\Services\Tools\WebSearch;
use Ai\Infrastructure\Services\Tools\WorkFolderContext;
use Ai\Infrastructure\Services\Tools\Youtube;
use Ai\Infrastructure\Services\WebResearch\FirecrawlWebResearchProvider;
use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Application;
use Psr\Container\ContainerInterface;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use Shared\Infrastructure\Config\Config;
use Shared\Infrastructure\Navigation\Item;
use Shared\Infrastructure\Navigation\Registry;
use Shared\Infrastructure\Services\ModelRegistry;

class AiModuleBootstrapper implements BootstrapperInterface
{
    /**
     * @param Application $app 
     * @return void 
     */
    public function __construct(
        private Application $app,
        private AiServiceFactory $factory,
        private ContainerInterface $container,
        private ServiceCollectionInterface $serviceCollection,
        private Registry $nav,
        private Config $config,
        private ModelRegistry $modelRegistry
    ) {}

    /** @inheritDoc */
    public function bootstrap(): void
    {
        $this->setupAiServiceFactory();
        $this->setupToolCollection();
        $this->setupNavigation();

        $this->config->set('model.registry', $this->modelRegistry->toArray());
    }

    /** @return void  */
    private function setupAiServiceFactory(): void
    {
        $this->app->set(
            LibraryItemRepositoryInterface::class,
            LibraryItemRepository::class
        );

        $this->app->set(
            LibraryItemFavoriteRepositoryInterface::class,
            LibraryItemFavoriteRepository::class
        );

        $this->app->set(
            WebMonitorRepositoryInterface::class,
            WebMonitorRepository::class
        );

        $this->app->set(
            WebIngestionJobRepositoryInterface::class,
            WebIngestionJobRepository::class
        );

        $this->app->set(
            ArtifactRepositoryInterface::class,
            ArtifactRepository::class
        );

        $this->app->set(
            ConversationCompactionRepositoryInterface::class,
            ConversationCompactionRepository::class
        );

        $this->app->set(
            CompactionSnapshotProviderInterface::class,
            ConversationCompactionRepository::class
        );

        $this->app->set(
            ConversationSummaryRepositoryInterface::class,
            ConversationSummaryRepository::class
        );

        $this->app->set(
            AiServiceFactoryInterface::class,
            $this->factory
        );

        $this->app->set(
            WebResearchProviderInterface::class,
            FirecrawlWebResearchProvider::class
        );

        $this->setupVectorStoreCollection();

        if (
            strtolower((string) env('ENVIRONMENT', 'prod')) === 'test'
            && (string) env('AVATAWORK_E2E_DETERMINISTIC_AI', '0') === '1'
        ) {
            $this->factory->register(
                DeterministicReleaseMessageService::class
            );
            $this->factory->register(
                DeterministicReleaseTranscriptionService::class
            );
        }

        $this->factory
            ->register(OpenAi\CompletionService::class)
            ->register(OpenAi\ImageService::class)
            ->register(OpenAi\VideoService::class)
            ->register(OpenAi\TranscriptionService::class)
            ->register(OpenAi\SpeechService::class)
            ->register(OpenAi\MessageService::class)
            ->register(OpenAi\ClassificationService::class)
            ->register(OpenAi\EmbeddingService::class)
            ->register(ElevenLabs\SpeechService::class)
            ->register(ElevenLabs\VoiceIsolatorService::class)
            ->register(ElevenLabs\TranscriptionService::class)
            ->register(Speechify\SpeechService::class)
            ->register(Speechify\VoiceCloningService::class)
            ->register(Google\SpeechService::class)
            ->register(StabilityAi\ImageGeneratorService::class)
            ->register(Clipdrop\ImageGeneratorService::class)
            ->register(Anthropic\CompletionService::class)
            ->register(Anthropic\MessageService::class)
            ->register(Azure\SpeechService::class)
            ->register(Cohere\MessageService::class)
            ->register(Cohere\CompletionService::class)
            ->register(FalAi\ImageGeneratorService::class)
            ->register(FalAi\VideoService::class)
            ->register(FalAi\CompositionService::class)
            ->register(Aimlapi\CompositionService::class)
            ->register(xAi\MessageService::class)
            ->register(xAi\CompletionService::class)
            ->register(xAi\ImageService::class)
            ->register(xAi\VideoService::class)
            ->register(Ollama\MessageService::class)
            ->register(Ollama\CompletionService::class)
            ->register(Ollama\EmbeddingService::class)
            ->register(Custom\MessageService::class)
            ->register(Custom\CompletionService::class)
            ->register(Custom\RerankService::class)
            ->register(Luma\VideoService::class)
            ->register(Luma\ImageService::class);
    }

    private function setupVectorStoreCollection(): void
    {
        $this->serviceCollection->add(
            FileVectorStore::LOOKUP_KEY,
            FileVectorStore::class,
            VectorStoreInterface::class
        );
    }

    private function setupToolCollection(): void
    {
        $collection = new ToolCollection(
            $this->container,
            $this->modelRegistry,
            $this->serviceCollection,
        );

        $collection->add(
            WebSearch::LOOKUP_KEY,
            WebSearch::class
        );

        $collection->add(
            GoogleSearch::LOOKUP_KEY,
            GoogleSearch::class
        );

        $collection->add(
            WebRead::LOOKUP_KEY,
            WebRead::class
        );

        $collection->add(
            WebExtract::LOOKUP_KEY,
            WebExtract::class
        );

        $collection->add(
            WebScrap::LOOKUP_KEY,
            WebScrap::class
        );

        $collection->add(
            SiteMap::LOOKUP_KEY,
            SiteMap::class
        );

        $collection->add(
            SiteCrawl::LOOKUP_KEY,
            SiteCrawl::class
        );

        $collection->add(
            WebMonitor::LOOKUP_KEY,
            WebMonitor::class
        );

        $collection->add(
            GenerateImage::LOOKUP_KEY,
            GenerateImage::class
        );

        $collection->add(
            GenerateDocument::LOOKUP_KEY,
            GenerateDocument::class
        );

        $collection->add(
            GeneratePdf::LOOKUP_KEY,
            GeneratePdf::class
        );

        $collection->add(
            GenerateVideo::LOOKUP_KEY,
            GenerateVideo::class
        );

        $collection->add(
            GenerateSpeech::LOOKUP_KEY,
            GenerateSpeech::class
        );

        $collection->add(
            \Ai\Infrastructure\Services\Tools\GenerateMusic::LOOKUP_KEY,
            \Ai\Infrastructure\Services\Tools\GenerateMusic::class
        );

        $collection->add(
            Transcribe::LOOKUP_KEY,
            Transcribe::class
        );

        $collection->add(
            EmbeddingSearch::LOOKUP_KEY,
            EmbeddingSearch::class
        );

        $collection->add(
            KnowledgeBase::LOOKUP_KEY,
            KnowledgeBase::class
        );

        $collection->add(
            Youtube::LOOKUP_KEY,
            Youtube::class
        );

        $collection->add(
            KeyFacts::LOOKUP_KEY,
            KeyFacts::class
        );

        $collection->add(
            GetMemory::LOOKUP_KEY,
            GetMemory::class
        );

        $collection->add(
            SaveMemory::LOOKUP_KEY,
            SaveMemory::class
        );

        $collection->add(
            ForgetMemory::LOOKUP_KEY,
            ForgetMemory::class
        );

        $collection->add(
            ChatHistory::LOOKUP_KEY,
            ChatHistory::class
        );

        $collection->add(
            WorkFolderContext::LOOKUP_KEY,
            WorkFolderContext::class
        );

        $collection->add(
            EditorDocumentContext::LOOKUP_KEY,
            EditorDocumentContext::class
        );

        $collection->add(
            EditorDocumentEdit::LOOKUP_KEY,
            EditorDocumentEdit::class
        );

        $collection->add(
            MeetingTranscript::LOOKUP_KEY,
            MeetingTranscript::class
        );

        $collection->add(
            SideDiscussionContext::LOOKUP_KEY,
            SideDiscussionContext::class
        );

        $collection->add(
            CanvasCreate::LOOKUP_KEY,
            CanvasCreate::class
        );

        $collection->add(
            CanvasUpdate::LOOKUP_KEY,
            CanvasUpdate::class
        );

        $collection->add(
            CanvasRead::LOOKUP_KEY,
            CanvasRead::class
        );

        $collection->add(
            AskQuestions::LOOKUP_KEY,
            AskQuestions::class
        );

        $collection->add(
            PickVoice::LOOKUP_KEY,
            PickVoice::class
        );

        $collection->add(
            ProposeConversation::LOOKUP_KEY,
            ProposeConversation::class
        );

        $this->app->set(ToolCollection::class, $collection);
    }

    private function setupNavigation(): void
    {
        $nav = $this->nav;
        $con = $this->container;
        $app = $this->app;

        if (
            $con->has('option.features.chat.is_enabled')
            && $con->get('option.features.chat.is_enabled')
        ) {
            $link = '/app/assistants';
            if ($app->make('option.features.chat.custom_assistants.is_enabled')) {
                $link = '/app/chat';
            }

            $item = new Item(
                $link,
                p__('nav', 'Chat'),
                // The same icon everywhere (Yves, 23/11): a line icon, no blue gradient tile.
                'message-dots'
            );
            $item->description = p__('nav', 'Ask your business questions, analyze your information and get actionable answers.');
            $item->tags = [
                p__('nav', 'AI assistant'),
            ];

            $nav->item('app.apps', $item);
        }

        // Apps are line icons on a neutral tile, the same everywhere (Yves, 23/11: no gradients, out of the DNA).
        // Chat as well as the Writer: a preset is answered in a wizard that
        // starts a chat, so with Chat off the entry would lead to a page that
        // turns the user away.
        if (
            $con->has('option.features.writer.is_enabled')
            && $con->get('option.features.writer.is_enabled')
            && $con->has('option.features.chat.is_enabled')
            && $con->get('option.features.chat.is_enabled')
        ) {
            $item = new Item(
                '/app/presets',
                p__('nav', 'PromptKit'),
                'template'
            );
            $item->description = p__('nav', 'Create reusable prompt templates to produce well-scoped content.');
            $item->tags = [
                p__('nav', 'Prompt templates'),
            ];

            $nav->item('app.apps', $item);
        }

        if (
            $con->has('option.features.imagine.is_enabled')
            && $con->get('option.features.imagine.is_enabled')
        ) {
            $item = new Item(
                '/app/imagine',
                p__('nav', 'Image'),
                'photo-spark'
            );
            $item->description = p__('nav', 'Create, edit, enhance and vectorize your visuals with AI.');
            $item->tags = [
                p__('nav', 'Visual creation'),
            ];

            $nav->item('app.apps', $item);
        }

        if (
            $con->has('option.features.video.is_enabled')
            && $con->get('option.features.video.is_enabled')
        ) {
            $item = new Item(
                '/app/video',
                p__('nav', 'Video'),
                'movie'
            );
            $item->description = p__('nav', 'Create, edit, enhance and sync your videos with AI.');
            $item->tags = [
                p__('nav', 'Video creation'),
            ];

            $nav->item('app.apps', $item);
        }

        $visualStudioEnabled = !$con->has('option.features.visual_studio.is_enabled')
            || $con->get('option.features.visual_studio.is_enabled');

        if ($visualStudioEnabled) {
            $item = new Item(
                '/app/visual-studio',
                p__('nav', 'Canva'),
                'palette'
            );
            $item->description = p__('nav', 'Build image, video and audio workflows with visual blocks.');
            $item->tags = [
                p__('nav', 'Visual workflow'),
                p__('nav', 'Image, video and audio'),
            ];

            $nav->item('app.apps', $item);
        }

        if (
            $con->has('option.features.transcriber.is_enabled')
            && $con->get('option.features.transcriber.is_enabled')
        ) {
            $item = new Item(
                '/app/transcriber',
                p__('nav', 'Meetings'),
                'microphone'
            );
            $item->description = p__('nav', 'Record, transcribe and turn your meetings into notes, action items and summaries.');
            $item->tags = [
                p__('nav', 'Audio to text'),
            ];

            $nav->item('app.apps', $item);
        }

        if (
            $con->has('option.features.voiceover.is_enabled')
            && $con->get('option.features.voiceover.is_enabled')
        ) {
            $item = new Item(
                '/app/voiceover',
                p__('nav', 'Voiceover'),
                'wave-sine'
            );
            $item->description = p__('nav', 'Convert your texts into lifelike speech');
            $item->tags = [
                p__('nav', 'Text to speech'),
            ];

            $nav->item('app.apps', $item);
        }

        if (
            $con->has('option.features.voice_isolator.is_enabled')
            && $con->get('option.features.voice_isolator.is_enabled')
        ) {
            $item = new Item(
                '/app/voice-isolator',
                p__('nav', 'Voice isolator'),
                'ear'
            );
            $item->description = p__('nav', 'Clean up a voice and separate it from background noise.');
            $item->tags = [
                p__('nav', 'Audio cleanup'),
            ];

            $nav->item('app.apps', $item);
        }

        if (
            $con->has('option.features.classifier.is_enabled')
            && $con->get('option.features.classifier.is_enabled')
        ) {
            $item = new Item(
                '/app/classifier',
                p__('nav', 'Classifier'),
                'tags'
            );
            $item->description = p__('nav', 'Classify content as potentially harmful across several categories');
            $item->tags = [
                p__('nav', 'Moderation'),
            ];

            $nav->item('app.apps', $item);
        }

        if (
            $con->has('option.features.composer.is_enabled')
            && $con->get('option.features.composer.is_enabled')
        ) {
            $item = new Item(
                '/app/composer',
                p__('nav', 'Music'),
                'music'
            );
            $item->description = p__('nav', 'Create music, ambiences and sound effects for your projects.');
            $item->tags = [
                p__('nav', 'Audio creation'),
            ];

            $nav->item('app.apps', $item);
        }
    }
}
