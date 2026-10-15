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
        // Stored once, in the language of the first person to open the blog.
        $site->setDescription(__('The Avatawork blog and newsletter.'));
        $site->setConsentText(__('By subscribing, you agree to receive our articles, tutorials and news by email.'));
        $site->setDoubleOptIn(true);
        $this->sites->add($site)->flush();

        return $site;
    }
}
