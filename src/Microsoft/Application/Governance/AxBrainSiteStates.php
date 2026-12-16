<?php

declare(strict_types=1);

namespace Microsoft\Application\Governance;

use Microsoft\Domain\Entities\MicrosoftSelectedGrantEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Microsoft\Domain\ValueObjects\SelectedGrantState;
use Microsoft\Domain\ValueObjects\SharePointResourceState;

/**
 * What a SharePoint site is worth for the workspace, in one word (AX Brain
 * and SharePoint, lot 1): ready, read only, waiting for Microsoft's consent,
 * or in error. Read from the site and its Selected grants, nothing is asked
 * to Microsoft here.
 */
final class AxBrainSiteStates
{
    public const READY = 'ready';
    public const READ_ONLY = 'read_only';
    public const WAITING_CONSENT = 'waiting_consent';
    public const ERROR = 'error';

    /**
     * @param list<MicrosoftSelectedGrantEntity> $grants every grant of the connection
     * @param list<SharePointDriveSelectionEntity> $libraries the libraries followed on the site
     * @return array<string, mixed>
     */
    public function describe(
        SharePointSiteConnectionEntity $site,
        array $grants,
        array $libraries,
        bool $connectionActive,
    ): array {
        $own = array_values(array_filter(
            $grants,
            static fn (MicrosoftSelectedGrantEntity $grant): bool => $grant->getSiteId() === $site->getSiteId(),
        ));
        $delegated = $this->grant($own, GraphAccessMode::DELEGATED);
        $service = $this->grant($own, GraphAccessMode::SERVICE);
        $missing = $this->missing($delegated, $service);
        [$state, $reason] = $this->state($site, $connectionActive, $missing, $delegated);

        return [
            'id' => (string) $site->getId(),
            'label' => $this->label($site),
            'web_url' => $site->getWebUrl(),
            'state' => $state,
            'reason' => $reason,
            'libraries' => array_map(static fn (SharePointDriveSelectionEntity $library): array => [
                'id' => (string) $library->getId(),
                'name' => $library->getDisplayName(),
            ], $libraries),
            'missing' => $missing,
            'write' => [
                'declared' => $delegated?->getRequiredRole() === SelectedGrantRole::WRITE,
                'verified' => $delegated?->getRequiredRole() === SelectedGrantRole::WRITE
                    && $delegated->getState() === SelectedGrantState::VERIFIED,
            ],
            'grants' => array_map(static fn (MicrosoftSelectedGrantEntity $grant): array => [
                'id' => (string) $grant->getId(),
                'mode' => $grant->getMode()->value,
                'required_role' => $grant->getRequiredRole()->value,
                'observed_role' => $grant->getObservedRole()?->value,
                'state' => $grant->getState()->value,
            ], $own),
        ];
    }

    /** @param list<MicrosoftSelectedGrantEntity> $grants */
    private function grant(array $grants, GraphAccessMode $mode): ?MicrosoftSelectedGrantEntity
    {
        foreach ($grants as $grant) {
            if ($grant->getMode() === $mode) {
                return $grant;
            }
        }

        return null;
    }

    /**
     * The apps Microsoft has not confirmed on this site yet: absent, pending
     * or revoked grants.
     *
     * @return list<string>
     */
    private function missing(?MicrosoftSelectedGrantEntity $delegated, ?MicrosoftSelectedGrantEntity $service): array
    {
        $missing = [];
        foreach (['delegated' => $delegated, 'service' => $service] as $app => $grant) {
            if ($grant === null || $grant->getState() !== SelectedGrantState::VERIFIED) {
                $missing[] = $app;
            }
        }

        return $missing;
    }

    /**
     * @param list<string> $missing
     * @return array{0: string, 1: ?string}
     */
    private function state(
        SharePointSiteConnectionEntity $site,
        bool $connectionActive,
        array $missing,
        ?MicrosoftSelectedGrantEntity $delegated,
    ): array {
        if (!$connectionActive) {
            return [self::ERROR, 'connection_inactive'];
        }
        if (!in_array($site->getState(), [SharePointResourceState::ACTIVE, SharePointResourceState::PENDING], true)) {
            return [self::ERROR, $site->getHealthReason() ?? $site->getState()->value];
        }
        if ($missing !== []) {
            return [self::WAITING_CONSENT, null];
        }
        if ($delegated?->getRequiredRole() === SelectedGrantRole::WRITE) {
            return [self::READY, null];
        }

        return [self::READ_ONLY, null];
    }

    /** The site's name as SharePoint shows it: the last segment of its address. */
    private function label(SharePointSiteConnectionEntity $site): string
    {
        $path = (string) parse_url($site->getWebUrl(), PHP_URL_PATH);
        $segments = array_values(array_filter(explode('/', $path), static fn (string $part): bool => $part !== ''));
        $last = $segments === [] ? '' : rawurldecode((string) end($segments));

        return $last !== '' ? $last : $site->getHostname();
    }
}
