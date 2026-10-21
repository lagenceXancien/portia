#!/usr/bin/env node

// Open source licence inventory (US-123).
//
//   node scripts/license-inventory.mjs --write    regenerate docs/legal/OPEN_SOURCE_INVENTORY.md
//   node scripts/license-inventory.mjs --check    fail when the committed inventory is stale
//
// The inventory is derived from composer.lock and package-lock.json only, so
// the same locks always give the same file. A licence that is neither
// permissive nor reviewed below fails the check: a new copyleft, unknown or
// multi-licensed dependency cannot enter unnoticed.

import { readFile, writeFile, mkdir } from 'node:fs/promises';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const OUTPUT = 'docs/legal/OPEN_SOURCE_INVENTORY.md';

/** Licences that ask for attribution only. */
export const PERMISSIVE = new Set([
    'MIT', 'MIT-0', 'ISC', '0BSD', 'BSD-2-Clause', 'BSD-3-Clause', 'Apache-2.0', 'BlueOak-1.0.0', 'Unlicense', 'CC0-1.0',
]);

/**
 * Packages whose lock entry carries no licence: the licence read in the
 * package itself, and where it was read.
 */
export const DECLARED_ELSEWHERE = {
    'npm:@ryangjchandler/alpine-tooltip': { license: 'MIT', source: 'LICENSE.md of the package' },
    'npm:@tabler/icons-webfont': { license: 'MIT', source: 'LICENSE of the package' },
};

/**
 * Reviewed packages that need attention. Any other package with a
 * non-permissive licence fails the check until it is reviewed here.
 */
export const REVIEWED = {
    'composer:nette/php-generator': 'multi-licence : BSD-3-Clause retenue, voir OPEN_SOURCE.md',
    'composer:nette/schema': 'multi-licence : BSD-3-Clause retenue, voir OPEN_SOURCE.md',
    'composer:nette/utils': 'multi-licence : BSD-3-Clause retenue, voir OPEN_SOURCE.md',
    'composer:phpoffice/phpword': 'LGPL : bibliothèque non modifiée, chargée par Composer, voir OPEN_SOURCE.md',
    'composer:smalot/pdfparser': 'LGPL : bibliothèque non modifiée, chargée par Composer, voir OPEN_SOURCE.md',
    'composer:phpcompatibility/php-compatibility': 'LGPL : outil de développement, absent de la production',
    'composer:avatawork/ax-brain': 'paquet interne du dépôt (packages/)',
    'composer:avatawork/composer': 'paquet interne du dépôt (packages/)',
    'composer:avatawork/default': 'paquet interne du dépôt (packages/)',
    'composer:avatawork/loops': 'paquet interne du dépôt (packages/)',
    'composer:avatawork/paystack': 'paquet interne du dépôt (packages/)',
    'npm:caniuse-lite': 'CC-BY-4.0 : données, outil de construction, absent de la production',
    'npm:argparse': 'Python-2.0 (licence PSF, permissive) : sert à la seule ligne de commande de remarkable, absent des écrans construits',
};

/** MPL-2.0 is file-level copyleft: fine unmodified, reviewed as a family. */
const REVIEWED_LICENSES = {
    'MPL-2.0': 'copyleft par fichier : paquets de construction non modifiés, absents de la production',
};

const compare = (left, right) => (left < right ? -1 : left > right ? 1 : 0);

function licenseList(value) {
    if (Array.isArray(value)) {
        return value.map(String);
    }
    if (typeof value === 'string' && value.trim() !== '') {
        return [value.trim()];
    }
    return [];
}

/**
 * @returns {Array<{ecosystem: string, name: string, version: string, scope: string, licenses: string[], source: string}>}
 */
export function collect(composerLock, npmLock) {
    const packages = [];
    const add = (ecosystem, name, version, scope, licenses) => {
        const declared = DECLARED_ELSEWHERE[`${ecosystem}:${name}`];
        packages.push({
            ecosystem,
            name,
            version: String(version),
            scope,
            licenses: licenses.length > 0 ? licenses : declared ? [declared.license] : [],
            source: licenses.length > 0 ? 'lock' : declared ? declared.source : 'none',
        });
    };

    for (const entry of composerLock.packages ?? []) {
        add('composer', entry.name, entry.version, 'production', licenseList(entry.license));
    }
    for (const entry of composerLock['packages-dev'] ?? []) {
        add('composer', entry.name, entry.version, 'development', licenseList(entry.license));
    }
    for (const [location, entry] of Object.entries(npmLock.packages ?? {})) {
        if (location === '') {
            continue;
        }
        const name = entry.name ?? location.slice(location.lastIndexOf('node_modules/') + 'node_modules/'.length);
        add('npm', name, entry.version, entry.dev ? 'development' : 'production', licenseList(entry.license));
    }

    return packages.sort((left, right) => compare(left.ecosystem, right.ecosystem)
        || compare(left.name, right.name)
        || compare(left.version, right.version));
}

/**
 * @returns {{status: 'permissive'|'reviewed'|'unreviewed', note: string}}
 */
export function classify(entry) {
    const key = `${entry.ecosystem}:${entry.name}`;
    if (REVIEWED[key] !== undefined) {
        return { status: 'reviewed', note: REVIEWED[key] };
    }
    if (entry.licenses.length === 0) {
        return { status: 'unreviewed', note: 'aucune licence déclarée' };
    }
    if (entry.licenses.length === 1 && PERMISSIVE.has(entry.licenses[0])) {
        return { status: 'permissive', note: '' };
    }
    if (entry.licenses.length === 1 && REVIEWED_LICENSES[entry.licenses[0]] !== undefined) {
        return { status: 'reviewed', note: REVIEWED_LICENSES[entry.licenses[0]] };
    }
    return {
        status: 'unreviewed',
        note: entry.licenses.length > 1 ? 'multi-licence non examinée' : 'licence non examinée',
    };
}

export function render(packages) {
    const lines = [
        '# Inventaire des licences open source',
        '',
        '<!-- Fichier généré par `node scripts/license-inventory.mjs --write`. Ne pas modifier à la main. -->',
        '',
        'Dépendances verrouillées par `composer.lock` et `package-lock.json`, avec',
        'la licence que chacune déclare. Le choix de licence et la conformité LGPL',
        'sont expliqués dans [OPEN_SOURCE.md](OPEN_SOURCE.md).',
        '',
        '## Synthèse',
        '',
        '| Écosystème | Périmètre | Paquets |',
        '| --- | --- | --- |',
    ];

    for (const ecosystem of ['composer', 'npm']) {
        for (const scope of ['production', 'development']) {
            const count = packages.filter(entry => entry.ecosystem === ecosystem && entry.scope === scope).length;
            lines.push(`| ${ecosystem} | ${scope === 'production' ? 'production' : 'développement'} | ${count} |`);
        }
    }

    lines.push('', '| Licence déclarée | Production | Développement |', '| --- | --- | --- |');
    const byLicense = new Map();
    for (const entry of packages) {
        const label = entry.licenses.join(' ou ') || 'non déclarée';
        const counts = byLicense.get(label) ?? { production: 0, development: 0 };
        counts[entry.scope] += 1;
        byLicense.set(label, counts);
    }
    for (const [label, counts] of [...byLicense].sort(([left], [right]) => compare(left, right))) {
        lines.push(`| ${label} | ${counts.production} | ${counts.development} |`);
    }

    const watched = packages
        .map(entry => ({ entry, verdict: classify(entry) }))
        .filter(({ verdict }) => verdict.status !== 'permissive');
    lines.push(
        '',
        '## Licences à surveiller',
        '',
        'Tout ce qui n\'est pas une licence permissive simple : GPL, LGPL, MPL,',
        'multi-licences, licences de données, paquets internes, licence absente.',
        '',
        '| Paquet | Version | Écosystème | Périmètre | Licence | Examen |',
        '| --- | --- | --- | --- | --- | --- |',
    );
    for (const { entry, verdict } of watched) {
        const scope = entry.scope === 'production' ? 'production' : 'développement';
        const status = verdict.status === 'unreviewed' ? `**NON EXAMINÉ** : ${verdict.note}` : verdict.note;
        lines.push(`| ${entry.name} | ${entry.version} | ${entry.ecosystem} | ${scope} | ${entry.licenses.join(' ou ') || 'non déclarée'} | ${status} |`);
    }

    const elsewhere = packages.filter(entry => entry.source !== 'lock' && entry.source !== 'none');
    if (elsewhere.length > 0) {
        lines.push('', '## Licence lue hors du fichier de verrouillage', '', '| Paquet | Version | Licence | Source |', '| --- | --- | --- | --- |');
        for (const entry of elsewhere) {
            lines.push(`| ${entry.name} | ${entry.version} | ${entry.licenses.join(' ou ')} | ${entry.source} |`);
        }
    }

    for (const [ecosystem, title] of [['composer', 'Paquets PHP (Composer)'], ['npm', 'Paquets JavaScript (npm)']]) {
        lines.push('', `## ${title}`, '', '| Paquet | Version | Périmètre | Licence |', '| --- | --- | --- | --- |');
        for (const entry of packages.filter(item => item.ecosystem === ecosystem)) {
            const scope = entry.scope === 'production' ? 'production' : 'développement';
            lines.push(`| ${entry.name} | ${entry.version} | ${scope} | ${entry.licenses.join(' ou ') || 'non déclarée'} |`);
        }
    }

    return `${lines.join('\n')}\n`;
}

async function main() {
    const mode = process.argv[2];
    if (mode !== '--write' && mode !== '--check') {
        throw new Error('Usage: license-inventory.mjs --write | --check');
    }

    const composerLock = JSON.parse(await readFile('composer.lock', 'utf8'));
    const npmLock = JSON.parse(await readFile('package-lock.json', 'utf8'));
    const packages = collect(composerLock, npmLock);
    const rendered = render(packages);
    const unreviewed = packages.filter(entry => classify(entry).status === 'unreviewed');

    if (mode === '--write') {
        await mkdir(path.dirname(OUTPUT), { recursive: true });
        await writeFile(OUTPUT, rendered);
        process.stdout.write(`${OUTPUT}: ${packages.length} packages, ${unreviewed.length} unreviewed.\n`);
    } else {
        const committed = await readFile(OUTPUT, 'utf8').catch(() => '');
        if (committed !== rendered) {
            process.stderr.write(`${OUTPUT} is stale: run node scripts/license-inventory.mjs --write and review the change.\n`);
            process.exitCode = 1;
        }
    }

    for (const entry of unreviewed) {
        process.stderr.write(
            `Unreviewed licence: ${entry.ecosystem} ${entry.name} ${entry.version} (${entry.licenses.join(' / ') || 'none'}).`
            + ' Review it and record the decision in scripts/license-inventory.mjs.\n',
        );
    }
    if (unreviewed.length > 0) {
        process.exitCode = 1;
    }
    if (mode === '--check' && process.exitCode !== 1) {
        process.stdout.write(`Licence inventory is current: ${packages.length} packages, none unreviewed.\n`);
    }
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
    main().catch(error => {
        process.stderr.write(`${error.message}\n`);
        process.exitCode = 1;
    });
}
