#!/usr/bin/env node

import { readFile, readdir } from 'node:fs/promises';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

import {
    verifyComposerManifestLock,
    verifyNpmManifestLock,
} from './generate-sbom.mjs';

function compareStrings(left, right) {
    return left < right ? -1 : left > right ? 1 : 0;
}

async function readJson(filePath) {
    return JSON.parse(await readFile(filePath, 'utf8'));
}

export function validateWorkflowPins(workflowText, policy, sourceName = 'workflow') {
    const errors = [];
    const observedActions = new Set();
    const usesPattern = /^\s*uses:\s*([^\s#]+)(?:\s+#\s*(.+?))?\s*$/gm;
    let match;

    while ((match = usesPattern.exec(workflowText)) !== null) {
        const reference = match[1];
        const versionComment = match[2]?.trim();

        if (reference.startsWith('./')) {
            continue;
        }
        if (reference.startsWith('docker://')) {
            if (!/@sha256:[a-f0-9]{64}$/.test(reference)) {
                errors.push(`${sourceName}: container action ${reference} is not pinned by SHA-256 digest.`);
            }
            continue;
        }

        const actionMatch = reference.match(/^([^@]+)@([a-f0-9]{40})$/);
        if (!actionMatch) {
            errors.push(`${sourceName}: external action ${reference} is not pinned to a lowercase 40-character commit SHA.`);
            continue;
        }

        const [, actionName, sha] = actionMatch;
        const expected = policy?.actions?.[actionName];
        observedActions.add(actionName);
        if (!expected) {
            errors.push(`${sourceName}: action ${actionName} is absent from scripts/supply-chain-policy.json.`);
            continue;
        }
        if (sha !== expected.sha) {
            errors.push(`${sourceName}: action ${actionName} SHA differs from the reviewed policy.`);
        }
        if (versionComment !== expected.version) {
            errors.push(`${sourceName}: action ${actionName} must carry the exact version comment "# ${expected.version}".`);
        }
    }

    return { errors, observedActions };
}

/**
 * A workflow never writes to the repository or its issues unless the policy
 * lists the file with the scopes reviewed for it (C2-12: the scheduled scan
 * alert opens an issue, nothing else).
 *
 * @param {string} workflowText
 * @param {string} sourceName
 * @param {string[]} reviewedWrites write scopes reviewed for this workflow in the policy
 */
export function validateWorkflowSecurity(workflowText, sourceName, reviewedWrites = []) {
    const errors = [];
    if (/^\s*pull_request_target\s*:/m.test(workflowText)) {
        errors.push(`${sourceName}: pull_request_target is forbidden for the repository CI workflow.`);
    }
    if (/^\s*permissions\s*:\s*write-all\s*$/m.test(workflowText)) {
        errors.push(`${sourceName}: permissions: write-all is forbidden.`);
    }
    const writePattern = /^\s*(contents|actions|checks|deployments|id-token|issues|packages|pull-requests|security-events|statuses)\s*:\s*write\s*$/gm;
    for (const [, scope] of workflowText.matchAll(writePattern)) {
        if (!reviewedWrites.includes(scope)) {
            errors.push(`${sourceName}: write permission "${scope}" requires an explicit policy review.`);
        }
    }
    if (!/^permissions:\s*\r?\n\s+contents:\s*read\s*$/m.test(workflowText)) {
        errors.push(`${sourceName}: top-level permissions must be limited to contents: read.`);
    }
    const checkoutCount = (workflowText.match(/^\s*uses:\s*actions\/checkout@[a-f0-9]{40}/gm) ?? []).length;
    const credentialOptOutCount = (workflowText.match(/^\s*persist-credentials:\s*false\s*$/gm) ?? []).length;
    if (credentialOptOutCount < checkoutCount) {
        errors.push(`${sourceName}: every checkout must disable persisted credentials.`);
    }
    if (/\b(?:curl|wget)\b/.test(workflowText)
        && !/sha256sum\s+--check\s+--strict/.test(workflowText)) {
        errors.push(`${sourceName}: downloaded executable/archive is not followed by a strict SHA-256 verification gate.`);
    }

    return errors;
}

function validateNpmPackageIntegrity(npmLock) {
    const errors = [];
    for (const [installPath, packageData] of Object.entries(npmLock?.packages ?? {})) {
        if (installPath === '' || packageData.link === true) {
            continue;
        }
        if (typeof packageData.version !== 'string' || packageData.version === '') {
            errors.push(`package-lock.json entry ${installPath} has no version.`);
        }
        if (typeof packageData.resolved === 'string'
            && packageData.resolved.includes('registry.npmjs.org')
            && !/^sha(?:1|256|384|512)-[A-Za-z0-9+/]+={0,2}(?:\s|$)/.test(packageData.integrity ?? '')) {
            errors.push(`package-lock.json registry entry ${installPath} has no supported integrity digest.`);
        }
    }

    return errors;
}

const PINNED_IMAGE = /^(?<name>[a-z0-9][a-z0-9._\/-]*):(?<tag>[A-Za-z0-9_][A-Za-z0-9_.-]{0,127})@sha256:[a-f0-9]{64}$/;

/**
 * Every container image referenced by a Dockerfile (FROM, COPY --from) or a
 * Compose file (image:) must carry a precise tag and a sha256 digest so that
 * builds are reproducible and image scans stay meaningful (US-019).
 *
 * @param {string} text file content
 * @param {string} sourceName repository-relative file name
 * @returns {{errors: string[], images: string[]}}
 */
export function validateImagePins(text, sourceName) {
    const errors = [];
    const images = [];
    const stages = new Set(
        [...text.matchAll(/^\s*FROM\s+\S+\s+AS\s+(\S+)/gim)].map(match => match[1].toLowerCase()),
    );
    const references = [
        ...[...text.matchAll(/^\s*FROM\s+(?:--platform=\S+\s+)?(\S+)/gim)].map(match => match[1]),
        ...[...text.matchAll(/^\s*COPY\s+(?:--[a-z]+=\S+\s+)*--from=(\S+)/gim)].map(match => match[1]),
        ...[...text.matchAll(/^\s*image:\s*["']?([^\s"'#]+)/gm)].map(match => match[1]),
    ];

    for (const reference of references) {
        if (stages.has(reference.toLowerCase())) {
            continue;
        }
        const match = reference.match(PINNED_IMAGE);
        if (!match) {
            errors.push(`${sourceName}: image ${reference} is not pinned by a precise tag and a sha256 digest.`);
            continue;
        }
        if (match.groups.tag === 'latest') {
            errors.push(`${sourceName}: image ${reference} uses the floating "latest" tag.`);
            continue;
        }
        images.push(reference);
    }

    return { errors, images: [...new Set(images)].sort(compareStrings) };
}

/**
 * Service containers of a workflow are pinned like any other image, and an
 * image that also exists in the Dockerfile or the Compose files must be the
 * very same one: the CI database is the production database (US-058).
 *
 * @param {string} workflowText workflow content
 * @param {string} sourceName repository-relative file name
 * @param {string[]} referenceImages pinned images of the Dockerfile and Compose files
 * @returns {{errors: string[], images: string[]}}
 */
export function validateWorkflowServiceImages(workflowText, sourceName = 'workflow', referenceImages = []) {
    // "image:" of a service container, and "<NAME>_IMAGE:" variables used by
    // "docker run" steps.
    const imageLines = [
        ...[...workflowText.matchAll(/^\s*image:.*$/gm)].map(match => match[0]),
        ...[...workflowText.matchAll(/^\s*[A-Z][A-Z0-9_]*_IMAGE:\s*(.*)$/gm)].map(match => `image: ${match[1]}`),
    ].join('\n');
    const result = validateImagePins(imageLines, sourceName);
    const errors = [...result.errors];
    const imageName = reference => reference.slice(0, reference.indexOf(':'));

    for (const image of result.images) {
        const references = referenceImages.filter(reference => imageName(reference) === imageName(image));
        if (references.length > 0 && !references.includes(image)) {
            errors.push(`${sourceName}: image ${image} differs from ${references.join(', ')} used by the Dockerfile or Compose files.`);
        }
    }

    return { errors, images: result.images };
}

function validateDependabotConfiguration(dependabotText) {
    const observed = [...dependabotText.matchAll(/^\s*-\s+package-ecosystem:\s*([^\s#]+)\s*$/gm)]
        .map(match => match[1]);
    const expected = ['composer', 'docker', 'docker-compose', 'github-actions', 'npm'];
    const actual = [...new Set(observed)].sort(compareStrings);

    return JSON.stringify(actual) === JSON.stringify(expected)
        ? []
        : [`dependabot.yml must cover exactly ${expected.join(', ')}; found ${actual.join(', ') || 'none'}.`];
}

function validatePolicy(policy) {
    const errors = [];
    if (policy?.schemaVersion !== 1) {
        errors.push('supply-chain-policy.json schemaVersion must be 1.');
    }
    for (const [actionName, pin] of Object.entries(policy?.actions ?? {})) {
        if (!/^[a-f0-9]{40}$/.test(pin?.sha ?? '')) {
            errors.push(`Policy action ${actionName} does not use a full lowercase commit SHA.`);
        }
        if (!/^(?:v)?\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/.test(pin?.version ?? '')) {
            errors.push(`Policy action ${actionName} has no auditable semantic version comment.`);
        }
    }
    for (const [runtime, version] of Object.entries(policy?.runtimes ?? {})) {
        if (!/^\d+\.\d+\.\d+$/.test(version)) {
            errors.push(`Policy runtime ${runtime} must use an exact three-part version.`);
        }
    }
    const gitleaks = policy?.verifiedArchives?.['gitleaks-linux-x64'];
    if (!/^\d+\.\d+\.\d+$/.test(gitleaks?.version ?? '') || !/^[a-f0-9]{64}$/.test(gitleaks?.sha256 ?? '')) {
        errors.push('Gitleaks policy must pin an exact version and lowercase SHA-256 archive digest.');
    }

    return errors;
}

function requireWorkflowEvidence(workflowText, policy) {
    const errors = [];
    const requiredSnippets = [
        'composer validate --strict --no-check-publish',
        'composer audit --locked --abandoned=report --format=json',
        'npm audit --package-lock-only --ignore-scripts --audit-level=high --json',
        'npm audit --package-lock-only --ignore-scripts --omit=dev --audit-level=high --json',
        'node scripts/verify-supply-chain.mjs',
        'node scripts/static-debt-gate.mjs --check',
        'node scripts/generate-sbom.mjs --output var/reports/avatawork.cdx.json',
        'node scripts/generate-sbom.mjs --validate var/reports/avatawork.cdx.json',
        'php bin/sync-openapi-routes.php --check',
        '/tmp/gitleaks git',
        '--log-opts="--all"',
        'fetch-depth: 0',
        'scope=complete reachable git history (--all)',
        'avatawork.cdx.json',
    ];

    for (const snippet of requiredSnippets) {
        if (!workflowText.includes(snippet)) {
            errors.push(`ci.yml is missing required supply-chain gate: ${snippet}`);
        }
    }

    const gitleaks = policy.verifiedArchives['gitleaks-linux-x64'];
    if (!workflowText.includes(`GITLEAKS_VERSION: ${gitleaks.version}`)) {
        errors.push('ci.yml Gitleaks version differs from the reviewed policy.');
    }
    if (!workflowText.includes(`GITLEAKS_LINUX_X64_SHA256: ${gitleaks.sha256}`)) {
        errors.push('ci.yml Gitleaks SHA-256 differs from the reviewed policy.');
    }
    if (!workflowText.includes(`tools: composer:${policy.runtimes.composer}`)) {
        errors.push('ci.yml Composer runtime differs from the reviewed policy.');
    }
    if (!workflowText.includes(`node-version: ${policy.runtimes.node}`)) {
        errors.push('ci.yml Node runtime differs from the reviewed policy.');
    }

    return errors;
}

export async function verifyRepositorySupplyChain(rootDirectory = process.cwd()) {
    const locations = {
        composerManifest: path.join(rootDirectory, 'composer.json'),
        composerLock: path.join(rootDirectory, 'composer.lock'),
        npmManifest: path.join(rootDirectory, 'package.json'),
        npmLock: path.join(rootDirectory, 'package-lock.json'),
        policy: path.join(rootDirectory, 'scripts', 'supply-chain-policy.json'),
        dependabot: path.join(rootDirectory, '.github', 'dependabot.yml'),
        workflows: path.join(rootDirectory, '.github', 'workflows'),
        // docker/ci/Dockerfile pins the images the CI uses alone (C2-13).
        imageFiles: ['Dockerfile', 'docker-compose.yml', 'docker-compose.override.yml', 'docker/ci/Dockerfile']
            .map(name => ({ name, filePath: path.join(rootDirectory, name) })),
    };
    const [composerManifest, composerLock, npmManifest, npmLock, policy, dependabotText, workflowNames] = await Promise.all([
        readJson(locations.composerManifest),
        readJson(locations.composerLock),
        readJson(locations.npmManifest),
        readJson(locations.npmLock),
        readJson(locations.policy),
        readFile(locations.dependabot, 'utf8'),
        readdir(locations.workflows),
    ]);

    const workflowFiles = workflowNames
        .filter(name => /\.ya?ml$/i.test(name))
        .sort(compareStrings);
    const workflowEntries = await Promise.all(workflowFiles.map(async name => ({
        name,
        text: await readFile(path.join(locations.workflows, name), 'utf8'),
    })));
    const allWorkflowText = workflowEntries.map(entry => entry.text).join('\n');
    const imagePins = { errors: [], images: [] };
    for (const imageFile of locations.imageFiles) {
        const result = validateImagePins(await readFile(imageFile.filePath, 'utf8'), imageFile.name);
        imagePins.errors.push(...result.errors);
        imagePins.images.push(...result.images);
    }
    imagePins.images = [...new Set(imagePins.images)].sort(compareStrings);
    const errors = [
        ...validatePolicy(policy),
        ...verifyComposerManifestLock(composerManifest, composerLock),
        ...verifyNpmManifestLock(npmManifest, npmLock),
        ...validateNpmPackageIntegrity(npmLock),
        ...validateDependabotConfiguration(dependabotText),
        ...requireWorkflowEvidence(allWorkflowText, policy),
        ...imagePins.errors,
    ];
    const observedActions = new Set();

    const workflowImages = new Set();

    for (const workflow of workflowEntries) {
        const pinResult = validateWorkflowPins(workflow.text, policy, `.github/workflows/${workflow.name}`);
        const serviceImages = validateWorkflowServiceImages(
            workflow.text,
            `.github/workflows/${workflow.name}`,
            imagePins.images,
        );
        errors.push(
            ...pinResult.errors,
            ...validateWorkflowSecurity(
                workflow.text,
                `.github/workflows/${workflow.name}`,
                policy.reviewedWritePermissions?.[workflow.name] ?? [],
            ),
            ...serviceImages.errors,
        );
        for (const image of serviceImages.images) {
            workflowImages.add(image);
        }
        for (const actionName of pinResult.observedActions) {
            observedActions.add(actionName);
        }
    }

    for (const actionName of Object.keys(policy.actions).sort(compareStrings)) {
        if (!observedActions.has(actionName)) {
            errors.push(`Reviewed policy action ${actionName} is not used by any workflow.`);
        }
    }

    const report = {
        status: errors.length === 0 ? 'pass' : 'fail',
        checks: {
            composerPackages: (composerLock.packages?.length ?? 0) + (composerLock['packages-dev']?.length ?? 0),
            npmPackages: Math.max(0, Object.keys(npmLock.packages ?? {}).length - 1),
            workflowFiles,
            pinnedActions: [...observedActions].sort(compareStrings),
            dependabotEcosystems: ['composer', 'docker', 'docker-compose', 'github-actions', 'npm'],
            pinnedImages: imagePins.images,
            workflowServiceImages: [...workflowImages].sort(compareStrings),
        },
        errors: [...new Set(errors)].sort(compareStrings),
    };

    return report;
}

async function main() {
    const rootArgumentIndex = process.argv.indexOf('--root');
    if (process.argv.length > 2 && rootArgumentIndex === -1) {
        throw new Error('Only --root <path> is supported.');
    }
    const rootDirectory = rootArgumentIndex === -1
        ? process.cwd()
        : path.resolve(process.argv[rootArgumentIndex + 1] ?? '');
    if (rootArgumentIndex !== -1 && !process.argv[rootArgumentIndex + 1]) {
        throw new Error('--root requires a path.');
    }

    const report = await verifyRepositorySupplyChain(rootDirectory);
    process.stdout.write(`${JSON.stringify(report, null, 2)}\n`);
    if (report.errors.length > 0) {
        process.exitCode = 1;
    }
}

const invokedAsScript = process.argv[1]
    && import.meta.url === pathToFileURL(path.resolve(process.argv[1])).href;

if (invokedAsScript) {
    main().catch(error => {
        process.stderr.write(`${error.message}\n`);
        process.exitCode = 1;
    });
}
