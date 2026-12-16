<?php

declare(strict_types=1);

namespace User\Infrastructure;

use Application;
use Easy\Container\Attributes\Inject;
use Override;
use Realtime\Application\ConnectionAuthenticatorInterface;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Application\Privacy\PrivacyErasureOrchestrator;
use User\Application\Privacy\PrivacyErasureOrchestratorInterface;
use User\Infrastructure\Realtime\SessionAuthenticator;
use User\Infrastructure\Repositories\DoctrineOrm\UserRepository;
use User\Infrastructure\SSO\IdentityProviderFactory;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;
use User\Infrastructure\SSO\OidcTokenVerifier;
use User\Infrastructure\SSO\OidcTokenVerifierInterface;
use User\Infrastructure\SSO\IdentityProviders\GithubIdentityProvider;
use User\Infrastructure\SSO\IdentityProviders\GoogleIdentityProvider;
use User\Infrastructure\SSO\IdentityProviders\LinkedInIdentityProvider;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) wires every service of the module: repositories, sign-in
 * providers and the way a signed-in browser listens on the event server
 */
class UserModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app,
        private IdentityProviderFactory $factory,
        private ServiceCollectionInterface $services,
        #[Inject('option.google.is_sso_enabled')]
        private bool $isGoogleSSOEnabled = false,
        #[Inject('option.facebook.is_sso_enabled')]
        private bool $isFacebookSSOEnabled = false,
        #[Inject('option.linkedin.is_sso_enabled')]
        private bool $isLinkedInSSOEnabled = false,
        #[Inject('option.github.is_sso_enabled')]
        private bool $isGithubSSOEnabled = false,
    ) {
    }

    #[Override]
    public function bootstrap(): void
    {
        // Register repository implementations
        $this->app->set(
            UserRepositoryInterface::class,
            UserRepository::class
        );
        $this->app->set(
            PrivacyErasureOrchestratorInterface::class,
            PrivacyErasureOrchestrator::class
        );

        // The key is the kind of subscriber: a signed-in browser listens on « user:<person> » (Realtime).
        $this->services->add('session', SessionAuthenticator::class, ConnectionAuthenticatorInterface::class);

        $this->registerIdentityProviderFactory();
    }

    private function registerIdentityProviderFactory(): void
    {
        if ($this->isGoogleSSOEnabled) {
            $this->factory
                ->register(
                    'google',
                    GoogleIdentityProvider::class
                );
        }

        if ($this->isFacebookSSOEnabled) {
            // Fail closed: the current Graph profile contract does not expose
            // an email_verified claim. Re-enable only with provider evidence
            // and a verifier that satisfies AUTH-301.
        }

        if ($this->isLinkedInSSOEnabled) {
            $this->factory->register(
                'linkedin',
                LinkedInIdentityProvider::class
            );
        }

        if ($this->isGithubSSOEnabled) {
            $this->factory->register(
                'github',
                GithubIdentityProvider::class
            );
        }

        $this->app->set(
            IdentityProviderFactoryInterface::class,
            $this->factory
        );
        $this->app->set(
            OidcTokenVerifierInterface::class,
            OidcTokenVerifier::class
        );
    }
}
