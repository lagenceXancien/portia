<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Ai\Domain\Embedding\VectorStoreInterface;
use Billing\Infrastructure\Currency\RateProviderCollectionInterface;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Billing\Infrastructure\Tax\TaxEngineInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\CurrencyResource;
use Presentation\Response\ViewResponse;
use Presentation\Security\ModelRegistrySecretPolicy;
use Progression\Application\Services\CoachRuntimeAssistantResolver;
use Progression\Application\Services\CoachReadinessMetrics;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\CurrencyCode;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use Shared\Infrastructure\FileSystem\CdnAdapterCollectionInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Intl\Exception\MissingResourceException;

#[Route(path: '/settings', method: RequestMethod::GET)]
#[Route(path: '/settings/web-research', method: RequestMethod::GET)]
#[Route(
    path: '/settings/[general|models|logo|billing|payments|credits|rate-providers|affiliates|tax-engines|openai|cohere|anthropic|xai|ollama|elevenlabs|speechify|falai|luma|stabilityai|gcp|azure|clipdrop|onesignal|serper|searchapi|web-research|mail|smtp|policies|accounts|public-details|recaptcha|appearance|pwa|storage|cdn|embeddings|vector-databases:name]?',
    method: RequestMethod::GET
)]
#[Route(
    path: '/settings/[identity-providers:group]/[google|linkedin|facebook|github:name]?',
    method: RequestMethod::GET
)]
#[Route(
    path: '/settings/[script-tags:group]/[google-analytics|google-tag-manager|intercom|custom:name]?',
    method: RequestMethod::GET
)]
#[Route(
    path: '/settings/[features:group]/[writer|chat|coach|voiceover|video|imagine|visual-studio|composer|rest-api:name]?',
    method: RequestMethod::GET
)]
class SettingsRequestHandler extends AbstractAdminViewRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private PaymentGatewayFactoryInterface $factory,
        private CdnAdapterCollectionInterface $cdnAdapters,
        private RateProviderCollectionInterface $rateProviders,
        private ServiceCollectionInterface $serviceCollection,
        private ModelRegistry $registry,
        private ModelRegistrySecretPolicy $modelRegistrySecretPolicy,
        #[Inject('config.dirs.webroot')]
        private string $webroot,
        #[Inject('option.credit_rate')]
        private array $rates = [],
        private ?CoachReadinessMetrics $coachReadinessMetrics = null,
        private ?CoachRuntimeAssistantResolver $coachRuntimeAssistantResolver = null,
    ) {
    }

    /**
     * @throws MissingResourceException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $name = $request->getAttribute('name');
        $group = $request->getAttribute('group');

        if (!$name && str_ends_with($request->getUri()->getPath(), '/settings/web-research')) {
            $name = 'web-research';
        }

        if (!$name) {
            $name = 'index';
        }

        if ($group) {
            $name = $group . '/' . $name;
        }

        $data = [];
        $currencies = array_filter(
            Currencies::getNames(),
            fn($code) => CurrencyCode::tryFrom($code) !== null,
            ARRAY_FILTER_USE_KEY
        );

        $data['currencies'] = array_map(
            fn($code) => new CurrencyResource($code),
            array_keys($currencies)
        );

        $data['payment_gateways'] = $this->factory;
        $data['cdn_adapters'] = $this->cdnAdapters;
        $data['rate_providers'] = $this->rateProviders;
        $data['vector_stores'] = $this->serviceCollection
            ->ofType(VectorStoreInterface::class);
        $data['tax_engines'] = $this->serviceCollection
            ->ofType(TaxEngineInterface::class);

        $path = $this->webroot . '/app.webmanifest';
        $data['pwa'] = json_decode(
            file_exists($path) ? file_get_contents($path) : '{}'
        );

        if ($name === 'models') {
            $data['services'] = $this->getServices($request);
        }

        if ($name === 'ollama') {
            foreach ($this->registry['directory'] as $service) {
                if (($service['key'] ?? null) !== 'ollama') {
                    continue;
                }

                $data['llm'] = $this->modelRegistrySecretPolicy
                    ->maskService($service);
                break;
            }
        }

        if ($name === 'features/coach' && $this->coachReadinessMetrics instanceof CoachReadinessMetrics) {
            $data['coach_readiness'] = $this->coachReadinessMetrics->snapshot();
        }

        if ($name === 'features/coach' && $this->coachRuntimeAssistantResolver instanceof CoachRuntimeAssistantResolver) {
            $data['coach_runtime'] = $this->coachRuntimeAssistantResolver->diagnostics();
        }

        return new ViewResponse(
            '/templates/admin/settings/' . $name . '.twig',
            $data
        );
    }

    private function getServices(ServerRequestInterface $request): array
    {
        $services = [];
        foreach ($this->registry['directory'] as $service) {
            $service = $this->modelRegistrySecretPolicy->maskService($service);
            $service = $this->normalizeCustomModelTypes($service);
            $models = $service['models'];

            array_walk(
                $models,
                function (&$model) {
                    if (isset($model['rates'])) {
                        array_walk($model['rates'], function (&$rate) {
                            $rate['value'] = $this->rates[$rate['key']] ?? 0;
                        });
                    }
                }
            );
            $models = array_values($models);

            $service['models'] = $models;
            if (isset($service['rates'])) {
                array_walk($service['rates'], function (&$rate) {
                    $rate['value'] = $this->rates[$rate['key']] ?? 0;
                });
            }

            $services[] = $service;
        }

        return $services;
    }

    private function normalizeCustomModelTypes(array $service): array
    {
        if (!($service['custom'] ?? false)) {
            return $service;
        }

        $types = $service['allowed_custom_types'] ?? [];
        if (!in_array('llm', $types, true)) {
            return $service;
        }

        $types[] = 'rerank';
        $service['allowed_custom_types'] = array_values(array_unique($types));

        return $service;
    }
}
