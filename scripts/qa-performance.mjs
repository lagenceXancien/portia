import fs from 'node:fs';
import path from 'node:path';
import process from 'node:process';
import { gzipSync } from 'node:zlib';
import { fileURLToPath, pathToFileURL } from 'node:url';

const scriptDirectory = path.dirname(fileURLToPath(import.meta.url));
const defaultRoot = path.resolve(scriptDirectory, '..');

function parseArguments(argv) {
    const options = {};
    for (let index = 0; index < argv.length; index += 1) {
        const argument = argv[index];
        if (!argument.startsWith('--')) {
            continue;
        }

        const name = argument.slice(2);
        options[name] = argv[index + 1];
        index += 1;
    }
    return options;
}

function readJson(file) {
    return JSON.parse(fs.readFileSync(file, 'utf8'));
}

function collectManifestKeys(manifest, roots) {
    const keys = new Set();
    const visit = (key) => {
        if (keys.has(key)) {
            return;
        }

        const entry = manifest[key];
        if (!entry) {
            throw new Error(`Vite manifest entry is missing: ${key}`);
        }

        keys.add(key);
        for (const dependency of entry.imports || []) {
            visit(dependency);
        }
    };

    roots.forEach(visit);
    return keys;
}

function manifestFiles(manifest, keys, extension) {
    const files = new Set();
    for (const key of keys) {
        const entry = manifest[key];
        if (entry?.file?.endsWith(extension)) {
            files.add(entry.file);
        }
        for (const css of entry?.css || []) {
            if (extension === '.css') {
                files.add(css);
            }
        }
    }
    return files;
}

function entryFiles(manifest, keys) {
    const files = new Set();
    for (const key of keys) {
        const entry = manifest[key];
        if (!entry) {
            throw new Error(`Vite manifest entry is missing: ${key}`);
        }
        files.add(entry.file);
    }
    return files;
}

function gzipFile(publicDirectory, relativeFile) {
    const absoluteFile = path.resolve(publicDirectory, relativeFile);
    if (!absoluteFile.startsWith(`${path.resolve(publicDirectory)}${path.sep}`) || !fs.existsSync(absoluteFile)) {
        throw new Error(`Built asset is missing: ${relativeFile}`);
    }
    return gzipSync(fs.readFileSync(absoluteFile), { level: 9 }).byteLength;
}

function measureFiles(publicDirectory, files) {
    const details = [...files].sort().map((file) => ({
        file,
        gzipBytes: gzipFile(publicDirectory, file),
    }));
    return {
        gzipBytes: details.reduce((total, item) => total + item.gzipBytes, 0),
        files: details,
    };
}

function findLocalFontFiles(publicDirectory, cssFiles) {
    const fonts = new Set();
    for (const cssFile of cssFiles) {
        const cssPath = path.resolve(publicDirectory, cssFile);
        const source = fs.readFileSync(cssPath, 'utf8');
        for (const match of source.matchAll(/url\((?:['"])?([^)'"\s]+)(?:['"])?\)/g)) {
            const reference = match[1];
            if (/^(?:data:|https?:|\/)/i.test(reference)) {
                continue;
            }
            const target = path.normalize(path.join(path.dirname(cssFile), reference)).replaceAll('\\', '/');
            if (/\.(?:woff2?|ttf|otf)(?:\?|$)/i.test(target)) {
                fonts.add(target.replace(/\?.*$/, ''));
            }
        }
    }
    return fonts;
}

function matchingChunkException(file, exceptions) {
    return exceptions.find((exception) => new RegExp(exception.pattern).test(file));
}

function sourceContractErrors(rootDirectory) {
    const errors = [];
    const assetsRoot = path.join(rootDirectory, 'resources/assets');
    const visit = (directory) => fs.readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const target = path.join(directory, entry.name);
        return entry.isDirectory() ? visit(target) : [target];
    });

    for (const file of visit(path.join(assetsRoot, 'js')).filter((item) => /\.(?:js|jsx)$/.test(item))) {
        const source = fs.readFileSync(file, 'utf8');
        if (/from\s+['"]highlight\.js['"]|import\s*\(\s*['"]highlight\.js['"]\s*\)/.test(source)) {
            errors.push(`Full highlight.js import is forbidden: ${path.relative(rootDirectory, file)}`);
        }
    }

    const universalCss = fs.readFileSync(path.join(assetsRoot, 'css/index.css'), 'utf8');
    if (universalCss.includes('editor.css')) {
        errors.push('Editor CSS must stay out of the universal stylesheet.');
    }

    const baseEntry = fs.readFileSync(path.join(assetsRoot, 'js/base/index.js'), 'utf8');
    if (/editor(?:\.css|-css)/i.test(baseEntry)) {
        errors.push('Editor CSS must stay out of the base JavaScript entry.');
    }

    return errors;
}

function resultMetric(actualBytes, budgetBytes, files = []) {
    return {
        actualBytes,
        budgetBytes,
        actualKiB: Number((actualBytes / 1024).toFixed(2)),
        budgetKiB: Number((budgetBytes / 1024).toFixed(2)),
        pass: actualBytes <= budgetBytes,
        files,
    };
}

export function evaluatePerformanceBudgets({
    rootDirectory = defaultRoot,
    manifestPath = path.join(rootDirectory, 'public/.vite/manifest.json'),
    config = readJson(path.join(rootDirectory, 'config/performance-budgets.json')),
    checkSourceContracts = true,
} = {}) {
    const manifest = readJson(manifestPath);
    const publicDirectory = path.dirname(path.dirname(manifestPath));
    const errors = [];

    const universalKeys = collectManifestKeys(manifest, config.entries.universalJs);
    const universalJs = measureFiles(publicDirectory, manifestFiles(manifest, universalKeys, '.js'));

    const universalCssFiles = entryFiles(manifest, config.entries.universalCss);
    for (const file of manifestFiles(manifest, universalKeys, '.css')) {
        universalCssFiles.add(file);
    }
    const universalCss = measureFiles(publicDirectory, universalCssFiles);

    const iconFiles = entryFiles(manifest, config.entries.initialIcons);
    const localFontFiles = findLocalFontFiles(publicDirectory, new Set([
        ...universalCssFiles,
        ...iconFiles,
    ]));
    const fontsAndIcons = measureFiles(publicDirectory, new Set([...iconFiles, ...localFontFiles]));
    fontsAndIcons.gzipBytes += Number(config.remoteFontReservationGzipBytes || 0);

    const visualStudioKeys = collectManifestKeys(manifest, [config.entries.visualStudio]);
    const visualStudioExclusiveKeys = new Set(
        [...visualStudioKeys].filter((key) => !universalKeys.has(key)),
    );
    const visualStudio = measureFiles(publicDirectory, manifestFiles(manifest, visualStudioExclusiveKeys, '.js'));

    const chunks = new Map();
    for (const entry of Object.values(manifest)) {
        if (entry.file?.endsWith('.js') && !chunks.has(entry.file)) {
            chunks.set(entry.file, gzipFile(publicDirectory, entry.file));
        }
    }

    const oversizedChunks = [];
    for (const exception of config.chunkExceptions || []) {
        if (!exception.pattern || !exception.reason || !Number(exception.maxGzipBytes)) {
            errors.push('Every chunk exception requires pattern, reason and maxGzipBytes.');
        }
    }
    for (const [file, gzipBytes] of chunks) {
        if (gzipBytes <= config.budgets.individualChunkGzipBytes) {
            continue;
        }
        const exception = matchingChunkException(file, config.chunkExceptions || []);
        if (!exception || gzipBytes > Number(exception.maxGzipBytes || 0)) {
            oversizedChunks.push({ file, gzipBytes, exception: exception || null });
        }
    }

    const metrics = {
        universalJs: resultMetric(universalJs.gzipBytes, config.budgets.universalJsGzipBytes, universalJs.files),
        universalCss: resultMetric(universalCss.gzipBytes, config.budgets.universalCssGzipBytes, universalCss.files),
        initialFontsAndIcons: resultMetric(
            fontsAndIcons.gzipBytes,
            config.budgets.initialFontsAndIconsGzipBytes,
            fontsAndIcons.files,
        ),
        visualStudioInitial: resultMetric(
            visualStudio.gzipBytes,
            config.budgets.visualStudioInitialGzipBytes,
            visualStudio.files,
        ),
        individualChunks: {
            budgetBytes: config.budgets.individualChunkGzipBytes,
            budgetKiB: Number((config.budgets.individualChunkGzipBytes / 1024).toFixed(2)),
            largest: [...chunks].map(([file, gzipBytes]) => ({ file, gzipBytes }))
                .sort((left, right) => right.gzipBytes - left.gzipBytes)
                .slice(0, 10),
            oversized: oversizedChunks,
            pass: oversizedChunks.length === 0,
        },
    };

    for (const [name, metric] of Object.entries(metrics)) {
        if (!metric.pass) {
            errors.push(`${name} exceeds its performance budget.`);
        }
    }
    if (checkSourceContracts) {
        errors.push(...sourceContractErrors(rootDirectory));
    }

    return {
        generatedAt: new Date().toISOString(),
        manifest: path.relative(rootDirectory, manifestPath).replaceAll('\\', '/'),
        remoteFontReservationGzipBytes: Number(config.remoteFontReservationGzipBytes || 0),
        metrics,
        errors,
        pass: errors.length === 0,
    };
}

function printReport(report) {
    for (const [name, metric] of Object.entries(report.metrics)) {
        if (name === 'individualChunks') {
            const largest = metric.largest[0];
            console.log(`${metric.pass ? 'PASS' : 'FAIL'} ${name}: largest ${largest ? `${(largest.gzipBytes / 1024).toFixed(2)} KiB (${largest.file})` : 'n/a'} / ${metric.budgetKiB.toFixed(2)} KiB`);
            continue;
        }
        console.log(`${metric.pass ? 'PASS' : 'FAIL'} ${name}: ${metric.actualKiB.toFixed(2)} / ${metric.budgetKiB.toFixed(2)} KiB gzip`);
    }
    report.errors.forEach((error) => console.error(`ERROR ${error}`));
}

async function main() {
    const options = parseArguments(process.argv.slice(2));
    const rootDirectory = path.resolve(options.root || defaultRoot);
    const manifestPath = path.resolve(rootDirectory, options.manifest || 'public/.vite/manifest.json');
    const configPath = path.resolve(rootDirectory, options.config || 'config/performance-budgets.json');
    const reportPath = path.resolve(rootDirectory, options.report || 'var/reports/performance-budget.json');

    if (!fs.existsSync(manifestPath)) {
        throw new Error(`Vite manifest not found at ${manifestPath}. Run npm run build first.`);
    }

    const report = evaluatePerformanceBudgets({
        rootDirectory,
        manifestPath,
        config: readJson(configPath),
    });
    fs.mkdirSync(path.dirname(reportPath), { recursive: true });
    fs.writeFileSync(reportPath, `${JSON.stringify(report, null, 2)}\n`);
    printReport(report);
    if (!report.pass) {
        process.exitCode = 1;
    }
}

if (process.argv[1] && import.meta.url === pathToFileURL(path.resolve(process.argv[1])).href) {
    main().catch((error) => {
        console.error(error.message);
        process.exitCode = 1;
    });
}
