import { readFile } from 'node:fs/promises';
import path from 'node:path';

import { beforeAll, describe, expect, it } from 'vitest';

import {
    generateBomFromFiles,
    serializeBom,
    validateBom,
    verifyNpmManifestLock,
} from '../../scripts/generate-sbom.mjs';
import {
    validateWorkflowPins,
    validateWorkflowServiceImages,
} from '../../scripts/verify-supply-chain.mjs';

const repositoryRoot = path.resolve(import.meta.dirname, '../..');

describe('deterministic CycloneDX lockfile SBOM', () => {
    let bom;

    beforeAll(async () => {
        bom = await generateBomFromFiles(repositoryRoot);
    });

    it('generates byte-for-byte identical output from unchanged lockfiles', async () => {
        const regenerated = await generateBomFromFiles(repositoryRoot);

        expect(serializeBom(regenerated)).toBe(serializeBom(bom));
    });

    it('contains one valid dependency graph node for every component and the root', () => {
        expect(validateBom(bom)).toEqual([]);
        expect(bom.$schema).toBe('http://cyclonedx.org/schema/bom-1.7.schema.json');
        expect(bom.dependencies).toHaveLength(bom.components.length + 1);
        expect(bom.metadata.component).toMatchObject({
            name: 'avatawork',
            version: '5.1.0',
            purl: 'pkg:generic/avatawork@5.1.0',
        });
        expect(bom).not.toHaveProperty('serialNumber');
        expect(bom.metadata).not.toHaveProperty('timestamp');
    });

    it('represents both Composer and npm packages with package URLs and lock integrity', () => {
        const composerComponent = bom.components.find(component => component.purl.startsWith('pkg:composer/psr/log@'));
        const npmComponent = bom.components.find(component => component.purl.startsWith('pkg:npm/react@'));

        expect(composerComponent).toMatchObject({
            group: 'psr',
            name: 'log',
            scope: 'required',
        });
        expect(npmComponent).toMatchObject({
            name: 'react',
            scope: 'required',
        });
        expect(npmComponent.hashes?.some(hash => hash.alg === 'SHA-512')).toBe(true);
    });

    it('detects package.json and package-lock.json root drift', async () => {
        const [manifest, lock] = await Promise.all([
            readFile(path.join(repositoryRoot, 'package.json'), 'utf8').then(JSON.parse),
            readFile(path.join(repositoryRoot, 'package-lock.json'), 'utf8').then(JSON.parse),
        ]);
        manifest.dependencies.react = '^0.0.0';

        expect(verifyNpmManifestLock(manifest, lock)).toContain(
            'package.json dependencies differs from package-lock.json packages[""] dependencies.'
        );
    });

    it('rejects nondeterministic SBOM metadata', () => {
        const changed = structuredClone(bom);
        changed.metadata.timestamp = '2026-07-15T00:00:00Z';

        expect(validateBom(changed)).toContain(
            'metadata.timestamp is forbidden because this SBOM must be byte-for-byte reproducible.'
        );
    });
});

describe('GitHub Actions supply-chain policy', () => {
    const policy = {
        actions: {
            'actions/checkout': {
                sha: '9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0',
                version: 'v7.0.0',
            },
        },
    };

    it('accepts a reviewed full SHA with its exact version comment', () => {
        const workflow = '    uses: actions/checkout@9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0 # v7.0.0\n';

        expect(validateWorkflowPins(workflow, policy).errors).toEqual([]);
    });

    it('rejects mutable tags and missing version comments', () => {
        const mutable = '    uses: actions/checkout@v4\n';
        const undocumented = '    uses: actions/checkout@9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0\n';

        expect(validateWorkflowPins(mutable, policy).errors[0]).toContain('not pinned');
        expect(validateWorkflowPins(undocumented, policy).errors[0]).toContain('version comment');
    });

    it('requires service containers to use immutable digests', () => {
        const pinned = '      image: mysql:8.4.10@sha256:ef9038553b7ea407704f16770e407ffd32f5566f125d0d94f63ff736af1d43f8\n';
        const mutable = '      image: mysql:8.4\n';

        expect(validateWorkflowServiceImages(pinned)).toEqual([]);
        expect(validateWorkflowServiceImages(mutable)[0]).toContain(
            'not pinned by SHA-256 digest',
        );
    });
});
