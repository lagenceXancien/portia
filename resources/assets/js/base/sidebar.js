`use strict`;

export class SidebarController {
    constructor() {
        this.sidebar = document.getElementById('sidebar');
        this.boundShellToggles = false;
    }

    open(key) {
        document.documentElement.dataset.sidebar = true;

        if (this.sidebar) {
            this.sidebar.dataset.key = key;
        }

        this.notifyLayoutChanged();
    }

    close() {
        delete document.documentElement.dataset.sidebar;

        if (this.sidebar) {
            delete this.sidebar.dataset.key;
        }

        this.notifyLayoutChanged();
    }

    toggleCollapsed() {
        const root = document.documentElement;

        if (root.dataset.collapsed) {
            delete root.dataset.collapsed;
            delete localStorage.collapsed;
            this.notifyLayoutChanged();
            return;
        }

        root.dataset.collapsed = true;
        localStorage.collapsed = true;
        this.notifyLayoutChanged();
    }

    notifyLayoutChanged() {
        const dispatch = () => {
            window.dispatchEvent(new Event('resize'));
            window.dispatchEvent(new CustomEvent('avatawork:sidebar-layout-changed', {
                detail: {
                    collapsed: Boolean(document.documentElement.dataset.collapsed),
                    sidebar: Boolean(document.documentElement.dataset.sidebar),
                },
            }));
        };

        requestAnimationFrame(dispatch);
        window.setTimeout(dispatch, 260);
    }

    toggleMobileMenu(menu) {
        if (!menu) {
            return;
        }

        const root = document.documentElement;

        if (root.dataset.mobileMenu === menu) {
            delete root.dataset.mobileMenu;
            return;
        }

        root.dataset.mobileMenu = menu;
    }

    bindShellToggles() {
        if (this.boundShellToggles) {
            return;
        }

        this.boundShellToggles = true;

        document.addEventListener('click', (event) => {
            const collapseToggle = event.target.closest('[data-collapse-sidebar-toggle]');
            if (collapseToggle) {
                if (event.defaultPrevented) {
                    return;
                }

                this.toggleCollapsed();
                return;
            }

            const mobileToggle = event.target.closest('[data-mobile-menu-toggle]');
            if (mobileToggle) {
                this.toggleMobileMenu(mobileToggle.dataset.mobileMenuToggle);
            }
        });
    }
}

/** @type {SidebarController} */
const sc = new SidebarController();
export default sc;
