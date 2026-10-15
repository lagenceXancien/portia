<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\CreateConversationFromPresetCommand;
use Ai\Application\Services\SelectedSourceContextBuilder;
use Ai\Application\Services\PrivateModeContext;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\PresetPart;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Dataset\Application\Services\AccessibleDataUnitResolver;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Placeholder\ParserService;
use Preset\Domain\Repositories\PresetRepositoryInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

class CreateConversationFromPresetCommandHandler
{
    /**
     * A deliverable is handed to a client as it comes out (t04, 28/09): the
     * model had filled a deck with follower counts, profile links and a
     * manager's name it made up. What only the person can know is left for
     * them to fill, visibly.
     */
    public const FACTS_RULE = "Never invent verifiable facts about real people or organisations that the brief does not give:
"
        . "audience figures, profile links, contact names, prices. Write the words « to be confirmed » in the
"
        . "language of the document instead (« À préciser » in French). The plan itself remains yours to propose
"
        . "in full: concepts, dates and calendar, budget split, targets and estimates.";

    public function __construct(
        private UserRepositoryInterface $userRepo,
        private WorkspaceRepositoryInterface $wsRepo,
        private PresetRepositoryInterface $presetRepo,
        private LibraryItemRepositoryInterface $repo,
        private BillingService $billing,
        private ParserService $parser,
        private AccessibleDataUnitResolver $sources,
        private SelectedSourceContextBuilder $sourceContext,
        private PrivateModeContext $privateMode,
    ) {}

    /**
     * @throws WorkspaceNotFoundException
     * @throws InsufficientCreditsException
     * @throws ModelNotAccessibleException
     */
    public function handle(
        CreateConversationFromPresetCommand $cmd
    ): ConversationEntity {
        $ws = $cmd->workspace instanceof WorkspaceEntity
            ? $cmd->workspace
            : $this->wsRepo->ofId($cmd->workspace);

        $user = $cmd->user instanceof UserEntity
            ? $cmd->user
            : $this->userRepo->ofId($cmd->user);

        $preset = $cmd->preset instanceof PresetEntity
            ? $cmd->preset
            : $this->presetRepo->ofId($cmd->preset);

        if (!$ws->isModelGranted($cmd->model)) {
            throw new ModelNotAccessibleException($cmd->model);
        }

        $this->billing->assertCanConsume($ws, $cmd->model);

        $conversation = new ConversationEntity($ws, $user);
        $conversation->setPreset($preset);

        // The title is left unset on purpose, so the existing titler names the
        // conversation on the first turn. It sees the answers rather than the
        // preset prompt, because PartCollection::toPlainText() gives it the
        // summary — which is what makes the titles distinguishable between two
        // runs of the same preset.

        $rows = $this->rows($preset, $cmd->answers);
        $values = array_column($rows, 'value', 'name');

        $prompt = $this->parser->fillTemplate(
            $preset->getTemplate()->value,
            $values
        ) . "

" . self::FACTS_RULE;

        // The chosen source's most relevant excerpts go into the hidden
        // prompt, so the reply is grounded in them. A source the user can no
        // longer read is dropped rather than refused: it is optional.
        $source = $this->sources->resolve($cmd->sourceId, $ws, $user);

        if ($source) {
            $context = $this->sourceContext->build($prompt, $values, $source);
            $prompt = $context['prompt'];

            // The embedding is spent now; the reply is billed later.
            $this->billing->consume($ws, $context['cost']);
        }

        MessageEntity::userMessage(
            $conversation,
            new PartCollection([
                new PresetPart(
                    $prompt,
                    $rows,
                    [
                        'id' => (string) $preset->getId(),
                        'title' => $preset->getTitle()->value,
                        'image' => $preset->getImage()->value,
                        'color' => $preset->getColor()->value,
                    ]
                )
            ]),
            $user,
            $cmd->model,

            // Nothing has been generated yet; the reply is billed when the chat
            // page asks for it.
            new CreditCount(0)
        );

        $this->privateMode->apply($conversation);
        $this->repo->add($conversation);

        return $conversation;
    }

    /**
     * Order the answers the way the template asks them, and drop anything the
     * template does not define — the client controls this payload, and a stray
     * key would otherwise show up in the card as a question nobody was asked.
     *
     * @param array<int, array<string, mixed>> $answers
     * @return array<int, array{name: string, label: string, value: string}>
     */
    private function rows(PresetEntity $preset, array $answers): array
    {
        $byName = [];
        foreach ($answers as $answer) {
            $byName[(string) ($answer['name'] ?? '')] = $answer;
        }

        $rows = [];
        foreach ($this->parser->parse($preset->getTemplate()->value) as $ph) {
            // Read through jsonSerialize(): PlaceholderInterface promises only
            // that, and a builtin has no `label` at all.
            $definition = $ph->jsonSerialize();
            $name = (string) ($definition['name'] ?? '');

            $answer = $byName[$name] ?? null;
            $value = trim((string) ($answer['value'] ?? ''));

            if ($value === '') {
                continue;
            }

            $rows[] = [
                'name' => $name,
                'label' => trim((string) ($answer['label'] ?? ''))
                    ?: (string) ($definition['label'] ?? $name),
                'value' => $value,
            ];
        }

        return $rows;
    }
}
