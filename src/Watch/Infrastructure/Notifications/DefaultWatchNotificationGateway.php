<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Notifications;

use InvalidArgumentException;
use Override;
use Presentation\Security\CanonicalPublicUrl;
use Presentation\Services\AlertRecipients;
use User\Domain\Entities\UserEntity;
use Shared\Infrastructure\Email\EmailService;
use Watch\Domain\Entities\WatchAlertEntity;
use Watch\Domain\Entities\WatchDigestEntity;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Notifications\WatchNotificationGatewayInterface;
use Watch\Domain\Notifications\WatchNotificationReceipt;

final class DefaultWatchNotificationGateway implements WatchNotificationGatewayInterface
{
    public function __construct(
        private EmailService $email,
        private CanonicalPublicUrl $publicUrls,
        private ?\Shared\Infrastructure\Notifications\Notifications $notifications = null,
        private ?\Shared\Infrastructure\I18n\LocaleTranslator $locales = null,
        private ?AlertRecipients $recipients = null,
    ) {
    }

    /** The app's own channel is the bell (e21); those the creator added get it too (trou n°9). */
    private function bell(WatchEntity $watch, string $title, string $sharedTitle, ?string $body): void
    {
        $creator = $this->creator($watch);
        foreach ([$creator, ...$this->others($watch)] as $person) {
            $line = $person === $creator ? $title : $sharedTitle;
            $this->notifications?->notify(
                (string) $person->getId(),
                (string) $watch->getWorkspace()->getId(),
                'watch',
                $this->locales?->within(
                    $person->getLanguage()->value,
                    fn (): string => __($line, [':name' => $watch->getName()]),
                ) ?? $line,
                '/app/routines?watch_id=' . rawurlencode((string) $watch->getId()),
                $body
            );
        }
    }

    private function creator(WatchEntity $watch): UserEntity
    {
        return $watch->getOwner() ?? $watch->getWorkspace()->getOwner();
    }

    /** @return list<UserEntity> */
    private function others(WatchEntity $watch): array
    {
        return $this->recipients?->people(
            $watch->getFolder(),
            $watch->getAlertRecipients(),
            $watch->getMutedRecipients(),
            $this->creator($watch),
        ) ?? [];
    }

    /**
     * The creator's copy may fail and be retried; the others' are sent once, best effort, each with a way out.
     *
     * @param array<string,mixed> $context
     */
    private function sendToAll(WatchEntity $watch, string $template, array $context, string $idempotencyKey): void
    {
        $creator = $this->creator($watch);
        $this->email->sendTemplateOrFail(
            $creator->requireContactEmail()->value,
            $template,
            ['locale' => $creator->getLanguage()->value] + $context,
            messageId: $this->messageId($idempotencyKey),
        );
        $stopUrl = $this->publicUrls->forPath('/app/alerts/stop?watch=' . rawurlencode((string) $watch->getId()));
        foreach ($this->others($watch) as $person) {
            try {
                $this->email->sendTemplate($person->requireContactEmail()->value, $template, [
                    'locale' => $person->getLanguage()->value,
                    'stop_url' => $stopUrl,
                ] + $context);
            } catch (\Throwable $error) {
                error_log('watch alert to a recipient: ' . $error->getMessage());
            }
        }
    }

    #[Override]
    public function deliverAlert(
        WatchAlertEntity $alert,
        string $channel,
        string $idempotencyKey,
    ): WatchNotificationReceipt {
        if ($channel === 'internal') {
            $changed = $alert->getWatch()->reportsEveryChange();
            $this->bell(
                $alert->getWatch(),
                $changed ? 'The page of your watch “:name” has changed' : 'New signal from your watch “:name”',
                $changed ? 'The page of the watch “:name” has changed' : 'New signal from the watch “:name”',
                $alert->getSignal()->getClaim(),
            );
            return new WatchNotificationReceipt('internal:watch-alert:' . (string) $alert->getId());
        }
        if ($channel !== 'email') {
            throw new InvalidArgumentException('Unsupported watch notification channel.');
        }
        return $this->sendAlertEmail([$alert], $idempotencyKey);
    }

    /** @param non-empty-list<WatchAlertEntity> $alerts */
    #[Override]
    public function deliverAlertBatch(array $alerts, string $idempotencyKey): WatchNotificationReceipt
    {
        return $this->sendAlertEmail(array_values($alerts), $idempotencyKey);
    }

    /** @param non-empty-list<WatchAlertEntity> $alerts */
    private function sendAlertEmail(array $alerts, string $idempotencyKey): WatchNotificationReceipt
    {
        $watch = $alerts[0]->getWatch();
        $signals = [];
        foreach ($alerts as $alert) {
            $signal = $alert->getSignal();
            // The e-mail carries the same reading as the briefing when one was
            // written. Without it the verified claim stands on its own.
            $article = $signal->getArticle() ?? [];
            $signals[] = [
                'claim' => $signal->getClaim(),
                'headline' => $article['headline'] ?? null,
                'summary' => $article['summary'] ?? null,
                'takeaways' => $article['takeaways'] ?? [],
                'severity' => $signal->getSeverity()->value,
                'confidence_percent' => (int) round($signal->getConfidence() * 100),
                'corroboration_count' => $signal->getCorroborationCount(),
                'page_url' => $signal->getSourceUrls()[0] ?? null,
            ];
        }

        $this->sendToAll($watch, '@emails/watch-alert.twig', [
            'watch_name' => $watch->getName(),
            'signals' => $signals,
            // « Report every change of the page » (trou n°14): a change, not a critical alert.
            'every_change' => $watch->reportsEveryChange(),
            'watch_url' => $this->watchUrl($watch),
        ], $idempotencyKey);

        return new WatchNotificationReceipt('email:' . $this->messageId($idempotencyKey));
    }

    public function deliverDigest(
        WatchDigestEntity $digest,
        string $channel,
        string $idempotencyKey,
    ): WatchNotificationReceipt {
        if ($channel === 'internal') {
            $this->bell(
                $digest->getWatch(),
                'The digest of your watch “:name” is ready',
                'The digest of the watch “:name” is ready',
                $digest->getSummary(),
            );
            return new WatchNotificationReceipt('internal:watch-digest:' . (string) $digest->getId());
        }
        if ($channel !== 'email') {
            throw new InvalidArgumentException('Unsupported watch notification channel.');
        }
        $watch = $digest->getWatch();
        $this->sendToAll($watch, '@emails/watch-digest.twig', [
            'watch_name' => $watch->getName(),
            'summary' => $digest->getSummary(),
            'signal_count' => count($digest->getSignalIds()),
            'window_end' => $digest->getWindowEnd(),
            'timezone' => $digest->getTimezone(),
            'watch_url' => $this->watchUrl($watch),
        ], $idempotencyKey);
        return new WatchNotificationReceipt('email:' . $this->messageId($idempotencyKey));
    }

    private function watchUrl(WatchEntity $watch): string
    {
        return $this->publicUrls->forPath(
            '/app/routines?watch_id=' . rawurlencode((string) $watch->getId())
        );
    }

    private function messageId(string $idempotencyKey): string
    {
        return $idempotencyKey . '@watch.avatawork.local';
    }
}
