<?php

declare(strict_types=1);

namespace Composio\Infrastructure\Http;

use Composio\Application\ComposioRequestException;

/**
 * Every Composio connected-account request shape, in one file.
 *
 * Partly verified. The two reads have met the live service: listing by user
 * returns an `items` envelope, and asking for an unknown account answers 404
 * with a message, which is what revoke() treats as success.
 *
 * The link and revoke calls are NOT verified: one opens an authorization
 * session and the other destroys a credential, so neither can be tried
 * without consequence. Their shapes still come from the reference, and they
 * are gathered here so confronting them is a change to one file.
 *
 * @see https://docs.composio.dev/reference/api-reference/connected-accounts
 */
final class ComposioAccounts
{
    private const LINK_PATH = '/api/v3.1/connected_accounts/link';
    private const ACCOUNT_PATH = '/api/v3.1/connected_accounts/';

    /** Composio's own vocabulary for a usable connection. */
    private const ACTIVE = 'ACTIVE';

    public function __construct(private ComposioClient $client)
    {
    }

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    /**
     * Opens a hosted authorization session for one person.
     *
     * Composio runs the consent page itself and creates the connected account
     * when the person agrees, which is why Avatawork never sees a credential.
     *
     * The toolkit is not named here. What identifies what is being authorized
     * is an auth configuration — created once per toolkit in Composio, and
     * holding the OAuth application used. Sending a toolkit slug instead is
     * rejected outright: « Error in payload.auth_config_id: Required ».
     *
     * @return array{redirect_url:string,connected_account_id:null|string}
     */
    public function createAuthorizationLink(
        string $userId,
        string $authConfigId,
        string $callbackUrl,
    ): array {
        $response = $this->client->request('POST', self::LINK_PATH, [
            'user_id' => $userId,
            'auth_config_id' => $authConfigId,
            'callback_url' => $callbackUrl,
        ]);

        $redirect = $this->firstString($response, ['redirect_url', 'redirectUrl', 'url']);

        if ($redirect === null) {
            throw new ComposioRequestException(
                'Composio returned no authorization link.',
            );
        }

        return [
            'redirect_url' => $redirect,
            'connected_account_id' => $this->firstString($response, ['id', 'connected_account_id', 'nanoid']),
        ];
    }

    /**
     * The current state of one connected account.
     *
     * @return array{id:null|string,active:bool}
     */
    public function read(string $accountId): array
    {
        $response = $this->client->request(
            'GET',
            self::ACCOUNT_PATH . rawurlencode($accountId),
        );

        $status = $this->firstString($response, ['status', 'state']);

        return [
            'id' => $this->firstString($response, ['id', 'nanoid']) ?? $accountId,
            'active' => $status !== null && strtoupper($status) === self::ACTIVE,
        ];
    }

    /**
     * Finds this person's account for one toolkit.
     *
     * The hosted flow hands nothing back on return but the person themselves,
     * so the account it created is looked up rather than remembered.
     *
     * @return null|array{id:string,active:bool}
     */
    public function findForUser(string $userId, string $toolkit): ?array
    {
        $response = $this->client->request(
            'GET',
            '/api/v3.1/connected_accounts?user_id=' . rawurlencode($userId)
                . '&toolkit_slug=' . rawurlencode($toolkit),
        );

        $items = $response['items'] ?? $response['data'] ?? [];

        if (!is_array($items)) {
            return null;
        }

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $id = $this->firstString($item, ['id', 'nanoid']);
            if ($id === null) {
                continue;
            }

            $status = $this->firstString($item, ['status', 'state']);

            return [
                'id' => $id,
                'active' => $status !== null && strtoupper($status) === self::ACTIVE,
            ];
        }

        return null;
    }

    /** A 404 is success: the account this call had to remove is gone. */
    public function revoke(string $accountId): void
    {
        try {
            $this->client->request(
                'DELETE',
                self::ACCOUNT_PATH . rawurlencode($accountId),
            );
        } catch (ComposioRequestException $exception) {
            if ($exception->statusCode !== 404) {
                throw $exception;
            }
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @param list<string> $keys
     */
    private function firstString(array $payload, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $payload[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}
