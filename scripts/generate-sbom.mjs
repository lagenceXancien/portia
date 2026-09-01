#!/usr/bin/env node

import { createHash } from 'node:crypto';
import { mkdir, readFile, rename, rm, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const CYCLONEDX_SPEC_VERSION = '1.7';
const GENERATOR_VERSION = '1.0.0';
const SUPPORTED_INTEGRITY_ALGORITHMS = new Map([
    ['sha1', 'SHA-1'],
    ['sha256', 'SHA-256'],
    ['sha384', 'SHA-384'],
    ['sha512', 'SHA-512'],
]);

function compareStrings(left, right) {
    return left < right ? -1 : left > right ? 1 : 0;
}

function sortedUnique(values) {
    return [...new Set(values)].sort(compareStrings);
}

function sha256(value) {
    return createHash('sha256').update(value).digest('hex');
}

function encodePurlSegment(value) {
    return encodeURIComponent(String(value));
}

function composerPurl(name, version) {
    const [namespace, packageName] = String(name).split('/', 2);

    if (!namespace || !packageName || !version) {
        throw new Error(`Invalid Composer package identity: ${name}@${version ?? ''}`);
    }

    return `pkg:composer/${encodePurlSegment(namespace)}/${encodePurlSegment(packageName)}@${encodePurlSegment(version)}`;
}

function npmPurl(name, version) {
    if (!name || !version) {
        throw new Error(`Invalid npm package identity: ${name ?? ''}@${version ?? ''}`);
    }

    if (name.startsWith('@')) {
        const [scope, packageName] = name.split('/', 2);
        if (!scope || !packageName) {
            throw new Error(`Invalid scoped npm package name: ${name}`);
        }

        return `pkg:npm/${encodePurlSegment(scope)}/${encodePurlSegment(packageName)}@${encodePurlSegment(version)}`;
    }

    return `pkg:npm/${encodePurlSegment(name)}@${encodePurlSegment(version)}`;
}

function packageNameFromInstallPath(installPath) {
    const marker = 'node_modules/';
    const markerIndex = installPath.lastIndexOf(marker);
    const tail = installPath.slice(markerIndex === -1 ? 0 : markerIndex + marker.length);
    const segments = tail.split('/');

    return segments[0]?.startsWith('@')
        ? segments.slice(0, 2).join('/')
        : segments[0];
}

function componentLicenses(value) {
    const licenses = Array.isArray(value) ? value : value ? [value] : [];
    const names = sortedUnique(licenses.filter(item => typeof item === 'string' && item.trim()).map(item => item.trim()));

    return names.length > 0
        ? names.map(name => ({ license: { name } }))
        : undefined;
}

function integrityHashes(integrity) {
    if (typeof integrity !== 'string' || integrity.trim() === '') {
        return undefined;
    }

    const hashes = [];
    for (const token of integrity.trim().split(/\s+/)) {
        const separator = token.indexOf('-');
        if (separator === -1) {
            continue;
        }

        const algorithm = token.slice(0, separator).toLowerCase();
        const encoded = token.slice(separator + 1).split('?')[0];
        const cycloneAlgorithm = SUPPORTED_INTEGRITY_ALGORITHMS.get(algorithm);
        if (!cycloneAlgorithm || !/^[A-Za-z0-9+/]+={0,2}$/.test(encoded)) {
            continue;
        }

        const bytes = Buffer.from(encoded, 'base64');
        const expectedLengths = { sha1: 20, sha256: 32, sha384: 48, sha512: 64 };
        if (bytes.length !== expectedLengths[algorithm]) {
            continue;
        }

        hashes.push({ alg: cycloneAlgorithm, content: bytes.toString('hex') });
    }

    hashes.sort((left, right) => compareStrings(`${left.alg}:${left.content}`, `${right.alg}:${right.content}`));
    return hashes.length > 0 ? hashes : undefined;
}

function composerArtifactHashes(packageData) {
    const value = packageData?.dist?.shasum;
    if (typeof value !== 'string' || !/^[a-fA-F0-9]+$/.test(value)) {
        return undefined;
    }

    const algorithms = new Map([
        [40, 'SHA-1'],
        [64, 'SHA-256'],
        [96, 'SHA-384'],
        [128, 'SHA-512'],
    ]);
    const algorithm = algorithms.get(value.length);

    return algorithm ? [{ alg: algorithm, content: value.toLowerCase() }] : undefined;
}

function resolveNpmDependencyPath(packages, fromPath, dependencyName) {
    let currentPath = fromPath;

    while (currentPath) {
        const candidate = `${currentPath}/node_modules/${dependencyName}`;
        if (Object.hasOwn(packages, candidate)) {
            return candidate;
        }

        const parentMarker = currentPath.lastIndexOf('/node_modules/');
        if (parentMarker === -1) {
            break;
        }
        currentPath = currentPath.slice(0, parentMarker);
    }

    const rootCandidate = `node_modules/${dependencyName}`;
    return Object.hasOwn(packages, rootCandidate) ? rootCandidate : undefined;
}

function normalizeDependencySection(value) {
    if (!value || typeof value !== 'object' || Array.isArray(value)) {
        return {};
    }

    return Object.fromEntries(Object.entries(value).sort(([left], [right]) => compareStrings(left, right)));
}

export function verifyNpmManifestLock(npmManifest, npmLock) {
    const errors = [];
    const root = npmLock?.packages?.[''];

    if (npmLock?.lockfileVersion !== 3) {
        errors.push(`package-lock.json must use lockfileVersion 3 (found ${npmLock?.lockfileVersion ?? 'missing'}).`);
    }
    if (!root || typeof root !== 'object') {
        errors.push('package-lock.json does not contain the root packages[""] entry.');
        return errors;
    }

    for (const field of ['name', 'version']) {
        if ((npmManifest?.[field] ?? null) !== (root[field] ?? null)) {
            errors.push(`package.json ${field} does not match package-lock.json root ${field}.`);
        }
    }

    for (const section of ['dependencies', 'devDependencies', 'optionalDependencies', 'peerDependencies']) {
        const manifestValue = normalizeDependencySection(npmManifest?.[section]);
        const lockValue = normalizeDependencySection(root?.[section]);
        if (JSON.stringify(manifestValue) !== JSON.stringify(lockValue)) {
            errors.push(`package.json ${section} differs from package-lock.json packages[""] ${section}.`);
        }
    }

    return errors;
}

export function verifyComposerManifestLock(composerManifest, composerLock) {
    const errors = [];
    const productionPackages = Array.isArray(composerLock?.packages) ? composerLock.packages : [];
    const developmentPackages = Array.isArray(composerLock?.['packages-dev']) ? composerLock['packages-dev'] : [];
    const lockedNames = new Set([...productionPackages, ...developmentPackages].map(item => item?.name).filter(Boolean));
    const platformPackage = name => name === 'php'
        || name === 'hhvm'
        || name.startsWith('ext-')
        || name.startsWith('lib-')
        || name.startsWith('composer-');

    if (!/^[a-f0-9]{32}$/i.test(composerLock?.['content-hash'] ?? '')) {
        errors.push('composer.lock content-hash is missing or malformed.');
    }

    const seenNames = new Set();
    for (const packageData of [...productionPackages, ...developmentPackages]) {
        if (!packageData?.name || !packageData?.version) {
            errors.push('composer.lock contains a package without a name or version.');
            continue;
        }
        if (seenNames.has(packageData.name)) {
            errors.push(`composer.lock contains duplicate package ${packageData.name}.`);
        }
        seenNames.add(packageData.name);
    }

    for (const section of ['require', 'require-dev']) {
        for (const name of Object.keys(composerManifest?.[section] ?? {})) {
            if (!platformPackage(name) && !lockedNames.has(name)) {
                errors.push(`composer.json ${section} package ${name} is absent from composer.lock.`);
            }
        }
    }

    return errors;
}

function buildComposerComponents(composerLock) {
    const packageGroups = [
        ...(composerLock.packages ?? []).map(packageData => ({ packageData, development: false })),
        ...(composerLock['packages-dev'] ?? []).map(packageData => ({ packageData, development: true })),
    ];
    const referencesByName = new Map();
    const components = [];

    for (const { packageData, development } of packageGroups) {
        const purl = composerPurl(packageData.name, packageData.version);
        const [group, packageName] = packageData.name.split('/', 2);
        const component = {
            type: 'library',
            'bom-ref': purl,
            group,
            name: packageName,
            version: packageData.version,
            ...(componentLicenses(packageData.license) ? { licenses: componentLicenses(packageData.license) } : {}),
            ...(composerArtifactHashes(packageData) ? { hashes: composerArtifactHashes(packageData) } : {}),
            purl,
            scope: development ? 'optional' : 'required',
            properties: [
                { name: 'avatawork:ecosystem', value: 'composer' },
                { name: 'avatawork:development-dependency', value: development ? 'true' : 'false' },
            ],
        };

        referencesByName.set(packageData.name, purl);
        components.push(component);
    }

    const dependencies = packageGroups.map(({ packageData }) => ({
        ref: referencesByName.get(packageData.name),
        dependsOn: sortedUnique(
            Object.keys(packageData.require ?? {})
                .map(name => referencesByName.get(name))
                .filter(Boolean)
        ),
    }));

    return { components, dependencies, referencesByName };
}

function buildNpmComponents(npmLock) {
    const packages = npmLock.packages ?? {};
    const packageRows = Object.entries(packages)
        .filter(([installPath]) => installPath !== '')
        .map(([installPath, packageData]) => {
            const name = packageData.name || packageNameFromInstallPath(installPath);
            const purl = npmPurl(name, packageData.version);
            return { installPath, packageData, name, purl };
        });

    const purlCounts = new Map();
    for (const row of packageRows) {
        purlCounts.set(row.purl, (purlCounts.get(row.purl) ?? 0) + 1);
    }

    const referencesByPath = new Map();
    for (const row of packageRows) {
        const duplicateQualifier = purlCounts.get(row.purl) > 1
            ? `?package_path=${encodePurlSegment(row.installPath)}`
            : '';
        referencesByPath.set(row.installPath, `${row.purl}${duplicateQualifier}`);
    }

    const components = packageRows.map(({ installPath, packageData, name, purl }) => {
        const [group, unscopedName] = name.startsWith('@') ? name.split('/', 2) : [undefined, name];
        const licenses = componentLicenses(packageData.license);
        const hashes = integrityHashes(packageData.integrity);

        return {
            type: 'library',
            'bom-ref': referencesByPath.get(installPath),
            ...(group ? { group } : {}),
            name: unscopedName,
            version: packageData.version,
            ...(licenses ? { licenses } : {}),
            ...(hashes ? { hashes } : {}),
            purl,
            scope: packageData.dev || packageData.optional ? 'optional' : 'required',
            properties: [
                { name: 'avatawork:ecosystem', value: 'npm' },
                { name: 'avatawork:install-path', value: installPath },
                { name: 'avatawork:development-dependency', value: packageData.dev ? 'true' : 'false' },
            ],
        };
    });

    const dependencies = packageRows.map(({ installPath, packageData }) => {
        const dependencyNames = sortedUnique([
            ...Object.keys(packageData.dependencies ?? {}),
            ...Object.keys(packageData.optionalDependencies ?? {}),
            ...Object.keys(packageData.peerDependencies ?? {}),
        ]);
        const dependsOn = dependencyNames
            .map(name => resolveNpmDependencyPath(packages, installPath, name))
            .map(resolvedPath => referencesByPath.get(resolvedPath))
            .filter(Boolean);

        return {
            ref: referencesByPath.get(installPath),
            dependsOn: sortedUnique(dependsOn),
        };
    });

    return { components, dependencies, referencesByPath };
}

export function generateBom({
    composerManifest,
    composerLock,
    npmManifest,
    npmLock,
    lockDigests = {},
}) {
    const manifestErrors = [
        ...verifyComposerManifestLock(composerManifest, composerLock),
        ...verifyNpmManifestLock(npmManifest, npmLock),
    ];
    if (manifestErrors.length > 0) {
        throw new Error(`Manifest/lock drift detected:\n- ${manifestErrors.join('\n- ')}`);
    }

    const rootName = npmManifest.name || composerManifest.name || 'avatawork';
    const rootVersion = npmManifest.version || composerManifest.version || '0.0.0';
    const rootPurl = `pkg:generic/${encodePurlSegment(rootName)}@${encodePurlSegment(rootVersion)}`;
    const composer = buildComposerComponents(composerLock);
    const npm = buildNpmComponents(npmLock);

    const rootDependencies = [];
    for (const section of ['require', 'require-dev']) {
        for (const name of Object.keys(composerManifest[section] ?? {})) {
            const reference = composer.referencesByName.get(name);
            if (reference) {
                rootDependencies.push(reference);
            }
        }
    }
    for (const section of ['dependencies', 'devDependencies', 'optionalDependencies']) {
        for (const name of Object.keys(npmManifest[section] ?? {})) {
            const installPath = resolveNpmDependencyPath(npmLock.packages, '', name);
            const reference = npm.referencesByPath.get(installPath);
            if (reference) {
                rootDependencies.push(reference);
            }
        }
    }

    const components = [...composer.components, ...npm.components]
        .sort((left, right) => compareStrings(left['bom-ref'], right['bom-ref']));
    const dependencies = [
        { ref: rootPurl, dependsOn: sortedUnique(rootDependencies) },
        ...composer.dependencies,
        ...npm.dependencies,
    ]
        .map(dependency => ({ ref: dependency.ref, dependsOn: sortedUnique(dependency.dependsOn) }))
        .sort((left, right) => compareStrings(left.ref, right.ref));

    const rootProperties = [
        { name: 'avatawork:composer-lock-input', value: 'composer.lock' },
        { name: 'avatawork:npm-lock-input', value: 'package-lock.json' },
    ];
    if (/^[a-f0-9]{64}$/.test(lockDigests.composer ?? '')) {
        rootProperties.push({ name: 'avatawork:composer-lock-sha256', value: lockDigests.composer });
    }
    if (/^[a-f0-9]{64}$/.test(lockDigests.npm ?? '')) {
        rootProperties.push({ name: 'avatawork:package-lock-sha256', value: lockDigests.npm });
    }
    rootProperties.sort((left, right) => compareStrings(`${left.name}:${left.value}`, `${right.name}:${right.value}`));

    return {
        $schema: `http://cyclonedx.org/schema/bom-${CYCLONEDX_SPEC_VERSION}.schema.json`,
        bomFormat: 'CycloneDX',
        specVersion: CYCLONEDX_SPEC_VERSION,
        version: 1,
        metadata: {
            tools: {
                components: [{
                    type: 'application',
                    name: 'avatawork-lockfile-sbom',
                    version: GENERATOR_VERSION,
                }],
            },
            component: {
                type: 'application',
                'bom-ref': rootPurl,
                name: rootName,
                version: rootVersion,
                purl: rootPurl,
                properties: rootProperties,
            },
        },
        components,
        dependencies,
    };
}

export function validateBom(bom) {
    const errors = [];
    if (bom?.bomFormat !== 'CycloneDX' || bom?.specVersion !== CYCLONEDX_SPEC_VERSION || bom?.version !== 1) {
        errors.push(`Expected CycloneDX ${CYCLONEDX_SPEC_VERSION} with BOM version 1.`);
    }
    if (Object.hasOwn(bom ?? {}, 'serialNumber')) {
        errors.push('serialNumber is forbidden because this SBOM must be byte-for-byte reproducible.');
    }
    if (Object.hasOwn(bom?.metadata ?? {}, 'timestamp')) {
        errors.push('metadata.timestamp is forbidden because this SBOM must be byte-for-byte reproducible.');
    }

    const rootReference = bom?.metadata?.component?.['bom-ref'];
    if (!rootReference) {
        errors.push('metadata.component.bom-ref is required.');
    }

    const components = Array.isArray(bom?.components) ? bom.components : [];
    const componentReferences = components.map(component => component?.['bom-ref']);
    if (componentReferences.some(reference => typeof reference !== 'string' || reference === '')) {
        errors.push('Every component must have a non-empty bom-ref.');
    }
    if (new Set(componentReferences).size !== componentReferences.length) {
        errors.push('Component bom-ref values must be unique.');
    }
    if (JSON.stringify(componentReferences) !== JSON.stringify([...componentReferences].sort(compareStrings))) {
        errors.push('Components must be sorted by bom-ref.');
    }
    for (const component of components) {
        if (typeof component?.purl !== 'string' || !component.purl.startsWith('pkg:')) {
            errors.push(`Component ${component?.['bom-ref'] ?? '<unknown>'} has no valid package URL.`);
        }
        for (const hash of component?.hashes ?? []) {
            if (!['SHA-1', 'SHA-256', 'SHA-384', 'SHA-512'].includes(hash?.alg)
                || !/^[a-f0-9]+$/.test(hash?.content ?? '')) {
                errors.push(`Component ${component?.['bom-ref'] ?? '<unknown>'} has a malformed hash.`);
            }
        }
    }

    const knownReferences = new Set([rootReference, ...componentReferences]);
    const dependencies = Array.isArray(bom?.dependencies) ? bom.dependencies : [];
    const dependencyReferences = dependencies.map(dependency => dependency?.ref);
    if (JSON.stringify(dependencyReferences) !== JSON.stringify([...dependencyReferences].sort(compareStrings))) {
        errors.push('Dependency graph entries must be sorted by ref.');
    }
    if (new Set(dependencyReferences).size !== dependencyReferences.length) {
        errors.push('Dependency graph refs must be unique.');
    }
    if (dependencyReferences.length !== knownReferences.size) {
        errors.push('Dependency graph must contain exactly one entry for the root and every component.');
    }
    for (const dependency of dependencies) {
        if (!knownReferences.has(dependency?.ref)) {
            errors.push(`Dependency graph contains an unknown ref: ${dependency?.ref ?? '<missing>'}.`);
        }
        const dependsOn = dependency?.dependsOn ?? [];
        if (JSON.stringify(dependsOn) !== JSON.stringify([...dependsOn].sort(compareStrings))) {
            errors.push(`Dependency graph entry ${dependency?.ref ?? '<missing>'} is not sorted.`);
        }
        for (const reference of dependsOn) {
            if (!knownReferences.has(reference)) {
                errors.push(`Dependency ${dependency?.ref ?? '<missing>'} points to unknown ref ${reference}.`);
            }
        }
    }

    return errors;
}

export function serializeBom(bom) {
    const errors = validateBom(bom);
    if (errors.length > 0) {
        throw new Error(`Invalid CycloneDX SBOM:\n- ${errors.join('\n- ')}`);
    }

    return `${JSON.stringify(bom, null, 2)}\n`;
}

export async function generateBomFromFiles(rootDirectory = process.cwd()) {
    const paths = {
        composerManifest: path.join(rootDirectory, 'composer.json'),
        composerLock: path.join(rootDirectory, 'composer.lock'),
        npmManifest: path.join(rootDirectory, 'package.json'),
        npmLock: path.join(rootDirectory, 'package-lock.json'),
    };
    const [composerManifestRaw, composerLockRaw, npmManifestRaw, npmLockRaw] = await Promise.all([
        readFile(paths.composerManifest, 'utf8'),
        readFile(paths.composerLock, 'utf8'),
        readFile(paths.npmManifest, 'utf8'),
        readFile(paths.npmLock, 'utf8'),
    ]);

    return generateBom({
        composerManifest: JSON.parse(composerManifestRaw),
        composerLock: JSON.parse(composerLockRaw),
        npmManifest: JSON.parse(npmManifestRaw),
        npmLock: JSON.parse(npmLockRaw),
        lockDigests: {
            composer: sha256(composerLockRaw),
            npm: sha256(npmLockRaw),
        },
    });
}

async function writeAtomically(outputPath, value) {
    await mkdir(path.dirname(outputPath), { recursive: true });
    const temporaryPath = `${outputPath}.tmp-${process.pid}`;
    await writeFile(temporaryPath, value, { encoding: 'utf8', mode: 0o644 });
    try {
        await rename(temporaryPath, outputPath);
    } catch (error) {
        if (error?.code !== 'EEXIST' && error?.code !== 'EPERM') {
            throw error;
        }
        await rm(outputPath, { force: true });
        await rename(temporaryPath, outputPath);
    }
}

function parseArguments(argv) {
    const options = { root: process.cwd() };

    for (let index = 0; index < argv.length; index += 1) {
        const argument = argv[index];
        if (argument === '--stdout') {
            options.stdout = true;
        } else if (['--root', '--output', '--check', '--validate'].includes(argument)) {
            const value = argv[index + 1];
            if (!value || value.startsWith('--')) {
                throw new Error(`${argument} requires a path.`);
            }
            options[argument.slice(2)] = value;
            index += 1;
        } else {
            throw new Error(`Unknown argument: ${argument}`);
        }
    }

    const modes = [options.output, options.check, options.validate, options.stdout].filter(Boolean);
    if (modes.length !== 1) {
        throw new Error('Choose exactly one mode: --output, --check, --validate, or --stdout.');
    }

    return options;
}

async function main() {
    const options = parseArguments(process.argv.slice(2));
    const rootDirectory = path.resolve(options.root);

    if (options.validate) {
        const inputPath = path.resolve(rootDirectory, options.validate);
        const bom = JSON.parse(await readFile(inputPath, 'utf8'));
        const errors = validateBom(bom);
        if (errors.length > 0) {
            throw new Error(`Invalid CycloneDX SBOM:\n- ${errors.join('\n- ')}`);
        }
        process.stdout.write(`Valid CycloneDX ${bom.specVersion} SBOM: ${inputPath}\n`);
        return;
    }

    const serialized = serializeBom(await generateBomFromFiles(rootDirectory));
    if (options.stdout) {
        process.stdout.write(serialized);
        return;
    }
    if (options.check) {
        const inputPath = path.resolve(rootDirectory, options.check);
        const current = await readFile(inputPath, 'utf8');
        if (current !== serialized) {
            throw new Error(`SBOM drift detected: regenerate ${inputPath}.`);
        }
        process.stdout.write(`SBOM is reproducible and current: ${inputPath}\n`);
        return;
    }

    const outputPath = path.resolve(rootDirectory, options.output);
    await writeAtomically(outputPath, serialized);
    process.stdout.write(`Generated deterministic CycloneDX ${CYCLONEDX_SPEC_VERSION} SBOM: ${outputPath}\n`);
}

const invokedAsScript = process.argv[1]
    && import.meta.url === pathToFileURL(path.resolve(process.argv[1])).href;

if (invokedAsScript) {
    main().catch(error => {
        process.stderr.write(`${error.message}\n`);
        process.exitCode = 1;
    });
}
