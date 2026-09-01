<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Ai\Domain\Exceptions\InsufficientCreditsException;
use Billing\Domain\Exceptions\UsageLimitException;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\StatusCode;
use Presentation\Cookies\UserCookie;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\UnauthorizedException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Presentation\Response\RedirectResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\UriFactoryInterface;
use Shared\Domain\Exceptions\InvalidValueException;

class ExceptionMiddleware implements MiddlewareInterface
{
    public function __construct(
        private UriFactoryInterface $uriFactory,
        private LoggerInterface $logger,
        #[Inject('config.enable_debugging')]
        private bool $enableDebugging = true,
    ) {
    }

    /** @inheritDoc */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        try {
            return $handler->handle($request);
        } catch (ValidationException $th) {
            return new JsonResponse(
                [
                    'code' => $th->getCode(),
                    'message' => $th->getMessage(),
                    'param' => $th->getParam()
                ],
                StatusCode::BAD_REQUEST
            );
        } catch (UnauthorizedException $th) {
            $path = $request->getUri()->getPath();

            if ($this->isApiRequest($request)) {
                return new JsonResponse(
                    [
                        'message' => $th->getMessage(),
                        'param' => $th->param
                    ],
                    $th->statusCode
                );
            }

            $uri = $this->uriFactory->createUri('/login');

            // Set redirect query string with full path including query parameters
            $query = $request->getUri()->getQuery();

            if ($path && $path !== '/') {
                $redirectPath = $path;

                if ($query) {
                    $redirectPath .= '?' . $query;
                }

                $uri = $uri->withQuery('redirect=' . urlencode($redirectPath));
            }

            $resp = new RedirectResponse($uri);
            $cookie = UserCookie::createFromRequest($request);
            if ($cookie) {
                $resp = $resp->withAddedHeader(
                    'Set-Cookie',
                    $cookie->toHeaderValue(true)
                );
            }

            return $resp;
        } catch (UsageLimitException | InsufficientCreditsException $th) {
            return new JsonResponse(
                [
                    'message' => $th->getMessage(),
                ],
                StatusCode::FORBIDDEN
            );
        } catch (HttpException $th) {
            $payload = [
                'message' => $th->getMessage(),
                'param' => $th->param,
            ];
            if ($th->errorCode !== null) {
                $payload['code'] = $th->errorCode;
            }

            return new JsonResponse($payload, $th->statusCode);
        } catch (InvalidValueException $th) {
            return new JsonResponse(
                [
                    'message' => $th->getMessage()
                ],
                StatusCode::BAD_REQUEST
            );
        } catch (\Throwable $th) {
            $this->logger->error('Unhandled request exception', [
                'exception' => $th,
                'type' => get_debug_type($th),
                'method' => $request->getMethod(),
                'path' => $request->getUri()->getPath(),
            ]);

            if ($this->isApiRequest($request)) {
                $payload = [
                    'message' => $this->enableDebugging
                        ? $th->getMessage()
                        : 'An unexpected error occurred! Please try again later!'
                ];

                if ($this->enableDebugging) {
                    $payload['error'] = [
                        'type' => get_debug_type($th),
                        'file' => $th->getFile(),
                        'line' => $th->getLine(),
                    ];
                }

                return new JsonResponse(
                    $payload,
                    StatusCode::INTERNAL_SERVER_ERROR
                );
            }

            if (!$this->enableDebugging) {
                return new EmptyResponse(StatusCode::INTERNAL_SERVER_ERROR);
            }

            return new EmptyResponse(StatusCode::INTERNAL_SERVER_ERROR);
        }
    }

    private function isApiRequest(ServerRequestInterface $request): bool
    {
        $path = $request->getUri()->getPath();

        return str_starts_with($path, '/api')
            || str_starts_with($path, '/admin/api');
    }
}
