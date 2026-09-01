<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Navigation;

use Application;

class Helper
{
    public function __construct(
        private Application $app
    ) {}

    public function applyDefaults(Registry $registry): void
    {
        $r = $registry;
        $app = $this->app;

        // App sections
        $r->section('app.primary');
        $r->section('app.build', p__('nav', 'Build'), true);
        $r->section('app.engagement', p__('nav', 'Engagement'), true);
        $r->section('app.apps', p__('nav', 'Apps'), true);

        $item = new Item('/app', p__('nav', 'Home'), 'home');
        $r->item('app.primary', $item);

        $item = new Item('/app/library', p__('nav', 'Library'), 'library');
        $r->item('app.primary', $item);

        // if ($app->make('option.features.voiceover.is_enabled')) {
        //     $item = new Item('/app/voiceover/voices', p__('nav', 'Voices'), 'circles');
        //     $r->item('app.primary', $item);
        // }

        if (
            $app->make('option.features.chat.is_enabled')
            && $app->make('option.features.chat.custom_assistants.is_enabled')
        ) {
            $item = new Item('/app/sources', p__('nav', 'Sources'), 'file-stack');
            $r->item('app.build', $item);

            $item = new Item('/app/assistants', p__('nav', 'Assistants'), 'user-square-rounded');
            $r->item('app.build', $item);
        }

        $item = new Item('/app/work-folders', p__('nav', 'Dossiers'), 'folders');
        $r->item('app.build', $item);

        $item = new Item('/app/coach', p__('nav', 'Coach'), 'brand-codesandbox');
        $r->item('app.build', $item);

        // Admin sections
        $r->section('admin.primary');
        $r->section('admin.ai', p__('nav', 'AI'), true);
        $r->section('admin.billing', p__('nav', 'Billing'), true);
        $r->section('admin.affiliates', p__('nav', 'Affiliates'), true);
        $r->section('admin.accounts', p__('nav', 'Accounts'), true);
        $r->section('admin.platform', p__('nav', 'Platform'), true);


        $item = new Item('/admin', p__('nav', 'Dashboard'), 'home');
        $r->item('admin.primary', $item);

        $item = new Item('/admin/analytics', p__('nav', 'Analytics'), 'graph');
        $r->item('admin.primary', $item);

        $item = new Item('/admin/categories', p__('nav', 'Categories'), 'category');
        $r->item('admin.primary', $item);


        $item = new Item('/admin/templates', p__('nav', 'Templates'), 'stack');
        $r->item('admin.ai', $item);

        $item = new Item('/admin/assistants', p__('nav', 'Assistants'), 'message-bolt');
        $r->item('admin.ai', $item);

        $item = new Item('/admin/voices', p__('nav', 'Voices'), 'microphone');
        $r->item('admin.ai', $item);

        $item = new Item('/admin/plans', p__('nav', 'Plans'), 'box');
        $r->item('admin.billing', $item);

        $item = new Item('/admin/orders', p__('nav', 'Orders'), 'coins');
        $r->item('admin.billing', $item);

        $item = new Item('/admin/subscriptions', p__('nav', 'Subscriptions'), 'refresh');
        $r->item('admin.billing', $item);

        $item = new Item('/admin/coupons', p__('nav', 'Coupons'), 'rosette-discount');
        $r->item('admin.billing', $item);


        $item = new Item('/admin/affiliates', p__('nav', 'Accounts'), 'affiliate');
        $r->item('admin.affiliates', $item);

        $item = new Item('/admin/affiliates/payouts', p__('nav', 'Payouts'), 'credit-card-pay');
        $r->item('admin.affiliates', $item);


        $item = new Item('/admin/users', p__('nav', 'Users'), 'users');
        $r->item('admin.accounts', $item);

        $item = new Item('/admin/workspaces', p__('nav', 'Workspaces'), 'building');
        $r->item('admin.accounts', $item);


        $item = new Item('/admin/plugins', p__('nav', 'Plugins'), 'puzzle');
        $r->item('admin.platform', $item);

        $item = new Item('/admin/themes', p__('nav', 'Themes'), 'palette');
        $r->item('admin.platform', $item);

        $item = new Item('/admin/settings', p__('nav', 'Settings'), 'settings');
        $r->item('admin.platform', $item);

        $item = new Item('/admin/status', p__('nav', 'Status'), 'broadcast');
        $r->item('admin.platform', $item);

        $item = new Item('/admin/update', p__('nav', 'Update'), 'refresh');
        $r->item('admin.platform', $item);
    }
}
