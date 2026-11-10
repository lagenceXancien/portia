import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { afterEach, describe, expect, it } from 'vitest';

const repo = path.resolve(__dirname, '../..');
const script = path.join(repo, 'scripts/audit-falai-models.js');
const registryPath = path.join(repo, 'config/registry/base.json');
const payloadTest = path.join(repo, 'tests/Unit/Ai/FalAiPayloadBuilderTest.php');

const run = (scriptPath, args = []) => spawnSync(process.execPath, [scriptPath, ...args], { encoding: 'utf8' });

/*
 * The script reads the catalogue next to itself. To feed it a broken card we
 * copy the real script, the real catalogue and the real payload test into a
 * throwaway root, change one card and run it there.
 */
const sandboxes = [];
function runOnEditedRegistry(edit) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'audit-falai-'));
    sandboxes.push(root);
    fs.mkdirSync(path.join(root, 'scripts'));
    fs.mkdirSync(path.join(root, 'config/registry'), { recursive: true });
    fs.mkdirSync(path.join(root, 'tests/Unit/Ai'), { recursive: true });
    fs.copyFileSync(script, path.join(root, 'scripts/audit-falai-models.js'));
    fs.copyFileSync(payloadTest, path.join(root, 'tests/Unit/Ai/FalAiPayloadBuilderTest.php'));

    const registry = JSON.parse(fs.readFileSync(registryPath, 'utf8'));
    const card = key => registry.directory.find(s => s.key === 'falai').models.find(m => m.key === key);
    edit(card);
    fs.writeFileSync(path.join(root, 'config/registry/base.json'), JSON.stringify(registry));

    return run(path.join(root, 'scripts/audit-falai-models.js'));
}

afterEach(() => {
    while (sandboxes.length) {
        fs.rmSync(sandboxes.pop(), { recursive: true, force: true });
    }
});

// Each case spawns node on the whole catalogue: slow on a busy machine.
describe('audit-falai-models.js', { timeout: 30000 }, () => {
    it('passes on the real catalogue, with Nano Banana 2 and 2.1 productized and OK', () => {
        const result = run(script, ['--report']);
        expect(result.status, result.stderr).toBe(0);

        for (const key of ['fal-ai/nano-banana-2', 'google/nano-banana-2.1']) {
            const row = result.stdout.split('\n').find(line => line.split('|')[1]?.trim() === key);
            expect(row, key).toBeDefined();
            expect(row.split('|')[0].trim(), key).toBe('OK');
        }
    });

    it('rejects a release month that is not YYYY-MM', () => {
        const result = runOnEditedRegistry(card => {
            card('fal-ai/nano-banana-2').config.product.released = '2026-13';
        });
        expect(result.status).toBe(1);
        expect(result.stderr).toContain('fal-ai/nano-banana-2 config.product.released must be YYYY-MM');
    });

    it('names each offered image or video card that lacks its maker, family or release month', () => {
        const result = runOnEditedRegistry(card => {
            delete card('kling/v4').config.product.brand;
            delete card('minimax/h3').config.product.released;
            delete card('alibaba/wan-3.0').config.product;
        });
        expect(result.status).toBe(1);
        expect(result.stderr).toContain('kling/v4 needs config.product.brand');
        expect(result.stderr).toContain('minimax/h3 needs config.product.released');
        for (const field of ['brand', 'family', 'released']) {
            expect(result.stderr).toContain(`alibaba/wan-3.0 needs config.product.${field}`);
        }
    });

    it('lets a retired card go without them', () => {
        const result = runOnEditedRegistry(card => {
            const wan = card('alibaba/wan-3.0');
            wan.attributes = { ...(wan.attributes || {}), deprecated: true };
            delete wan.config.product.released;
        });
        expect(result.stderr).not.toContain('alibaba/wan-3.0 needs');
        expect(result.status, result.stderr).toBe(0);
    });

    it('rejects a blank maker, even on a retired card', () => {
        const result = runOnEditedRegistry(card => {
            const wan = card('alibaba/wan-3.0');
            wan.attributes = { ...(wan.attributes || {}), deprecated: true };
            wan.config.product.brand = '  ';
        });
        expect(result.status).toBe(1);
        expect(result.stderr).toContain('alibaba/wan-3.0 config.product.brand must be a non-empty string');
    });

    it('rejects a blank version', () => {
        const result = runOnEditedRegistry(card => {
            card('google/nano-banana-2.1').config.product.version = '  ';
        });
        expect(result.status).toBe(1);
        expect(result.stderr).toContain('google/nano-banana-2.1 config.product.version must be a non-empty string');
    });
});
