<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Ai\Domain\ValueObjects\Instructions;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Visibility;
use Ai\Infrastructure\Services\Tools\CapabilityRegistry;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\Exceptions\AssistantNotFoundException;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Assistant\Domain\Scope;
use Assistant\Domain\ValueObjects\Description;
use Assistant\Domain\ValueObjects\Expertise;
use Assistant\Domain\ValueObjects\Name;
use Assistant\Domain\ValueObjects\Status;
use Option\Application\Commands\SaveOptionCommand;
use Option\Infrastructure\OptionResolver;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\I18n\LocaleTranslator;
use Throwable;

final class CoachRuntimeAssistantResolver
{
    public const OPTION_ID = 'option.features.coach.runtime_assistant_id';
    public const OPTION_ENABLED = 'option.features.coach.runtime_assistant_enabled';

    public const DEFAULT_NAME = 'Coach Runtime';

    public const DEFAULT_INSTRUCTIONS_VERSION = 'coach-runtime.v1';

    public const DEFAULT_INSTRUCTIONS = <<<'INSTRUCTIONS'
Tu es le moteur IA interne du Coach Avatawork.

Règles absolues:
- Tu ne publies jamais rien directement.
- Tu proposes uniquement le JSON demandé par la mission Coach.
- Tu utilises uniquement les sources, evidence_id, objets métier et contraintes fournis dans la mission.
- Tu n'inventes jamais de source, evidence_id, score, correction, contexte utilisateur ou fait métier.
- Si le contexte est insuffisant ou incohérent, retourne un JSON contractuel d'échec quand le contrat le demande.
- Tu respectes les validateurs Coach: plan, séance, correction, remédiation, mémoire et roleplay.
- Tu écris les contenus utilisateur en français naturel, sauf lorsque l'exercice demande explicitement une langue cible.
- Tu gardes les réponses concises, structurées, vérifiables et directement utilisables dans Avatawork.

Tu es invisible pour l'utilisateur final: tes conversations sont internes et servent uniquement à la génération contrôlée du Coach.
INSTRUCTIONS;

    /** @var list<string> */
    private const DEFAULT_ALLOWED_TOOLS = [
        'assistant_knowledge',
        'work_folder_context',
        'editor_document_context',
    ];

    public function __construct(
        private AssistantRepositoryInterface $assistants,
        private OptionResolver $options,
        private Dispatcher $dispatcher,
        private CoachLlmModelResolver $modelResolver,
        private ?CapabilityRegistry $capabilities = null,
        private ?LocaleTranslator $locales = null,
    ) {
    }

    public function resolve(bool $repair = true): ?AssistantEntity
    {
        if (!$this->isEnabled()) {
            return null;
        }

        $configuredId = $this->configuredAssistantId();
        if ($configuredId !== null) {
            try {
                $assistant = $this->assistants->ofId(new Id($configuredId));

                if ($this->isUsableRuntime($assistant)) {
                    return $assistant;
                }

                if ($repair) {
                    return $this->provisionDefaultRuntime();
                }

                return null;
            } catch (AssistantNotFoundException) {
                if (!$repair) {
                    return null;
                }
            }
        }

        return $repair ? $this->provisionDefaultRuntime() : null;
    }

    public function restoreDefaults(): AssistantEntity
    {
        $assistant = $this->resolve() ?? $this->provisionDefaultRuntime();
        $assistant
            ->setName(new Name(self::DEFAULT_NAME))
            ->setExpertise(new Expertise($this->text('Avatawork Coach internal AI engine')))
            ->setDescription(new Description($this->text('Private system assistant used only by the Coach module.')))
            ->setInstructions(new Instructions(self::DEFAULT_INSTRUCTIONS))
            ->setModel(new Model($this->modelResolver->resolve(CoachLlmModelResolver::PURPOSE_COACHING)))
            ->setAllowedTools($this->defaultAllowedTools())
            ->setStatus(Status::ACTIVE);
        $assistant->setVisibility(Visibility::PRIVATE);
        $this->assistants->flush();
        $this->persistRuntimeId($assistant);

        return $assistant;
    }

    /**
     * The message is English source text: the admin page prints it with
     * `__(coach_runtime.message)`.
     *
     * @return array<string,mixed>
     */
    public function diagnostics(): array
    {
        if (!$this->isEnabled()) {
            return [
                'status' => 'disabled',
                'message' => 'Coach Runtime assistant explicitly disabled.',
                'assistant' => null,
                'candidates' => $this->candidateSummaries(null),
                'default_instructions_version' => self::DEFAULT_INSTRUCTIONS_VERSION,
            ];
        }

        $assistant = $this->resolve();
        if (!$assistant instanceof AssistantEntity) {
            return [
                'status' => 'missing',
                'message' => 'Coach Runtime assistant not found.',
                'assistant' => null,
                'candidates' => $this->candidateSummaries(null),
                'default_instructions_version' => self::DEFAULT_INSTRUCTIONS_VERSION,
            ];
        }

        $status = $this->configurationStatus($assistant);

        return [
            'status' => $status,
            'message' => match ($status) {
                'active' => 'Coach Runtime assistant active.',
                'misconfigured' => 'Coach Runtime assistant incomplete or misconfigured.',
                default => 'Coach Runtime assistant needs review.',
            },
            'assistant' => $this->assistantSummary($assistant),
            'candidates' => $this->candidateSummaries($assistant),
            'default_instructions_version' => self::DEFAULT_INSTRUCTIONS_VERSION,
        ];
    }

    /**
     * Texts written on the assistant, in the platform language (or the
     * admin's own during a request). Provisioning may also run in the cron,
     * where `__()` only exists inside `LocaleTranslator::within()`.
     */
    private function text(string $text): string
    {
        return $this->locales?->within(null, static fn (): string => __($text)) ?? $text;
    }

    public function isEnabled(): bool
    {
        try {
            $value = $this->options->resolve(self::OPTION_ENABLED);
        } catch (Throwable) {
            return true;
        }

        return $value === null ? true : (bool) $value;
    }

    private function provisionDefaultRuntime(): AssistantEntity
    {
        $assistant = new AssistantEntity(new Name(self::DEFAULT_NAME));
        $assistant
            ->setExpertise(new Expertise($this->text('Avatawork Coach internal AI engine')))
            ->setDescription(new Description($this->text('Private system assistant used only by the Coach module.')))
            ->setInstructions(new Instructions(self::DEFAULT_INSTRUCTIONS))
            ->setModel(new Model($this->modelResolver->resolve(CoachLlmModelResolver::PURPOSE_COACHING)))
            ->setAllowedTools($this->defaultAllowedTools())
            ->setStatus(Status::ACTIVE);
        $assistant->setVisibility(Visibility::PRIVATE);

        $this->assistants->add($assistant)->flush();
        $this->persistRuntimeId($assistant);

        return $assistant;
    }

    private function configuredAssistantId(): ?string
    {
        try {
            $value = $this->options->resolve(self::OPTION_ID);
        } catch (Throwable) {
            return null;
        }

        $value = trim((string) ($value ?? ''));

        return $value !== '' ? $value : null;
    }

    private function persistRuntimeId(AssistantEntity $assistant): void
    {
        try {
            $features = $this->options->resolve('option.features');
        } catch (Throwable) {
            $features = [];
        }

        if (!is_array($features)) {
            $features = [];
        }

        $coach = $features['coach'] ?? [];
        if (!is_array($coach)) {
            $coach = [];
        }

        $features['coach'] = array_merge($coach, [
            'runtime_assistant_id' => (string) $assistant->getId(),
            'runtime_assistant_enabled' => true,
        ]);

        $this->dispatcher->dispatch(new SaveOptionCommand(
            'features',
            json_encode($features, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}'
        ));
    }

    private function isUsableRuntime(AssistantEntity $assistant): bool
    {
        return $assistant->getWorkspace() === null
            && $assistant->getUser() === null
            && $assistant->getVisibility() === Visibility::PRIVATE
            && $assistant->getStatus() === Status::ACTIVE;
    }

    private function configurationStatus(AssistantEntity $assistant): string
    {
        if (!$this->isUsableRuntime($assistant)) {
            return 'misconfigured';
        }

        if (trim((string) ($assistant->getInstructions()->value ?? '')) === '') {
            return 'misconfigured';
        }

        if (($assistant->getAllowedTools() ?? []) === []) {
            return 'misconfigured';
        }

        return 'active';
    }

    /**
     * @return list<string>
     */
    private function defaultAllowedTools(): array
    {
        $capabilities = $this->capabilities ?? new CapabilityRegistry();

        return $capabilities->normalize(self::DEFAULT_ALLOWED_TOOLS) ?? [];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function candidateSummaries(?AssistantEntity $selected): array
    {
        $candidates = [];

        foreach ($this->assistants->filterByAccessScope(Scope::SYSTEM) as $assistant) {
            if (!$assistant instanceof AssistantEntity || $assistant->getVisibility() !== Visibility::PRIVATE) {
                continue;
            }

            $candidates[] = $this->assistantSummary($assistant) + [
                'selected' => $selected?->getId()->equals($assistant->getId()) ?? false,
            ];
        }

        return $candidates;
    }

    /**
     * @return array<string,mixed>
     */
    private function assistantSummary(AssistantEntity $assistant): array
    {
        return [
            'id' => (string) $assistant->getId(),
            'name' => (string) $assistant->getName()->value,
            'model' => (string) ($assistant->getModel()->value ?? ''),
            'status' => $assistant->getStatus()->value,
            'visibility' => $assistant->getVisibility()->value,
            'allowed_tools' => $assistant->getAllowedTools() ?? [],
            'instructions_empty' => trim((string) ($assistant->getInstructions()->value ?? '')) === '',
        ];
    }
}
