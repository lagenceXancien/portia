#!/usr/bin/env node

// Coverage non-regression gate (US-102).
//
//   node scripts/coverage-gate.mjs --check     compare the Clover report with the baseline
//   node scripts/coverage-gate.mjs --update    record the current coverage as the baseline
//
// The baseline only moves up on purpose: a drop of line coverage fails the
// build, a rise is reported so the baseline can be raised in the same change.

import { mkdir, readFile, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const DEFAULT_CLOVER = 'var/reports/coverage/clover.xml';
const DEFAULT_BASELINE = 'scripts/coverage-baseline.json';
const DEFAULT_SUMMARY = 'var/reports/coverage/summary.md';
// Modules the remediation plan asks to cover first.
export const PRIORITY_MODULES = ['Billing', 'User', 'Ai', 'Workspace', 'Privacy', 'Migration'];
// Percentage points the total may lose before the gate fails: line counts
// move by a few units when PHP or PHPUnit is updated.
const DEFAULT_TOLERANCE = 0.05;

const percent = (covered, total) => (total === 0 ? 0 : Math.round((covered / total) * 10000) / 100);

/**
 * Reads the line counts of every file of a Clover report.
 *
 * @param {string} clover Clover XML
 * @returns {{total: {lines: number, covered: number}, modules: Record<string, {lines: number, covered: number}>}}
 */
export function parseClover(clover) {
    const modules = {};
    const total = { lines: 0, covered: 0 };
    const filePattern = /<file name="([^"]+)">([\s\S]*?)<\/file>/g;

    for (const [, name, body] of clover.matchAll(filePattern)) {
        // The last <metrics> of a file is the one of the file itself.
        const metrics = [...body.matchAll(/<metrics [^>]*\bstatements="(\d+)" coveredstatements="(\d+)"/g)].at(-1);
        const relative = name.replaceAll('\\', '/').split('/src/').at(-1);
        if (metrics === undefined || relative === undefined) {
            continue;
        }

        const module = relative.includes('/') ? relative.split('/')[0] : '(root)';
        modules[module] ??= { lines: 0, covered: 0 };
        modules[module].lines += Number(metrics[1]);
        modules[module].covered += Number(metrics[2]);
        total.lines += Number(metrics[1]);
        total.covered += Number(metrics[2]);
    }

    return { total, modules };
}

/** Privacy and migration code is spread over several modules: matched by path. */
export function parseTopics(clover) {
    const topics = { Privacy: { lines: 0, covered: 0 }, Migration: { lines: 0, covered: 0 } };
    const filePattern = /<file name="([^"]+)">([\s\S]*?)<\/file>/g;

    for (const [, name, body] of clover.matchAll(filePattern)) {
        const metrics = [...body.matchAll(/<metrics [^>]*\bstatements="(\d+)" coveredstatements="(\d+)"/g)].at(-1);
        if (metrics === undefined) {
            continue;
        }
        for (const topic of Object.keys(topics)) {
            if (name.includes(topic)) {
                topics[topic].lines += Number(metrics[1]);
                topics[topic].covered += Number(metrics[2]);
            }
        }
    }

    return topics;
}

export function summarize(clover) {
    const { total, modules } = parseClover(clover);
    const topics = parseTopics(clover);
    const line = ({ lines, covered }) => ({ lines, covered, percent: percent(covered, lines) });

    return {
        total: line(total),
        modules: Object.fromEntries(
            Object.entries(modules)
                .sort(([left], [right]) => left.localeCompare(right))
                .map(([name, counts]) => [name, line(counts)]),
        ),
        topics: Object.fromEntries(Object.entries(topics).map(([name, counts]) => [name, line(counts)])),
    };
}

/**
 * @returns {{status: 'pass'|'fail', drop: number, message: string}}
 */
export function compare(current, baseline) {
    const tolerance = baseline.tolerance ?? DEFAULT_TOLERANCE;
    const drop = Math.round((baseline.total.percent - current.total.percent) * 100) / 100;

    if (drop > tolerance) {
        return {
            status: 'fail',
            drop,
            message: `Line coverage fell from ${baseline.total.percent} % to ${current.total.percent} %`
                + ` (tolerance ${tolerance} point). Add tests for the new code,`
                + ' or lower the baseline on purpose with --update and explain why in the change.',
        };
    }

    return {
        status: 'pass',
        drop,
        message: drop < 0
            ? `Line coverage rose from ${baseline.total.percent} % to ${current.total.percent} %:`
                + ' raise the baseline with --update.'
            : `Line coverage ${current.total.percent} %, baseline ${baseline.total.percent} %.`,
    };
}

export function renderSummary(current, baseline, verdict) {
    const rows = [];
    const row = (name, counts, reference) => rows.push(
        `| ${name} | ${counts.percent} % | ${counts.covered} / ${counts.lines} | ${reference?.percent ?? 'n/a'} % |`,
    );

    row('**Total**', current.total, baseline?.total);
    for (const name of PRIORITY_MODULES) {
        const counts = current.modules[name] ?? current.topics[name];
        if (counts !== undefined) {
            row(name, counts, baseline?.modules?.[name] ?? baseline?.topics?.[name]);
        }
    }

    return [
        '# Line coverage',
        '',
        verdict.message,
        '',
        '| Scope | Lines covered | Covered / total | Baseline |',
        '| --- | --- | --- | --- |',
        ...rows,
        '',
    ].join('\n');
}

async function main() {
    const args = process.argv.slice(2);
    const option = (name, fallback) => {
        const index = args.indexOf(name);
        return index === -1 ? fallback : args[index + 1];
    };
    const update = args.includes('--update');
    if (!update && !args.includes('--check')) {
        throw new Error('Usage: coverage-gate.mjs --check | --update [--clover <file>] [--baseline <file>]');
    }

    const cloverPath = option('--clover', DEFAULT_CLOVER);
    const baselinePath = option('--baseline', DEFAULT_BASELINE);
    const summaryPath = option('--summary', DEFAULT_SUMMARY);
    const current = summarize(await readFile(cloverPath, 'utf8'));
    if (current.total.lines === 0) {
        throw new Error(`${cloverPath} holds no line: was the suite run with a coverage driver?`);
    }

    if (update) {
        const baseline = { schemaVersion: 1, tolerance: DEFAULT_TOLERANCE, ...current };
        await writeFile(baselinePath, `${JSON.stringify(baseline, null, 4)}\n`);
        process.stdout.write(`Baseline recorded: ${current.total.percent} % of ${current.total.lines} lines.\n`);
        return;
    }

    const baseline = JSON.parse(await readFile(baselinePath, 'utf8'));
    if (baseline.pending === true) {
        // A baseline still to measure (the code base changed under it): the
        // run reports the coverage without judging it. Record it with
        // --update from this run's Clover report, then the gate applies.
        const summary = `Coverage measured, baseline still to record: ${current.total.percent} % of ${current.total.lines} lines.`;
        await mkdir(path.dirname(summaryPath), { recursive: true });
        await writeFile(summaryPath, `${summary}
`);
        process.stdout.write(`${summary}
`);
        return;
    }
    const verdict = compare(current, baseline);
    await mkdir(path.dirname(summaryPath), { recursive: true });
    await writeFile(summaryPath, renderSummary(current, baseline, verdict));
    process.stdout.write(`${renderSummary(current, baseline, verdict)}\n`);
    if (verdict.status === 'fail') {
        process.exitCode = 1;
    }
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
    main().catch(error => {
        process.stderr.write(`${error.message}\n`);
        process.exitCode = 1;
    });
}
