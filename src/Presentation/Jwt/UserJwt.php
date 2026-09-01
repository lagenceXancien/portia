<?php

declare(strict_types=1);

namespace Presentation\Jwt;

use Application;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use InvalidArgumentException;
use Firebase\JWT\SignatureInvalidException;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use UnexpectedValueException;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;

class UserJwt
{
    public const TTL_SHORT = 7200; // 2 hours
    public const TTL_LONG = 604800; // 7 days

    private DateTimeInterface $expiresAt;
    private ?string $csrfHash;

    /**
     * @param string $jwt
     * @return UserJwt
     * @throws InvalidArgumentException
     * @throws DomainException
     * @throws UnexpectedValueException
     * @throws SignatureInvalidException
     * @throws BeforeValidException
     * @throws ExpiredException
     * @throws NoHandlerFoundException
     * @throws UserNotFoundException
     */
    public static function createFromJwtString(string $jwt): UserJwt
    {
        $key = new Key(env('JWT_TOKEN'), 'HS256');
        $payload = JWT::decode($jwt, $key);

        if (!isset($payload->exp) || !is_numeric($payload->exp)) {
            throw new UnexpectedValueException('JWT expiration claim is required.');
        }

        if (
            !isset($payload->sub, $payload->iat, $payload->jti, $payload->sv)
            || !is_string($payload->sub)
            || !is_numeric($payload->iat)
            || !is_string($payload->jti)
            || !is_numeric($payload->sv)
        ) {
            throw new UnexpectedValueException(
                'JWT session claims are incomplete.'
            );
        }

        if ((int) $payload->iat > time() + 60) {
            throw new UnexpectedValueException('JWT issued-at claim is invalid.');
        }

        $exp = new DateTime('@' . $payload->exp);

        $dispatcher = Application::make(Dispatcher::class);

        // uuid is for backwards compatibility
        $cmd = new ReadUserCommand($payload->sub ?? $payload->uuid);

        /** @var UserEntity $user */
        $user = $dispatcher->dispatch($cmd);

        if ((int) $payload->sv !== $user->getSessionVersion()) {
            throw new UnexpectedValueException('JWT session has been revoked.');
        }

        return new UserJwt(
            $user,
            $exp,
            csrfHash: isset($payload->csrf_hash) && is_string($payload->csrf_hash)
                ? $payload->csrf_hash
                : null
        );
    }

    /**
     * @param UserEntity $user
     * @param DateTimeInterface|int $expiresAt TTL in seconds when int
     * @return void
     */
    public function __construct(
        public readonly UserEntity $user,
        DateTimeInterface|int $expiresAt = self::TTL_SHORT,
        ?string $csrfToken = null,
        ?string $csrfHash = null,
    ) {
        $this->expiresAt = $expiresAt instanceof DateTimeInterface
            ? $expiresAt
            : new DateTimeImmutable('+' . $expiresAt . ' seconds');
        $this->csrfHash = $csrfHash ?? (
            $csrfToken !== null ? hash('sha256', $csrfToken) : null
        );
    }

    public function getExpiresAt(): DateTimeInterface
    {
        return $this->expiresAt;
    }

    public function validatesCsrfToken(string $token): bool
    {
        return $this->csrfHash !== null
            && $token !== ''
            && hash_equals($this->csrfHash, hash('sha256', $token));
    }

    /**
     * @return string
     * @throws DomainException
     */
    public function getJwtString(): string
    {
        $u = $this->user;

        $payload = [
            'sub' => (string) $u->getId()->getValue(),
            'iat' => time(),
            'jti' => Uuid::uuid4()->toString(),
            'sv' => $u->getSessionVersion(),
            'exp' => $this->expiresAt->getTimestamp(),
        ];

        if ($this->csrfHash !== null) {
            $payload['csrf_hash'] = $this->csrfHash;
        }

        return JWT::encode($payload, env('JWT_TOKEN'), 'HS256');
    }
}
