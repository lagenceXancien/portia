<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

use Mcp\Infrastructure\Client\Exceptions\McpProtocolException;
use Mcp\Infrastructure\Client\Exceptions\McpTransportException;

/**
 * JSON-RPC 2.0 message helpers.
 */
final class JsonRpc
{
    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function request(int|string $id, string $method, array $params): array
    {
        $message = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method];

        if ($params !== []) {
            $message['params'] = $params;
        }

        return $message;
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function notification(string $method, array $params = []): array
    {
        $message = ['jsonrpc' => '2.0', 'method' => $method];

        if ($params !== []) {
            $message['params'] = $params;
        }

        return $message;
    }

    /** @param array<mixed> $message */
    public static function isResponse(array $message): bool
    {
        return array_key_exists('id', $message)
            && !array_key_exists('method', $message)
            && (array_key_exists('result', $message) || array_key_exists('error', $message));
    }

    /** @param array<mixed> $message */
    public static function isRequest(array $message): bool
    {
        return is_string($message['method'] ?? null) && array_key_exists('id', $message);
    }

    /**
     * Whether a response answers the request with this ID. JSON-RPC IDs are
     * strings or numbers, and a server echoing 1 as "1" is still answering.
     *
     * @param array<mixed> $message
     */
    public static function answers(array $message, int|string $id): bool
    {
        $theirs = $message['id'] ?? null;

        return self::isResponse($message)
            && (is_int($theirs) || is_string($theirs))
            && (string) $theirs === (string) $id;
    }

    /**
     * Parse a body that should hold one JSON-RPC message -- or, from an older
     * server, a batch array of them -- and pick out the answer to $id.
     *
     * @return array<string,mixed>|null Null when the body is empty or not
     *  JSON-RPC at all, which is itself a signal during era detection.
     * @throws McpTransportException
     */
    public static function find(string $body, int|string $id): ?array
    {
        if (trim($body) === '') {
            return null;
        }

        $decoded = json_decode($body, true, 128);

        if (!is_array($decoded)) {
            return null;
        }

        if (array_is_list($decoded)) {
            foreach ($decoded as $message) {
                if (is_array($message) && self::answers($message, $id)) {
                    return $message;
                }
            }

            return null;
        }

        // An error for a request the server could not read has no ID.
        if (self::isResponse($decoded) && ($decoded['id'] === null || self::answers($decoded, $id))) {
            return $decoded;
        }

        return null;
    }

    /**
     * @param array<string,mixed> $message
     */
    public static function error(array $message): ?McpProtocolException
    {
        $error = $message['error'] ?? null;

        if (!is_array($error)) {
            return null;
        }

        return new McpProtocolException(
            is_int($error['code'] ?? null) ? $error['code'] : 0,
            is_string($error['message'] ?? null) ? $error['message'] : 'The server reported an error.',
            $error['data'] ?? null
        );
    }

    /**
     * The result of a response, or the error it carries, thrown.
     *
     * @param array<string,mixed> $message
     * @return array<string,mixed>
     * @throws McpProtocolException
     * @throws McpTransportException
     */
    public static function result(array $message): array
    {
        $error = self::error($message);

        if ($error !== null) {
            throw $error;
        }

        $result = $message['result'] ?? null;

        if (!is_array($result) || ($result !== [] && array_is_list($result))) {
            throw new McpTransportException('The server replied with a malformed result.');
        }

        return $result;
    }
}
