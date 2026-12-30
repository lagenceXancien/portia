<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Ai\Application\Commands\ListLibraryItemsCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\FalAi\QueueItemSynchronizer as FalQueue;
use Ai\Infrastructure\Services\Luma\QueueItemSynchronizer as LumaQueue;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Cron\Domain\Events\CronEvent;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Traversable;

/**
 * @SuppressWarnings(PHPMD.ShortVariable) `$em` is the name of the entity manager everywhere here
 */
class EndFailedGenerations
{
    /**
     * Au-delà, une génération encore « en cours » chez son fournisseur est
     * abandonnée comme avant.
     * ponytail: 24 h fixes ; à régler si un fournisseur garde ses tâches plus longtemps.
     */
    private const PROVIDER_CEILING = 86400;

    public function __construct(
        private Dispatcher $dispatcher,
        private BillingService $billing,
        private EntityManagerInterface $em,
        private ?FalQueue $fal = null,
        private ?LumaQueue $luma = null,
    ) {}

    /**
     * @throws NoHandlerFoundException
     */
    public function __invoke(CronEvent $event)
    {
        $cmd = new ListLibraryItemsCommand();
        $cmd->setState(State::DRAFT, State::QUEUED, State::PROCESSING);

        // Temporary items get stuck too, and the purge only takes finished
        // ones: left in flight they would keep their reserved credit forever.
        $cmd->excludeTemporary = false;

        // Only end failed generations that are older than 1 hour
        $cmd->createdBefore(date('Y-m-d H:i:s', time() - 3600));
        $cmd->setLimit(20);
        // Les générations encore en cours chez leur fournisseur restent dans cette
        // liste : chaque passage les touche, elles repassent derrière les autres.
        $cmd->setOrderBy('updated_at', 'asc');

        /** @var Traversable<AbstractLibraryItemEntity> */
        $items = $this->dispatcher->dispatch($cmd);

        foreach ($items as $listed) {
            // What the earlier tasks of this run left pending is written now,
            // outside any transaction, and before sync(): a synchronizer that
            // rolls back clears the EntityManager and would drop it.
            $this->em->flush();

            // A synchronizer's clear() detaches the items still to come, and
            // sync() and refresh() both need a managed one: take it again.
            $item = $this->attached($listed);
            if ($item === null) {
                continue;
            }

            // Une génération qui attend chez son fournisseur n'a pas échoué. 22/09 :
            // une vidéo d'une heure et plus, faite et facturée par fal, était
            // déclarée en échec et sa réservation rendue, sans qu'on le lui demande.
            $queue = match (true) {
                $item->hasMeta('falai_id') => $this->fal,
                $item->hasMeta('luma_id') => $this->luma,
                default => null,
            };
            $waitsForProvider = false;
            if ($queue !== null) {
                $item = $queue->sync($item);
                // Le fournisseur a tranché : le résultat et sa facture sont déjà appliqués.
                if ($item->getState() === State::FAILED || $item->getState()->isSuccess()) {
                    continue;
                }
                $waitsForProvider = $item->getCreatedAt()->getTimestamp() > time() - self::PROVIDER_CEILING;
            }

            $this->settle($item, $waitsForProvider);
        }
    }

    /**
     * The item as a managed entity, or null when its row is gone.
     *
     * A row deleted after the list is skipped, and nothing is released for it:
     * the cron cannot know whether a webhook already settled the reservation
     * before the deletion, and releasing it a second time would remove another
     * generation's hold. The reservation stays held, as before this listener
     * locked anything. Releasing it when an in-flight generation is deleted is
     * for the deletion itself to do, under the row lock (#726).
     */
    private function attached(AbstractLibraryItemEntity $item): ?AbstractLibraryItemEntity
    {
        if ($this->em->contains($item)) {
            return $item;
        }

        return $this->em->find($item::class, (string) $item->getId());
    }

    /**
     * Écrit la décision (attendre ou abandonner) sous le verrou de la ligne.
     *
     * Le cron ne flushe qu'une fois, à la fin du passage : sans verrou ni flush
     * ici, un webhook qui termine la génération entre la liste et l'écriture se
     * faisait écraser par FAILED, et sa réservation était rendue une 2e fois
     * (#722). On relit donc la ligne (FOR UPDATE), on vérifie qu'elle existe
     * encore et qu'elle est toujours en cours, puis on écrit et on flushe avant
     * le commit, dans le même ordre de verrous que les webhooks : génération,
     * puis workspace (le registre des crédits verrouille sa ligne dans cette
     * transaction).
     */
    private function settle(AbstractLibraryItemEntity $item, bool $waitsForProvider): void
    {
        // sync() may have rolled back and cleared the EntityManager again, and
        // handed back its own detached copy when it could not reload the row.
        $item = $this->attached($item);
        if ($item === null) {
            return;
        }

        // Transaction DBAL, comme les synchroniseurs fal et Luma :
        // wrapInTransaction() ferme l'EntityManager partagé à la moindre exception.
        $this->em->getConnection()->transactional(function () use ($item, $waitsForProvider): void {
            $this->em->refresh($item, LockMode::PESSIMISTIC_WRITE);

            // refresh() sur une ligne supprimée ne lève rien et laisse l'élément
            // tel qu'il était listé. On ne l'écrit pas et on ne rend rien : le
            // cron ne peut pas savoir si un webhook a déjà réglé la réservation
            // avant la suppression, et la rendre deux fois retirerait la
            // retenue d'une autre génération. La libération à la suppression
            // relève de la suppression elle-même (#726).
            if (!$this->em->getUnitOfWork()->getEntityPersister($item::class)->exists($item)) {
                return;
            }

            // Terminée, échouée ou arrêtée par un webhook, un utilisateur ou un
            // autre passage : on n'y touche pas et on ne rend rien.
            if (!$item->getState()->isInFlight()) {
                return;
            }

            if ($waitsForProvider) {
                $item->addMeta('provider_checked_at', time());
                $this->em->flush();

                return;
            }

            $item->setState(State::FAILED);

            // The billing rules apply as for a webhook (#703): nothing goes back to
            // a workspace that reserved nothing, a mission take is paid elsewhere,
            // and the balance changes under the workspace's row lock, so another
            // request's reservation is never overwritten.
            $reserved = new CreditCount(
                (float) ($item->getMeta('reserved_credit') ?: 0)
            );
            $release = fn () => $this->billing->release($item->getWorkspace(), $reserved, $item->getModel());
            $item->hasMeta('paid_by_mission') ? $this->billing->paidElsewhere($release) : $release();

            $this->em->flush();
        });
    }
}
