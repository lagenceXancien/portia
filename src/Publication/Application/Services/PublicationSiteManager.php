<?php

declare(strict_types=1);

namespace Publication\Application\Services;

use Easy\Container\Attributes\Inject;
use Publication\Domain\Entities\PublicationSiteEntity;
use Publication\Domain\Repositories\PublicationSiteRepositoryInterface;

class PublicationSiteManager
{
    public function __construct(
        private PublicationSiteRepositoryInterface $sites,
        #[Inject('option.site.name')]
        private ?string $defaultTitle = null,
    ) {
    }

    public function getOrCreate(): PublicationSiteEntity
    {
        $site = $this->sites->first();
        if ($site instanceof PublicationSiteEntity) {
            return $site;
        }

        $site = new PublicationSiteEntity($this->defaultTitle ?: 'Avatawork');
        $site->setDescription("Le blog et la newsletter d'Avatawork.");
        $site->setConsentText("En vous abonnant, vous acceptez de recevoir nos articles, tutoriels et actualites par e-mail.");
        $site->setDoubleOptIn(true);
        $this->sites->add($site)->flush();

        return $site;
    }
}
