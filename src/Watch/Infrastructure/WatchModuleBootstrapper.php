<?php

declare(strict_types=1);

namespace Watch\Infrastructure;

use Application;
use Gettext\TranslatorFunctions;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\Navigation\Item;
use Shared\Infrastructure\Navigation\Registry;
use Watch\Infrastructure\Bindings\WatchBindings;

final class WatchModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app,
        private Registry $navigation,
    ) {
    }

    public function bootstrap(): void
    {
        (new WatchBindings())->register($this->app);

        if ($this->app->make('option.features.tools.web_monitor.is_enabled')) {
            $label = TranslatorFunctions::getTranslator()
                ->pgettext('nav', 'Routines');
            $this->navigation->item(
                'app.build',
                new Item('/app/routines', $label, 'clock-play'),
            );
        }
    }
}
