<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Notifications;

use InvalidArgumentException;
use Override;
use Presentation\Security\CanonicalPublicUrl;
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
    ) {
    }

    /** The app's own channel is the bell (e21). */
    private function bell(WatchEntity $watch, string $title, ?string $body): void
    {
        $recipient = $watch->getOwner() ?? $watch->getWorkspace()->getOwner();
        $this->notifications?->notify(
            (string) $recipient->getId(),
            (string) $watch->getWorkspace()->getId(),
            'watch',
            $this->locales?->within($recipient->getLanguage()->value, fn (): string => __($title, [':name' => $watch->getName()])) ?? $title,
            '/app/routines?watch_id=' . rawurlencode((string) $watch->getId()),
            $body
        );
    }

    #[Override]
    public function deliverAlert(
        WatchAlertEntity $alert,
        string $channel,
        string $idempotencyKey,
    ): WatchNotificationReceipt {
        if ($channel === 'internal') {
            $this->bell($alert->getWatch(), 'New signal from your watch “:name”', $alert->getSignal()->getClaim());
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
        $recipient = $watch->getOwner() ?? $watch->getWorkspace()->getOwner();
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
            ];
        }

        $this->email->sendTemplateOrFail(
            $recipient->requireContactEmail()->value,
            '@emails/watch-alert.twig',
            [
                'locale' => $recipient->getLanguage()->value,
                'watch_name' => $watch->getName(),
                'signals' => $signals,
                'watch_url' => $this->watchUrl($watch),
            ],
            messageId: $this->messageId($idempotencyKey),
        );

        return new WatchNotificationReceipt('email:' . $this->messageId($idempotencyKey));
    }

    public function deliverDigest(
        WatchDigestEntity $digest,
        string $channel,
        string $idempotencyKey,
    ): WatchNotificationReceipt {
        if ($channel === 'internal') {
            $this->bell($digest->getWatch(), 'The digest of your watch “:name” is ready', $digest->getSummary());
            return new WatchNotificationReceipt('internal:watch-digest:' . (string) $digest->getId());
        }
        if ($channel !== 'email') {
            throw new InvalidArgumentException('Unsupported watch notification channel.');
        }
        $watch = $digest->getWatch();
        $recipient = $watch->getOwner() ?? $watch->getWorkspace()->getOwner();
        $this->email->sendTemplateOrFail(
            $recipient->requireContactEmail()->value,
            '@emails/watch-digest.twig',
            [
                'locale' => $recipient->getLanguage()->value,
                'watch_name' => $watch->getName(),
                'summary' => $digest->getSummary(),
                'signal_count' => count($digest->getSignalIds()),
                'window_end' => $digest->getWindowEnd(),
                'timezone' => $digest->getTimezone(),
                'watch_url' => $this->watchUrl($watch),
            ],
            messageId: $this->messageId($idempotencyKey),
        );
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
