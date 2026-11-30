// @vitest-environment jsdom
import fs from 'node:fs';
import path from 'node:path';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/admin/api.js', () => ({
    default: {
        get: vi.fn(() => Promise.resolve({ data: { members: [] } })),
        post: vi.fn(() => Promise.resolve({ data: { id: 'role-new' } })),
        patch: vi.fn(() => Promise.resolve({ data: {} })),
        delete: vi.fn(() => Promise.resolve({ data: {} })),
    },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn(), defer: vi.fn() },
}));

import Alpine from 'alpinejs';
import { rolesView } from '../../resources/assets/js/admin/roles.js';

const root = path.resolve(__dirname, '../..');
const template = fs.readFileSync(path.join(root, 'resources/views/templates/admin/role.twig'), 'utf8');

function extractBoundTag(idOrPattern) {
    const match = template.match(idOrPattern);
    expect(match, `expected markup matching ${idOrPattern}`).toBeTruthy();
    return match[0];
}

function mountRoleForm(initialArg) {
    const nameInputTag = extractBoundTag(/<input[^>]*id="role-name"[^>]*>/);
    const descTextareaTag = extractBoundTag(/<textarea[^>]*id="role-description"[^>]*><\/textarea>/);
    const viewCheckboxTag = extractBoundTag(/<input[^>]*value="\{\{ module\.view \}\}"[^>]*>/)
        .replaceAll('{{ module.view }}', 'admin.users.view')
        .replaceAll('{{ module.manage }}', 'admin.users.manage');
    const manageCheckboxTag = extractBoundTag(/<input[^>]*value="\{\{ module\.manage \}\}"[^>]*>/)
        .replaceAll('{{ module.view }}', 'admin.users.view')
        .replaceAll('{{ module.manage }}', 'admin.users.manage');
    const sensitiveCheckboxTag = extractBoundTag(/<input[^>]*value="\{\{ action\.key \}\}"[^>]*>/)
        .replaceAll('{{ action.key }}', 'admin.roles.manage');

    document.body.innerHTML = `
        <div id="host" x-data="role(${initialArg})">
            ${nameInputTag}
            ${descTextareaTag}
            ${viewCheckboxTag}
            ${manageCheckboxTag}
            ${sensitiveCheckboxTag}
        </div>
    `;

    const host = document.getElementById('host');
    Alpine.initTree(host);

    return {
        host,
        data: Alpine.$data(host),
        name: document.getElementById('role-name'),
        description: document.getElementById('role-description'),
        view: host.querySelector('input[value="admin.users.view"]'),
        manage: host.querySelector('input[value="admin.users.manage"]'),
        sensitive: host.querySelector('input[value="admin.roles.manage"]'),
    };
}

describe('admin role creation form (/admin/roles/new)', () => {
    beforeAll(() => {
        rolesView();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('uses null (not Twig empty array {}) when role is undefined', () => {
        expect(template).toContain('role({{ (role is defined ? role : null)|json_encode|raw }})');
    });

    it.each(['null', '[]', '{}'])('keeps name, description, manage and sensitive inputs enabled for a new role (%s)', async (initialArg) => {
        const ui = mountRoleForm(initialArg);
        await Alpine.nextTick();

        expect(ui.data.role.is_system).toBe(false);
        expect(ui.name.disabled).toBe(false);
        expect(ui.name.getAttribute('disabled')).toBeNull();
        expect(ui.description.disabled).toBe(false);
        expect(ui.description.getAttribute('disabled')).toBeNull();
        expect(ui.view.disabled).toBe(false);
        expect(ui.manage.disabled).toBe(false);
        expect(ui.sensitive.disabled).toBe(false);

        ui.name.value = 'Équipe support';
        ui.name.dispatchEvent(new Event('input', { bubbles: true }));
        ui.description.value = 'Accès lecture et gestion utilisateurs';
        ui.description.dispatchEvent(new Event('input', { bubbles: true }));
        await Alpine.nextTick();

        expect(ui.data.model.name).toBe('Équipe support');
        expect(ui.data.model.description).toBe('Accès lecture et gestion utilisateurs');

        ui.manage.checked = true;
        ui.manage.dispatchEvent(new Event('change', { bubbles: true }));
        await Alpine.nextTick();

        expect(ui.data.model.permissions).toEqual(expect.arrayContaining(['admin.users.manage', 'admin.users.view']));
        expect(ui.view.disabled).toBe(true);
    });

    it('keeps every field disabled on the system super-administrator role', async () => {
        const ui = mountRoleForm(JSON.stringify({
            id: '0199c0de-0000-7000-8000-000000000000',
            name: 'Super administrateur',
            description: 'Tous les droits',
            is_system: true,
            permissions: [],
        }).replaceAll('"', '&quot;'));
        await Alpine.nextTick();

        expect(ui.data.role.is_system).toBe(true);
        expect(ui.name.disabled).toBe(true);
        expect(ui.description.disabled).toBe(true);
        expect(ui.view.disabled).toBe(true);
        expect(ui.manage.disabled).toBe(true);
        expect(ui.sensitive.disabled).toBe(true);
    });
});
