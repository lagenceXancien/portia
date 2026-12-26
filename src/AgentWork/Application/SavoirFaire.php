<?php

declare(strict_types=1);

namespace AgentWork\Application;

use Access\Application\Services\AccessGrantManager;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\{AccessCapability, AccessRole};
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\{Content, ItemType, Model, Title};
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Savoir-faire made by the people of a workspace (lot 7 of « la porte Portia », 15/11, Yves: « les utilisateurs
 * doivent aussi créer des savoir-faire comme pour les agents »). Like Claude Code's skills: a procedure written
 * once, its name and « when to use it » shown to every Agent, read only when it serves, through the door.
 * Kept as a Portia document marked `savoir_faire`, with a document's rights: its author's alone, or shared with
 * the workspace (a viewer grant, as the Share button gives). Any member makes them (decided 15/11).
 */
final class SavoirFaire
{
    public const META = 'savoir_faire';

    public function __construct(
        private EntityManagerInterface $em,
        private LibraryItemRepositoryInterface $items,
        private AccessDecisionService $access,
        private AccessGrantManager $grants,
    ) {}

    /** How the chat writes the sheet, read before writing it. */
    public static function guide(): string
    {
        return <<<GUIDE
How to write a savoir-faire (a procedure any Agent of this workspace can follow), then call savoir_faire_sheet again
with the whole sheet each time it changes:
- name: 2 to 6 words, what it does (e.g. « Relancer un devis non signé »).
- when: one sentence an Agent reads to know when to use it (« Quand un devis envoyé depuis plus de 7 jours n'est pas signé »).
- steps: the whole procedure as numbered steps in plain words, in the person's language: what to check, what to do,
  what to write and where, what never to do. A joined document becomes these steps. 100 to 800 words.
- shared: true when it serves the whole workspace, false when it serves only the person's own work.
When it is for one Agent only, say so: the person picks that Agent beside the sheet.
Ask what you cannot guess (shared or not, a missing step) with ask_questions, at most one round. Never say it is
made: the person makes it from the card.
GUIDE;
    }

    /**
     * A sheet kept to what is saved; without an Agent, it serves all of them.
     *
     * @return array{name:string,when:string,steps:string,shared:bool,agent:string}
     */
    public static function sheet(array $data): array
    {
        return [
            'name' => mb_substr(trim((string) ($data['name'] ?? '')), 0, 120),
            'when' => mb_substr(trim((string) ($data['when'] ?? '')), 0, 300),
            'steps' => mb_substr(trim((string) ($data['steps'] ?? '')), 0, 20000),
            'shared' => ($data['shared'] ?? false) === true,
            'agent' => mb_substr(trim((string) ($data['agent'] ?? '')), 0, 36),
        ];
    }

    /** The document an Agent reads: its name, when to use it, its steps. */
    public static function content(array $sheet): string
    {
        return '# ' . $sheet['name'] . "\n\n**Quand s'en servir** : " . $sheet['when'] . "\n\n" . $sheet['steps'] . "\n";
    }

    public function create(UserEntity $user, WorkspaceEntity $workspace, array $data): DocumentEntity
    {
        $sheet = self::sheet($data);
        if ($sheet['name'] === '' || $sheet['steps'] === '') {
            throw new \InvalidArgumentException('savoir_faire_incomplete');
        }
        $document = new DocumentEntity($workspace, $user, new Model(null), new Title($sheet['name']));
        $document->setContent(new Content(self::content($sheet)));
        $document->addMeta(self::META, array_filter(['when' => $sheet['when'], 'agent' => $sheet['agent']]));
        $this->em->persist($document);
        $this->em->flush();
        if ($sheet['shared']) {
            $this->grants->setWorkspaceGrant($user, $document, AccessRole::VIEWER);
            $this->em->flush();
            $this->access->invalidateCache();
        }

        return $document;
    }

    /**
     * The savoir-faire this person may read in this workspace, theirs and the shared ones.
     *
     * @return list<array{id:string,name:string,when:string,mine:bool,agent:string,updated_at:?int}> those kept
     *     for one Agent are left out for another
     */
    public function readableBy(UserEntity $user, WorkspaceEntity $workspace, ?string $agent = null): array
    {
        $found = [];
        // ponytail: the 100 latest; a search when a workspace holds more.
        foreach ($this->items->filterByWorkspace($workspace)->filterByType(ItemType::DOCUMENT)->withMetaKey(self::META)
            ->setMaxResults(new MaxResults(100)) as $item) {
            if (!$item instanceof DocumentEntity || !$this->access->isGranted(AccessCapability::READ, $user, $item)) {
                continue;
            }
            $meta = $item->getMeta(self::META);
            $for = is_array($meta) ? (string) ($meta['agent'] ?? '') : '';
            if ($agent !== null && $for !== '' && $for !== $agent) {
                continue;
            }
            $found[] = [
                'id' => (string) $item->getId(),
                'name' => (string) $item->getTitle()->value,
                'when' => is_array($meta) ? (string) ($meta['when'] ?? '') : '',
                'agent' => $for,
                'mine' => $item->getUser()->getId()->equals($user->getId()),
                'updated_at' => ($item->getUpdatedAt() ?? $item->getCreatedAt())?->getTimestamp(),
            ];
        }

        return $found;
    }

    /** What an Agent is told in its instructions: the list, and how to read one. */
    public static function instructions(array $list): string
    {
        if ($list === []) {
            return '';
        }
        $lines = array_map(static fn (array $one): string => '- « ' . $one['name'] . ' »' . ($one['when'] !== '' ? ' — ' . $one['when'] : '')
            . ' (GET /api/library/documents/' . $one['id'] . ')', $list);

        return "\nSavoir-faire de l'espace : quand l'un d'eux correspond au travail, lis-le avec " . MissionTools::READ
            . " avant de commencer et suis ses étapes ; ne les lis pas tous.\n" . implode("\n", $lines);
    }
}
