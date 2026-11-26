import fs from 'fs';
import os from 'os';
import path from 'path';
import { createServer, normalizePath } from 'vite';
import { afterAll, describe, expect, it, vi } from 'vitest';
import viteConfig from '../../vite.config.mjs';

// Agents build in full copies of the repo under .claude/worktrees (issue #272).

const scratch = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'portia-watch-')));
afterAll(() => fs.rmSync(scratch, { recursive: true, force: true }));

// A checkout with an agent's copy of the repo in it.
function checkout(name) {
    const root = path.join(scratch, name);
    for (const file of [
        'resources/assets/js/app/index.js',
        'resources/views/layouts/app.twig',
        'scripts/install-local-cron.ps1',
        'var/cache/x.php',
        'vendor/autoload.php',
        '.pnpm-store/v3/index.json',
        '.claude/settings.local.json',
        // A sibling sharing the prefix (Claude Code plugin manifests) is not a copy.
        '.claude-plugin/plugin.json',
        '.claude/worktrees/agent-copy/resources/assets/js/app/index.js',
        '.claude/worktrees/agent-copy/resources/views/layouts/app.twig',
        '.claude/worktrees/agent-copy/public/assets/favicon-192.abc123.png',
        '.claude/worktrees/agent-copy/.claude/worktrees/nested/resources/x.js',
    ]) {
        fs.mkdirSync(path.dirname(path.join(root, file)), { recursive: true });
        fs.writeFileSync(path.join(root, file), '');
    }
    return root;
}

// `npm run dev` started from `root`: the real config, as Vite calls it, and
// Vite's own file watcher. Returns the directories it watches, relative to
// root, once the scan has reached the `expected` ones and settled.
async function watchedDirectories(root, expected) {
    vi.spyOn(process, 'cwd').mockReturnValue(root);
    let config;
    try {
        config = viteConfig({ command: 'serve', mode: 'development' });
    } finally {
        vi.restoreAllMocks();
    }

    const server = await createServer({
        ...config,
        configFile: false,
        root,
        logLevel: 'silent',
        cacheDir: path.join(root, 'node_modules/.vite'),
        optimizeDeps: { noDiscovery: true, include: [] },
        server: { ...config.server, middlewareMode: true, hmr: false, ws: false },
    });
    try {
        // chokidar's "ready" fires early when some watched paths are missing
        // (the .env files here): wait for the scan to settle instead.
        let watched = [];
        for (let stable = 0, deadline = Date.now() + 15000; stable < 6 && Date.now() < deadline;) {
            await new Promise((resolve) => setTimeout(resolve, 50));
            const now = Object.keys(server.watcher.getWatched())
                .map((directory) => normalizePath(path.relative(root, directory))).sort();
            stable = expected.every((directory) => now.includes(directory)) && now.join() === watched.join() ? stable + 1 : 0;
            watched = now;
        }
        return watched;
    } finally {
        await server.close();
    }
}

describe('dev server watcher', () => {
    it('leaves out the agents\' copies and still watches the sources', async () => {
        const sources = ['resources/assets/js/app', 'resources/views/layouts', '.claude-plugin'];
        const watched = await watchedDirectories(checkout('main'), sources);

        expect(watched).toEqual(expect.arrayContaining(sources));
        expect(watched.filter((directory) => directory === '.claude' || directory.startsWith('.claude/'))).toEqual([]);
        // The earlier ignores still hold.
        expect(watched).not.toContain('scripts');
        expect(watched).not.toContain('var/cache');
        expect(watched).not.toContain('vendor');
        expect(watched.filter((directory) => directory.startsWith('.pnpm-store'))).toEqual([]);
    }, 30000);

    it('leaves them out when the checkout path holds glob characters', async () => {
        const sources = ['resources/assets/js/app', 'resources/views/layouts'];
        const watched = await watchedDirectories(checkout('Projets (2) [old]'), sources);

        expect(watched).toEqual(expect.arrayContaining(sources));
        expect(watched.filter((directory) => directory === '.claude' || directory.startsWith('.claude/'))).toEqual([]);
    }, 30000);

    it('still watches its own sources when started inside an agent copy', async () => {
        const sources = ['resources/assets/js/app', 'resources/views/layouts', 'public/assets'];
        const watched = await watchedDirectories(path.join(checkout('copy'), '.claude/worktrees/agent-copy'), sources);

        expect(watched).toEqual(expect.arrayContaining(sources));
        expect(watched.filter((directory) => directory === '.claude' || directory.startsWith('.claude/'))).toEqual([]);
    }, 30000);
});

// Docker's .dockerignore semantics (moby/patternmatcher): patterns are
// cleaned and relative to the context root, "**" spans directories, "*" and
// "?" stay within one segment, a path is excluded when it or a parent
// matches, and the last matching pattern wins ("!" re-includes).
function dockerignore(file) {
    const patterns = fs.readFileSync(file, 'utf8').split(/\r?\n/)
        .map((line) => line.trim())
        .filter((line) => line !== '' && !line.startsWith('#'))
        .map((line) => {
            const negated = line.startsWith('!');
            const cleaned = path.posix.normalize((negated ? line.slice(1) : line).trim()).replace(/^\/+|\/+$/g, '');
            return { negated, regex: dockerPatternRegex(cleaned) };
        });

    return (target) => {
        const parts = target.split('/');
        const candidates = parts.map((_, index) => parts.slice(0, index + 1).join('/'));
        let excluded = false;
        for (const { negated, regex } of patterns) {
            if (candidates.some((candidate) => regex.test(candidate))) {
                excluded = !negated;
            }
        }
        return excluded;
    };
}

function dockerPatternRegex(pattern) {
    let source = '^';
    for (let index = 0; index < pattern.length; index++) {
        const char = pattern[index];
        if (char === '*' && pattern[index + 1] === '*') {
            index++;
            if (pattern[index + 1] === '/') {
                index++;
                source += '(.*/)?';
            } else {
                source += '.*';
            }
        } else if (char === '*') {
            source += '[^/]*';
        } else if (char === '?') {
            source += '[^/]';
        } else if (char === '\\') {
            index++;
            source += pattern[index].replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        } else if (char === '[') {
            const end = pattern.indexOf(']', index);
            source += pattern.slice(index, end + 1).replace('[!', '[^');
            index = end;
        } else {
            source += char.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        }
    }
    return new RegExp(source + '$');
}

describe('docker build context', () => {
    const excluded = dockerignore(path.resolve('.dockerignore'));

    it('leaves out the agents\' copies and local Claude settings', () => {
        expect(excluded('.claude')).toBe(true);
        expect(excluded('.claude/worktrees/agent-copy/node_modules/vite/package.json')).toBe(true);
        expect(excluded('.claude/worktrees/agent-copy/src/Kernel.php')).toBe(true);
        expect(excluded('.claude/settings.local.json')).toBe(true);
    });

    it('still sends what the image is built from', () => {
        for (const file of ['Dockerfile', 'composer.json', 'package.json', 'src/Ai/Domain/x.php',
            'resources/assets/js/app/index.js', 'docker/entrypoint.sh', 'public/index.php', 'packages/avatawork/x/composer.json',
            'config/registry/base.json', 'var/.htaccess',
            // A sibling sharing the prefix is not Claude Code state.
            '.claude-plugin/plugin.json']) {
            expect(excluded(file), file).toBe(false);
        }
        expect(excluded('node_modules/vite/package.json')).toBe(true);
        expect(excluded('var/cache/x.php')).toBe(true);
    });
});
