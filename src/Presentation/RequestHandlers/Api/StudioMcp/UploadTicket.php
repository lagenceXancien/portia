<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\StudioMcp;

/**
 * A short-lived permission to add files to one person's library in one workspace, and nothing else.
 *
 * An MCP client cannot hand a local file to a tool, and must not be given the API key to post it
 * itself: the `upload_file` tool issues a ticket instead, and the client posts the file to the
 * ticket's address. Deliberately not a JWT, so it can never be read as a session token.
 */
final class UploadTicket
{
    // ponytail: valid until it expires, for any number of files (several references in a row);
    // make it single-use with a stored nonce if that ever matters.
    public const LIFETIME = 600;

    public static function issue(string $userId, string $workspaceId, ?int $now = null): string
    {
        $claims = $userId . '.' . $workspaceId . '.' . (($now ?? time()) + self::LIFETIME);

        // No dot in a ticket: it travels as one segment of an address, and the router ends a segment at a dot.
        return self::sign($claims) . self::encode($claims);
    }

    /** @return null|array{user: string, workspace: string} */
    public static function verify(string $ticket, ?int $now = null): ?array
    {
        $signature = substr($ticket, 0, 64);
        $claims = base64_decode(strtr(substr($ticket, 64), '-_', '+/'), true);
        if ($claims === false || !hash_equals(self::sign($claims), $signature)) {
            return null;
        }

        [$user, $workspace, $expires] = explode('.', $claims) + [1 => '', 2 => '0'];

        return (int) $expires >= ($now ?? time()) ? ['user' => $user, 'workspace' => $workspace] : null;
    }

    private static function sign(string $claims): string
    {
        return hash_hmac('sha256', 'studio-mcp-upload|' . $claims, (string) env('JWT_TOKEN'));
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
