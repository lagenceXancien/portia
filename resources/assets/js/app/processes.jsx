'use strict';

// The processes of a workspace (lot 5 of « Workflows Portia : une seule expérience », 16/11): a list to read.
// They are made and changed in the Chat, whose sheet writes them; everyone reads them here and launches them
// from a folder. The block drawing and its side chat are gone.

import Alpine from 'alpinejs';
import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { render, unmountComponentAtNode } from 'react-dom';

import api from './api';
import agentApi from './agent-api.js';
import { toast } from '../base/toast';
import { confirmWindow } from '../base/confirm';
import { __, p__ } from '../base/translate';
import { blockTitle, startsKey, startsText, stepName, whoText } from './process-blocks.js';
import { toText } from './process-text.jsx';
import { readingOrder } from './process-layout.js';
import { ProcessTriggerPanel } from './process-trigger-panel.jsx';
import { launchFromPage } from './chat-process-launch.js';

const errorText = (error) => error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.');
const quiet = { errorHandler: false };

/** Found without its accents or case (lot 5): « etape » finds « Étape ». */
const plain = (text) => (text || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

const foldersText = (count) => (count === 1 ? __('1 folder') : __(':count folders', { ':count': count }));

/** The version a process shows: a draft never published reads as its draft. */
const shownVersion = (process) => (process.published === false ? { ...process, ...(process.draft || {}) } : process);

/** A process as the list shows it (lot 6): its blocks, its phases, how it starts. */
function listed(process) {
    const nodes = shownVersion(process).nodes || [];
    // Counted like a run's steps everywhere else: a milestone is a mark, not a step.
    const blocks = nodes.filter((node) => !['start', 'end', 'milestone'].includes(node.type)).length;
    const phases = new Set(nodes.map((node) => (node.config?.phase || '').trim().toLowerCase()).filter(Boolean)).size;
    const starts = process.starts;
    // In a few words in its column, as a sentence when pointed at.
    const short = !starts ? __('By hand') : starts.event === 'call' ? __('Call address') : starts.event === 'schedule'
        ? ({ week: __('Every week'), month: __('Every month') }[starts.every] || (starts.at || '').split('-').reverse().join('/'))
        : {
            'folder.created|top': __('Project created'),
            'folder.created|': __('Folder created'),
            'folder.document_added|': __('Document added'),
            'meeting.transcribed|': __('Meeting transcribed'),
        }[startsKey(starts)] || startsText(starts);
    return {
        meta: [blocks === 1 ? __('1 block') : __(':count blocks', { ':count': blocks }), phases && (phases === 1 ? __('1 phase') : __(':count phases', { ':count': phases }))].filter(Boolean).join(' · '),
        how: !starts ? 'hand' : ['schedule', 'call'].includes(starts.event) ? starts.event : 'event',
        starts: short,
        said: startsText(starts) || __('By hand, from the Chat'),
    };
}

/** « Today », or the day and month: the last launch of a process. */
function launchedText(seconds) {
    if (!seconds) return null;
    const date = new Date(seconds * 1000);
    if (date.toDateString() === new Date().toDateString()) return __('Today');
    return date.toLocaleDateString(document.documentElement.lang || undefined, { day: 'numeric', month: 'short', ...(date.getFullYear() === new Date().getFullYear() ? {} : { year: 'numeric' }) });
}

const STARTS_ICON = { hand: 'hand-click', event: 'bolt', schedule: 'calendar-repeat', call: 'webhook' };

/** Launches the process in the Chat, for whoever may. */
function LaunchButton({ process, className = '' }) {
    if (!process.launchable) return null;
    return (
        <button type="button" className={`button button-sm ${className}`} onClick={(event) => { event.stopPropagation(); launchFromPage(process); }} data-testid="process-launch">
            <i className="ti ti-player-play" aria-hidden="true"></i> {p__('button', 'Launch')}
        </button>
    );
}

/** The hour a process on a date starts at (30/12), changed here without writing the process again. */
function StartTime({ process, time, onSaved }) {
    const [value, setValue] = useState(time);
    const [saving, setSaving] = useState(false);
    useEffect(() => { setValue(time); }, [process.id, time]);
    const save = async (event) => {
        event.preventDefault();
        setSaving(true);
        try {
            await api.put(`/processes/${process.id}/start-time`, { time: value }, quiet);
            await onSaved();
            toast.success(__('Start time saved.'));
        } catch (error) {
            toast.error(errorText(error));
        } finally {
            setSaving(false);
        }
    };
    return (
        <form className="flex gap-3 items-center" onSubmit={save} data-testid="process-start-time">
            <label className="text-sm" htmlFor="process-start-time">{__('Start time')}</label>
            <input id="process-start-time" type="time" required className="w-32 input input-sm" value={value} onChange={(event) => setValue(event.target.value)} />
            {value !== time && (
                <button type="submit" className="button button-sm" disabled={saving}>{saving ? __('Saving…') : p__('button', 'Save')}</button>
            )}
        </form>
    );
}

/**
 * A process read as a sentence (lot 5, 16/11), as the Chat's sheet shows it: what starts it, its steps in
 * order and who does each. « Change it in the Chat » hands it over to the Chat, quoted, to be written again.
 */
function ProcessWindow({ process, choices, agents, canChange, canManage, onClose, onRefresh }) {
    const ref = useRef(null);
    const [tab, setTab] = useState('overview');
    const [triggerSave, setTriggerSave] = useState(null);
    useEffect(() => { setTab('overview'); setTriggerSave(null); }, [process?.id]);
    useEffect(() => {
        const element = ref.current;
        if (!process || !element) return undefined;
        const away = (event) => { if (event.target === element) onClose(); };
        const escape = (event) => { if (event.key === 'Escape') onClose(); };
        element.addEventListener('click', away);
        window.addEventListener('keydown', escape);
        return () => {
            element.removeEventListener('click', away);
            window.removeEventListener('keydown', escape);
        };
    }, [process, onClose]);
    const version = process ? shownVersion(process) : null;
    const steps = version ? readingOrder({ nodes: version.nodes || [], edges: version.edges || [] }) : [];
    const showTrigger = Boolean(canChange && process && process.published !== false);
    const who = (node) => (node.type === 'agent'
        ? agents.find((agent) => agent.id === node.config?.agent_id)?.name
        : whoText(node.config?.who, choices));
    const change = () => {
        try {
            sessionStorage.setItem('avatawork:process-edit', JSON.stringify({ id: process.id, name: version.name, text: toText(version, choices, agents) }));
        } catch (_) { /* the Chat opens without it */ }
        window.location.href = '/app/chat';
    };
    return (
        <modal-element ref={ref} class={`group/modal ${process ? 'open' : ''}`}>
            {version && (
                <div className="flex flex-col gap-5 !overflow-hidden max-h-[85vh] modal" role="dialog" aria-modal="true" aria-labelledby="process-read-title" data-testid="process-window">
                    <div className="flex flex-col gap-4 shrink-0">
                        <div className="flex gap-4 justify-between items-start">
                            <div className="flex flex-col gap-1 min-w-0">
                                {/* Chantier 4, lot 4.4 (mockup « Processus · fiche »): how it starts reads under its name. */}
                                <h2 id="process-read-title">{version.name || p__('process', 'Unnamed')}</h2>
                                <p className="text-sm text-content-dimmed">{startsText(version.starts) || __('By hand, from the Chat')}</p>
                                {version.description && <p className="text-sm text-content-dimmed">{version.description}</p>}
                            </div>
                            <button type="button" className="flex justify-center items-center rounded-full border border-transparent size-8 shrink-0 bg-line-dimmed hover:border-line cursor-pointer" aria-label={p__('button', 'Close')} onClick={onClose}>
                                <i className="text-xl ti ti-x"></i>
                            </button>
                        </div>
                        {showTrigger && (
                            <div className="tabs tabs-sm self-start" role="tablist">
                                <button type="button" role="tab" aria-selected={tab === 'overview'} className={tab === 'overview' ? 'active' : ''} onClick={() => setTab('overview')} data-testid="process-tab-overview">
                                    {p__('tab', 'Overview')}
                                </button>
                                <button type="button" role="tab" aria-selected={tab === 'trigger'} className={tab === 'trigger' ? 'active' : ''} onClick={() => setTab('trigger')} data-testid="process-tab-trigger">
                                    {version.starts?.event === 'call' && <span className="rounded-full size-1.5 bg-success me-1.5" aria-hidden="true"></span>}
                                    {p__('tab', 'Trigger')}
                                </button>
                            </div>
                        )}
                    </div>
                    <div className="flex-1 min-h-0 overflow-y-auto scrollbar-hairline -mx-2 px-2 py-0.5" data-testid="process-window-body">
                        {tab === 'trigger' && showTrigger ? (
                            <ProcessTriggerPanel process={process} version={version} onSaved={onRefresh} onSaveStateChange={setTriggerSave} />
                        ) : (
                            <div className="flex flex-col gap-2">
                                {canManage && process.published !== false && version.starts?.event === 'schedule' && (
                                    <div className="pb-3"><StartTime process={process} time={version.starts.time || '08:00'} onSaved={onRefresh} /></div>
                                )}
                                <h4 className="text-[11px] font-semibold tracking-wide uppercase text-content-dimmed">{steps.length === 1 ? __('Its step') : __('Its :count steps', { ':count': steps.length })}</h4>
                                <ol className="flex flex-col gap-3">
                                    {steps.map((node, index) => (
                                        <li key={node.id} className="flex gap-3 items-start text-sm">
                                            <span className="grid place-items-center text-xs font-semibold rounded-[8px] size-6 shrink-0 bg-intermediate">{index + 1}</span>
                                            <span className="flex flex-col pt-0.5 min-w-0">
                                                <span className="font-medium">{stepName(node)}</span>
                                                <span className="text-xs text-content-dimmed">{[blockTitle(node.type), who(node)].filter(Boolean).join(' · ')}</span>
                                            </span>
                                        </li>
                                    ))}
                                </ol>
                            </div>
                        )}
                    </div>
                    <div className="flex flex-col gap-3 pt-4 border-t border-line-dimmed shrink-0">
                        {tab === 'overview' || !showTrigger ? (
                            canChange ? (
                                <>
                                    <p className="text-xs text-content-dimmed">{__('Say the change in the Chat; its sheet follows. Once saved, the folders under way keep their version.')}</p>
                                    <div className="flex flex-wrap gap-2 justify-end">
                                        <button type="button" className="button button-sm button-outline" onClick={onClose}>{p__('button', 'Close')}</button>
                                        <button type="button" className={`button button-sm ${process.launchable ? 'button-outline' : ''}`} onClick={change} data-testid="process-change-in-chat">
                                            <i className="ti ti-message-2"></i> {p__('button', 'Change it in the Chat')}
                                        </button>
                                        <LaunchButton process={process} />
                                    </div>
                                </>
                            ) : (
                                <>
                                    <ul className="info"><li>{__('The owner of the workspace, or whoever they allow, changes it in the Chat.')}</li></ul>
                                    <LaunchButton process={process} className="self-end" />
                                </>
                            )
                        ) : (
                            <div className="flex flex-wrap gap-2 justify-end">
                                <button type="button" className="button button-sm button-outline" onClick={onClose}>{p__('button', 'Close')}</button>
                                {triggerSave?.dirty && (
                                    <button type="button" className="button button-sm" disabled={triggerSave.saving} onClick={() => triggerSave.save()} data-testid="trigger-save-btn">
                                        <i className="ti ti-check"></i> {triggerSave.saving ? __('Saving…') : p__('button', 'Save')}
                                    </button>
                                )}
                            </div>
                        )}
                    </div>
                </div>
            )}
        </modal-element>
    );
}

function ProcessesRoot() {
    const [state, setState] = useState({ loading: true, data: [], can_manage: false, positions: [], people: [] });
    const [agents, setAgents] = useState([]);
    const [templates, setTemplates] = useState([]);
    const [open, setOpen] = useState(null);

    const load = useCallback(async () => {
        try {
            const response = (await api.get('/processes', {}, quiet)).data;
            setState({ loading: false, ...response });
        } catch (error) {
            setState((current) => ({ ...current, loading: false }));
            toast.error(errorText(error));
        }
    }, []);

    useEffect(() => { load(); }, [load]);
    useEffect(() => {
        agentApi.get('/missions/catalogue')
            .then((response) => setAgents(response.data?.agents || []))
            .catch(() => setAgents([]));
        // The Editor's models (08/11): a « Document » block names one, written back by its title.
        api.get('/editor/documents/templates', {}, quiet)
            .then((response) => setTemplates((response.data.data || []).map(({ key, title }) => ({ key, title }))))
            .catch(() => setTemplates([]));
    }, []);

    const choices = useMemo(() => ({
        positions: state.positions || [], people: state.people || [], teams: state.teams || [], processes: state.data, templates,
    }), [state.positions, state.people, state.teams, state.data, templates]);

    const removeProcess = async (process) => {
        if (!await confirmWindow({ heading: p__('heading', 'Remove the process'), message: __('Remove “:name”? The runs already launched go on.', { ':name': process.name }), confirm: p__('button', 'Remove') })) return;
        try {
            await api.delete('/processes/' + process.id, quiet);
            load();
        } catch (error) {
            toast.error(errorText(error));
        }
    };

    // Lot 6 (09/11): how each one starts, where it runs, when it was last launched; found by name or state.
    const [query, setQuery] = useState('');
    const [view, setView] = useState('all');
    const [display, setDisplay] = useState(() => {
        try { return localStorage.getItem('aw_processes_view') || 'cards'; } catch { return 'cards'; }
    });
    const switchDisplay = (mode) => {
        setDisplay(mode);
        try { localStorage.setItem('aw_processes_view', mode); } catch {}
    };
    const [menuId, setMenuId] = useState(null);
    const views = [['all', __('All')], ['running', __('Running')], ['alone', __('Start alone')]];
    const shown = state.data.filter((process) => {
        if (query.trim() && !plain(`${process.name} ${process.description || ''}`).includes(plain(query.trim()))) return false;
        if (view === 'running') return process.running > 0;
        if (view === 'alone') return Boolean(process.starts);
        return true;
    });
    useEffect(() => {
        if (!menuId) return undefined;
        const away = () => setMenuId(null);
        window.addEventListener('click', away);
        return () => window.removeEventListener('click', away);
    }, [menuId]);
    const closeWindow = useCallback(() => setOpen(null), []);

    return (
        <div className="overflow-y-auto h-full" data-testid="processes-list">
            <div className="flex flex-col gap-6 p-4 mx-auto w-full max-w-5xl lg:px-6 lg:pt-8 lg:pb-8">
                <div className="flex gap-4 justify-between items-center">
                    <h1 className="min-w-0 truncate">{p__('heading', 'Processes')}</h1>
                    {state.can_change_in_chat && (
                        <a className="button button-sm shrink-0" href="/app/chat">
                            <i className="ti ti-plus" aria-hidden="true"></i> {p__('button', 'Describe one in the Chat')}
                        </a>
                    )}
                </div>
                <ProcessWindow process={open && (state.data.find((one) => one.id === open.id) || open)} choices={choices} agents={agents} canChange={state.can_change_in_chat === true} canManage={state.can_manage === true} onClose={closeWindow} onRefresh={load} />
                {!state.loading && state.data.length > 0 && (
                    // Chantier 4, lot 4.4: calm search + segmented filters + Cards/List toggle (Claude /artifacts grammar).
                    <div className="flex flex-wrap gap-2 items-center">
                        <div className="flex gap-2 items-center px-3 h-9 min-w-48 grow rounded-[10px] bg-main shadow-field">
                            <i className="text-lg ti ti-search text-content-dimmed" aria-hidden="true"></i>
                            <input className="p-0 text-sm bg-transparent border-0 grow focus:ring-0" value={query} placeholder={__('Search…')} aria-label={__('Search…')} onChange={(event) => setQuery(event.target.value)} />
                        </div>
                        <div className="tabs tabs-sm" role="tablist">
                            {views.map(([key, text]) => (
                                <button key={key} type="button" role="tab" aria-selected={view === key} className={view === key ? 'active' : ''} onClick={() => setView(key)}>{text}</button>
                            ))}
                        </div>
                        <div className="hidden tabs tabs-sm sm:flex" role="radiogroup" aria-label={p__('label', 'Display')}>
                            <button type="button" role="radio" aria-checked={display === 'cards'} className={display === 'cards' ? 'active' : ''} aria-label={p__('label', 'Cards')} onClick={() => switchDisplay('cards')}><i className="ti ti-layout-grid" aria-hidden="true"></i></button>
                            <button type="button" role="radio" aria-checked={display === 'list'} className={display === 'list' ? 'active' : ''} aria-label={p__('label', 'List')} onClick={() => switchDisplay('list')}><i className="ti ti-list" aria-hidden="true"></i></button>
                        </div>
                        <span className="px-1 text-xs text-content-dimmed" role="status">{shown.length === 1 ? __('1 process') : __(':count processes', { ':count': shown.length })}</span>
                    </div>
                )}
                {/* Vague 1 (22/11): while it loads, the cards' shape; empty, the design system's empty page with its one gesture. */}
                {state.loading && (
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3" aria-hidden="true">
                        {[0, 1, 2].map((n) => (
                            <div key={n} className="flex flex-col gap-2 p-1.5 aw-card">
                                <span className="aspect-[16/10] w-full rounded-xl loading"></span>
                                <span className="px-2 py-1.5 flex flex-col gap-1.5"><span className="w-2/3 h-4 rounded loading"></span><span className="w-1/2 h-3 rounded loading"></span></span>
                            </div>
                        ))}
                    </div>
                )}
                {!state.loading && state.data.length === 0 && (
                    <div className="flex flex-col gap-1 items-center py-12 text-center">
                        <span className="grid place-items-center mb-3 rounded-[13px] size-11 bg-intermediate text-content-dimmed"><i className="text-xl ti ti-route"></i></span>
                        <span className="text-[15px] leading-[22px] font-semibold">{p__('heading', 'No process yet')}</span>
                        <span className="max-w-[42ch] text-[13px] leading-[19px] text-content-dimmed">
                            {/* Recette 13/12: in a personal workspace this sent the person to a Chat that cannot make one. */}
                            {state.can_change_in_chat
                                ? __('Describe the first one in the Chat: from a new lead to the project’s kick-off, for instance.')
                                : __('Processes are made in a shared workspace, by its owner or a person the owner allowed.')}
                        </span>
                        {state.can_change_in_chat && (
                            <a className="mt-4 button button-sm" href="/app/chat"><i className="ti ti-message-2"></i> {p__('button', 'Describe one in the Chat')}</a>
                        )}
                    </div>
                )}
                {!state.loading && state.data.length > 0 && display === 'cards' && (
                    <div className="flex flex-col gap-3">
                        {shown.length === 0 && <p className="p-6 text-center box text-content-dimmed">{__('No process matches.')}</p>}
                        <ul className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            {shown.map((process) => {
                                const row = listed(process);
                                const last = launchedText(process.last_run_at);
                                const title = shownVersion(process).name || p__('process', 'Unnamed');
                                return (
                                    <li key={process.id} className="group aw-card p-1.5 cursor-pointer" data-testid="process-row" onClick={() => setOpen(process)}>
                                        <div className="aw-card-cover">
                                            <span className="aw-card-icon-tile">
                                                <i className={`text-lg ti ti-${STARTS_ICON[row.how] || 'route'}`} aria-hidden="true"></i>
                                            </span>
                                            <span className="aw-card-editorial-title">{title}</span>
                                            {process.published === false && (
                                                <span className="aw-card-pill absolute top-2.5 start-2.5">{__('Draft')}</span>
                                            )}
                                            <span className="aw-card-pill absolute bottom-2.5 end-2.5">
                                                {process.running > 0 ? (
                                                    <>
                                                        <span className="rounded-full size-1.5 bg-success" aria-hidden="true"></span>
                                                        <span>{foldersText(process.running)}</span>
                                                    </>
                                                ) : (
                                                    <span>{row.meta}</span>
                                                )}
                                            </span>
                                        </div>
                                        <div className="flex items-start justify-between gap-2 px-2 pt-2.5 pb-1.5 min-w-0">
                                            <button type="button" className="flex flex-col gap-0.5 min-w-0 text-start">
                                                <span className="text-sm font-semibold truncate text-content">{title}</span>
                                                <span className="flex gap-1.5 items-center text-xs truncate text-content-dimmed" title={row.said}>
                                                    <span className="truncate">{row.starts}</span>
                                                    <span>·</span>
                                                    <span className="shrink-0">{last || __('Never launched')}</span>
                                                </span>
                                                {process.for_me > 0 && (
                                                    <span className="inline-flex mt-1 w-max badge badge-info" data-testid="process-for-me">{process.for_me === 1 ? __('1 for you') : __(':count for you', { ':count': process.for_me })}</span>
                                                )}
                                            </button>
                                            {(state.can_manage || process.editable === true) && (
                                                <div className="relative shrink-0 ms-auto opacity-0 group-hover:opacity-100 focus-within:opacity-100 transition-opacity" onClick={(event) => event.stopPropagation()}>
                                                    <button type="button" className="flex justify-center items-center rounded-lg size-7 text-content-dimmed hover:bg-intermediate hover:text-content" aria-label={p__('button', 'Options')} onClick={(event) => { event.nativeEvent.stopImmediatePropagation(); setMenuId(menuId === process.id ? null : process.id); }}>
                                                        <i className="text-base ti ti-dots" aria-hidden="true"></i>
                                                    </button>
                                                    <ul className="menu" role="menu" data-open={menuId === process.id || undefined}>
                                                        <li role="none"><button type="button" className="menu-item text-failure" role="menuitem" onClick={() => { setMenuId(null); removeProcess(process); }}><i className="ti ti-trash"></i><span>{p__('button', 'Remove')}</span></button></li>
                                                    </ul>
                                                </div>
                                            )}
                                            <LaunchButton process={process} className="button-outline shrink-0" />
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>
                    </div>
                )}
                {!state.loading && state.data.length > 0 && display === 'list' && (
                    <div className="flex flex-col gap-1 text-sm">
                        <div className="hidden gap-4 px-3.5 pb-1 text-[11px] font-semibold tracking-wide uppercase whitespace-nowrap md:grid md:grid-cols-12 text-content-dimmed">
                            <span className="col-span-4 ps-[50px]">{p__('label', 'Process')}</span>
                            <span className="col-span-3">{p__('label', 'Starts')}</span>
                            <span className="col-span-2">{p__('label', 'Running')}</span>
                            <span className="col-span-3">{p__('label', 'Last launch')}</span>
                        </div>
                        {shown.length === 0 && <p className="p-6 text-center box text-content-dimmed">{__('No process matches.')}</p>}
                        <ul className="flex flex-col gap-0.5">
                            {shown.map((process) => {
                                const row = listed(process);
                                const last = launchedText(process.last_run_at);
                                return (
                                    // The whole row opens the process; its name is the button the keyboard reaches.
                                    <li key={process.id} className="gap-4 items-center px-3.5 py-3 rounded-xl cursor-pointer md:grid md:grid-cols-12 hover:bg-intermediate" data-testid="process-row" onClick={() => setOpen(process)}>
                                        <div className="flex gap-3 items-center min-w-0 md:col-span-4">
                                            <span className="grid place-items-center rounded-[11px] size-[38px] shrink-0 bg-main shadow-[0_0_0_1px_var(--color-line-dimmed)]"><i className="text-lg ti ti-route text-content-dimmed"></i></span>
                                            <button type="button" className="flex flex-col gap-0.5 min-w-0 text-start">
                                                <span className="flex gap-2 items-center min-w-0 font-semibold">
                                                    <span className="truncate">{shownVersion(process).name || p__('process', 'Unnamed')}</span>
                                                    {process.published === false && <span className="badge shrink-0">{__('Draft')}</span>}
                                                </span>
                                                <span className="text-xs text-content-dimmed">{row.meta}</span>
                                            </button>
                                        </div>
                                        <div className="flex gap-2 items-center mt-2 min-w-0 md:mt-0 md:col-span-3" title={row.said}>
                                            <i className={`ti ti-${STARTS_ICON[row.how]} text-content-dimmed`} aria-hidden="true"></i>
                                            <span className="truncate">{row.starts}</span>
                                        </div>
                                        <div className="hidden md:block md:col-span-2">
                                            {process.running > 0 ? (
                                                <span className="flex gap-2 items-center"><span className="rounded-full size-2 bg-success" aria-hidden="true"></span>{foldersText(process.running)}</span>
                                            ) : <span className="text-content-dimmed">—</span>}
                                            {/* « Ce qui m'attend » (lot 4, 16/11): its steps under way that wait for you. */}
                                            {process.for_me > 0 && <span className="inline-flex mt-1 badge badge-info" data-testid="process-for-me">{process.for_me === 1 ? __('1 for you') : __(':count for you', { ':count': process.for_me })}</span>}
                                        </div>
                                        <div className="hidden gap-2 justify-between items-center md:flex md:col-span-3">
                                            <span className={last ? '' : 'text-content-dimmed'}>{last || __('Never launched')}</span>
                                            <LaunchButton process={process} className="button-outline shrink-0 ms-auto" />
                                            {(state.can_manage || process.editable === true) && (
                                                <div className="relative" onClick={(event) => event.stopPropagation()}>
                                                    <button type="button" className="flex justify-center items-center rounded-lg size-8 text-content-dimmed hover:bg-intermediate" aria-label={p__('button', 'Options')} onClick={(event) => { event.nativeEvent.stopImmediatePropagation(); setMenuId(menuId === process.id ? null : process.id); }}>
                                                        <i className="text-xl ti ti-dots-vertical"></i>
                                                    </button>
                                                    <ul className="menu" role="menu" data-open={menuId === process.id || undefined}>
                                                        <li role="none"><button type="button" className="menu-item text-failure" role="menuitem" onClick={() => { setMenuId(null); removeProcess(process); }}><i className="ti ti-trash"></i><span>{p__('button', 'Remove')}</span></button></li>
                                                    </ul>
                                                </div>
                                            )}
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>
                    </div>
                )}
            </div>
        </div>
    );
}

export function processesView() {
    Alpine.data('processes', () => ({
        root: null,
        init() {
            this.$nextTick(() => {
                const mount = this.$refs.processesMount?.firstElementChild;
                if (!mount || this.root) return;
                render(<ProcessesRoot />, mount);
                this.root = mount;
            });
        },
        destroy() {
            if (this.root) unmountComponentAtNode(this.root);
            this.root = null;
        },
    }));
}
