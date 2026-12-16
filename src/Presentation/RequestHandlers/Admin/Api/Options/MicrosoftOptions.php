<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Options;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\StatusCode;
use Microsoft\Application\Security\MicrosoftApplicationRegistrationPolicy;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\UnprocessableEntityException;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;
use User\Domain\Entities\UserEntity;

/**
 * The Microsoft settings as the admin page saves them (switches, 22/10).
 * The option is written as one block, so what the form does not send is
 * decided here: the redirect URI is computed from the host, the legacy
 * session flag keeps its saved value, and the sign-in button follows the
 * sign-in switch.
 */
final class MicrosoftOptions
{
    private const CALLBACK_PATH = '/microsoft/graph/callback';

    /** Both come from the saved options; without them nothing is on, and the legacy sessions stay accepted. */
    public function __construct(
        #[Inject('option.microsoft.sso.is_enabled')]
        private ?bool $ssoCurrentlyEnabled = null,
        #[Inject('option.microsoft.sso.workspace_session_legacy')]
        private ?bool $legacySessionSaved = null,
    ) {
    }

    /**
     * @throws UnprocessableEntityException
     * @throws HttpException 422 admin_needs_password when the admin would lock themselves out
     */
    public function normalize(object $payload, ServerRequestInterface $request): void
    {
        if (!isset($payload->microsoft)) {
            return;
        }
        if (!is_array($payload->microsoft) && !is_object($payload->microsoft)) {
            throw new UnprocessableEntityException('Invalid Microsoft configuration.', 'microsoft');
        }
        $microsoft = (array) $payload->microsoft;
        $sso = $this->signIn(isset($microsoft['sso']) ? (array) $microsoft['sso'] : []);
        $graph = $this->sharePoint(isset($microsoft['graph']) ? (array) $microsoft['graph'] : [], $request);

        $this->assertApplications($sso, $graph);
        $this->assertAdminKeepsAWayIn($sso['is_enabled'], $request);

        $microsoft['sso'] = $sso;
        $microsoft['graph'] = $graph;
        $payload->microsoft = $microsoft;
    }

    /**
     * @param array<string, mixed> $sso
     * @return array<string, mixed>
     */
    private function signIn(array $sso): array
    {
        $sso['is_enabled'] = $this->flag($sso['is_enabled'] ?? false);
        // No sign-in, no sign-in button.
        $sso['login_v2_enabled'] = $sso['is_enabled'] && $this->flag($sso['login_v2_enabled'] ?? false);
        $sso['workspace_session_legacy'] = array_key_exists('workspace_session_legacy', $sso)
            ? $this->flag($sso['workspace_session_legacy'])
            : $this->legacySessionSaved ?? true;
        $sso['client_id'] = trim((string) ($sso['client_id'] ?? ''));

        return $sso;
    }

    /**
     * @param array<string, mixed> $graph
     * @return array<string, mixed>
     */
    private function sharePoint(array $graph, ServerRequestInterface $request): array
    {
        $delegated = isset($graph['delegated']) ? (array) $graph['delegated'] : [];
        $service = isset($graph['service']) ? (array) $graph['service'] : [];
        $graph['is_enabled'] = $this->flag($graph['is_enabled'] ?? false);
        $delegated['client_id'] = trim((string) ($delegated['client_id'] ?? ''));
        $delegated['redirect_uri'] = $this->redirectUri($request);
        $service['client_id'] = trim((string) ($service['client_id'] ?? ''));
        $graph['delegated'] = $delegated;
        $graph['service'] = $service;

        return $graph;
    }

    /**
     * SharePoint needs the three distinct apps; sign-in alone needs its own
     * app; everything off saves without any identifier.
     *
     * @param array<string, mixed> $sso
     * @param array<string, mixed> $graph
     * @throws UnprocessableEntityException
     */
    private function assertApplications(array $sso, array $graph): void
    {
        if ($graph['is_enabled']) {
            try {
                (new MicrosoftApplicationRegistrationPolicy())->validate(
                    $sso['client_id'],
                    $graph['delegated']['client_id'],
                    $graph['service']['client_id'],
                );
            } catch (Throwable $exception) {
                throw new UnprocessableEntityException(
                    'Three distinct Microsoft application client IDs are required.',
                    'microsoft',
                    $exception,
                );
            }

            return;
        }
        if ($sso['is_enabled'] && $sso['client_id'] === '') {
            throw new UnprocessableEntityException(
                'The Microsoft sign-in app needs its Application (client) ID.',
                'microsoft.sso.client_id',
            );
        }
    }

    /**
     * Turning Microsoft sign-in off while the admin has no password would
     * lock them out: refused until they set one.
     *
     * @throws HttpException
     */
    private function assertAdminKeepsAWayIn(bool $ssoEnabled, ServerRequestInterface $request): void
    {
        if ($ssoEnabled || $this->ssoCurrentlyEnabled !== true) {
            return;
        }
        $actor = $request->getAttribute(UserEntity::class);
        if ($actor instanceof UserEntity && !$actor->hasPassword()) {
            throw new HttpException(
                'Set a password on your account before turning Microsoft sign-in off.',
                StatusCode::UNPROCESSABLE_ENTITY,
                'microsoft.sso.is_enabled',
                errorCode: 'admin_needs_password',
            );
        }
    }

    /** The callback URL is the platform's, never the form's. */
    private function redirectUri(ServerRequestInterface $request): string
    {
        $authority = $request->getUri()->getAuthority();
        $redirectUri = 'https://' . $authority . self::CALLBACK_PATH;
        $parts = parse_url($redirectUri);
        if ($authority === '' || $parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new UnprocessableEntityException(
                'The Microsoft delegated redirect URI is invalid.',
                'microsoft.graph.delegated.redirect_uri',
            );
        }

        return $redirectUri;
    }

    /** The form sends a switch as 0 then 1: the last value counts. */
    private function flag(mixed $value): bool
    {
        if (is_array($value)) {
            $value = end($value);
        }
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
    }
}
