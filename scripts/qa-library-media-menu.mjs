// Real Twig + Alpine + V5 CSS, with API responses intercepted locally. No account or provider call.
// First: node node_modules/vite/bin/vite.js build --outDir var/qa/library-media-build
import { chromium, expect } from '@playwright/test';
import { build } from 'esbuild';
import { execFileSync } from 'node:child_process';
import { readFile, mkdir } from 'node:fs/promises';
import path from 'node:path';
const root = path.resolve(import.meta.dirname, '..');
const out = path.join(root, 'var/qa/library-media-build');
const manifest = JSON.parse(await readFile(path.join(out, '.vite/manifest.json'), 'utf8'));
const bundle = await build({ bundle: true, write: false, format: 'iife', define: { 'import.meta.glob': '__fixtureGlob' }, banner: { js: 'function __fixtureGlob() { return {}; }' }, stdin: { resolveDir: root, contents: `
import Alpine from 'alpinejs';
import { listView } from './resources/assets/js/app/list.js';
import { initItemState } from './resources/assets/js/app/item-state.js';
import { Modal, ModalController } from './resources/assets/js/base/modal.js';
window.Alpine = Alpine; customElements.define('modal-element', Modal); window.modal = new ModalController();
Alpine.store('user', { id: 'owner' }); Alpine.store('recents', { find: () => null, remove: () => {} });
window.openResourceAccessPanel = (type,id) => window.shared = {type,id};
listView(); initItemState(); Alpine.start();
window.fixture = Alpine.$data(document.querySelector('#content'));
` } });
const browser = await chromium.launch({ headless: true });
const shots = path.join(root, 'var/qa/library-media-menu'); await mkdir(shots, { recursive: true });
try {
 for (const [kind, object] of Object.entries({ images:'image', videos:'video', compositions:'composition', speeches:'speech', 'isolated-voices':'isolated_voice' })) {
    const html = execFileSync('php', ['tests/fixtures/library-media-page.php', kind], { cwd: root, encoding: 'utf8' });
    const page = await browser.newPage({ viewport: { width: 1100, height: 800 } });
    page.setDefaultTimeout(10000);
    // Media playback is outside this menu test; the fixture uses a static illustration.
    await page.addInitScript(() => { HTMLMediaElement.prototype.play = () => Promise.resolve(); });
    const errors = []; page.on('pageerror', error => { errors.push(error.message); console.error(error.message); });
    const media = { id:'file-a', url:'/fixture.svg', width:800, height:600, extension:'png' };
    const item = { id:'a', object, title:'Création de test', state:3, created_at:1, model:'test', params:{prompt:'Illustration'}, user:{id:'owner'}, output_file:media, output_files:kind === 'images' ? [media,{...media,id:'file-b'}] : undefined };
    await page.route('**/*', async route => {
        const url = new URL(route.request().url()), pathname = url.pathname;
        if (pathname === '/fixture.js') return route.fulfill({ contentType:'text/javascript', body:bundle.outputFiles[0].text });
        if (pathname === '/style.css' || pathname === '/icons.css') {
            const key = pathname === '/style.css' ? 'resources/assets/css/index.css' : 'resources/assets/css/icons.css';
            return route.fulfill({ contentType:'text/css', body:await readFile(path.join(out,manifest[key].file)) });
        }
        if (pathname.startsWith('/assets/')) return route.fulfill({ body:await readFile(path.join(out,pathname.slice(1))) });
        if (pathname === '/fixture.svg') return route.fulfill({ contentType:'image/svg+xml', body:'<svg xmlns="http://www.w3.org/2000/svg" width="800" height="600"><rect width="800" height="600" fill="#c7d6c7"/><circle cx="400" cy="280" r="150" fill="#6a8670"/></svg>' });
        if (pathname.startsWith('/api/')) {
            let result = pathname.endsWith('/count') ? {count:1} : {data:[item]};
            if (route.request().method() === 'POST') result = {...item,...route.request().postDataJSON()};
            if (route.request().method() === 'DELETE') result = {};
            return route.fulfill({ json:result });
        }
        return route.fulfill({ contentType:'text/html', body:html });
    });
    await page.goto(`http://library.test/app/library/${kind}`);
    const trigger = page.getByTestId('library-media-actions').first(), menu = page.getByTestId('library-media-menu');
    await trigger.click(); await expect(menu).toBeVisible();
    await expect(menu.getByRole('button',{name:'Rename',exact:true})).toBeVisible();
    await expect(menu.getByRole('button',{name:'Share',exact:true})).toBeVisible();
    if (kind === 'images') {
        await menu.locator('summary').click(); await expect(menu.getByRole('link',{name:'Image 2',exact:true})).toHaveAttribute('download', 'Création de test-2.png');
        await expect(menu.getByRole('link',{name:'Animer en vidéo'})).toHaveAttribute('href','app/video?image=a');
    } else await expect(menu.getByRole('link',{name:'Download',exact:true})).toBeVisible();
    await page.screenshot({ path:path.join(shots,`${kind}-desktop.png`) });
    await menu.getByRole('button',{name:'Share',exact:true}).click();
    await expect.poll(() => page.evaluate(() => window.shared)).toEqual({type:'library_item',id:'a'});
    await trigger.click(); await menu.getByRole('button',{name:'Rename',exact:true}).click();
    const modal = page.locator('modal-element[name="library-media-rename"]');
    await expect(modal).toBeVisible(); await modal.locator('input').fill('Titre renommé'); await modal.getByRole('button',{name:'Save',exact:true}).click();
    await expect.poll(() => page.evaluate(() => window.fixture.resources[0]?.title)).toBe('Titre renommé');
    await expect(modal).not.toHaveClass(/open/);
    await page.setViewportSize({width:390,height:720}); await trigger.click(); await expect(menu).toBeVisible();
    const box = await menu.boundingBox(); expect(box.x).toBeGreaterThanOrEqual(0); expect(box.x+box.width).toBeLessThanOrEqual(391); expect(box.y).toBeGreaterThanOrEqual(0); expect(box.y+box.height).toBeLessThanOrEqual(721);
    await page.screenshot({path:path.join(shots,`${kind}-mobile.png`)});
    await page.keyboard.press('Escape'); await expect(menu).toHaveCount(0); await expect(trigger).toBeFocused();
    if (kind === 'images') {
        await trigger.evaluate(button => Object.assign(button.style, {position:'fixed',bottom:'8px',right:'8px'}));
        await trigger.click();
        const lower = await menu.boundingBox(); expect(lower.y).toBeGreaterThanOrEqual(0); expect(lower.y+lower.height).toBeLessThanOrEqual(721);
        await page.keyboard.press('ArrowDown'); await expect(menu.getByRole('button',{name:'Rename',exact:true})).toBeFocused();
        await page.keyboard.press('Escape'); await trigger.evaluate(button => button.removeAttribute('style'));
    }
    // Read-only rows retain output actions but lose management actions.
    await page.evaluate(() => window.fixture.resources[0].access = {capabilities:{read:true,download:true,use:true,edit:false,share:false,trash:false}});
    await trigger.click(); await expect(menu.getByRole('button',{name:'Rename',exact:true})).toHaveCount(0); await expect(menu.getByRole('button',{name:'Delete',exact:true})).toHaveCount(0);
    await page.keyboard.press('Escape');
    await page.evaluate(() => delete window.fixture.resources[0].access);
    await trigger.click(); await menu.getByRole('button',{name:'Delete',exact:true}).click();
    const confirmation = page.locator('modal-element[name="delete-modal"]');
    await expect(confirmation).toHaveClass(/open/);
    await confirmation.getByRole('button',{name:'Delete',exact:true}).click();
    await expect(trigger).toHaveCount(0);
    await expect.poll(() => page.evaluate(() => window.fixture.total)).toBe(0);
    expect(errors).toEqual([]); await page.close(); console.log(`${kind}: menu, sharing, rename, mobile, keyboard, permissions and deletion OK`);
 }
} finally { await browser.close(); }
