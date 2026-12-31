import { expect, test } from '@playwright/test';

/**
 * Video Studio, #443, the screen half: the user says what each image is -- start
 * frame, end frame or reference -- from a menu on the card of the image.
 *
 * Seedance 2.5 (the model whose card lists roles), three images.
 *  - The foot of a card opens the menu; the menu is whole on the screen, over the
 *    row that scrolls, and a click reaches each of its lines.
 *  - « Start frame » on the 2nd: its card says « @Image2 » and « Start », the two
 *    references are held (« Not sent »). From the keyboard, « End frame » on the 3rd.
 *  - The request has the two images that leave and their roles, in step.
 *  - A click on the picture still opens the viewer; Escape closes the menu.
 *  - A model without roles: no menu, and no role in the request.
 *  - On a phone (390 px, touch): a tap opens the menu, whole on the screen, a tap picks.
 *  - Beside a video to edit (01/12): the images are references, start and end are greyed
 *    in the menu with the reason, a start already chosen is held; the video removed, the
 *    roles come back. The bench has no Library video: the video is put on the studio as
 *    the Library picker leaves it, and the request, intercepted, carries its id.
 *
 * The generation endpoint answers from here: no provider is called.
 * AVATAWORK_E2E_SHOTS_DIR, when set, receives the screenshots of the open menu.
 */
const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;
const shotsDir = process.env.AVATAWORK_E2E_SHOTS_DIR;

/** Small coloured pictures, one per name, so the cards are told apart. */
const files = (names: string[]) => `(async () => {
    const make = (name, index) => new Promise(resolve => {
        const canvas = document.createElement('canvas');
        canvas.width = 240; canvas.height = 180;
        const context = canvas.getContext('2d');
        context.fillStyle = 'hsl(' + (index * 47) % 360 + ' 60% 55%)';
        context.fillRect(0, 0, 240, 180);
        context.fillStyle = 'rgba(255,255,255,.85)';
        context.beginPath(); context.arc(120, 90, 46, 0, Math.PI * 2); context.fill();
        canvas.toBlob(blob => resolve(new File([blob], name, { type: 'image/png' })), 'image/png');
    });
    return Promise.all(${JSON.stringify(names)}.map(make));
})()`;

type Sent = { frames: string[]; roles: string[]; model: string | null; sourceVideo: string | null };

async function interceptGeneration(page): Promise<Sent[]> {
    const sent: Sent[] = [];
    await page.route('**/api/ai/videos', async route => {
        const body = (route.request().postDataBuffer() || Buffer.alloc(0)).toString('latin1');
        sent.push({
            frames: [...body.matchAll(/name="frames\[\]"; filename="([^"]*)"/g)].map(match => match[1]),
            roles: [...body.matchAll(/name="frame_roles(?:\[\])?"\r\n\r\n([^\r]*)/g)].map(match => match[1]),
            model: body.match(/name="model"\r\n\r\n([^\r]*)/)?.[1] ?? null,
            sourceVideo: body.match(/name="source_video_id"\r\n\r\n([^\r]*)/)?.[1] ?? null,
        });
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({
                id: `00000000-0000-4000-8000-${String(sent.length).padStart(12, '0')}`, object: 'video', state: 1,
                params: {}, output_file: null, output_files: [], created_at: new Date().toISOString(),
            }),
        });
    });

    return sent;
}

async function openSeedanceWith(page, names: string[]) {
    await page.goto('/app/video', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('form [contenteditable]').first()).toBeVisible({ timeout: 20_000 });
    await page.waitForTimeout(800);

    const selected = await page.evaluate(`(() => {
        const studio = ${data};
        const adapter = studio.adapters.find(item => item.model.key === 'bytedance/seedance-2.5');
        if (!adapter) { return false; }
        studio.selectModel(adapter.model.key);
        return true;
    })()`);
    expect(selected, 'Seedance 2.5 must be enabled on the bench').toBe(true);

    await page.evaluate(`(async () => {
        const pictures = await ${files(names)};
        ${data}.frameItems = pictures.map(file => ({ source: 'file', file }));
    })()`);
    await expect(page.locator('form [data-reference-card]')).toHaveCount(names.length);

    const editor = page.locator('form [contenteditable]').first();
    await editor.click();
    await page.keyboard.type('A slow dolly in');
    await expect.poll(() => page.evaluate(`${data}.prompt`)).toBe('A slow dolly in');
}

/** What each card says at its foot: its tag, its tag and its role on two lines (« @Image1 · Start »), or « Not sent ». */
const feet = page => page.evaluate(() => [...document.querySelectorAll('form [data-reference-card]')].map((card) => {
    const held = card.querySelector('[data-reference-held]');
    const tag = card.querySelector<HTMLElement>('[data-reference-tag]');
    const lines = () => [...tag!.children].filter(line => line.tagName !== 'TEMPLATE').map(line => line.textContent!.trim()).join(' · ');

    return held ? held.textContent!.trim() : (tag && tag.offsetParent !== null ? lines() : null);
})) as Promise<Array<string | null>>;

/**
 * The open menu is whole inside the screen, and each of its lines is what a
 * pointer finds at its centre: nothing cuts it, nothing covers it.
 */
async function expectMenuWholeAndOnTop(page, menu) {
    await expect(menu).toBeVisible();
    await page.waitForTimeout(250);
    const viewport = page.viewportSize()!;
    const box = (await menu.boundingBox())!;
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.y).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(viewport.width);
    expect(box.y + box.height).toBeLessThanOrEqual(viewport.height);

    const items = menu.locator('[role="menuitemradio"]');
    await expect(items).toHaveCount(3);
    for (let index = 0; index < 3; index++) {
        const reached = await items.nth(index).evaluate((item) => {
            const rect = item.getBoundingClientRect();
            const found = document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2);

            return !!found && item.contains(found);
        });
        expect(reached, `the line ${index + 1} of the menu is under the pointer`).toBe(true);
    }
}

test('Seedance 2.5: the role of an image is chosen on its card, by pointer and keyboard, and the request says it', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));
    const warnings: string[] = [];
    page.on('console', message => { if (message.type() === 'warning' || message.type() === 'error') { warnings.push(message.text()); } });

    const sent = await interceptGeneration(page);
    await page.setViewportSize({ width: 1280, height: 800 });
    await openSeedanceWith(page, ['a.png', 'b.png', 'c.png']);

    const cards = page.locator('form [data-reference-card]');
    const trigger = index => cards.nth(index).locator('[data-reference-role-trigger]');
    const menu = index => cards.nth(index).locator('[data-reference-role-menu]');

    // Three images, nothing chosen: references, as the server would take them.
    expect(await feet(page)).toEqual(['@Image1', '@Image2', '@Image3']);
    await expect(page.locator('form [data-reference-role-trigger]')).toHaveCount(3);
    await expect(menu(1)).toBeHidden();

    // The mark that says « this opens » sits after the tag, not on it.
    const gap = await cards.nth(2).evaluate((card) => {
        const range = document.createRange();
        range.selectNodeContents(card.querySelector('[data-reference-tag]')!);
        const mark = card.querySelector('[data-reference-role-trigger] i')!.getBoundingClientRect();

        return mark.left - range.getBoundingClientRect().right;
    });
    expect(gap, 'the chevron does not cover the tag').toBeGreaterThanOrEqual(0);

    // The foot of the 2nd card opens its menu, over the row.
    await trigger(1).click();
    await expect(trigger(1)).toHaveAttribute('aria-expanded', 'true');
    await expectMenuWholeAndOnTop(page, menu(1));
    await expect(menu(1).locator('[role="menuitemradio"]')).toHaveText(['Start frame', 'End frame', 'Reference'].map(text => new RegExp(text)));
    await expect(menu(1).locator('[aria-checked="true"]')).toHaveText(/Reference/);
    await expect(page.locator('x-preview.open'), 'the foot opens the menu, not the viewer').toHaveCount(0);
    if (shotsDir) {
        await page.screenshot({ path: `${shotsDir}/role-menu-desktop.png` });
        await page.locator('form:has([data-reference-card])').first().screenshot({ path: `${shotsDir}/role-menu-desktop-form.png` });
    }

    await menu(1).locator('[data-reference-role-option="start"]').click();
    await expect(menu(1)).toBeHidden();
    await expect.poll(() => feet(page)).toEqual(['Not sent', '@Image2 · Start', 'Not sent']);
    if (shotsDir) {
        await page.locator('form:has([data-reference-card])').first().screenshot({ path: `${shotsDir}/role-start-chosen-desktop-form.png` });
    }

    // Escape closes an open menu without a choice.
    await trigger(0).click();
    await expect(menu(0)).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(menu(0)).toBeHidden();
    expect(await feet(page)).toEqual(['Not sent', '@Image2 · Start', 'Not sent']);

    // The keyboard: Enter on the foot of the 3rd opens its menu, the arrows reach « End frame », Enter takes it.
    await trigger(2).focus();
    await page.keyboard.press('Enter');
    await expect(menu(2)).toBeVisible();
    await expect(menu(2).locator('[data-reference-role-option="reference"]')).toBeFocused();
    await page.keyboard.press('ArrowUp');
    await expect(menu(2).locator('[data-reference-role-option="end"]')).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(menu(2)).toBeHidden();
    await expect.poll(() => feet(page)).toEqual(['Not sent', '@Image2 · Start', '@Image3 · End']);
    await expect(trigger(2)).toBeFocused();

    // The picture still opens the viewer, and no menu.
    await cards.nth(1).locator('img').click({ position: { x: 20, y: 12 } });
    await expect(page.locator('x-preview.open')).toHaveCount(1);
    await expect(page.locator('form [data-reference-role-trigger][aria-expanded="true"]')).toHaveCount(0);
    await page.keyboard.press('Escape');
    await expect(page.locator('x-preview.open')).toHaveCount(0);

    await page.evaluate(`${data}.submit(document.querySelector('form'))`);
    await expect.poll(() => sent.length).toBe(1);
    expect(sent[0].model).toBe('bytedance/seedance-2.5');
    expect(sent[0].frames).toEqual(['b.png', 'c.png']);
    expect(sent[0].roles).toEqual(['start', 'end']);

    // A model whose card lists no role: no menu on the cards, and no role in the request.
    const other = await page.evaluate(`(() => {
        const studio = ${data};
        studio.isProcessing = false;
        const adapter = studio.adapters.find(item => {
            const frames = (studio.activeModelConfig(item, 'all') || {}).frames;
            return frames && !frames.roles;
        });
        if (!adapter) { return null; }
        studio.selectModel(adapter.model.key);
        return adapter.model.key;
    })()`) as string | null;
    expect(other, 'a video model that takes images without roles must be enabled on the bench').not.toBeNull();
    await expect(page.locator('form [data-reference-role-trigger]')).toHaveCount(0);
    expect((await feet(page)).filter(foot => foot === 'Start' || foot === 'End').length).toBeLessThanOrEqual(2);

    await page.evaluate(`${data}.submit(document.querySelector('form'))`);
    await expect.poll(() => sent.length).toBe(2);
    expect(sent[1].model).toBe(other);
    expect(sent[1].frames.length).toBeGreaterThan(0);
    expect(sent[1].roles).toEqual([]);

    expect(warnings.filter(text => /x-anchored|Alpine/.test(text))).toEqual([]);
    expect(errors).toEqual([]);
});

test('Seedance 2.5: beside a video to edit the images are references, start and end greyed with the reason; the video removed, the roles come back', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));

    const sent = await interceptGeneration(page);
    await page.setViewportSize({ width: 1280, height: 800 });
    await openSeedanceWith(page, ['a.png', 'b.png']);

    const images = page.locator('form [data-reference-card]:has([data-reference-role-trigger])');
    const menu = index => images.nth(index).locator('[data-reference-role-menu]');
    const imageFeet = async () => (await feet(page)).slice(0, 2);
    const reason = 'With a video or sound to edit, the images go as references: no start or end image.';

    expect(await imageFeet()).toEqual(['@Image1 · Start', '@Image2 · End']);
    await images.nth(1).locator('[data-reference-role-trigger]').click();
    await menu(1).locator('[data-reference-role-option="start"]').click();
    await expect.poll(imageFeet).toEqual(['Not sent', '@Image2 · Start']);

    const video = '0193a5f0-7c11-7000-8000-00000000c001';
    await page.evaluate(`(() => {
        ${data}.sourceVideo = { id: '${video}', url: null, poster: null, title: 'The video to edit', origin: 'library', target: 'media:video' };
    })()`);

    // The start is held for the video, the other image leaves as a reference.
    await expect.poll(imageFeet).toEqual(['@Image1', 'Not sent']);
    await expect(images.nth(1).locator('[data-reference-held]')).toHaveAttribute('aria-label', reason);

    // Its menu: start and end greyed, described by the reason; reference available.
    await images.nth(1).locator('[data-reference-role-trigger]').click();
    await expect(menu(1)).toBeVisible();
    await page.waitForTimeout(250);
    for (const role of ['start', 'end']) {
        await expect(menu(1).locator(`[data-reference-role-option="${role}"]`)).toHaveAttribute('aria-disabled', 'true');
    }
    await expect(menu(1).locator('[data-reference-role-option="reference"]')).not.toHaveAttribute('aria-disabled', 'true');
    await expect(menu(1).locator('[data-reference-role-unavailable]')).toHaveText(reason);
    const described = await menu(1).locator('[data-reference-role-option="start"]').getAttribute('aria-describedby');
    expect(described).toBe(await menu(1).locator('[data-reference-role-unavailable]').getAttribute('id'));
    // The menu and its reason are whole on the screen.
    const viewport = page.viewportSize()!;
    const box = (await menu(1).boundingBox())!;
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.y).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(viewport.width);
    expect(box.y + box.height).toBeLessThanOrEqual(viewport.height);
    if (shotsDir) {
        await page.locator('form:has([data-reference-card])').first().screenshot({ path: `${shotsDir}/role-video-to-edit-desktop-form.png` });
    }
    // A click on a greyed role changes nothing (Playwright refuses an aria-disabled target: forced, as a pointer would).
    await menu(1).locator('[data-reference-role-option="end"]').click({ force: true });
    expect(await imageFeet()).toEqual(['@Image1', 'Not sent']);
    await page.keyboard.press('Escape');

    await page.evaluate(`${data}.submit(document.querySelector('form'))`);
    await expect.poll(() => sent.length).toBe(1);
    expect(sent[0].sourceVideo).toBe(video);
    expect(sent[0].frames).toEqual(['a.png']);
    expect(sent[0].roles).toEqual(['reference']);

    // The video removed: the start comes back, the other image is held for it again.
    await page.evaluate(`(() => { const studio = ${data}; studio.isProcessing = false; studio.removeSourceVideo(); })()`);
    await expect.poll(imageFeet).toEqual(['Not sent', '@Image2 · Start']);
    await page.evaluate(`${data}.submit(document.querySelector('form'))`);
    await expect.poll(() => sent.length).toBe(2);
    expect(sent[1].sourceVideo).toBeNull();
    expect(sent[1].frames).toEqual(['b.png']);
    expect(sent[1].roles).toEqual(['start']);

    expect(errors).toEqual([]);
});

test('Seedance 2.5: with nine images the menu of a card at the end of the scrolled row is whole, and closes when the row scrolls', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));

    await page.setViewportSize({ width: 1280, height: 800 });
    await openSeedanceWith(page, Array.from({ length: 9 }, (_, index) => `ref-${index + 1}.png`));

    const cards = page.locator('form [data-reference-card]');
    const row = page.locator('form [data-reference-cards]');
    await row.evaluate((el) => { el.style.maxWidth = '320px'; });
    await expect.poll(() => row.evaluate(el => el.scrollWidth > el.clientWidth)).toBe(true);

    await cards.nth(8).scrollIntoViewIfNeeded();
    await page.waitForTimeout(200);
    await cards.nth(8).locator('[data-reference-role-trigger]').click();
    const menu = cards.nth(8).locator('[data-reference-role-menu]');
    await expectMenuWholeAndOnTop(page, menu);
    if (shotsDir) {
        await page.locator('form:has([data-reference-card])').first().screenshot({ path: `${shotsDir}/role-menu-desktop-scrolled-row.png` });
    }

    // The row scrolls under the pointer: the menu does not stay behind, away from its card.
    await row.evaluate((el) => { el.scrollLeft = 0; });
    await expect(menu).toBeHidden();
    expect(errors).toEqual([]);
});

test.describe('on a phone', () => {
    test.use({ hasTouch: true, viewport: { width: 390, height: 844 } });

    test('Seedance 2.5, touch: a tap on the foot of a card opens the role menu, whole on the screen; a tap picks the role', async ({ page }) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));

        const sent = await interceptGeneration(page);
        await openSeedanceWith(page, ['a.png', 'b.png', 'c.png', 'd.png', 'e.png', 'f.png']);

        const cards = page.locator('form [data-reference-card]');
        const last = cards.nth(5);
        await last.scrollIntoViewIfNeeded();
        await page.waitForTimeout(200);

        await last.locator('[data-reference-role-trigger]').tap();
        const menu = last.locator('[data-reference-role-menu]');
        await expectMenuWholeAndOnTop(page, menu);
        await expect(page.locator('x-preview.open'), 'the tap on the foot opens the menu, not the viewer').toHaveCount(0);
        if (shotsDir) {
            await page.screenshot({ path: `${shotsDir}/role-menu-phone.png` });
        }

        await menu.locator('[data-reference-role-option="start"]').tap();
        await expect(menu).toBeHidden();
        await expect.poll(() => feet(page)).toEqual(['Not sent', 'Not sent', 'Not sent', 'Not sent', 'Not sent', '@Image6 · Start']);
        if (shotsDir) {
            await page.screenshot({ path: `${shotsDir}/role-start-chosen-phone.png` });
        }

        // The first card, at the other end of the row.
        await cards.nth(0).scrollIntoViewIfNeeded();
        await page.waitForTimeout(200);
        await cards.nth(0).locator('[data-reference-role-trigger]').tap();
        const first = cards.nth(0).locator('[data-reference-role-menu]');
        await expectMenuWholeAndOnTop(page, first);
        await first.locator('[data-reference-role-option="end"]').tap();
        await expect.poll(() => feet(page)).toEqual(['@Image1 · End', 'Not sent', 'Not sent', 'Not sent', 'Not sent', '@Image6 · Start']);

        await page.evaluate(`${data}.submit(document.querySelector('form'))`);
        await expect.poll(() => sent.length).toBe(1);
        expect(sent[0].frames).toEqual(['a.png', 'f.png']);
        expect(sent[0].roles).toEqual(['end', 'start']);
        expect(errors).toEqual([]);
    });
});

/**
 * Owner's choices of 30/11 on #443.
 *  - D2: a start or end card keeps the @tag the prompt cites, its role on a second
 *    line; neither line is cut, in English nor with the French words.
 *  - D1: a card held for its role shows the chevron of its menu, legible on the amber band.
 *  - D3: a prompt that cites a held image is warned under the cards; the send still goes.
 */
async function tagsRolesAndCitedHeld(page, shot: string) {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));
    const sent = await interceptGeneration(page);
    await openSeedanceWith(page, ['a.png', 'b.png']);
    const cards = page.locator('form [data-reference-card]');
    const warning = page.locator('form [data-reference-cited-held]');

    // D2: nothing chosen, two images: the start and the end, each under its tag.
    expect(await feet(page)).toEqual(['@Image1 · Start', '@Image2 · End']);
    const uncut = await cards.evaluateAll((all) => {
        const fits = (line: HTMLElement, text: string) => {
            const before = line.textContent;
            line.textContent = text;
            const ok = line.scrollWidth <= line.clientWidth;
            line.textContent = before;

            return ok;
        };

        return all.map((card) => {
            const box = card.getBoundingClientRect();
            const lines = [...card.querySelectorAll<HTMLElement>('[data-reference-tag] > span')];

            return lines.every(line => line.scrollWidth <= line.clientWidth
                && line.getBoundingClientRect().bottom <= box.bottom
                && line.getBoundingClientRect().left >= box.left)
                // The French words of the role are as long as « Départ » at most.
                && fits(lines[1], 'Départ') && fits(lines[0], '@Image9');
        });
    });
    expect(uncut, 'the tag and the role fit their card').toEqual([true, true]);
    if (shotsDir) {
        await page.locator('form:has([data-reference-card])').first().screenshot({ path: `${shotsDir}/d2-deduced-${shot}.png` });
    }

    // D1: « Start » on the 2nd, the 1st is held; its chevron is legible on the amber band, beside « Not sent ».
    await cards.nth(1).locator('[data-reference-role-trigger]').click();
    await cards.nth(1).locator('[data-reference-role-option="start"]').click();
    await expect.poll(() => feet(page)).toEqual(['Not sent', '@Image2 · Start']);
    const chevron = await cards.nth(0).evaluate((card) => {
        const mark = card.querySelector('[data-reference-role-trigger] i')!;
        const band = card.querySelector<HTMLElement>('[data-reference-held]')!;
        const at = mark.getBoundingClientRect();
        const found = document.elementFromPoint(at.left + at.width / 2, at.top + at.height / 2);
        // The words of the band, in English and in French (« Non envoyée »), whole and clear of the chevron.
        const before = band.textContent;
        const room = (text: string) => {
            band.textContent = text;
            const words = document.createRange();
            words.selectNodeContents(band);
            const right = words.getBoundingClientRect().right;

            return right <= at.left && band.scrollWidth <= band.clientWidth
                ? 'clear'
                : `cut or under the chevron: words end at ${right.toFixed(1)}, chevron starts at ${at.left.toFixed(1)}, ${band.scrollWidth}/${band.clientWidth}px`;
        };
        const english = room('Not sent');
        const french = room('Non envoyée');
        band.textContent = before;

        return {
            color: getComputedStyle(mark).color,
            onTop: !!found && card.querySelector('[data-reference-role-trigger]')!.contains(found),
            english,
            french,
        };
    });
    expect(chevron).toEqual({ color: 'rgb(255, 255, 255)', onTop: true, english: 'clear', french: 'clear' });
    if (shotsDir) {
        await page.locator('form:has([data-reference-card])').first().screenshot({ path: `${shotsDir}/d1-held-${shot}.png` });
    }

    // D3: the prompt cites the held image: warned; the send still goes, as the cards say.
    await expect(warning).toBeHidden();
    await page.locator('form [contenteditable]').first().click();
    await page.keyboard.press('End');
    await page.keyboard.type(' toward @image1');
    await expect(warning).toBeVisible();
    await expect(warning).toHaveText('The prompt cites @Image1, which the model won’t get with these roles.');
    if (shotsDir) {
        await page.locator('form:has([data-reference-card])').first().screenshot({ path: `${shotsDir}/d3-warning-${shot}.png` });
    }
    await page.evaluate(`${data}.submit(document.querySelector('form'))`);
    await expect.poll(() => sent.length).toBe(1);
    expect(sent[0].frames).toEqual(['b.png']);
    expect(sent[0].roles).toEqual(['start']);

    // Given back the « reference » role, the image leaves again: no warning.
    await page.evaluate(`${data}.isProcessing = false`);
    await cards.nth(1).locator('[data-reference-role-trigger]').click();
    await cards.nth(1).locator('[data-reference-role-option="reference"]').click();
    await expect.poll(() => feet(page)).toEqual(['@Image1', '@Image2']);
    await expect(warning).toBeHidden();
    expect(errors).toEqual([]);
}

test('Seedance 2.5, desktop: a start card keeps its @tag, a held card shows its chevron, a held image cited is warned', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await tagsRolesAndCitedHeld(page, 'desktop');
});

test.describe('the owner\'s choices on a phone', () => {
    test.use({ hasTouch: true, viewport: { width: 390, height: 844 } });

    test('Seedance 2.5, 390 px: a start card keeps its @tag, a held card shows its chevron, a held image cited is warned', async ({ page }) => {
        await tagsRolesAndCitedHeld(page, 'phone');
    });
});
