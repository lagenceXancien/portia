#!/usr/bin/env node

import { spawn } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdir, readFile, rename, rm, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const SCHEMA_VERSION = 2;
const DEFAULT_BASELINE = 'scripts/static-analysis-baseline.json';
const DEFAULT_REPORT_DIRECTORY = 'var/reports/static-analysis';
const PROCESS_TIMEOUT_MS = 15 * 60 * 1000;
const ANSI_PATTERN = /\u001b\[[0-?]*[ -/]*[@-~]/g;

// The tools themselves trip PHP 8.5+ deprecation notices (SplObjectStorage, setAccessible…)
// that would land in their JSON output or in stderr; they are the tools' debt, not ours.
const PHP_TOOL_OPTIONS = Object.freeze(['-d', 'error_reporting=E_ALL & ~E_DEPRECATED']);

const TOOL_DEFINITIONS = Object.freeze({
    phpstan: {
        packageName: 'phpstan/phpstan',
        command: ['php', ...PHP_TOOL_OPTIONS, 'vendor/bin/phpstan', 'analyse', '--no-progress', '--memory-limit=2G', '--error-format=json'],
        configurationFiles: ['phpstan.neon.dist'],
        acceptedExitCodes: [0, 1],
        parse: parsePhpStanReport,
    },
    phpcs: {
        packageName: 'squizlabs/php_codesniffer',
        command: ['php', ...PHP_TOOL_OPTIONS, 'vendor/bin/phpcs', '-q', '--no-colors', '--report=json'],
        configurationFiles: ['phpcs.xml.dist'],
        acceptedExitCodes: [0, 1, 2, 3],
        parse: parsePhpcsReport,
    },
    phpmd: {
        packageName: 'phpmd/phpmd',
        command: ['php', ...PHP_TOOL_OPTIONS, 'vendor/bin/phpmd', 'src', 'json', 'phpmd.xml', '--suffixes=php'],
        configurationFiles: ['phpmd.xml'],
        acceptedExitCodes: [0, 1, 2, 3],
        parse: parsePhpmdReport,
    },
});

function compareStrings(left, right) {
    return left < right ? -1 : left > right ? 1 : 0;
}

function sha256(value) {
    return createHash('sha256').update(value).digest('hex');
}

function normalizeSlashes(value) {
    return String(value ?? '').replaceAll('\\', '/');
}

function normalizeWhitespace(value) {
    return String(value ?? '')
        .replace(ANSI_PATTERN, '')
        .replace(/\s+/g, ' ')
        .trim();
}

function normalizedRootPath(rootDirectory) {
    const raw = normalizeSlashes(rootDirectory).replace(/\/$/, '');
    const absolute = raw.startsWith('/') || /^[A-Za-z]:\//.test(raw)
        ? raw
        : normalizeSlashes(path.resolve(rootDirectory));

    return absolute.replace(/\/$/, '');
}

export function normalizeRepositoryPath(value, rootDirectory = process.cwd()) {
    const normalizedRoot = normalizedRootPath(rootDirectory);
    let normalized = normalizeSlashes(value).trim();

    if (normalized === '') {
        return '<global>';
    }
    if (normalized.toLowerCase() === normalizedRoot.toLowerCase()) {
        return '.';
    }
    if (normalized.toLowerCase().startsWith(`${normalizedRoot.toLowerCase()}/`)) {
        normalized = normalized.slice(normalizedRoot.length + 1);
    }

    return normalized.replace(/^\.\//, '');
}

export function normalizeMessage(value, rootDirectory = process.cwd()) {
    const normalizedRoot = normalizedRootPath(rootDirectory);
    const normalized = normalizeSlashes(value);
    const rootPattern = new RegExp(normalizedRoot.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'gi');

    return normalizeWhitespace(normalized.replace(rootPattern, '<repo>'));
}

function finding(tool, category, file, rule, message, line, column, rootDirectory) {
    return {
        tool,
        category,
        file: normalizeRepositoryPath(file, rootDirectory),
        rule: normalizeWhitespace(rule) || 'unidentified',
        message: normalizeMessage(message, rootDirectory),
        ...(Number.isInteger(line) && line > 0 ? { line } : {}),
        ...(Number.isInteger(column) && column > 0 ? { column } : {}),
    };
}

function parseJsonReport(raw, tool) {
    try {
        return JSON.parse(raw);
    } catch (error) {
        throw new Error(`${tool} did not emit valid JSON: ${error.message}`);
    }
}

export function parsePhpStanReport(raw, rootDirectory = process.cwd()) {
    const report = parseJsonReport(raw, 'PHPStan');
    const findings = [];

    for (const [fileName, fileReport] of Object.entries(report.files ?? {}).sort(([left], [right]) => compareStrings(left, right))) {
        for (const message of fileReport?.messages ?? []) {
            findings.push(finding(
                'phpstan',
                'violation',
                fileName,
                message.identifier ?? 'unidentified',
                message.message,
                message.line,
                undefined,
                rootDirectory
            ));
        }
    }
    for (const error of report.errors ?? []) {
        const message = typeof error === 'string' ? error : error?.message ?? JSON.stringify(error);
        findings.push(finding('phpstan', 'tool-error', '<global>', 'analysis-error', message, undefined, undefined, rootDirectory));
    }

    const expected = Number(report?.totals?.file_errors ?? 0) + Number(report?.totals?.errors ?? 0);
    if (expected !== findings.length) {
        throw new Error(`PHPStan JSON totals report ${expected} findings but ${findings.length} were parsed.`);
    }

    return findings;
}

export function parsePhpcsReport(raw, rootDirectory = process.cwd()) {
    const report = parseJsonReport(raw, 'PHPCS');
    const findings = [];

    for (const [fileName, fileReport] of Object.entries(report.files ?? {}).sort(([left], [right]) => compareStrings(left, right))) {
        for (const message of fileReport?.messages ?? []) {
            const type = normalizeWhitespace(message.type).toLowerCase() || 'unknown';
            findings.push(finding(
                'phpcs',
                `violation:${type}`,
                fileName,
                message.source ?? 'unidentified',
                message.message,
                message.line,
                message.column,
                rootDirectory
            ));
        }
    }

    const expected = Number(report?.totals?.errors ?? 0) + Number(report?.totals?.warnings ?? 0);
    if (expected !== findings.length) {
        throw new Error(`PHPCS JSON totals report ${expected} findings but ${findings.length} were parsed.`);
    }

    return findings;
}

function stablePhpmdViolationMessage(message) {
    return String(message ?? '').replace(/\b\d+(?:\.\d+)?\b/g, '<number>');
}

export function parsePhpmdReport(raw, rootDirectory = process.cwd()) {
    const report = parseJsonReport(raw, 'PHPMD');
    const findings = [];

    for (const fileReport of report.files ?? []) {
        for (const violation of fileReport?.violations ?? []) {
            const stableDescription = stablePhpmdViolationMessage(violation.description);
            findings.push(finding(
                'phpmd',
                'violation',
                fileReport.file,
                `${violation.ruleSet ?? 'ruleset'}/${violation.rule ?? 'unidentified'}`,
                stableDescription,
                violation.beginLine,
                undefined,
                rootDirectory
            ));
        }
    }
    for (const error of report.errors ?? []) {
        const stableMessage = String(error.message ?? '').split(/\r?\n/, 1)[0];
        findings.push(finding(
            'phpmd',
            'tool-error',
            error.fileName ?? '<global>',
            'processing-error',
            stableMessage,
            undefined,
            undefined,
            rootDirectory
        ));
    }

    return findings;
}

export function parseStderrFindings(tool, raw, rootDirectory = process.cwd()) {
    return String(raw ?? '')
        .split(/\r?\n/)
        .map(line => normalizeWhitespace(line))
        .filter(Boolean)
        .filter(line => !(tool === 'phpstan' && /^Note: Using configuration file .+phpstan\.neon\.dist\.$/.test(line)))
        .map(line => finding(tool, 'tool-stderr', '<stderr>', 'stderr', line, undefined, undefined, rootDirectory));
}

function canonicalFinding(findingValue) {
    return [
        findingValue.tool,
        findingValue.category,
        findingValue.file,
        findingValue.rule,
        findingValue.message,
    ];
}

export function aggregateFindings(findings) {
    const aggregated = new Map();

    for (const findingValue of findings) {
        const canonical = canonicalFinding(findingValue);
        const id = sha256(JSON.stringify(canonical));
        const current = aggregated.get(id) ?? {
            id,
            tool: findingValue.tool,
            category: findingValue.category,
            file: findingValue.file,
            rule: findingValue.rule,
            message: findingValue.message,
            count: 0,
            locations: [],
        };
        current.count += 1;

        if (findingValue.line) {
            const location = findingValue.column
                ? `${findingValue.line}:${findingValue.column}`
                : String(findingValue.line);
            if (!current.locations.includes(location)) {
                current.locations.push(location);
            }
        }
        aggregated.set(id, current);
    }

    return [...aggregated.values()]
        .map(item => ({ ...item, locations: item.locations.sort(compareStrings) }))
        .sort((left, right) => compareStrings(left.id, right.id));
}

function baselineFingerprint(fingerprint) {
    return {
        id: fingerprint.id,
        category: fingerprint.category,
        file: fingerprint.file,
        rule: fingerprint.rule,
        message: fingerprint.message,
        maxCount: fingerprint.count,
    };
}

export function migrateLegacyFingerprints(toolName, fingerprints) {
    const byId = new Map();

    for (const fingerprint of fingerprints) {
        const message = toolName === 'phpmd' && fingerprint.category === 'violation'
            ? stablePhpmdViolationMessage(fingerprint.message)
            : fingerprint.message;
        const canonical = [toolName, fingerprint.category, fingerprint.file, fingerprint.rule, message];
        const migrated = {
            ...fingerprint,
            id: sha256(JSON.stringify(canonical)),
            message,
        };
        const current = byId.get(migrated.id);
        if (current) {
            current.maxCount += migrated.maxCount;
        } else {
            byId.set(migrated.id, migrated);
        }
    }

    return [...byId.values()].sort((left, right) => compareStrings(left.id, right.id));
}

export function compareFingerprintSets(baselineFingerprints, currentFingerprints) {
    const baselineById = new Map(baselineFingerprints.map(item => [item.id, item]));
    const currentById = new Map(currentFingerprints.map(item => [item.id, item]));
    const regressions = [];
    const reductions = [];

    for (const current of currentFingerprints) {
        const baseline = baselineById.get(current.id);
        if (!baseline) {
            regressions.push({
                type: 'new-fingerprint',
                id: current.id,
                file: current.file,
                rule: current.rule,
                message: current.message,
                baselineCount: 0,
                currentCount: current.count,
            });
            continue;
        }
        if (current.count > baseline.maxCount) {
            regressions.push({
                type: 'count-increase',
                id: current.id,
                file: current.file,
                rule: current.rule,
                message: current.message,
                baselineCount: baseline.maxCount,
                currentCount: current.count,
            });
        } else if (current.count < baseline.maxCount) {
            reductions.push({
                type: 'count-reduction',
                id: current.id,
                file: current.file,
                rule: current.rule,
                baselineCount: baseline.maxCount,
                currentCount: current.count,
            });
        }
    }

    for (const baseline of baselineFingerprints) {
        if (!currentById.has(baseline.id)) {
            reductions.push({
                type: 'fingerprint-removed',
                id: baseline.id,
                file: baseline.file,
                rule: baseline.rule,
                baselineCount: baseline.maxCount,
                currentCount: 0,
            });
        }
    }

    return {
        regressions: regressions.sort((left, right) => compareStrings(`${left.type}:${left.id}`, `${right.type}:${right.id}`)),
        reductions: reductions.sort((left, right) => compareStrings(`${left.type}:${left.id}`, `${right.type}:${right.id}`)),
    };
}

async function readJson(filePath) {
    return JSON.parse(await readFile(filePath, 'utf8'));
}

async function configurationDigests(rootDirectory) {
    const files = [...new Set(Object.values(TOOL_DEFINITIONS).flatMap(tool => tool.configurationFiles))]
        .sort(compareStrings);
    const result = {};

    for (const file of files) {
        const contents = await readFile(path.join(rootDirectory, file), 'utf8');
        result[file] = sha256(contents.replace(/\r\n/g, '\n'));
    }

    return result;
}

async function lockedToolVersions(rootDirectory) {
    const composerLock = await readJson(path.join(rootDirectory, 'composer.lock'));
    const packages = [...(composerLock.packages ?? []), ...(composerLock['packages-dev'] ?? [])];
    const versions = new Map(packages.map(packageData => [packageData.name, packageData.version]));
    const result = {};

    for (const [toolName, definition] of Object.entries(TOOL_DEFINITIONS)) {
        const version = versions.get(definition.packageName);
        if (!version) {
            throw new Error(`${definition.packageName} is absent from composer.lock.`);
        }
        result[toolName] = version;
    }

    return result;
}

function resolveCommand(command) {
    if (command === 'php' && process.env.PHP_BINARY) {
        return process.env.PHP_BINARY;
    }

    return command;
}

async function runProcess(
    command,
    args,
    rootDirectory,
    environment = {},
) {
    return new Promise((resolve, reject) => {
        const child = spawn(resolveCommand(command), args, {
            cwd: rootDirectory,
            env: { ...process.env, ...environment, NO_COLOR: '1' },
            shell: false,
            windowsHide: true,
        });
        const stdout = [];
        const stderr = [];
        let timedOut = false;

        child.stdout.on('data', chunk => stdout.push(chunk));
        child.stderr.on('data', chunk => stderr.push(chunk));
        child.on('error', reject);

        const timeout = setTimeout(() => {
            timedOut = true;
            child.kill('SIGTERM');
        }, PROCESS_TIMEOUT_MS);

        child.on('close', (exitCode, signal) => {
            clearTimeout(timeout);
            resolve({
                exitCode,
                signal,
                timedOut,
                stdout: Buffer.concat(stdout).toString('utf8'),
                stderr: Buffer.concat(stderr).toString('utf8'),
            });
        });
    });
}

async function runAnalyzers(rootDirectory) {
    const results = {};

    for (const [toolName, definition] of Object.entries(TOOL_DEFINITIONS)) {
        process.stdout.write(`Running ${toolName} debt inventory...\n`);
        const [command, ...args] = definition.command;
        const pdependHome = toolName === 'phpmd'
            ? path.join(
                rootDirectory,
                'var',
                'cache',
                'static-debt',
                `pdepend-${process.pid}`,
            )
            : null;
        if (pdependHome !== null) {
            await mkdir(pdependHome, { recursive: true });
        }

        let execution;
        try {
            execution = await runProcess(
                command,
                args,
                rootDirectory,
                pdependHome === null ? {} : { HOME: pdependHome },
            );
        } finally {
            if (pdependHome !== null) {
                const cacheRoot = path.join(
                    rootDirectory,
                    'var',
                    'cache',
                    'static-debt',
                );
                if (!pdependHome.startsWith(`${cacheRoot}${path.sep}`)) {
                    throw new Error('Refusing to remove an unsafe PDepend cache path.');
                }
                await rm(pdependHome, { recursive: true, force: true });
            }
        }

        if (execution.timedOut) {
            throw new Error(`${toolName} exceeded the ${PROCESS_TIMEOUT_MS / 60000}-minute timeout.`);
        }
        if (!definition.acceptedExitCodes.includes(execution.exitCode)) {
            throw new Error(
                `${toolName} exited with unexpected status ${execution.exitCode ?? execution.signal ?? 'unknown'}: `
                + normalizeMessage(execution.stderr || execution.stdout, rootDirectory).slice(0, 500)
            );
        }

        const findings = [
            ...definition.parse(execution.stdout, rootDirectory),
            ...parseStderrFindings(toolName, execution.stderr, rootDirectory),
        ];
        const fingerprints = aggregateFindings(findings);
        results[toolName] = {
            exitCode: execution.exitCode,
            findingCount: findings.length,
            fingerprintCount: fingerprints.length,
            toolErrorCount: findings.filter(item => item.category.startsWith('tool-')).length,
            fingerprints,
        };
    }

    return results;
}

function baselineFromCurrent(configurations, versions, currentTools) {
    return {
        schemaVersion: SCHEMA_VERSION,
        kind: 'static-analysis-debt-cap',
        policy: 'reductions-allowed; new-fingerprints-and-count-increases-denied',
        configurations,
        tools: Object.fromEntries(Object.entries(TOOL_DEFINITIONS).map(([toolName, definition]) => {
            const current = currentTools[toolName];
            return [toolName, {
                package: definition.packageName,
                version: versions[toolName],
                command: definition.command,
                baselineFindingCount: current.findingCount,
                baselineFingerprintCount: current.fingerprintCount,
                baselineToolErrorCount: current.toolErrorCount,
                fingerprints: current.fingerprints.map(baselineFingerprint),
            }];
        })),
    };
}

function migrateLegacyBaseline(legacyBaseline, legacyRaw, configurations, versions) {
    if (legacyBaseline?.schemaVersion !== 1 || legacyBaseline?.kind !== 'static-analysis-debt-cap') {
        throw new Error('Only a schemaVersion 1 static-analysis debt baseline can be migrated.');
    }

    const tools = {};
    for (const [toolName, definition] of Object.entries(TOOL_DEFINITIONS)) {
        const legacyTool = legacyBaseline?.tools?.[toolName];
        if (!legacyTool) {
            throw new Error(`Legacy baseline is missing ${toolName}.`);
        }
        if (legacyTool.package !== definition.packageName || legacyTool.version !== versions[toolName]) {
            throw new Error(`${toolName} package/version changed; schema migration cannot accept dependency drift.`);
        }
        const fingerprints = migrateLegacyFingerprints(toolName, legacyTool.fingerprints ?? []);
        tools[toolName] = {
            ...legacyTool,
            command: definition.command,
            baselineFindingCount: fingerprints.reduce((total, item) => total + item.maxCount, 0),
            baselineFingerprintCount: fingerprints.length,
            baselineToolErrorCount: fingerprints
                .filter(item => String(item.category).startsWith('tool-'))
                .reduce((total, item) => total + item.maxCount, 0),
            fingerprints,
        };
    }

    return {
        schemaVersion: SCHEMA_VERSION,
        kind: legacyBaseline.kind,
        policy: legacyBaseline.policy,
        provenance: {
            migration: 'v1-to-v2-stable-phpmd-metrics-and-execution-context',
            sourceBaselineSha256: sha256(legacyRaw),
            acceptedFindingCountUnchanged: true,
        },
        configurations,
        tools,
    };
}

function validateBaseline(baseline) {
    const errors = [];
    if (baseline?.schemaVersion !== SCHEMA_VERSION || baseline?.kind !== 'static-analysis-debt-cap') {
        errors.push(`Baseline must use schemaVersion ${SCHEMA_VERSION} and kind static-analysis-debt-cap.`);
    }
    const expectedTools = Object.keys(TOOL_DEFINITIONS).sort(compareStrings);
    const actualTools = Object.keys(baseline?.tools ?? {}).sort(compareStrings);
    if (JSON.stringify(expectedTools) !== JSON.stringify(actualTools)) {
        errors.push(`Baseline tools must be exactly: ${expectedTools.join(', ')}.`);
    }

    for (const toolName of expectedTools) {
        const tool = baseline?.tools?.[toolName];
        if (!tool) {
            continue;
        }
        const seen = new Set();
        for (const fingerprint of tool.fingerprints ?? []) {
            const canonical = [toolName, fingerprint.category, fingerprint.file, fingerprint.rule, fingerprint.message];
            const expectedId = sha256(JSON.stringify(canonical));
            if (fingerprint.id !== expectedId) {
                errors.push(`${toolName} baseline fingerprint ${fingerprint.id ?? '<missing>'} has invalid content hash.`);
            }
            if (!Number.isInteger(fingerprint.maxCount) || fingerprint.maxCount < 1) {
                errors.push(`${toolName} baseline fingerprint ${fingerprint.id ?? '<missing>'} has invalid maxCount.`);
            }
            if (seen.has(fingerprint.id)) {
                errors.push(`${toolName} baseline contains duplicate fingerprint ${fingerprint.id}.`);
            }
            seen.add(fingerprint.id);
        }
        const sortedIds = (tool.fingerprints ?? []).map(item => item.id).sort(compareStrings);
        if (JSON.stringify(sortedIds) !== JSON.stringify((tool.fingerprints ?? []).map(item => item.id))) {
            errors.push(`${toolName} baseline fingerprints are not sorted by id.`);
        }
        const findingCount = (tool.fingerprints ?? []).reduce((total, item) => total + Number(item.maxCount ?? 0), 0);
        const toolErrorCount = (tool.fingerprints ?? [])
            .filter(item => String(item.category).startsWith('tool-'))
            .reduce((total, item) => total + Number(item.maxCount ?? 0), 0);
        if (tool.baselineFindingCount !== findingCount) {
            errors.push(`${toolName} baselineFindingCount does not match its fingerprint caps.`);
        }
        if (tool.baselineFingerprintCount !== (tool.fingerprints ?? []).length) {
            errors.push(`${toolName} baselineFingerprintCount does not match its fingerprint list.`);
        }
        if (tool.baselineToolErrorCount !== toolErrorCount) {
            errors.push(`${toolName} baselineToolErrorCount does not match its tool-error fingerprints.`);
        }
    }

    return errors;
}

function compareContext(baseline, configurations, versions) {
    const errors = [];
    if (JSON.stringify(baseline.configurations) !== JSON.stringify(configurations)) {
        errors.push('Static-analysis configuration digests differ from the reviewed baseline.');
    }

    for (const [toolName, definition] of Object.entries(TOOL_DEFINITIONS)) {
        const baselineTool = baseline?.tools?.[toolName];
        if (baselineTool?.package !== definition.packageName) {
            errors.push(`${toolName} package identity differs from the reviewed baseline.`);
        }
        if (baselineTool?.version !== versions[toolName]) {
            errors.push(`${toolName} locked version changed from ${baselineTool?.version ?? '<missing>'} to ${versions[toolName]}.`);
        }
        if (JSON.stringify(baselineTool?.command) !== JSON.stringify(definition.command)) {
            errors.push(`${toolName} command or analysis scope differs from the reviewed baseline.`);
        }
    }

    return errors;
}

function compareCurrentWithBaseline(baseline, currentTools, contextErrors = []) {
    const tools = {};
    const regressions = [];
    const reductions = [];

    for (const toolName of Object.keys(TOOL_DEFINITIONS)) {
        const current = currentTools[toolName];
        const comparison = compareFingerprintSets(baseline.tools[toolName].fingerprints, current.fingerprints);
        tools[toolName] = {
            baselineFindingCap: baseline.tools[toolName].baselineFindingCount,
            currentFindingCount: current.findingCount,
            baselineFingerprintCount: baseline.tools[toolName].baselineFingerprintCount,
            currentFingerprintCount: current.fingerprintCount,
            baselineToolErrorCount: baseline.tools[toolName].baselineToolErrorCount,
            currentToolErrorCount: current.toolErrorCount,
            exitCode: current.exitCode,
            regressionCount: comparison.regressions.length,
            reductionCount: comparison.reductions.length,
        };
        regressions.push(...comparison.regressions.map(item => ({ tool: toolName, ...item })));
        reductions.push(...comparison.reductions.map(item => ({ tool: toolName, ...item })));
    }

    return {
        schemaVersion: SCHEMA_VERSION,
        status: contextErrors.length === 0 && regressions.length === 0 ? 'pass' : 'fail',
        meaning: 'pass means no growth in acknowledged debt; it does not mean the analyzers are clean',
        contextErrors,
        tools,
        regressions,
        reductions,
    };
}

function markdownEscape(value) {
    return String(value ?? '').replaceAll('|', '\\|').replace(/\r?\n/g, ' ');
}

export function renderMarkdown(report, baselineHash) {
    const lines = [
        '# Static-analysis debt non-regression gate',
        '',
        `Status: **${report.status.toUpperCase()}**`,
        '',
        '> A passing result means only that acknowledged PHPStan, PHPCS and PHPMD debt did not grow. It does not mean the codebase is free of static-analysis findings.',
        '',
        `Baseline SHA-256: \`${baselineHash}\``,
        '',
        '| Tool | Baseline findings | Current findings | Baseline fingerprints | Current fingerprints | Known tool errors now | Regressions | Reductions |',
        '| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |',
    ];

    for (const [toolName, tool] of Object.entries(report.tools)) {
        lines.push(`| ${toolName} | ${tool.baselineFindingCap} | ${tool.currentFindingCount} | ${tool.baselineFingerprintCount} | ${tool.currentFingerprintCount} | ${tool.currentToolErrorCount} | ${tool.regressionCount} | ${tool.reductionCount} |`);
    }

    lines.push('', '## PHPMD coverage warning', '');
    const phpmdErrors = report.tools.phpmd?.currentToolErrorCount ?? 0;
    const baselinePhpmdErrors = report.tools.phpmd?.baselineToolErrorCount ?? 0;
    if (phpmdErrors > 0) {
        lines.push(
            `PHPMD still reports ${phpmdErrors} acknowledged processing error(s). Its analysis coverage is therefore incomplete; these errors are debt, not successful analysis.`,
        );
    } else if (baselinePhpmdErrors > 0) {
        lines.push(
            'PHPMD reports no processing error in this run. Remove obsolete PHPMD error fingerprints from the baseline in the same reviewed change.',
        );
    } else {
        lines.push(
            'PHPMD reports no processing error in either the baseline or this run; parser failures do not reduce the measured coverage.',
        );
    }

    if (report.contextErrors.length > 0) {
        lines.push('', '## Context drift', '');
        for (const error of report.contextErrors) {
            lines.push(`- ${markdownEscape(error)}`);
        }
    }

    if (report.regressions.length > 0) {
        lines.push('', '## Regressions', '');
        for (const regression of report.regressions) {
            lines.push(`- **${regression.tool} / ${regression.type}** — \`${markdownEscape(regression.file)}\` — \`${markdownEscape(regression.rule)}\` — ${regression.baselineCount} → ${regression.currentCount}: ${markdownEscape(regression.message)}`);
        }
    }

    if (report.reductions.length > 0) {
        lines.push('', '## Reductions eligible for baseline ratcheting', '');
        for (const reduction of report.reductions.slice(0, 100)) {
            lines.push(`- **${reduction.tool} / ${reduction.type}** — \`${markdownEscape(reduction.file)}\` — \`${markdownEscape(reduction.rule)}\` — ${reduction.baselineCount} → ${reduction.currentCount}`);
        }
        if (report.reductions.length > 100) {
            lines.push(`- ${report.reductions.length - 100} additional reductions are available in the JSON report.`);
        }
    }

    lines.push('');
    return `${lines.join('\n')}\n`;
}

async function writeAtomically(filePath, contents) {
    await mkdir(path.dirname(filePath), { recursive: true });
    const temporaryPath = `${filePath}.${process.pid}.tmp`;
    await writeFile(temporaryPath, contents, 'utf8');
    try {
        await rename(temporaryPath, filePath);
    } finally {
        await rm(temporaryPath, { force: true });
    }
}

function parseArguments(argv) {
    const options = {
        mode: 'check',
        rootDirectory: process.cwd(),
        baselinePath: DEFAULT_BASELINE,
        reportDirectory: DEFAULT_REPORT_DIRECTORY,
        acknowledged: false,
        migrationAcknowledged: false,
    };

    for (let index = 0; index < argv.length; index += 1) {
        const argument = argv[index];
        if (argument === '--check') {
            options.mode = 'check';
        } else if (argument === '--write-baseline') {
            options.mode = 'write-baseline';
        } else if (argument === '--migrate-baseline-v1') {
            options.mode = 'migrate-baseline-v1';
        } else if (argument === '--acknowledge-existing-debt') {
            options.acknowledged = true;
        } else if (argument === '--acknowledge-baseline-migration') {
            options.migrationAcknowledged = true;
        } else if (argument === '--root' || argument === '--baseline' || argument === '--report-dir') {
            const value = argv[index + 1];
            if (!value) {
                throw new Error(`${argument} requires a path.`);
            }
            index += 1;
            if (argument === '--root') {
                options.rootDirectory = path.resolve(value);
            } else if (argument === '--baseline') {
                options.baselinePath = value;
            } else {
                options.reportDirectory = value;
            }
        } else {
            throw new Error(`Unsupported argument: ${argument}`);
        }
    }

    if (options.mode === 'write-baseline' && !options.acknowledged) {
        throw new Error('--write-baseline requires --acknowledge-existing-debt so debt cannot be silently accepted.');
    }
    if (options.mode === 'migrate-baseline-v1' && !options.migrationAcknowledged) {
        throw new Error('--migrate-baseline-v1 requires --acknowledge-baseline-migration.');
    }

    return options;
}

async function main() {
    const options = parseArguments(process.argv.slice(2));
    const rootDirectory = options.rootDirectory;
    const baselinePath = path.resolve(rootDirectory, options.baselinePath);
    const reportDirectory = path.resolve(rootDirectory, options.reportDirectory);
    const [configurations, versions] = await Promise.all([
        configurationDigests(rootDirectory),
        lockedToolVersions(rootDirectory),
    ]);

    if (options.mode === 'migrate-baseline-v1') {
        const legacyRaw = await readFile(baselinePath, 'utf8');
        const migrated = migrateLegacyBaseline(JSON.parse(legacyRaw), legacyRaw, configurations, versions);
        const errors = validateBaseline(migrated);
        if (errors.length > 0) {
            throw new Error(`Migrated baseline is invalid:\n- ${errors.join('\n- ')}`);
        }
        await writeAtomically(baselinePath, `${JSON.stringify(migrated, null, 2)}\n`);
        process.stdout.write(
            `Migrated baseline schema without accepting current findings: ${baselinePath}.\n`
        );
        return;
    }

    const currentTools = await runAnalyzers(rootDirectory);

    if (options.mode === 'write-baseline') {
        const baseline = baselineFromCurrent(configurations, versions, currentTools);
        const serialized = `${JSON.stringify(baseline, null, 2)}\n`;
        await writeAtomically(baselinePath, serialized);
        process.stdout.write(
            `Wrote acknowledged static-analysis debt baseline to ${baselinePath}. `
            + 'This file records unresolved debt and requires review.\n'
        );
        return;
    }

    const baselineRaw = await readFile(baselinePath, 'utf8');
    const baseline = JSON.parse(baselineRaw);
    const baselineErrors = validateBaseline(baseline);
    if (baselineErrors.length > 0) {
        throw new Error(`Invalid static-analysis baseline:\n- ${baselineErrors.join('\n- ')}`);
    }
    const contextErrors = compareContext(baseline, configurations, versions);
    const report = compareCurrentWithBaseline(baseline, currentTools, contextErrors);
    const currentReport = {
        schemaVersion: SCHEMA_VERSION,
        tools: currentTools,
    };
    const baselineHash = sha256(baselineRaw);

    await Promise.all([
        writeAtomically(path.join(reportDirectory, 'static-debt-current.json'), `${JSON.stringify(currentReport, null, 2)}\n`),
        writeAtomically(path.join(reportDirectory, 'static-debt-gate.json'), `${JSON.stringify(report, null, 2)}\n`),
        writeAtomically(path.join(reportDirectory, 'static-debt-gate.md'), renderMarkdown(report, baselineHash)),
    ]);

    process.stdout.write(renderMarkdown(report, baselineHash));
    if (report.status !== 'pass') {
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
