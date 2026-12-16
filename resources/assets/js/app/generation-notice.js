'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { isFailed, isInFlight, isSuccess } from './item-state';

/**
 * Tell the person a generation is over (recette 10/11, G6). Hidden tab: a
 * browser notification when allowed, a short sound when not; the tab title
 * says it is ready until they come back. Visible tab: a toast.
 *
 * The permission is asked once, from the click on "Generate", and never again
 * after that, whatever the answer. Nothing here may break a generation: every
 * browser API is optional.
 */

const ASKED_KEY = 'generation-notice.asked';
const WATCH_DELAY_MS = 10000;
const WATCH_MAX_MS = 60 * 60 * 1000;
const WATCH_MAX_FAILURES = 5;

const noticed = new Set();
const watching = new Set();

let originalTitle = null;
let returnListener = false;
let asking = false;

function remembered() {
    try {
        return localStorage.getItem(ASKED_KEY) === '1';
    } catch {
        return false;
    }
}

function remember() {
    try {
        localStorage.setItem(ASKED_KEY, '1');
    } catch {
        // Private mode: the browser's own answer still holds.
    }
}

function isHidden() {
    return typeof document !== 'undefined' && document.visibilityState === 'hidden';
}

function canNotify() {
    return typeof Notification !== 'undefined' && Notification.permission === 'granted';
}

/** Where a creation lives, for the click on its notification. */
function creationPath(item) {
    const studio = item.object === 'video' ? 'video' : 'imagine';

    return `/app/${studio}/${encodeURIComponent(item.id)}`;
}

export function noticeText(item) {
    const failed = isFailed(item.state);

    if (item.object === 'video') {
        return failed ? __('Video did not complete') : __('Video ready');
    }

    if (item.object === 'image') {
        return failed ? __('Image did not complete') : __('Image ready');
    }

    return failed ? __('Creation did not complete') : __('Creation ready');
}

/**
 * Ask for the browser's permission, once. Call it from a click: browsers
 * refuse (or ignore) a request that does not follow a gesture. Never on load.
 */
export function askNoticePermission() {
    if (typeof Notification === 'undefined' || Notification.permission !== 'default' || remembered()) {
        return;
    }

    // Chrome and Firefox refuse the request in a cross-origin frame, and it
    // needs HTTPS.
    try {
        if (window.top !== window.self || window.isSecureContext === false) {
            return;
        }
    } catch {
        return;
    }

    // A dismissed prompt ('default') is not an answer: the next click asks
    // again. Two clicks before the answer ask once.
    if (asking) {
        return;
    }

    asking = true;

    try {
        Promise.resolve(Notification.requestPermission())
            .then(answer => {
                if (answer === 'denied' || answer === 'granted') {
                    remember();
                }
            })
            .catch(() => {})
            .finally(() => { asking = false; });
    } catch {
        asking = false;
        // An old browser: the sound and the title still work.
    }
}

function beep() {
    try {
        const Context = window.AudioContext || window.webkitAudioContext;
        const context = new Context();
        const oscillator = context.createOscillator();
        const gain = context.createGain();

        oscillator.type = 'sine';
        oscillator.frequency.value = 880;
        gain.gain.setValueAtTime(0.15, context.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.001, context.currentTime + 0.4);
        oscillator.connect(gain);
        gain.connect(context.destination);
        oscillator.start();
        oscillator.stop(context.currentTime + 0.4);
        oscillator.onended = () => context.close?.();
    } catch {
        // No audio, or the browser wants a gesture first: silence is fine.
    }
}

function restoreTitle() {
    if (originalTitle !== null && !isHidden()) {
        document.title = originalTitle;
        originalTitle = null;
    }
}

function markTitle(text) {
    if (originalTitle === null) {
        originalTitle = document.title;
    }

    document.title = `${text} - ${originalTitle}`;

    if (!returnListener) {
        returnListener = true;
        document.addEventListener('visibilitychange', restoreTitle);
    }
}

/**
 * One notice per item, however many followers see it end. Does nothing for a
 * generation that has not ended.
 */
export function noticeGenerationEnd(item) {
    if (!item?.id || !(isSuccess(item.state) || isFailed(item.state))) {
        return;
    }

    const key = String(item.id);

    if (noticed.has(key)) {
        return;
    }

    noticed.add(key);

    const text = noticeText(item);

    if (!isHidden()) {
        // Already looking at it: the result says it better than a toast.
        if (window.location.pathname !== creationPath(item)) {
            toast.show(text, isFailed(item.state) ? 'ti ti-alert-circle' : 'ti ti-circle-check');
        }
        return;
    }

    markTitle(text);

    if (!canNotify()) {
        beep();
        return;
    }

    try {
        const notification = new Notification(text, { tag: `generation-${key}` });

        notification.onclick = () => {
            window.focus();
            notification.close?.();

            const path = creationPath(item);
            if (window.location.pathname !== path) {
                window.location.href = path;
            }
        };
    } catch {
        // Some mobile browsers only allow notifications from a service worker.
        beep();
    }
}

/**
 * Follow generations started in this page until they end, whichever tab is
 * open (the Créations feed only follows while it is showing). A hidden tab
 * slows timers down; a notice a minute late is fine.
 */
export function watchGenerations(items) {
    (items || []).forEach(item => {
        if (!item?.id || !isInFlight(item.state) || watching.has(String(item.id))) {
            return;
        }

        watchOne(item);
    });
}

function watchOne(item) {
    const key = String(item.id);
    const kind = item.object === 'video' ? 'videos' : 'images';
    const until = Date.now() + WATCH_MAX_MS;
    let failures = 0;

    watching.add(key);

    const step = () => {
        if (noticed.has(key) || Date.now() > until || failures >= WATCH_MAX_FAILURES) {
            watching.delete(key);
            return;
        }

        api.get(`/library/${kind}/${item.id}`, {}, { errorHandler: false })
            .then(response => response.json())
            .then(fresh => {
                failures = 0;

                if (isInFlight(fresh.state)) {
                    setTimeout(step, WATCH_DELAY_MS);
                    return;
                }

                watching.delete(key);
                noticeGenerationEnd(fresh);
            })
            .catch(() => {
                failures++;
                setTimeout(step, WATCH_DELAY_MS);
            });
    };

    setTimeout(step, WATCH_DELAY_MS);
}

/** "3:05" for 185 seconds. */
export function formatElapsed(seconds) {
    const total = Math.max(0, Math.floor(Number(seconds) || 0));

    return `${Math.floor(total / 60)}:${String(total % 60).padStart(2, '0')}`;
}

/**
 * `$elapsed(item.created_at)` in a template: the time since the generation
 * started, ticking each second. Only what the clock says; no estimate.
 */
export function initGenerationClock() {
    const clock = Alpine.reactive({ now: Date.now() });
    let ticking = null;
    let lastRead = 0;

    Alpine.magic('elapsed', () => (since) => {
        lastRead = Date.now();

        // Each tick re-reads the clock while a template shows it; once none
        // has for two seconds (the generation ended, the row left), it stops.
        if (!ticking) {
            ticking = setInterval(() => {
                if (Date.now() - lastRead > 2000) {
                    clearInterval(ticking);
                    ticking = null;
                    return;
                }
                clock.now = Date.now();
            }, 1000);
        }

        if (!since) {
            return '';
        }

        return __('Elapsed: :time', { ':time': formatElapsed(clock.now / 1000 - Number(since)) });
    });
}

/** Tests only. */
export function resetGenerationNotice() {
    noticed.clear();
    watching.clear();
    originalTitle = null;
    asking = false;
}
