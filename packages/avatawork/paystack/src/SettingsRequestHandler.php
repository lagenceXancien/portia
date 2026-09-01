<?php

declare(strict_types=1);

namespace Avatawork\Paystack;

use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\Admin\AbstractAdminViewRequestHandler;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Symfony\Component\Intl\Currencies;

/**
 * Class SettingsRequestHandler
 *
 * This class handles the request for the Paystack settings page.
 */
#[Route(path: '/settings/payments/paystack', method: RequestMethod::GET)]
class SettingsRequestHandler extends AbstractAdminViewRequestHandler implements
    RequestHandlerInterface
{
    /**
     * SettingsRequestHandler constructor.
     *
     * @param Dispatcher $dispatcher The dispatcher instance.
     * @param PaymentGatewayFactoryInterface $factory The payment gateway
     * factory instance.
     */
    public function __construct(
        private Dispatcher $dispatcher,
        private PaymentGatewayFactoryInterface $factory,
    ) {
    }

    /**
     * Handles the server request and returns the response.
     *
     * @param ServerRequestInterface $request The server request instance.
     * @return ResponseInterface The response instance.
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $currencies = Currencies::getNames();
        $supported = ["USD", "GHS", "NGN", "ZAR", "KES"];

        $currencies = array_filter(
            $currencies,
            fn ($key) => in_array($key, $supported),
            ARRAY_FILTER_USE_KEY
        );

        return new ViewResponse(
            '@paystack/settings.twig',
            [
                'currencies' => $currencies,
            ]
        );
    }
}
