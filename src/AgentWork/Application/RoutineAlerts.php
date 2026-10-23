<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Infrastructure\Persistence\MissionStore;
use Presentation\Security\CanonicalPublicUrl;
use Presentation\Services\AlertRecipients;
use Shared\Infrastructure\Email\EmailService;
use Shared\Infrastructure\I18n\LocaleTranslator;
use Shared\Infrastructure\Notifications\Notifications;
use User\Domain\Entities\UserEntity;

/**
 * Une routine qui s'arrête le dit. Sans cela, elle passait « À vérifier » sur
 * une page que personne n'ouvre, et le travail cessait sans bruit (audit du 23/09).
 * Those its creator added are told too (trou n°9), with the folder for a link.
 */
final class RoutineAlerts
{
    /** Reasons that skip one run without stopping the routine. */
    private const SKIPS = ['routine_daily_limit', 'connector_missing'];

    public function __construct(
        private MissionStore $store,
        private MissionAccess $access,
        private EmailService $email,
        private CanonicalPublicUrl $urls,
        private LocaleTranslator $locales,
        private ?Notifications $notifications = null,
        private ?AlertRecipients $recipients = null,
    ) {
    }

    /** La fin d'une exécution : son résumé d'une ligne, et sa conversation. */
    public function finished(array $trigger, array $mission, string $outcome, string $summary): void
    {
        try {
            [, $user] = $this->access->identities($trigger);
            $conversation = $mission['payload']['conversation_id'] ?? null;
            $path = is_string($conversation) ? '/app/chat/' . $conversation : '/app/routines';
            $locale = $user->getLanguage()->value;
            // Écrit dans la langue du destinataire, pas dans celle du worker.
            [$name, $outcomeText, $summary] = $this->locales->within(
                $locale,
                fn (): array => [...$this->outcome($trigger, $outcome), $this->summary($outcome, $summary)],
            );
            // In the bell first (e21): an e-mail that fails must not take the line with it.
            $this->notifications?->notify(
                (string) $user->getId(),
                (string) $trigger['workspace_id'],
                'routine',
                $this->locales->within($locale, fn (): string => __(
                    'Your routine “:name”: :outcome.',
                    [':name' => $name, ':outcome' => $outcomeText],
                )),
                $path,
                $summary
            );
            $this->email->sendTemplate($user->requireContactEmail()->value, '@emails/routine-finished.twig', [
                'locale' => $locale,
                'name' => $name,
                'summary' => $summary,
                'outcome' => $outcomeText,
                'run_url' => $this->urls->forPath($path),
            ]);
            // Those the creator added: the folder, never the creator's own conversation.
            foreach ($this->others($trigger, $user) as [$person, $folderPath]) {
                $words = function () use ($trigger, $outcome, $summary): array {
                    [$name, $outcomeText] = $this->outcome($trigger, $outcome);
                    $line = __('The routine “:name”: :outcome.', [':name' => $name, ':outcome' => $outcomeText]);

                    return [$line, $summary, ['name' => $name, 'summary' => $summary, 'outcome' => $outcomeText]];
                };
                $this->tellOther($trigger, $person, $folderPath, '@emails/routine-finished.twig', $words);
            }
        } catch (\Throwable $error) {
            error_log('routine notice: ' . $error->getMessage());
        }
    }

    /**
     * Une fois par routine, par raison et par jour : un arrêt n'inonde pas la boîte de réception. $episode remplace le
     * jour quand l'arrêt dure (un connecteur débranché : un seul avis jusqu'à ce qu'il revienne) ; $detail le nomme.
     */
    public function stopped(array $trigger, string $reason, ?string $episode = null, string $detail = ''): void
    {
        try {
            $key = 'routine-stopped:' . $trigger['id'] . ':' . $reason . ':' . ($episode ?? date('Y-m-d'));
            if ($this->store->byKey('routine_alert', $trigger['workspace_id'], $key)) {
                return;
            }
            $this->store->create(
                'routine_alert',
                $trigger['workspace_id'],
                $trigger['owner_id'],
                $key,
                ['reason' => $reason],
                $trigger['id'],
                'done',
            );
            [, $user] = $this->access->identities($trigger);
            $locale = $user->getLanguage()->value;
            [$name, $reasonText] = $this->locales->within(
                $locale,
                fn (): array => $this->reason($trigger, $reason, $detail),
            );
            // The day's limit and a missing connector skip a run; the routine itself goes on (r03).
            $skipped = in_array($reason, self::SKIPS, true);
            $values = [':name' => $name, ':reason' => $reasonText];
            // The routine itself, to resume or fix it (r06).
            $routinePath = '/app/routines?routine_id=' . rawurlencode((string) $trigger['id']);
            $this->notifications?->notify(
                (string) $user->getId(),
                (string) $trigger['workspace_id'],
                'routine',
                $this->locales->within($locale, fn (): string => $skipped
                    ? __('Your routine “:name” skipped a run: :reason.', $values)
                    : __('Your routine “:name” no longer runs: :reason.', $values)),
                $routinePath
            );
            $this->email->sendTemplate($user->requireContactEmail()->value, '@emails/routine-stopped.twig', [
                'locale' => $locale,
                'name' => $name,
                'reason' => $reasonText,
                'skipped' => $skipped,
                'routines_url' => $this->urls->forPath($routinePath),
            ]);
            foreach ($this->others($trigger, $user) as [$person, $folderPath]) {
                $words = function () use ($trigger, $reason, $detail, $skipped): array {
                    [$name, $reasonText] = $this->reason($trigger, $reason, $detail);
                    $values = [':name' => $name, ':reason' => $reasonText];
                    $line = $skipped
                        ? __('The routine “:name” skipped a run: :reason.', $values)
                        : __('The routine “:name” no longer runs: :reason.', $values);

                    return [$line, null, ['name' => $name, 'reason' => $reasonText, 'skipped' => $skipped]];
                };
                $this->tellOther($trigger, $person, $folderPath, '@emails/routine-stopped.twig', $words);
            }
        } catch (\Throwable $error) {
            // Prévenir ne doit jamais empêcher les autres routines de partir.
            error_log('routine alert: ' . $error->getMessage());
        }
    }

    /** @return array{0:string,1:string} the routine's name and what its run came to, in the current language */
    private function outcome(array $trigger, string $outcome): array
    {
        return [$this->name($trigger), $this->outcomes()[$outcome] ?? __('finished')];
    }

    /** The run's one line, or what it came to when the Agent wrote none. */
    private function summary(string $outcome, string $summary): string
    {
        if ($summary !== '') {
            return $summary;
        }
        $outcomes = $this->outcomes();

        return isset($outcomes[$outcome])
            ? __('Run :outcome.', [':outcome' => $outcomes[$outcome]])
            : __('Run finished.');
    }

    /** @return array<string,string> */
    private function outcomes(): array
    {
        return [
            'delivered' => __('delivered'),
            'answered' => __('finished, no file'),
            'budget' => __('stopped at its budget'),
            'failed' => __('failed'),
            'cancelled' => __('stopped'),
            'not_done' => __('finished without being able to do the work'),
            'delivered_budget' => __('delivered, then stopped at its budget'),
        ];
    }

    /** @return array{0:string,1:string} the routine's name and why it stopped, in the current language */
    private function reason(array $trigger, string $reason, string $detail): array
    {
        $reasons = [
            'insufficient_credits' => __('the workspace balance no longer covers a run'),
            'credit_cap_exceeds_balance' => __('the workspace balance no longer covers a run'),
            'mandate_requires_renewal' => __('its authorization has expired'),
            'agent_not_available' => __('its Agent is no longer available'),
            'agent_not_open_to_you' => __('you no longer have access to its Agent'),
            'agent_republication_required' => __('its Agent must be republished by your administrator'),
            'model_not_in_plan' => __('its Agent’s model is no longer in your plan'),
            'agent_unattended_not_allowed' => __('its Agent can no longer run on its own'),
            'routine_daily_limit' => __(
                'the workspace has reached the number of routine runs allowed per day; '
                . 'it will resume at its next scheduled time'
            ),
            'connector_missing' => __(
                ':names is disconnected; it will resume by itself once it is reconnected',
                [':names' => $detail],
            ),
        ];

        return [$this->name($trigger), $reasons[$reason] ?? __('an error interrupted it')];
    }

    private function name(array $trigger): string
    {
        return (string) ($trigger['payload']['label'] ?? '') ?: __('Your routine');
    }

    /** @return list<array{0:UserEntity,1:string}> the others to tell, with the folder they can open */
    private function others(array $trigger, UserEntity $owner): array
    {
        $folderId = null;
        foreach ($trigger['payload']['mission']['sources'] ?? [] as $source) {
            if (is_array($source) && ($source['type'] ?? '') === 'work_folder') {
                $folderId = (string) $source['id'];
                break;
            }
        }
        if ($this->recipients === null || $folderId === null) {
            return [];
        }

        $people = $this->recipients->people(
            $this->recipients->folder($folderId),
            $trigger['payload']['recipients'] ?? [],
            $trigger['payload']['muted'] ?? [],
            $owner,
        );

        return array_map(static fn (UserEntity $person): array => [$person, '/app/work-folders/' . $folderId], $people);
    }

    /** @param callable():array{0:string,1:?string,2:array<string,mixed>} $words line, body, e-mail words */
    private function tellOther(
        array $trigger,
        UserEntity $person,
        string $folderPath,
        string $template,
        callable $words,
    ): void {
        try {
            $locale = $person->getLanguage()->value;
            [$line, $body, $context] = $this->locales->within($locale, $words);
            $workspaceId = (string) $trigger['workspace_id'];
            $personId = (string) $person->getId();
            $this->notifications?->notify($personId, $workspaceId, 'routine', $line, $folderPath, $body);
            $this->email->sendTemplate($person->requireContactEmail()->value, $template, $context + [
                'locale' => $locale,
                'shared' => true,
                'run_url' => $this->urls->forPath($folderPath),
                'routines_url' => $this->urls->forPath($folderPath),
                'stop_url' => $this->urls->forPath('/app/alerts/stop?routine=' . rawurlencode((string) $trigger['id'])),
            ]);
        } catch (\Throwable $error) {
            error_log('routine notice to a recipient: ' . $error->getMessage());
        }
    }
}
