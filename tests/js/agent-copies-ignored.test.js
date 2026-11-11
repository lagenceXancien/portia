import fs from 'fs';
import path from 'path';
import picomatch from 'picomatch';
import { normalizePath } from 'vite';
import { afterEach, describe, expect, it, vi } from 'vitest';
import viteConfig from '../../vite.config.mjs';

// Agents build in full copies of the repo under .claude/worktrees (issue #272).

const mainRoot = path.resolve('/srv/portia');
const copyRoot = path.join(mainRoot, '.claude', 'worktrees', 'agent-copy');

// The config as Vite resolves it for `npm run dev`, started from `root`.
function devConfig(root) {
    vi.spyOn(process, 'cwd').mockReturnValue(root);
    try {
        return viteConfig({ command: 'serve', mode: 'development' });
    } finally {
        vi.restoreAllMocks();
    }
}

// Vite hands server.watch.ignored to chokidar, which normalises each entry,
// adds "<entry>/**" for plain paths and tests absolute file paths with
// anymatch/picomatch in dot mode.
function watcherIgnores(root) {
    const ignored = devConfig(root).server.watch.ignored.map((entry) => normalizePath(path.join('', entry)));
    const matchers = ignored
        .concat(ignored.filter((entry) => !picomatch.scan(entry).isGlob).map((entry) => entry + '/**'))
        .map((entry) => picomatch(entry, { dot: true }));

    return (file) => matchers.some((match) => match(normalizePath(path.join(root, file))));
}

describe('dev server watcher', () => {
    afterEach(() => vi.restoreAllMocks());

    it('ignores the agents\' copies of the repo', () => {
        const ignores = watcherIgnores(mainRoot);

        expect(ignores('.claude/worktrees/agent-copy/public/assets/favicon-192.abc123.png')).toBe(true);
        expect(ignores('.claude/worktrees/agent-copy/resources/assets/js/app/index.js')).toBe(true);
        expect(ignores('.claude/worktrees/agent-copy')).toBe(true);
        expect(ignores('.claude/settings.local.json')).toBe(true);
    });

    it('still watches the sources and keeps the earlier ignores', () => {
        const ignores = watcherIgnores(mainRoot);

        expect(ignores('resources/assets/js/app/index.js')).toBe(false);
        expect(ignores('resources/views/layouts/app.twig')).toBe(false);
        expect(ignores('resources/assets/css/index.css')).toBe(false);
        expect(ignores('scripts/install-local-cron.ps1')).toBe(true);
        expect(ignores('var/cache/x.php')).toBe(true);
        expect(ignores('vendor/autoload.php')).toBe(true);
        expect(ignores('.pnpm-store/v3/x')).toBe(true);
    });

    it('still watches its own sources when started inside an agent copy', () => {
        const ignores = watcherIgnores(copyRoot);

        expect(ignores('resources/assets/js/app/index.js')).toBe(false);
        expect(ignores('resources/views/layouts/app.twig')).toBe(false);
        expect(ignores('.claude/worktrees/nested/resources/x.js')).toBe(true);
    });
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
            'config/registry/base.json', 'var/.htaccess']) {
            expect(excluded(file), file).toBe(false);
        }
        expect(excluded('node_modules/vite/package.json')).toBe(true);
        expect(excluded('var/cache/x.php')).toBe(true);
    });
});
