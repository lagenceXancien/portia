'use strict';

import Alpine from 'alpinejs';

const STORAGE_KEY = 'nav_sections';

function readAll() {
    try {
        return JSON.parse(localStorage.getItem(STORAGE_KEY) || '{}');
    } catch {
        return {};
    }
}

function readState(namespace, key) {
    const id = `${namespace}.${key}`;
    const stored = readAll();

    if (typeof stored[id] === 'boolean') {
        return stored[id];
    }

    return null;
}

function writeState(namespace, key, open) {
    const id = `${namespace}.${key}`;

    try {
        const stored = readAll();
        stored[id] = open;
        localStorage.setItem(STORAGE_KEY, JSON.stringify(stored));
    } catch (error) {
        console.error('Failed to save navigation section state to localStorage:', error);
    }
}

export function navSectionView() {
    Alpine.data('navSection', (namespace, key, defaultOpen = true) => {
        const stored = readState(namespace, key);

        return {
            open: stored !== null ? stored : Boolean(defaultOpen),

            toggle() {
                this.open = !this.open;
                writeState(namespace, key, this.open);
            },
        };
    });
}
