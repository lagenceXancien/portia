<?php

declare(strict_types=1);

namespace Avatawork\Paystack;

use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Easy\Router\Mapper\AttributeMapper;
use Plugin\Domain\Context;
use Plugin\Domain\PluginInterface;
use Twig\Loader\FilesystemLoader;

class Plugin implements PluginInterface
{
    /**
     * Plugin constructor.
     *
     * @param PaymentGatewayFactoryInterface $factory The payment gateway factory.
     * @param FilesystemLoader $loader The Twig filesystem loader.
     * @param AttributeMapper $mapper The route attribute mapper.
     */
    public function __construct(
        private PaymentGatewayFactoryInterface $factory,
        private FilesystemLoader $loader,
        private AttributeMapper $mapper
    ) {
    }

    /**
     * Bootstraps the Paystack payment gateway plugin.
     *
     * @param Context $context The plugin context.
     * @return void
     */
    public function boot(Context $context): void
    {
        // Add the Paystack payment gateway template path
        $this->loader->addPath(__DIR__, 'paystack');

        // Register the Paystack payment gateway
        $this->factory->register(
            Paystack::LOOKUP_KEY,
            Paystack::class
        );

        // Add the Paystack payment gateway routes
        $this->mapper->addPath(__DIR__);
    }
}
