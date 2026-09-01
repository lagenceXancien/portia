`use strict`;

import Alpine from 'alpinejs';
import mask from '@alpinejs/mask'
import sort from '@alpinejs/sort'
import Tooltip from "@ryangjchandler/alpine-tooltip";
import tippy, { delegate } from 'tippy.js';
import 'tippy.js/dist/tippy.css';

import { listView } from './list.js';
import { presetView } from './preset.js';
import { userView } from './user.js';
import { categoryView } from './category.js';
import { planView } from './plan.js';
import { settingsView } from './settings.js';
import { pluginsView } from './plugins.js';
import { pluginView } from './plugin.js';
import { workspaceView } from './workspace.js';
import { subscriptionView } from './subscription.js';
import { planSnapshowView } from './plan-snapshot.js';
import { dashboardView } from './dashboard.js';
import { analyticsView } from './analytics.js';
import { updateView } from './update.js';
import { assistantView } from './assistant.js';
import { voiceView } from './voice.js';
import { payoutView } from './payout.js';
import { couponView } from './coupon.js';
import { orderView } from './order.js';
import { navSectionView } from '../base/nav-section.js';
// Load views
navSectionView();
listView();

dashboardView();
analyticsView();
presetView();
userView();
workspaceView();
categoryView();
planView();
pluginsView();
pluginView();
subscriptionView();
planSnapshowView();
settingsView();
updateView();
assistantView();
voiceView();
payoutView();
couponView();
orderView();

// Call after views are loaded
Alpine.plugin(mask);
Alpine.plugin(sort);
Alpine.plugin(Tooltip.defaultProps({ arrow: false }));
Alpine.start();

// Unify all title attributes with Avatawork tooltip style
initializeAdminTitleTooltips();

window.Alpine = Alpine;

function initializeAdminTitleTooltips() {
    // First pass: convert title to data-tooltip attribute to preserve content
    document.querySelectorAll('[title]:not([x-tooltip])').forEach(el => {
        if (!el.dataset.tooltip) {
            el.dataset.tooltip = el.getAttribute('title');
            el.removeAttribute('title');
        }
    });

    // Apply Tippy.js delegation using data-tooltip
    delegate('[data-tooltip]:not([x-tooltip])', {
        content(reference) {
            return reference.dataset.tooltip;
        },
        arrow: false,
        placement: 'top',
        delay: [200, 0],
    });

    // Also watch for dynamically added elements
    const observer = new MutationObserver((mutations) => {
        mutations.forEach((mutation) => {
            mutation.addedNodes.forEach((node) => {
                if (node.nodeType === 1 && node.hasAttribute('title') && !node.hasAttribute('x-tooltip')) {
                    if (!node.dataset.tooltip) {
                        node.dataset.tooltip = node.getAttribute('title');
                        node.removeAttribute('title');
                    }
                    tippy(node, {
                        content: node.dataset.tooltip,
                        arrow: false,
                        placement: 'top',
                        delay: [200, 0],
                    });
                }
            });
        });
    });

    observer.observe(document.body, {
        childList: true,
        subtree: true,
    });
}
