<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Memory\MemoryText;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\MemoryKind;
use Ai\Domain\ValueObjects\Visibility;
use DateTimeImmutable;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Ecriture d'un souvenir : deduplication, remplacement, indexation.
 *
 * Le partage du travail est delibere. La deduplication mecanique traite les
 * REFORMULATIONS — « je travaille dans le conseil » dit deux fois. Les
 * CONTRADICTIONS — « j'habite a Lyon » puis « j'habite a Paris » — sont
 * declarees par le modele via `replaces`, parce qu'aucune mesure de similarite
 * ne les distingue de variations compatibles comme « j'aime le cafe » /
 * « j'aime le the » : les deux paires tournent autour de 0,90, et un seuil qui
 * fusionne les premieres detruit les secondes.
 */
class MemoryWriteService
{
    private MemoryText $text;

    /**
     * Au-dessus, deux textes disent la meme chose et le nouveau remplace
     * l'ancien sur place. Constante volontairement non configurable : c'est un
     * jugement a valider sur des donnees reelles — la bande basse ci-dessous
     * est justement la pour les observer — pas un bouton a offrir a
     * l'exploitant.
     */
    public const MERGE_THRESHOLD = 0.85;

    /** En dessous, deux textes n'ont rien a voir et ne meritent pas d'etre signales. */
    public const NEIGHBOUR_THRESHOLD = 0.70;

    /** Un fait tient en une phrase ; en dessous ce n'est pas un fait. */
    private const MIN_CONTENT_LENGTH = 3;

    public function __construct(
        private LibraryItemRepositoryInterface $repo,
        private MemoryWriteIndexingService $indexing,
        private ?MemoryQuotaService $quota = null,
        ?MemoryText $text = null,
    ) {
        $this->text = $text ?? new MemoryText();
    }

    /**
     * @param list<string> $replaces Identifiants des souvenirs que ce fait remplace.
     */
    public function save(
        UserEntity $user,
        WorkspaceEntity $workspace,
        string $content,
        array $replaces = [],
        ?MemoryKind $kind = null,
        ?DateTimeImmutable $validUntil = null,
    ): MemorySaveResult {
        $content = trim($content);

        if (mb_strlen($content) < self::MIN_CONTENT_LENGTH) {
            return new MemorySaveResult(MemorySaveResult::REJECTED, reason: 'empty');
        }

        // 1. Supersession explicite : le modele nous dit ce que ce fait remplace.
        $replaced = $this->applyReplacements($user, $workspace, $replaces);

        // 2. Doublon exact : une egalite d'empreinte sur colonne indexee, aucune
        //    comparaison et aucun balayage.
        $existing = $this->ofHash(
            $user,
            $workspace,
            $this->text->fingerprint($content),
        );
        if ($existing instanceof MemoryEntity) {
            $changed = $replaced !== [];
            if ($kind !== null && $existing->getKind() !== $kind) {
                $existing->setKind($kind);
                $changed = true;
            }
            if ($validUntil !== null) {
                $existing->setValidUntil($validUntil);
                $changed = true;
            }
            if ($changed) {
                $this->repo->flush();
            }

            return new MemorySaveResult(
                MemorySaveResult::DUPLICATE,
                $existing,
                $replaced,
            );
        }

        // 3. Reformulation : meme fait, autre ecriture. Mise a jour sur place,
        //    ce qui conserve l'identifiant et reprogramme l'indexation.
        //    Un seul balayage du jeu de souvenirs, ici.
        [$closest, $neighbours] = $this->neighbours($user, $workspace, $content);

        if ($closest !== null && $closest['similarity'] >= self::MERGE_THRESHOLD) {
            $memory = $closest['memory'];
            $memory->setContent(new Content($content));
            if ($kind !== null) {
                $memory->setKind($kind);
            }
            if ($validUntil !== null) {
                $memory->setValidUntil($validUntil);
            }

            $cost = $this->indexing->index($memory);
            $this->repo->flush();

            return new MemorySaveResult(
                MemorySaveResult::UPDATED,
                $memory,
                $replaced,
                $neighbours,
                $cost,
            );
        }

        // 4. Quota. Seule la CREATION est plafonnee : une mise a jour sur place
        //    ou un remplacement n'augmentent pas le nombre de souvenirs, et les
        //    refuser au plafond empecherait l'utilisateur de se corriger.
        $usage = $this->quota?->usageFor($user, $workspace);
        if ($usage !== null && $usage->isFull()) {
            if ($replaced !== []) {
                $this->repo->flush();
            }

            return new MemorySaveResult(
                MemorySaveResult::QUOTA_REACHED,
                null,
                $replaced,
                $neighbours,
                reason: 'quota',
                usage: $usage,
            );
        }

        // 5. Fait nouveau.
        $memory = new MemoryEntity(
            $workspace,
            $user,
            new Content($content),
            kind: $kind,
            validUntil: $validUntil,
        );

        $this->repo->add($memory);

        // Un embedding rate ne doit pas perdre le souvenir : il reste
        // needsIndexing() et sera repris au rappel suivant.
        $cost = $this->indexing->index($memory);
        $this->repo->flush();

        return new MemorySaveResult(
            MemorySaveResult::CREATED,
            $memory,
            $replaced,
            $neighbours,
            $cost,
        );
    }

    /**
     * Supprime definitivement un souvenir et son vecteur, apres verification
     * d'appartenance.
     */
    public function forget(
        UserEntity $user,
        WorkspaceEntity $workspace,
        Id $memoryId,
    ): bool {
        $memory = $this->ownedMemory(
            $user,
            $workspace,
            $memoryId,
        );

        if (!$memory instanceof MemoryEntity) {
            return false;
        }

        $this->indexing->drop($memory);
        $this->repo->remove($memory);
        $this->repo->flush();

        return true;
    }

    /**
     * @param list<string> $replaces
     * @return list<string> Identifiants effectivement supprimes.
     */
    private function applyReplacements(
        UserEntity $user,
        WorkspaceEntity $workspace,
        array $replaces,
    ): array {
        $replaced = [];

        foreach ($replaces as $reference) {
            $reference = trim((string) $reference);
            if ($reference === '') {
                continue;
            }

            try {
                $memoryId = new Id($reference);
            } catch (Throwable) {
                continue;
            }

            $memory = $this->ownedMemory(
                $user,
                $workspace,
                $memoryId,
            );
            if (!$memory instanceof MemoryEntity) {
                continue;
            }

            $this->indexing->drop($memory);
            $this->repo->remove($memory);
            $replaced[] = $reference;
        }

        return $replaced;
    }

    /**
     * Charge un souvenir par identifiant en refusant celui d'un autre
     * utilisateur ou d'un autre espace. Un modele ne doit jamais pouvoir
     * supprimer le souvenir d'un collegue, meme s'il en devine l'identifiant.
     */
    private function ownedMemory(
        UserEntity $user,
        WorkspaceEntity $workspace,
        Id $memoryId,
    ): ?MemoryEntity {
        try {
            $item = $this->repo->ofId($memoryId);
        } catch (Throwable) {
            return null;
        }

        if (!$item instanceof MemoryEntity) {
            return null;
        }

        $sameUser = (string) $item->getUser()->getId()->getValue()
            === (string) $user->getId()->getValue();
        $sameWorkspace = (string) $item->getWorkspace()->getId()->getValue()
            === (string) $workspace->getId()->getValue();

        return $sameUser && $sameWorkspace ? $item : null;
    }

    private function ofHash(
        UserEntity $user,
        WorkspaceEntity $workspace,
        string $hash,
    ): ?MemoryEntity {
        $matches = $this->repo
            ->filterByMemoryHash($hash)
            ->excludeMetaKey('memory_agent')
            ->filterByWorkspace($workspace)
            ->filterByUser($user, Visibility::PRIVATE);

        foreach ($matches as $memory) {
            if ($memory instanceof MemoryEntity) {
                return $memory;
            }
        }

        return null;
    }

    /**
     * @return array{
     *     0: ?array{memory: MemoryEntity, similarity: float},
     *     1: list<array{id: string, content: string, similarity: float}>
     * }
     */
    private function neighbours(
        UserEntity $user,
        WorkspaceEntity $workspace,
        string $content,
    ): array {
        $closest = null;
        $neighbours = [];

        foreach ($this->indexing->candidates($user, $workspace) as $memory) {
            if (!$memory instanceof MemoryEntity) {
                continue;
            }

            $similarity = $this->text->compare(
                $content,
                (string) $memory->getContent()->value
            );

            if ($closest === null || $similarity > $closest['similarity']) {
                $closest = ['memory' => $memory, 'similarity' => $similarity];
            }

            if (
                $similarity >= self::NEIGHBOUR_THRESHOLD
                && $similarity < self::MERGE_THRESHOLD
            ) {
                $neighbours[] = [
                    'id' => (string) $memory->getId()->getValue(),
                    'content' => (string) $memory->getContent()->value,
                    'similarity' => $similarity,
                ];
            }
        }

        return [$closest, $neighbours];
    }
}
