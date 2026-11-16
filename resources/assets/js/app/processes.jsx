'use strict';

// Trou n°13: the processes of a workspace, drawn as blocks from top to bottom (React Flow,
// laid out by process-layout.js since 07/11). The owner and the managers draw them; everyone reads them, and launches
// them from a folder's « Processes » tab.

import Alpine from 'alpinejs';
import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { render, unmountComponentAtNode } from 'react-dom';
import { Background, Controls, Handle, Position, ReactFlow } from '@xyflow/react';
import '@xyflow/react/dist/style.css';
import './processes.css';

import api from './api';
import agentApi from './agent-api.js';
import { toast } from '../base/toast';
import { confirmWindow } from '../base/confirm';
import { __, p__ } from '../base/translate';
import { BLOCKS, approvalModes, blockFamilies, blockHint, blockTitle, conditionText, instructionStarter, leadStarter, operators, startsChoices, startsKey, startsText, waitEvents, whoText, eachModes } from './process-blocks.js';
import { Notes, TagEditor, toText } from './process-text.jsx';
import { MAKE_AGENT, answerText, chatQuote, freshIds } from './process-chat.js';
import { framing, CARD, LEAF, copy, deadNo, fold, goTo, insert, isLinear, layout, move, remove, removeArrow, unfinished } from './process-layout.js';

const quiet = { errorHandler: false };
const errorText = (error) => error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.');
const newId = (kind) => kind + '-' + Math.random().toString(36).slice(2, 8);

/** A block's icon on its colour (processes.css: one colour per family of blocks, as their tags in the text). */
const KindIcon = ({ kind, small = false }) => (
    <span className={`process-icon ${small ? 'process-icon-sm' : ''}`} data-kind={kind}>
        <i className={`ti ti-${BLOCKS[kind].icon}`}></i>
    </span>
);

/** A block in one line of words: who, how long, which answers. */
function summary(node, choices, agents) {
    const config = node.config || {};
    // On a card, whoever launches is « the launcher », as « @lanceur » in the text: the line stays whole.
    const who = config.who?.type === 'launcher' ? p__('process', 'The launcher') : whoText(config.who, choices);
    const days = (count) => (count === 1 ? __('1 day') : __(':count days', { ':count': count }));
    const others = (config.others || []).length ? ` +${config.others.length}` : '';
    const due = config.due_days ? days(config.due_days) : null;
    switch (node.type) {
    case 'start': return __('Launched on a folder');
    case 'ask': return [who, (config.questions || []).map((question) => question.label).filter(Boolean).join(', ')].filter(Boolean).join(' · ');
    case 'task': case 'meeting': case 'document': case 'present': return [who && who + others, node.type === 'meeting' && config.meet ? __('in :days days at :hour h', { ':days': config.meet.days, ':hour': config.meet.hour ?? 10 }) : due, node.type === 'document' && config.template && __('from a model')].filter(Boolean).join(' · ');
    case 'notify': return who ? who + others : '';
    case 'share': return [who, due].filter(Boolean).join(' · ');
    case 'approval': return [who && who + others, config.mode && config.mode !== 'one' ? approvalModes()[config.mode][0] : null, due].filter(Boolean).join(' · ');
    case 'choice': return (config.options || []).filter((option) => option.trim()).join(' · ');
    case 'designate': return config.becomes ? '→ @' + config.becomes : '';
    case 'if': return __('Decided alone, from the form');
    case 'each': return [eachModes()[config.mode] || '', config.enough > 0 && __('once :count are over', { ':count': config.enough })].filter(Boolean).join(' · ');
    case 'agent': return agents.find((agent) => agent.id === config.agent_id)?.name || '';
    case 'folder': return [(config.subfolders || []).join(', '), config.team && '→ ' + config.team].filter(Boolean).join(' · ');
    case 'phase': return __(':count blocks folded: click to unfold', { ':count': config.count });
    case 'client': return [p__('process', 'Waiting for the client'), due].filter(Boolean).join(' · ');
    case 'wait': {
        if (config.event) return Object.fromEntries(waitEvents())[config.event] || '';
        const hours = config.hours ? (config.hours === 1 ? __('1 hour') : __(':count hours', { ':count': config.hours })) : null;
        return [config.days ? days(config.days) : null, hours].filter(Boolean).join(' ');
    }
    case 'todo': return config.why || '';
    default: return '';
    }
}

/** Optional or on demand (08/11), said on the card. */
const adaptive = (line, config) => [line, config?.optional && p__('process', 'optional'), config?.on_demand && p__('process', 'on demand'), config?.when && __('opens when: :event', { ':event': (Object.fromEntries(waitEvents())[config.when] || '').toLowerCase() })].filter(Boolean).join(' · ');

/** A card's line with the folder stage it sets (07/11), flagged. */
const withStage = (line, stage) => [line, stage?.trim() && '⚑ ' + stage.trim()].filter(Boolean).join(' · ');

const hidden = { opacity: 0, pointerEvents: 'none' };
/** Where lines meet a node, given rather than measured: top and bottom middle. */
const handles = (width, height) => [
    { type: 'target', position: Position.Top, x: width / 2, y: 0, width: 1, height: 1 },
    { type: 'source', position: Position.Bottom, x: width / 2, y: height, width: 1, height: 1 },
];
const Ends = () => (
    <>
        <Handle type="target" position={Position.Top} style={hidden} isConnectable={false} />
        <Handle type="source" position={Position.Bottom} style={hidden} isConnectable={false} />
    </>
);

/** A block: its kind, its name, one line of what it does, and its menu. */
function CardNode({ data }) {
    const { node, line, todo, selected, moving, menuOpen, canManage, onMenu, onAct } = data;
    const kind = node.type;
    if (data.compact) {
        return (
            <div className={`process-pill text-sm ${selected ? 'process-selected' : ''} ${data.fresh ? 'process-fresh' : ''}`} data-kind={kind}>
                <Ends />
                <KindIcon kind={kind} small />
                <span className="font-medium">{node.label || blockTitle(kind)}</span>
                {data.line && <span className="truncate text-content-dimmed">{data.line}</span>}
            </div>
        );
    }
    return (
        <div className={`process-card ${todo ? 'process-card-todo' : ''} ${selected ? 'process-selected' : ''} ${moving ? 'process-moving' : ''} ${data.fresh ? 'process-fresh' : ''}`} data-kind={todo ? 'todo' : kind}>
            <Ends />
            <div className="flex gap-2.5 items-center px-3.5 pt-3 pb-1 process-card-head">
                <KindIcon kind={todo ? 'todo' : kind} />
                <span className="process-kind grow truncate" title={node.config?.phase ? __('Phase “:name”', { ':name': node.config.phase }) : undefined}>
                    {kind === 'todo' ? `${node.config.title} · ${blockTitle(kind)}` : blockTitle(kind)}
                    {node.config?.phase && <span className="process-phase"> · {node.config.phase}</span>}
                </span>
                {canManage && kind !== 'start' && (
                    <div className="relative nodrag">
                        <button type="button" className="flex justify-center items-center rounded-lg size-6 text-content-dimmed hover:bg-intermediate" aria-label={p__('button', 'Options')} onClick={(event) => { event.stopPropagation(); onMenu(); }}>
                            <i className="ti ti-dots-vertical"></i>
                        </button>
                        <ul className="menu" role="menu" data-open={menuOpen || undefined}>
                            <li role="none"><button type="button" className="menu-item" role="menuitem" onClick={(event) => { event.stopPropagation(); onAct('edit'); }}><i className="ti ti-pencil"></i><span>{p__('button', 'Edit')}</span></button></li>
                            {isLinear(kind) && <li role="none"><button type="button" className="menu-item" role="menuitem" onClick={(event) => { event.stopPropagation(); onAct('move'); }}><i className="ti ti-arrows-move"></i><span>{p__('button', 'Move')}</span></button></li>}
                            {isLinear(kind) && <li role="none"><button type="button" className="menu-item" role="menuitem" onClick={(event) => { event.stopPropagation(); onAct('copy'); }}><i className="ti ti-copy"></i><span>{p__('button', 'Copy')}</span></button></li>}
                            <li role="none"><button type="button" className="menu-item text-failure" role="menuitem" onClick={(event) => { event.stopPropagation(); onAct('remove'); }}><i className="ti ti-trash"></i><span>{p__('button', 'Remove')}</span></button></li>
                        </ul>
                    </div>
                )}
            </div>
            <div className="flex flex-col gap-0.5 px-3.5 pb-3 min-w-0">
                {/* Unnamed, the block reads as what it does: never its kind twice. */}
                <span className={`text-sm font-medium truncate ${node.label || line ? '' : 'text-content-dimmed'}`} title={node.label || line || undefined}>{node.label || line || p__('process', 'Unnamed')}</span>
                <span className={`text-xs truncate ${todo ? 'text-failure' : 'text-content-dimmed'}`} title={(node.label && line) || undefined}>{todo && kind !== 'todo' ? p__('process', 'To set') : (node.label && line) || ' '}</span>
            </div>
        </div>
    );
}

/** Found without its accents or case (lot 5): « etape » finds « Étape ». */
const plain = (text) => (text || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

/**
 * A « + »: the blocks that may go there, in five families with a line each and a search at the top
 * (lot 5 of the redesign, 09/11), or « Go to » a block already drawn.
 */
function AddNode({ data }) {
    const { open, slot, nodes, onOpen, onPick, onGoTo, moving, onPlace } = data;
    const [going, setGoing] = useState(false);
    const [query, setQuery] = useState('');
    const search = useRef(null);
    useEffect(() => {
        if (!open) {
            setQuery('');
            return;
        }
        search.current?.focus({ preventScroll: true });
    }, [open]);
    const allowed = (kind) => kind !== 'end' || slot.to === null;
    const families = blockFamilies()
        .map(([title, kinds]) => [title, kinds.filter((kind) => allowed(kind) && (!query.trim() || plain(`${blockTitle(kind)} ${blockHint(kind)} ${BLOCKS[kind].help()}`).includes(plain(query.trim()))))])
        .filter(([, kinds]) => kinds.length);
    const first = families[0]?.[1][0];
    return (
        <div className="relative nodrag">
            <Ends />
            <button
                type="button"
                className={`process-add ${moving ? 'process-add-moving' : ''} ${open ? 'process-add-open' : ''}`}
                aria-label={moving ? p__('button', 'Put it here') : p__('button', 'Add a block')}
                onClick={(event) => { event.stopPropagation(); if (moving) onPlace(slot); else { setGoing(false); onOpen(); } }}
            >
                <i className={`ti ${moving ? 'ti-arrow-down-to-arc' : 'ti-plus'} text-sm`}></i>
            </button>
            <div className="menu menu-b w-[22rem] whitespace-normal" data-open={open || undefined} onClick={(event) => event.stopPropagation()}>
                {!going && (
                    <div className="flex gap-2 items-center px-2 mb-1 h-9 rounded-xl bg-line-super-dimmed">
                        <i className="ti ti-search text-content-dimmed" aria-hidden="true"></i>
                        <input
                            ref={search} className="p-0 text-sm bg-transparent border-0 grow focus:ring-0" value={query}
                            placeholder={__('Add a block…')} aria-label={__('Add a block…')}
                            onChange={(event) => setQuery(event.target.value)}
                            onKeyDown={(event) => { if (event.key === 'Enter' && first) onPick(slot, first); }}
                        />
                    </div>
                )}
                <ul role="menu" className="overflow-y-auto max-h-[20rem]">
                    {!going && families.map(([title, kinds]) => (
                        <li key={title} role="none" className="flex flex-col">
                            <span className="px-2 pt-2 pb-1 text-xs font-medium text-content-dimmed">{title}</span>
                            {kinds.map((kind) => (
                                <button key={kind} type="button" className="menu-item" role="menuitem" aria-label={blockTitle(kind)} aria-describedby={`process-hint-${slot.from}-${kind}`} onClick={() => onPick(slot, kind)}>
                                    <KindIcon kind={kind} small />
                                    <span className="flex flex-col min-w-0 leading-tight text-start">
                                        <span>{blockTitle(kind)}</span>
                                        <span id={`process-hint-${slot.from}-${kind}`} className="text-xs text-content-dimmed">{blockHint(kind)}</span>
                                    </span>
                                </button>
                            ))}
                        </li>
                    ))}
                    {!going && !families.length && <li role="none" className="px-2 py-3 text-sm text-content-dimmed">{__('No block by that name.')}</li>}
                    {!going && slot.to === null && (
                        <li role="none" className="pt-1 mt-1 border-t border-line-dimmed">
                            <button type="button" className="menu-item" role="menuitem" onClick={() => setGoing(true)}>
                                <i className="ti ti-corner-down-left"></i><span>{p__('button', 'Go to a block…')}</span>
                            </button>
                        </li>
                    )}
                    {going && nodes.filter((node) => node.type !== 'start' && node.id !== slot.from).map((node) => (
                        <li key={node.id} role="none">
                            <button type="button" className="menu-item" role="menuitem" onClick={() => onGoTo(slot, node.id)}>
                                <KindIcon kind={node.type} small /><span className="truncate max-w-56">{node.label || blockTitle(node.type)}</span>
                            </button>
                        </li>
                    ))}
                </ul>
            </div>
        </div>
    );
}

/** An arrow back to a block already drawn: « Go to “…” ». */
function JumpNode({ data }) {
    return (
        <div className="process-pill process-jump text-xs">
            <Ends />
            <button type="button" className="flex gap-1 items-center min-w-0 grow text-start" onClick={(event) => { event.stopPropagation(); data.onShow(); }}>
                <i className="ti ti-corner-down-left text-content-dimmed"></i>
                <span className="truncate" title={__('Go to “:name”', { ':name': data.name })}>{__('Go to “:name”', { ':name': data.name })}</span>
            </button>
            {data.canManage && (
                <button type="button" className="flex justify-center items-center rounded-full size-6 text-content-dimmed hover:bg-intermediate shrink-0" aria-label={p__('button', 'Remove')} onClick={(event) => { event.stopPropagation(); data.onRemove(); }}>
                    <i className="ti ti-x"></i>
                </button>
            )}
        </div>
    );
}

const nodeTypes = { card: CardNode, add: AddNode, jump: JumpNode };

function portLabel(port, node) {
    if (port?.startsWith('option-')) return node?.config?.options?.[Number(port.slice(7))] || '…';
    return { yes: p__('process', 'Yes'), no: p__('process', 'No'), refused: p__('process', 'Refused'), after: p__('process', 'Then') }[port];
}

const foldersText = (count) => (count === 1 ? __('1 folder') : __(':count folders', { ':count': count }));

/** A process as the list shows it (lot 6): its blocks (a draft's own), its phases, how it starts. */
function listed(process) {
    const nodes = (process.published === false ? process.draft?.nodes : process.nodes) || [];
    const blocks = nodes.filter((node) => !['start', 'end'].includes(node.type)).length;
    const phases = new Set(nodes.map((node) => (node.config?.phase || '').trim().toLowerCase()).filter(Boolean)).size;
    const starts = process.starts;
    // In a few words in its column, as a sentence when pointed at.
    const short = !starts ? __('By hand') : starts.event === 'schedule'
        ? ({ week: __('Every week'), month: __('Every month') }[starts.every] || (starts.at || '').split('-').reverse().join('/'))
        : {
            'folder.created|client': __('Client created'),
            'folder.created|project': __('Project created'),
            'folder.created|': __('Folder created'),
            'folder.document_added|': __('Document added'),
            'meeting.transcribed|': __('Meeting transcribed'),
        }[startsKey(starts)] || startsText(starts);
    return {
        meta: [blocks === 1 ? __('1 block') : __(':count blocks', { ':count': blocks }), phases && (phases === 1 ? __('1 phase') : __(':count phases', { ':count': phases }))].filter(Boolean).join(' · '),
        how: !starts ? 'hand' : starts.event === 'schedule' ? 'schedule' : 'event',
        starts: short,
        said: startsText(starts) || __('By hand, from a folder'),
    };
}

/** « Today », or the day and month: the last launch of a process. */
function launchedText(seconds) {
    if (!seconds) return null;
    const date = new Date(seconds * 1000);
    if (date.toDateString() === new Date().toDateString()) return __('Today');
    return date.toLocaleDateString(document.documentElement.lang || undefined, { day: 'numeric', month: 'short', ...(date.getFullYear() === new Date().getFullYear() ? {} : { year: 'numeric' }) });
}

const STARTS_ICON = { hand: 'hand-click', event: 'bolt', schedule: 'calendar-repeat' };

/**
 * A new process (lot 6, 09/11), in a V5 window: an empty drawing, the model, or a description the AI draws.
 */
function CreateWindow({ open, brief, drawing, choices, agents, onBrief, onDraw, onEmpty, onModel, onInstruction, onClose }) {
    const ref = useRef(null);
    // Lot 5 of « Processus par consigne » (14/11): the whole workflow as one instruction, for one Agent.
    const [instruction, setInstruction] = useState(null);
    useEffect(() => { if (!open) setInstruction(null); }, [open]);
    useEffect(() => {
        const element = ref.current;
        if (!open || !element) return undefined;
        const away = (event) => { if (event.target === element) onClose(); };
        const escape = (event) => { if (event.key === 'Escape') onClose(); };
        element.addEventListener('click', away);
        window.addEventListener('keydown', escape);
        return () => {
            element.removeEventListener('click', away);
            window.removeEventListener('keydown', escape);
        };
    }, [open, onClose]);
    const choice = 'flex gap-3 items-start p-3 rounded-xl border text-start border-line-dimmed hover:border-line';
    return (
        <modal-element ref={ref} class={`group/modal ${open ? 'open' : ''}`}>
            <div className="flex flex-col gap-6 modal" role="dialog" aria-modal="true" aria-labelledby="process-create-title">
                <div className="flex gap-4 justify-between items-start">
                    <div className="flex flex-col gap-1">
                        <h2 id="process-create-title">{p__('heading', 'New process')}</h2>
                        <p className="text-sm text-content-dimmed">{__('Start from an empty drawing or from a model, or describe it and the AI draws it.')}</p>
                    </div>
                    <button type="button" className="flex justify-center items-center rounded-full border border-transparent size-8 shrink-0 bg-line-dimmed hover:border-line" aria-label={p__('button', 'Close')} onClick={onClose}>
                        <i className="text-xl ti ti-x"></i>
                    </button>
                </div>
                <div className="grid gap-2">
                    <button type="button" className={choice} onClick={onEmpty}>
                        <i className="text-xl ti ti-square-plus text-content-dimmed"></i>
                        <span className="flex flex-col gap-1">
                            <span className="font-medium">{p__('process-starter', 'Empty drawing')}</span>
                            <span className="text-xs text-content-dimmed">{__('A start and an end: add the blocks yourself.')}</span>
                        </span>
                    </button>
                    <button type="button" className={choice} onClick={onModel}>
                        <i className="text-xl ti ti-user-plus text-content-dimmed"></i>
                        <span className="flex flex-col gap-1">
                            <span className="font-medium">{p__('process-starter', 'From a new lead to the project’s kick-off')}</span>
                            <span className="text-xs text-content-dimmed">{__('Qualify the lead, prepare and approve the proposal, wait for the client’s answer, then launch the project.')}</span>
                        </span>
                    </button>
                    <button type="button" className={choice} data-testid="process-by-instruction" aria-expanded={instruction !== null}
                        onClick={() => setInstruction(instruction ? null : { name: '', agent: agents[0]?.id || '', prompt: '' })}>
                        <i className="text-xl ti ti-message-2-bolt text-content-dimmed"></i>
                        <span className="flex flex-col gap-1">
                            <span className="font-medium">{p__('process-starter', 'Write the instruction, an Agent follows it')}</span>
                            <span className="text-xs text-content-dimmed">{__('Describe the whole workflow in your words: the Agent gives the tasks, asks for the approvals, waits for the answers and keeps its plan in the folder.')}</span>
                        </span>
                    </button>
                    {instruction && (
                        <div className="flex flex-col gap-3 p-3 rounded-xl border border-line-dimmed" data-testid="process-instruction-form">
                            <div className="flex flex-col gap-2">
                                <label className="label" htmlFor="process-instruction-name">{p__('label', 'Name')}</label>
                                <input id="process-instruction-name" className="input" maxLength={120} value={instruction.name} placeholder={__('For instance: New lead')}
                                    onChange={(event) => setInstruction({ ...instruction, name: event.target.value })} />
                            </div>
                            <div className="flex flex-col gap-2">
                                <label className="label" htmlFor="process-instruction-agent">{p__('label', 'Agent')}</label>
                                <select id="process-instruction-agent" className="input" value={instruction.agent} onChange={(event) => setInstruction({ ...instruction, agent: event.target.value })}>
                                    <option value="">{__('Choose…')}</option>
                                    {agents.map((agent) => <option key={agent.id} value={agent.id}>{agent.name}</option>)}
                                </select>
                                {agents.length === 0 && <p className="text-xs text-content-dimmed">{__('No Agent may work on its own yet. An admin allows it in the Agent’s settings.')}</p>}
                                {choices.canMakeAgents && <a className="text-xs underline" href={MAKE_AGENT}>{__('Make an Agent for this workspace')}</a>}
                                <p className="text-xs text-content-dimmed">{__('What it may do in the folder (give tasks, ask for approvals, notify, set the stage) is ticked on the Agent’s sheet.')}</p>
                            </div>
                            <div className="flex flex-col gap-2">
                                <label className="label" htmlFor="process-instruction-prompt">{p__('label', 'Instruction')}</label>
                                <textarea id="process-instruction-prompt" className="input" rows={8} maxLength={4000} value={instruction.prompt}
                                    placeholder={__('For instance: set the stage Qualification; give the account manager the call within 2 days; ask the director to approve the budget and wait for the answer; if approved, set the stage Proposal, otherwise Budget to review.')}
                                    onChange={(event) => setInstruction({ ...instruction, prompt: event.target.value })} />
                            </div>
                            <div className="flex justify-end">
                                <button type="button" className="button button-sm" disabled={!instruction.agent || instruction.prompt.trim() === ''}
                                    onClick={() => onInstruction(instruction)}>
                                    {p__('button', 'Continue')} <i className="ti ti-arrow-right"></i>
                                </button>
                            </div>
                        </div>
                    )}
                </div>
                <div className="flex flex-col gap-2">
                    <label className="label" htmlFor="process-brief">{__('Or describe it, and the AI draws it')}</label>
                    <TagEditor
                        id="process-brief" rows={5} value={brief} onChange={onBrief} choices={choices} agents={agents}
                        placeholder={__('For instance: when a client signs, the project manager opens the project, an Agent drafts the schedule, the director approves it, then the client is told.')}
                    />
                    <div className="flex gap-3 justify-end items-center">
                        {drawing && <span className="text-xs text-content-dimmed">{__('The AI is drawing the process…')}</span>}
                        <button type="button" className="button button-sm" disabled={drawing || brief.trim() === ''} onClick={onDraw}>
                            <i className="ti ti-sparkles"></i> {p__('button', 'Draw it')}
                        </button>
                    </div>
                </div>
            </div>
        </modal-element>
    );
}

const blank = () => ({
    name: '',
    description: '',
    nodes: [
        { id: 'start', type: 'start', label: '', config: {} },
        { id: 'end', type: 'end', label: '', config: {} },
    ],
    edges: [{ from: 'start', to: 'end', port: 'next' }],
});

/**
 * Who handles a block: a position, a named person, whoever launches the process, or the person
 * a « Designate » block of the drawing names (its roles).
 */
function WhoField({ who, choices, roles = [], label = p__('label', 'Who'), anyone = true, onChange }) {
    const type = who?.type || (anyone ? 'launcher' : 'position');
    const list = type === 'position' ? choices.positions : type === 'user' ? choices.people : type === 'role' ? roles.map((role) => ({ id: role, name: '@' + role })) : [];
    // Lot 5 (09/11): the kinds of « who » as pills, the one chosen named below.
    const kinds = [
        ...(anyone ? [['launcher', p__('process', 'The launcher')]] : []),
        ['position', __('A position')],
        ['user', __('A person')],
        ...(roles.length > 0 || type === 'role' ? [['role', __('A role')]] : []),
    ];
    return (
        <div className="flex flex-col gap-2">
            <Pills label={label} value={type} options={kinds} onChange={(next) => onChange({ type: next, id: null })} />
            {type !== 'launcher' && (
                <select className="input nodrag" value={who?.id || ''} onChange={(event) => onChange({ type, id: event.target.value })}>
                    <option value="">{__('Choose…')}</option>
                    {list.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
                </select>
            )}
            {type === 'position' && choices.positions.length === 0 && (
                <p className="text-xs text-content-dimmed">{__('No position yet. Positions are set in Settings › Agents.')}</p>
            )}
        </div>
    );
}

// The app's calendar, never the browser's (09/11): « Y-m-d » kept, the picker speaks in UTC-midnight seconds.
function DateField({ value, onChange }) {
    const ref = useRef(null);
    // The editor sits under x-ignore, which Alpine checks up the tree: lifted just while the calendar starts.
    // The element itself is loaded on demand, so it is started once defined.
    useEffect(() => {
        let root = null;
        let gone = false;
        customElements.whenDefined('x-datepicker').then(() => {
            root = ref.current?.querySelector('[data-datepicker-root]');
            if (gone || !root || root._x_dataStack) return;
            const ignored = ref.current.closest('[x-ignore]');
            const flag = ignored?._x_ignore;
            if (ignored) delete ignored._x_ignore;
            try {
                Alpine.initTree(root);
            } finally {
                if (ignored) ignored._x_ignore = flag;
            }
        });
        return () => {
            gone = true;
            if (root) Alpine.destroyTree(root);
        };
    }, []);
    useEffect(() => {
        const element = ref.current;
        const changed = () => {
            const seconds = Number(element.getValue());
            onChange(seconds ? new Date(seconds * 1000).toISOString().slice(0, 10) : '');
        };
        element.addEventListener('change', changed);
        return () => element.removeEventListener('change', changed);
    }, [onChange]);

    return <x-datepicker ref={ref} class="block nodrag" placeholder={__('Choose a date')} data-value={value ? String(Date.parse(`${value}T00:00:00Z`) / 1000) : ''} />;
}

function NumberField({ label, value, min = 0, max, onChange }) {
    return (
        <div className="flex flex-col gap-2">
            <label className="label">{label}</label>
            <input
                className="input nodrag" type="number" min={min} max={max} value={value ?? ''}
                onChange={(event) => onChange(event.target.value === '' ? null : Number(event.target.value))}
            />
        </div>
    );
}

/** V5 pills (lot 5 of the redesign, 09/11): a few choices, all in sight, instead of a list to open. */
function Pills({ label, value, options, onChange }) {
    return (
        <div className="flex flex-col gap-2">
            {label && <span className="label">{label}</span>}
            <div className="flex-wrap self-start tabs tabs-sm" role="radiogroup" aria-label={label || undefined}>
                {options.map(([key, text]) => (
                    <button key={key} type="button" role="radio" aria-checked={key === value} className={`nodrag ${key === value ? 'active' : ''}`} onClick={() => onChange(key)}>
                        {text}
                    </button>
                ))}
            </div>
        </div>
    );
}

const daysText = (count) => (count === 7 ? __('1 week') : count === 1 ? __('1 day') : __(':count days', { ':count': count }));

/** Days as pills (lot 5): the usual ones in sight, any other typed; never « 0 = … ». */
function DaysField({ label, value, none, presets = [1, 2, 7], max = 365, onChange }) {
    const days = Number(value || 0);
    const [typing, setTyping] = useState(days > 0 && !presets.includes(days));
    return (
        <div className="flex flex-col gap-2">
            <Pills
                label={label} value={typing ? 'other' : String(days)}
                options={[['0', none], ...presets.map((count) => [String(count), daysText(count)]), ['other', __('Other')]]}
                onChange={(next) => {
                    setTyping(next === 'other');
                    if (next !== 'other') onChange(Number(next));
                }}
            />
            {typing && (
                <div className="flex gap-2 items-center">
                    <input className="w-24 input nodrag" type="number" min={1} max={max} value={days || ''} aria-label={label} onChange={(event) => onChange(Math.min(max, Math.max(0, Number(event.target.value) || 0)))} />
                    <span className="text-content-dimmed">{p__('unit', 'days')}</span>
                </div>
            )}
        </div>
    );
}

/** Reminders on a rhythm (11/11): the days between two of them, « 3, 7, 14 »; one after each, then no more. */
function RhythmField({ plan, onChange }) {
    const [typed, setTyped] = useState((plan || []).join(', '));
    return (
        <div className="flex flex-col gap-2">
            <label className="label">{__('Or a rhythm: days between reminders')}</label>
            <input
                className="input nodrag" value={typed} inputMode="numeric" placeholder="3, 7, 14"
                onChange={(event) => {
                    setTyped(event.target.value);
                    onChange(event.target.value.split(/[^0-9]+/).map(Number).filter((days) => days > 0 && days <= 365).slice(0, 6));
                }}
            />
            <p className="-mt-1 text-xs text-content-dimmed">{__('One reminder after each delay, then no more.')}</p>
        </div>
    );
}

/** A V5 switch (lot 5), as in the settings: on or off, said in words. */
function Switch({ label, hint, checked, onChange }) {
    return (
        <label className="flex gap-3 justify-between items-center cursor-pointer nodrag">
            <span className="flex flex-col min-w-0">
                <span>{label}</span>
                {hint && <span className="text-xs text-content-dimmed">{hint}</span>}
            </span>
            <input type="checkbox" className="sr-only peer" checked={checked} onChange={(event) => onChange(event.target.checked)} />
            <span className="block relative w-10 h-6 rounded-3xl transition-colors shrink-0 bg-line peer-checked:bg-success peer-focus-visible:ring-2 peer-focus-visible:ring-content/20 after:h-5 after:w-5 after:top-0.5 after:absolute after:left-0 after:ms-0.5 after:transition-[left] after:rounded-full after:bg-white peer-checked:after:left-4"></span>
        </label>
    );
}

/** A setting seldom changed (lot 5): folded, with its value in sight. */
function Fold({ label, value, children }) {
    const [open, setOpen] = useState(false);
    return (
        <div className="border-t border-line-dimmed">
            <button type="button" className="flex gap-3 justify-between items-center py-2.5 w-full text-start nodrag" aria-expanded={open} onClick={() => setOpen(!open)}>
                <span className="text-content-dimmed shrink-0">{label}</span>
                <span className="flex gap-1.5 items-center min-w-0">
                    <span className="font-medium truncate">{value}</span>
                    <i className={`ti ti-chevron-${open ? 'up' : 'down'} text-content-dimmed`} aria-hidden="true"></i>
                </span>
            </button>
            {open && <div className="flex flex-col gap-3 pb-3">{children}</div>}
        </div>
    );
}

/** The answers of a choice (05/11): 2 to 8, each one an exit of the block. */
function OptionsField({ options, onChange, onRemove }) {
    const set = (index, value) => onChange(options.map((option, at) => (at === index ? value : option)));
    return (
        <div className="flex flex-col gap-2">
            <label className="label">{p__('label', 'Answers')}</label>
            {options.map((option, index) => (
                <div key={index} className="flex gap-2 items-center">
                    <input className="input nodrag grow" value={option} maxLength={60} onChange={(event) => set(index, event.target.value)} />
                    {options.length > 2 && (
                        <button type="button" className="flex justify-center items-center rounded-lg size-8 hover:bg-intermediate" aria-label={p__('button', 'Remove')} onClick={() => onRemove(index)}>
                            <i className="ti ti-x"></i>
                        </button>
                    )}
                </div>
            ))}
            {options.length < 8 && (
                <button type="button" className="button button-outline button-sm" onClick={() => onChange([...options, ''])}>
                    <i className="ti ti-plus"></i> {p__('button', 'Add an answer')}
                </button>
            )}
            <p className="text-xs text-content-dimmed">{__('Each answer has its own branch in the drawing.')}</p>
        </div>
    );
}

/** The people a « Designate » block offers (05/11), or the others who approve (06/11): 1 to 12. */
function AmongField({ among, choices, onChange, label = p__('label', 'Among'), min = 1, max = 12, anyone = true }) {
    const set = (index, who) => onChange(among.map((current, at) => (at === index ? who : current)));
    return (
        <div className="flex flex-col gap-2">
            {label && <label className="label">{label}</label>}
            {among.map((who, index) => (
                <div key={index} className="flex gap-2 items-start">
                    <div className="grow"><WhoField who={who} choices={choices} label={null} anyone={anyone} onChange={(next) => set(index, next)} /></div>
                    {among.length > min && (
                        <button type="button" className="flex justify-center items-center rounded-lg size-8 hover:bg-intermediate" aria-label={p__('button', 'Remove')} onClick={() => onChange(among.filter((_, at) => at !== index))}>
                            <i className="ti ti-x"></i>
                        </button>
                    )}
                </div>
            ))}
            {among.length < max && (
                <button type="button" className="button button-outline button-sm" onClick={() => onChange([...among, { type: 'position', id: null }])}>
                    <i className="ti ti-plus"></i> {p__('button', 'Add someone')}
                </button>
            )}
        </div>
    );
}

/** A « who » that may be nobody (06/11): who is told when a block is late, or reminded while it waits. */
function OptionalWho({ who, choices, roles, label, nobody, onChange }) {
    return (
        <div className="flex flex-col gap-2">
            <Pills label={label} value={who ? 'someone' : ''} options={[['', nobody], ['someone', __('Someone')]]} onChange={(next) => onChange(next ? { type: 'launcher' } : null)} />
            {who && <WhoField who={who} choices={choices} roles={roles} label={null} onChange={onChange} />}
        </div>
    );
}

/** The form filled at launch (07/11): its questions, each answered with words or yes / no. */
function AskField({ ask, onChange, label = p__('label', 'Asked at launch') }) {
    const set = (index, changes) => onChange(ask.map((question, at) => (at === index ? { ...question, ...changes } : question)));
    return (
        <div className="flex flex-col gap-2">
            <label className="label">{label}</label>
            {ask.map((question, index) => (
                <div key={index} className="flex flex-col gap-2">
                    <div className="flex gap-2 items-center">
                        <input className="input nodrag grow" value={question.label} maxLength={60} placeholder={__('A question, e.g. sector')} onChange={(event) => set(index, { label: event.target.value })} />
                        <select className="input nodrag w-32 shrink-0" value={question.type} onChange={(event) => set(index, { type: event.target.value, ...(event.target.value === 'choice' ? { options: question.options || [] } : {}) })}>
                            <option value="text">{__('Words')}</option>
                            <option value="yesno">{__('Yes / no')}</option>
                            <option value="choice">{__('A list')}</option>
                            <option value="date">{__('A date')}</option>
                        </select>
                        <button type="button" className="flex justify-center items-center rounded-lg size-8 shrink-0 hover:bg-intermediate" aria-label={p__('button', 'Remove')} onClick={() => onChange(ask.filter((_, at) => at !== index))}>
                            <i className="ti ti-x"></i>
                        </button>
                    </div>
                    {question.type === 'choice' && <ChoicesField options={question.options || []} onChange={(options) => set(index, { options })} />}
                </div>
            ))}
            {ask.length < 12 && (
                <button type="button" className="button button-outline button-sm" onClick={() => onChange([...ask, { label: '', type: 'text' }])}>
                    <i className="ti ti-plus"></i> {p__('button', 'Add a question')}
                </button>
            )}
            <p className="text-xs text-content-dimmed">{ask.length ? __('Write {the question} in a block: it becomes the answer.') : __('Nothing is asked: the process starts at once.')}</p>
        </div>
    );
}

/** The choices of a question (11/11): typed on one line, a slash between two. */
function ChoicesField({ options, onChange }) {
    const [typed, setTyped] = useState(options.join(' / '));
    return (
        <input
            className="input nodrag" value={typed} placeholder={__('The choices, e.g. Bank / Retail / Health')} aria-label={__('The choices')}
            onChange={(event) => {
                setTyped(event.target.value);
                onChange(event.target.value.split(/[/|\n]+/).map((option) => option.trim()).filter(Boolean).slice(0, 40));
            }}
        />
    );
}

/** Where the folder stands (07/11): a few words, shown at the top of the folder. Empty: unchanged. */
function StageField({ label, value, onChange }) {
    return (
        <div className="flex flex-col gap-2">
            {label && <label className="label">{label}</label>}
            <input className="input nodrag" value={value} maxLength={60} aria-label={label ? undefined : __('Folder stage')} placeholder={__('e.g. Proposal sent (empty: unchanged)')} onChange={(event) => onChange(event.target.value)} />
        </div>
    );
}

/** What « If » checks (07/11): an answer of the form at launch, how it compares, and to what. */
function IfField({ config, ask, onChange }) {
    const asked = ask.filter((question) => question.label.trim());
    const same = (left, right) => (left || '').trim().toLowerCase() === (right || '').trim().toLowerCase();
    const question = asked.find((one) => same(one.label, config.question));
    const yesNo = question?.type === 'yesno';
    const set = (changes) => onChange({ ...config, ...changes });
    const yes = p__('process', 'Yes').toLowerCase();
    const no = p__('process', 'No').toLowerCase();
    if (!asked.length) {
        return <p className="text-xs text-failure">{__('Add a question to the form of the start first: « If » checks its answer.')}</p>;
    }
    return (
        <>
            <div className="flex flex-col gap-2">
                <label className="label">{p__('label', 'Checks')}</label>
                <select
                    className="input nodrag" value={question?.label || ''}
                    onChange={(event) => {
                        const chosen = asked.find((one) => one.label === event.target.value);
                        set({ question: event.target.value, ...(chosen?.type === 'yesno' ? { op: '=', value: yes } : {}) });
                    }}
                >
                    <option value="">{__('Choose…')}</option>
                    {asked.map((one) => <option key={one.label} value={one.label}>{one.label}</option>)}
                </select>
            </div>
            <div className="grid grid-cols-[7rem_1fr] gap-2">
                <select className="input nodrag" aria-label={p__('label', 'Compared')} value={config.op || '='} onChange={(event) => set({ op: event.target.value })}>
                    {Object.entries(operators()).filter(([op]) => !yesNo || op === '=' || op === '!=').map(([op, sign]) => <option key={op} value={op}>{sign}</option>)}
                </select>
                {yesNo ? (
                    <select className="input nodrag" aria-label={p__('label', 'Value')} value={same(config.value, no) || same(config.value, 'no') ? no : yes} onChange={(event) => set({ value: event.target.value })}>
                        <option value={yes}>{p__('process', 'Yes')}</option>
                        <option value={no}>{p__('process', 'No')}</option>
                    </select>
                ) : (
                    <input className="input nodrag" aria-label={p__('label', 'Value')} value={config.value || ''} maxLength={200} placeholder={__('e.g. 5 000 000')} onChange={(event) => set({ value: event.target.value })} />
                )}
            </div>
            <p className="text-xs text-content-dimmed">{__('Decided alone at this point: « Yes » when the answer meets the condition, « No » otherwise. Numbers are compared as numbers.')}</p>
        </>
    );
}

/** What « For each » goes through (08/11): a question of the form at launch, and at what pace. */
function EachField({ config, ask, onChange }) {
    const asked = ask.filter((question) => question.label.trim() && question.type !== 'yesno');
    const same = (left, right) => (left || '').trim().toLowerCase() === (right || '').trim().toLowerCase();
    const question = asked.find((one) => same(one.label, config.list));
    const set = (changes) => onChange({ ...config, ...changes });
    if (!asked.length) {
        return <p className="text-xs text-failure">{__('Add a question to the form of the start first: « For each » goes through its answer.')}</p>;
    }
    return (
        <>
            <div className="flex flex-col gap-2">
                <label className="label">{p__('label', 'Goes through')}</label>
                <select className="input nodrag" value={question?.label || ''} onChange={(event) => set({ list: event.target.value })}>
                    <option value="">{__('Choose…')}</option>
                    {asked.map((one) => <option key={one.label} value={one.label}>{one.label}</option>)}
                </select>
                <p className="text-xs text-content-dimmed">{__('Answered as a list: one item per line, or separated by commas. Write {:name} in the blocks it repeats: it becomes the item.', { ':name': question?.label || __('the question') })}</p>
            </div>
            <div className="flex flex-col gap-2">
                <label className="label">{p__('label', 'Pace')}</label>
                <select className="input nodrag" value={config.mode || 'together'} onChange={(event) => set({ mode: event.target.value })}>
                    {Object.entries(eachModes()).map(([mode, text]) => <option key={mode} value={mode}>{text}</option>)}
                </select>
            </div>
            <NumberField label={__('Goes on once this many are over (0 = all)')} value={config.enough ?? 0} max={20} onChange={(value) => set({ enough: value ?? 0 })} />
            {config.enough > 0 && <p className="-mt-2 text-xs text-content-dimmed">{__('The items still open are then closed.')}</p>}
        </>
    );
}

/** The blocks a person answers with a task, and those a folder may skip or ask for (08/11). */
const ANSWERED = ['task', 'meeting', 'document', 'present', 'ask', 'approval', 'choice', 'designate', 'share'];
const ADAPTIVE = ['task', 'meeting', 'document', 'present', 'agent', 'notify', 'wait', 'folder'];

/** A panel's head: what it is about, and the way out. */
function PanelHead({ icon, title, onClose }) {
    return (
        <div className="flex gap-2 items-center font-medium">
            <i className={`ti ti-${icon}`} aria-hidden="true"></i>
            <span className="grow">{title}</span>
            <button type="button" className="flex justify-center items-center rounded-lg size-7 text-content-dimmed hover:bg-intermediate" aria-label={p__('button', 'Close')} onClick={onClose}>
                <i className="ti ti-x"></i>
            </button>
        </div>
    );
}

/**
 * The settings of the chosen block, beside the canvas (lot 5 of the redesign, 09/11): what it is and who
 * does it first, the deadline in pills, then the settings seldom changed folded with their value in sight.
 */
function BlockPanel({ node, choices, roles, agents, head, phases = [], onHead, onChange, onRemove, onRemoveOption, onClose }) {
    const { kind, label, config } = node.data;
    const set = (changes) => onChange({ config: { ...config, ...changes } });
    const nobody = __('No one');
    // In a folded value, whoever launches is « the launcher », as on the cards.
    const whoName = (who) => (!who ? nobody : who.type === 'launcher' ? p__('process', 'The launcher') : whoText(who, choices) || __('Someone'));
    const lateText = (who) => (who ? __('Tells :who', { ':who': whoName(who) }) : null);
    const remindText = (days, plan) => {
        if (plan?.length) return __('Reminders after :days days', { ':days': plan.join(', ') });
        return days ? __('Reminder every :days', { ':days': daysText(days) }) : null;
    };
    const phaseKey = (config.phase || '').trim().toLowerCase();
    const phaseRule = (head?.phases || []).find((one) => one.name.trim().toLowerCase() === phaseKey) || { name: (config.phase || '').trim(), due_days: 0 };
    const putPhase = (changes) => onHead({ phases: [...(head.phases || []).filter((one) => one.name.trim().toLowerCase() !== phaseKey), { ...phaseRule, ...changes }] });
    const others = config.others || [];
    return (
        <div className="flex flex-col gap-4 p-4 text-sm">
            <PanelHead icon={BLOCKS[kind].icon} title={blockTitle(kind)} onClose={onClose} />
            <p className="-mt-2 text-xs text-content-dimmed">{BLOCKS[kind].help()}</p>
            {kind === 'todo' && (
                <div className="flex flex-col gap-2">
                    <p className="text-failure">{config.why}</p>
                    <code className="p-2 text-xs whitespace-pre-wrap break-words rounded-lg bg-line-super-dimmed">{config.tag}</code>
                </div>
            )}
            {kind === 'each' && head && <EachField config={config} ask={head.asked || head.ask} onChange={(next) => onChange({ config: next, label: next.list ? `{${next.list}}` : '' })} />}
            {kind === 'if' && head && <IfField config={config} ask={head.asked || head.ask} onChange={(next) => onChange({ config: next, label: conditionText(next) })} />}
            {!['start', 'end', 'todo', 'if', 'each'].includes(kind) && (
                <div className="flex flex-col gap-2">
                    <label className="label" htmlFor="process-block-name">{p__('label', 'Name')}</label>
                    <input id="process-block-name" className="input nodrag" value={label} maxLength={120} onChange={(event) => onChange({ label: event.target.value })} />
                </div>
            )}
            {kind === 'ask' && <AskField ask={config.questions || []} label={p__('label', 'Questions asked')} onChange={(questions) => set({ questions })} />}
            {[...ANSWERED, 'notify'].includes(kind) && (
                <WhoField who={config.who} choices={choices} roles={kind === 'designate' ? [] : roles} onChange={(who) => set({ who })} />
            )}
            {['notify', 'task', 'meeting', 'document', 'present', 'choice', 'designate'].includes(kind) && (
                <>
                    <AmongField among={others} choices={choices} label={p__('label', 'And')} min={0} max={11} onChange={(next) => set({ others: next })} />
                    {kind !== 'notify' && others.length > 0 && (
                        <p className="-mt-2 text-xs text-content-dimmed">{['task', 'meeting', 'document', 'present'].includes(kind) ? __('Each one gets the task; the block ends once all of them are done.') : __('Each one gets the task; the first answer counts and closes the others.')}</p>
                    )}
                </>
            )}
            {kind === 'approval' && (
                <>
                    <Pills
                        label={p__('label', 'How they answer')} value={config.mode || 'one'}
                        options={Object.entries(approvalModes()).map(([mode, [text]]) => [mode, text])}
                        onChange={(mode) => set({ mode, others: mode === 'one' ? [] : others })}
                    />
                    {config.mode && config.mode !== 'one' && <p className="-mt-2 text-xs text-content-dimmed">{approvalModes()[config.mode][1]}</p>}
                    {config.mode && config.mode !== 'one' && (
                        <AmongField among={others} choices={choices} label={p__('label', 'And')} min={0} max={11} onChange={(next) => set({ others: next })} />
                    )}
                </>
            )}
            {kind === 'choice' && <OptionsField options={config.options || []} onChange={(options) => set({ options })} onRemove={onRemoveOption} />}
            {kind === 'share' && (
                <>
                    <AmongField among={config.among || []} choices={choices} min={0} label={p__('label', 'Hands tasks to')} onChange={(among) => set({ among })} />
                    <p className="-mt-2 text-xs text-content-dimmed">{(config.among || []).length ? __('They choose among these people, on the way.') : __('Nobody named: they choose among everyone who works on the folder.')}</p>
                </>
            )}
            {kind === 'designate' && (
                <>
                    <AmongField among={config.among || []} choices={choices} onChange={(among) => set({ among })} />
                    <div className="flex flex-col gap-2">
                        <label className="label">{p__('label', 'Becomes')}</label>
                        <input className="input nodrag" value={config.becomes || ''} maxLength={60} placeholder={__('e.g. lead of the proposal')} onChange={(event) => set({ becomes: event.target.value.replace(/^@/, '') })} />
                        <p className="text-xs text-content-dimmed">{__('The name of the role. Later blocks may be given to it in « Who ».')}</p>
                    </div>
                </>
            )}
            {ANSWERED.includes(kind) && (
                <DaysField label={p__('label', 'Due in')} none={__('No date')} value={config.due_days} onChange={(value) => set({ due_days: value, ...(value ? {} : { late_who: null }) })} />
            )}
            {kind === 'meeting' && (
                <>
                    <DaysField label={p__('label', 'Planned in')} none={__('No date')} max={60} value={config.meet?.days} onChange={(value) => set({ meet: value ? { days: value, hour: config.meet?.hour ?? 10 } : undefined })} />
                    {config.meet && <div className="w-32"><NumberField label={__('At (hour)')} value={config.meet.hour ?? 10} max={23} onChange={(value) => set({ meet: { ...config.meet, hour: value ?? 10 } })} /></div>}
                </>
            )}
            {kind === 'document' && (
                <div className="flex flex-col gap-2">
                    <label className="label">{p__('label', 'Made from the model')}</label>
                    <select className="input nodrag" value={config.template || ''} onChange={(event) => set({ template: event.target.value })}>
                        <option value="">{__('None: the person brings the document')}</option>
                        {(choices.templates || []).map((template) => <option key={template.key} value={template.key}>{template.title}</option>)}
                        {config.template && !(choices.templates || []).some((template) => template.key === config.template) && <option value={config.template}>{config.template}</option>}
                    </select>
                    {config.template && <p className="text-xs text-content-dimmed">{__('The document is made in the folder from the model when the block starts; the task opens it, and once done ends the block.')}</p>}
                </div>
            )}
            {kind === 'folder' && (
                <>
                    <div className="flex flex-col gap-2">
                        <label className="label">{p__('label', 'Subfolders')}</label>
                        <input className="input nodrag" value={(config.subfolders || []).join(', ')} placeholder={__('e.g. Brief, Budget, Administrative')} onChange={(event) => set({ subfolders: event.target.value.split(',').map((name) => name.trimStart()) })} />
                        <p className="text-xs text-content-dimmed">{__('Separated by commas. A subfolder already there is kept.')}</p>
                    </div>
                    <div className="flex flex-col gap-2">
                        <label className="label">{p__('label', 'Put in the team')}</label>
                        <select className="input nodrag" value={config.team || ''} onChange={(event) => set({ team: event.target.value })}>
                            <option value="">{__('None')}</option>
                            {[...new Set([...(choices.teams || []), config.team].filter((team) => team && !team.startsWith('{')))].map((team) => <option key={team} value={team}>{team}</option>)}
                            {/* The team given as an answer (11/11): chosen while the process runs. */}
                            {[...new Set([...((head?.asked || head?.ask || []).filter((question) => question.label.trim()).map((question) => `{${question.label.trim()}}`)), config.team].filter((team) => team?.startsWith('{')))].map((team) => (
                                <option key={team} value={team}>{__('The answer to “:question”', { ':question': team.slice(1, -1) })}</option>
                            ))}
                        </select>
                        {config.team && <p className="text-xs text-content-dimmed">{__('Only a client folder goes in a team. Who sees it changes as when it is moved by hand.')}</p>}
                    </div>
                </>
            )}
            {kind === 'client' && (
                <>
                    <DaysField label={p__('label', 'Answer awaited within')} none={__('No limit')} presets={[2, 5, 7]} value={config.due_days} onChange={(value) => set({ due_days: value, ...(value ? {} : { late_who: null, silent: '' }) })} />
                    {config.due_days > 0 && (
                        <div className="flex flex-col gap-2">
                            <label className="label">{p__('label', 'If no answer by then')}</label>
                            <select className="input nodrag" value={config.silent || ''} onChange={(event) => set({ silent: event.target.value })}>
                                <option value="">{__('Keep waiting')}</option>
                                <option value="yes">{__('Go on as approved')}</option>
                                <option value="no">{__('Go on as changes asked')}</option>
                                <option value="refused">{__('Go on as refused')}</option>
                            </select>
                        </div>
                    )}
                </>
            )}
            {kind === 'task' && (
                <div className="flex flex-col gap-2">
                    <label className="label">{p__('label', 'Message to send (optional)')}</label>
                    <textarea className="input nodrag" rows={4} maxLength={4000} value={config.message || ''} onChange={(event) => set({ message: event.target.value })} />
                    <p className="-mt-1 text-xs text-content-dimmed">{__('It is written in the task, ready to copy. {A question} becomes its answer.')}</p>
                </div>
            )}
            {kind === 'notify' && (
                <div className="flex flex-col gap-2">
                    <label className="label">{p__('label', 'Message')}</label>
                    <textarea className="input nodrag" rows={3} value={config.message || ''} onChange={(event) => set({ message: event.target.value })} />
                </div>
            )}
            {kind === 'agent' && (
                <>
                    <div className="flex flex-col gap-2">
                        <label className="label">{p__('label', 'Agent')}</label>
                        <select className="input nodrag" value={config.agent_id || ''} onChange={(event) => set({ agent_id: event.target.value })}>
                            <option value="">{__('Choose…')}</option>
                            {agents.map((agent) => <option key={agent.id} value={agent.id}>{agent.name}</option>)}
                        </select>
                        {agents.length === 0 && <p className="text-xs text-content-dimmed">{__('No Agent may work on its own yet. An admin allows it in the Agent’s settings.')}</p>}
                        {choices.canMakeAgents && <a className="text-xs underline" href={MAKE_AGENT} data-testid="process-make-agent">{__('Make an Agent for this workspace')}</a>}
                    </div>
                    <div className="flex flex-col gap-2">
                        <label className="label">{p__('label', 'Instruction')}</label>
                        <textarea className="input nodrag" rows={5} value={config.prompt || ''} onChange={(event) => set({ prompt: event.target.value })} />
                    </div>
                </>
            )}
            {kind === 'wait' && (
                <div className="flex flex-col gap-2">
                    <label className="label">{p__('label', 'Waits for')}</label>
                    <select className="input nodrag" value={config.event || ''} onChange={(event) => set({ event: event.target.value })}>
                        <option value="">{__('A length of time')}</option>
                        {waitEvents().map(([value, text]) => <option key={value} value={value}>{text}</option>)}
                    </select>
                </div>
            )}
            {kind === 'wait' && !config.event && (
                <div className="grid grid-cols-2 gap-2">
                    <NumberField label={p__('label', 'Days')} value={config.days ?? 0} max={365} onChange={(value) => set({ days: value ?? 0 })} />
                    <NumberField label={p__('label', 'Hours')} value={config.hours ?? 0} max={23} onChange={(value) => set({ hours: value ?? 0 })} />
                </div>
            )}
            {ADAPTIVE.includes(kind) && (
                <div className="flex flex-col gap-3">
                    <Switch label={p__('process-switch', 'Optional')} hint={__('May be skipped in the folder')} checked={!!config.optional} onChange={(optional) => set({ optional })} />
                    <Switch label={p__('process-switch', 'On demand')} hint={__('Left out unless asked for in the folder')} checked={!!config.on_demand} onChange={(on_demand) => set({ on_demand })} />
                </div>
            )}
            <div className="flex flex-col">
                {ANSWERED.includes(kind) && (
                    <Fold label={__('If it drags')} value={[remindText(config.remind_days, config.remind_plan), config.due_days > 0 && lateText(config.late_who)].filter(Boolean).join(' · ') || __('Nothing')}>
                        {config.due_days > 0 && <OptionalWho who={config.late_who} choices={choices} roles={roles} label={p__('label', 'If late, tell')} nobody={nobody} onChange={(late_who) => set({ late_who })} />}
                        <DaysField label={p__('label', 'Remind every')} none={__('Never')} presets={[1, 2, 7]} max={30} value={config.remind_days} onChange={(value) => set({ remind_days: value, ...(value ? { remind_plan: [] } : {}) })} />
                        <RhythmField plan={config.remind_plan} onChange={(remind_plan) => set({ remind_plan, ...(remind_plan.length ? { remind_days: 0 } : {}) })} />
                        {(config.remind_days > 0 || config.remind_plan?.length > 0) && <p className="-mt-2 text-xs text-content-dimmed">{__('The reminder goes to the people it still waits for.')}</p>}
                    </Fold>
                )}
                {(kind === 'wait' || kind === 'client') && (
                    <Fold label={__('If it drags')} value={[remindText(config.remind_days, config.remind_plan), kind === 'client' && config.due_days > 0 && lateText(config.late_who)].filter(Boolean).join(' · ') || __('Nothing')}>
                        {kind === 'client' && config.due_days > 0 && <OptionalWho who={config.late_who} choices={choices} roles={roles} label={p__('label', 'If late, tell')} nobody={nobody} onChange={(late_who) => set({ late_who })} />}
                        <DaysField label={p__('label', 'Remind every')} none={__('Never')} presets={[1, 2, 7]} max={30} value={config.remind_days} onChange={(value) => set({ remind_days: value, ...(value ? { remind_plan: [] } : {}) })} />
                        <RhythmField plan={config.remind_plan} onChange={(remind_plan) => set({ remind_plan, ...(remind_plan.length ? { remind_days: 0 } : {}) })} />
                        {(config.remind_days > 0 || config.remind_plan?.length > 0) && <WhoField who={config.remind_who || { type: 'launcher' }} choices={choices} roles={roles} label={p__('label', 'Who is reminded')} onChange={(remind_who) => set({ remind_who })} />}
                    </Fold>
                )}
                {ADAPTIVE.includes(kind) && (
                    <Fold label={p__('label', 'Opens when')} value={config.when ? Object.fromEntries(waitEvents())[config.when] : __('At once, when reached')}>
                        <select className="input nodrag" aria-label={p__('label', 'Opens when')} value={config.when || ''} onChange={(event) => set({ when: event.target.value })}>
                            <option value="">{__('At once, when reached')}</option>
                            {waitEvents().map(([value, text]) => <option key={value} value={value}>{text}</option>)}
                        </select>
                    </Fold>
                )}
                {kind === 'agent' && (
                    <Fold label={p__('label', 'Credit limit')} value={config.credit_cap ? String(config.credit_cap) : __('Sized by Portia')}>
                        <NumberField label={__('Credit limit (empty = sized by Portia)')} value={config.credit_cap} min={1} onChange={(value) => set({ credit_cap: value })} />
                    </Fold>
                )}
                {kind !== 'start' && kind !== 'todo' && (
                    <Fold label={p__('label', 'Phase')} value={config.phase?.trim() || __('None')}>
                        <input className="input nodrag" list="process-phases" aria-label={p__('label', 'Phase')} value={config.phase || ''} maxLength={60} placeholder={__('e.g. Recommendation (empty: none)')} onChange={(event) => set({ phase: event.target.value })} />
                        <datalist id="process-phases">{phases.map((phase) => <option key={phase} value={phase} />)}</datalist>
                        <p className="-mt-1 text-xs text-content-dimmed">{__('Blocks with the same phase are grouped under its name, in the folder and in the text.')}</p>
                        {head && phaseKey && (
                            <>
                                <DaysField label={__('Deadline of the whole phase')} none={__('None')} presets={[7, 14, 30]} value={phaseRule.due_days} onChange={(value) => putPhase({ due_days: value })} />
                                {phaseRule.due_days > 0 && <OptionalWho who={phaseRule.late_who} choices={choices} roles={roles} label={p__('label', 'If the phase is late, tell')} nobody={nobody} onChange={(late_who) => putPhase({ late_who })} />}
                            </>
                        )}
                    </Fold>
                )}
                {kind !== 'start' && kind !== 'todo' && (
                    <Fold label={kind === 'end' ? p__('label', 'Folder stage at the end') : p__('label', 'Folder stage once done')} value={config.stage?.trim() || __('Unchanged')}>
                        <StageField label={null} value={config.stage || ''} onChange={(stage) => set({ stage })} />
                    </Fold>
                )}
                {ANSWERED.includes(kind) && (
                    <Fold label={p__('label', 'Never given to')} value={(config.forbidden || []).map((who) => whoName(who)).join(', ') || nobody}>
                        <AmongField among={config.forbidden || []} choices={choices} label={null} min={0} onChange={(forbidden) => set({ forbidden })} />
                        {(config.forbidden || []).length > 0 && <p className="-mt-2 text-xs text-content-dimmed">{__('Not even whoever launches may answer in their place.')}</p>}
                    </Fold>
                )}
            </div>
            {kind !== 'start' && (
                <button type="button" className="self-start button button-outline button-sm" onClick={onRemove}>
                    <i className="ti ti-trash"></i> {p__('button', 'Remove the block')}
                </button>
            )}
        </div>
    );
}

/**
 * The settings of the whole process (lot 5, 09/11), out of the « Start » block: what it is for, how it
 * starts, who may launch it, what is asked at launch, the stage it sets, and the process that follows.
 */
function ProcessPanel({ head, description, choices, running = 0, onDescription, onHead, onClose }) {
    const starts = head.starts;
    const how = !starts ? 'hand' : starts.event === 'schedule' ? 'schedule' : 'event';
    const events = startsChoices().filter(([value]) => value && !value.startsWith('schedule'));
    const pickHow = (next) => {
        if (next === 'hand') onHead({ starts: null });
        if (next === 'event') {
            const [event, type] = events[0][0].split('|');
            onHead({ starts: { event, folder_type: type || '' } });
        }
        if (next === 'schedule') onHead({ starts: { event: 'schedule', folder_type: '', at: new Date().toISOString().slice(0, 10), every: '', on: '' } });
    };
    return (
        <div className="flex flex-col gap-4 p-4 text-sm" data-testid="process-settings">
            <PanelHead icon="adjustments-horizontal" title={p__('heading', 'Process settings')} onClose={onClose} />
            <div className="flex flex-col gap-2">
                <label className="label" htmlFor="process-description">{p__('label', 'What it is for')}</label>
                <textarea id="process-description" className="input nodrag" rows={3} maxLength={500} value={description} placeholder={__('What it is for (optional)')} onChange={(event) => onDescription(event.target.value)} />
            </div>
            <Pills label={p__('label', 'Starts')} value={how} options={[['hand', __('By hand')], ['event', __('On an event')], ['schedule', __('On a date')]]} onChange={pickHow} />
            {how === 'event' && (
                <>
                    <select
                        className="input nodrag" aria-label={p__('label', 'Starts')} value={startsKey(starts)}
                        onChange={(event) => {
                            const [what, type] = event.target.value.split('|');
                            onHead({ starts: { event: what, folder_type: type || '', ...(starts.in ? { in: starts.in } : {}) } });
                        }}
                    >
                        {events.map(([value, text]) => <option key={value} value={value}>{text}</option>)}
                    </select>
                    <p className="-mt-2 text-xs text-content-dimmed">{__('It starts alone on that folder, for whoever created the folder. It may still be launched by hand.')}</p>
                    <div className="flex flex-col gap-2">
                        <label className="label">{p__('label', 'Only in the folder')}</label>
                        <input className="input nodrag" value={starts.in || ''} maxLength={120} placeholder={__('e.g. HR / Job descriptions (empty: anywhere)')} onChange={(event) => onHead({ starts: { ...starts, in: event.target.value } })} />
                        <p className="text-xs text-content-dimmed">{__('Its name, or its path from the top with « / ». Its subfolders count too.')}</p>
                    </div>
                </>
            )}
            {how === 'schedule' && (
                <>
                    <div className="flex flex-col gap-2">
                        <label className="label">{p__('label', 'Date')}</label>
                        <DateField value={starts.at || ''} onChange={(at) => onHead({ starts: { ...starts, at } })} />
                    </div>
                    <Pills label={p__('label', 'Again')} value={starts.every || ''} options={[['', __('Once')], ['week', __('Every week')], ['month', __('Every month')]]} onChange={(every) => onHead({ starts: { ...starts, every } })} />
                    <div className="flex flex-col gap-2">
                        <label className="label">{p__('label', 'On the folder')}</label>
                        <input className="input nodrag" value={starts.on || ''} maxLength={120} placeholder={__('e.g. HR / Payroll')} onChange={(event) => onHead({ starts: { ...starts, on: event.target.value } })} />
                        <p className="text-xs text-content-dimmed">{__('Its name, or its path from the top with « / ». It starts at 8 a.m., for whoever owns the folder.')}</p>
                    </div>
                </>
            )}
            <AmongField
                label={p__('label', 'Launched by')} among={head.launched_by} choices={choices} min={0} anyone={false}
                onChange={(launched_by) => onHead({ launched_by })}
            />
            <p className="-mt-2 text-xs text-content-dimmed">{head.launched_by.length ? __('Only they see this process in a folder.') : __('Anyone who works on the folder may launch it.')}</p>
            <AskField ask={head.ask} onChange={(ask) => onHead({ ask })} />
            <StageField label={p__('label', 'Folder stage at launch')} value={head.stage} onChange={(stage) => onHead({ stage })} />
            <Switch label={__('Deadlines in working days')} hint={__('Saturdays and Sundays are not counted.')} checked={head.working_days} onChange={(working_days) => onHead({ working_days })} />
            <div className="flex flex-col gap-2">
                <label className="label">{p__('label', 'Then')}</label>
                <select className="input nodrag" value={head.then} onChange={(event) => onHead({ then: event.target.value })}>
                    <option value="">{__('Nothing: it stops at its end')}</option>
                    {head.processes.map((other) => <option key={other.id} value={other.id}>{other.name}</option>)}
                </select>
                <p className="text-xs text-content-dimmed">{__('This process starts on its own on the same folder once this one reaches its end.')}</p>
            </div>
            <div className="flex flex-col gap-1 pt-3 border-t border-line-dimmed">
                <span className="label">{p__('label', 'Right now')}</span>
                <span className="flex gap-2 items-center">
                    <span className={`size-2 rounded-full ${running ? 'bg-success' : 'bg-line'}`} aria-hidden="true"></span>
                    {running ? foldersText(running) : __('Runs on no folder')}
                </span>
                <p className="text-xs text-content-dimmed">{__('A change published applies to the next launches; the runs under way keep their version.')}</p>
            </div>
        </div>
    );
}

function Editor({ process: kept, processes = [], choices, agents, canManage, canPublish, onClose, onSaved }) {
    // Lot 5 (09/11): the draft opens when there is one; the version published goes on running meanwhile.
    const process = useMemo(() => (kept.draft ? { ...kept, ...kept.draft } : kept), [kept]);
    // The process as it is kept: blocks and arrows. The drawing is laid out from it (07/11).
    const [graph, setGraph] = useState(() => ({
        nodes: (process.nodes || []).map(({ id, type, label, config }) => ({ id, type, label: label || '', config: config || {} })),
        edges: (process.edges || []).map(({ from, to, port, label }) => ({ from, to, port: port || 'next', ...(label ? { label } : {}) })),
    }));
    // The text the drawing was made from (05/11): kept while the drawing still matches it.
    const [source, setSource] = useState(process.source || '');
    const [stale, setStale] = useState(false);
    const [notes, setNotes] = useState(process.notes || []);
    const [textOpen, setTextOpen] = useState(Boolean(process.notes?.length));
    const [text, setText] = useState(process.notes?.length ? process.source || '' : '');
    const [redrawing, setRedrawing] = useState(false);
    // What the side chat last changed (12/11): the state before it, and the blocks to ring.
    const [chatChange, setChatChange] = useState(null);
    const [chatOpen, setChatOpen] = useState(false);
    // The Editor's models (08/11), for a « Document » made from one.
    const [templates, setTemplates] = useState([]);
    useEffect(() => {
        api.get('/editor/documents/templates', {}, { errorHandler: false })
            .then((response) => setTemplates((response.data.data || []).map(({ key, title }) => ({ key, title }))))
            .catch(() => setTemplates([]));
    }, []);
    // What Portia proposes (08/11), read from the folders the process ran on.
    // Lot 5: a bulb with their number in the head bar; the list opens under it.
    const [suggestions, setSuggestions] = useState(null);
    const [suggestionsOpen, setSuggestionsOpen] = useState(false);
    useEffect(() => {
        if (!process.id || kept.published === false) return;
        api.get(`/processes/${process.id}/suggestions`, {}, { errorHandler: false })
            .then((response) => setSuggestions(response.data.data || []))
            .catch(() => setSuggestions([]));
    }, [process.id, kept.published]);
    const [name, setName] = useState(process.name || '');
    const [description, setDescription] = useState(process.description || '');
    // The head (07/11): who may launch it, and the process that follows it.
    const [launchedBy, setLaunchedBy] = useState(process.launched_by || []);
    const [then, setThen] = useState(process.then || '');
    const [starts, setStarts] = useState(process.starts || null);
    const [stage, setStage] = useState(process.stage || '');
    // Deadlines counted in working days (11/11).
    const [workingDays, setWorkingDays] = useState(process.working_days === true);
    const [ask, setAsk] = useState(process.ask || []);
    // A deadline for a whole phase (08/11).
    const [phaseRules, setPhaseRules] = useState(process.phases || []);
    // Only a process published may follow this one (lot 5).
    const others = useMemo(() => processes.filter((other) => other.id !== process.id && other.published !== false), [processes, process.id]);
    const onHead = (changes) => {
        setStale(true);
        if ('launched_by' in changes) setLaunchedBy(changes.launched_by);
        if ('then' in changes) setThen(changes.then);
        if ('starts' in changes) setStarts(changes.starts);
        if ('stage' in changes) setStage(changes.stage);
        if ('working_days' in changes) setWorkingDays(changes.working_days);
        if ('ask' in changes) setAsk(changes.ask);
        if ('phases' in changes) setPhaseRules(changes.phases);
    };
    const [selectedId, setSelectedId] = useState(null);
    // The process's own settings (lot 5), out of the « Start » block.
    const [settingsOpen, setSettingsOpen] = useState(false);
    const choose = (id) => {
        if (id === 'start') {
            setSelectedId(null);
            setSettingsOpen(true);
            return;
        }
        setSettingsOpen(false);
        setSelectedId(id);
    };
    const [menuId, setMenuId] = useState(null);
    const [pickerKey, setPickerKey] = useState(null);
    const [movingId, setMovingId] = useState(null);
    const [view, setView] = useState(null);
    const canvas = useRef(null);
    const selectedNode = graph.nodes.find((node) => node.id === selectedId);
    const selected = selectedNode && { data: { kind: selectedNode.type, label: selectedNode.label, config: selectedNode.config } };
    const byId = useMemo(() => Object.fromEntries(graph.nodes.map((node) => [node.id, node])), [graph.nodes]);
    // The roles the « Designate » blocks give: later blocks may be handed to them.
    const roles = useMemo(() => [...new Set(graph.nodes.filter((node) => node.type === 'designate').map((node) => (node.config.becomes || '').trim()).filter(Boolean))], [graph.nodes]);

    const edit = (next) => {
        setStale(true);
        setGraph(next);
        setPickerKey(null);
        setMenuId(null);
    };
    const closeAll = () => {
        setPickerKey(null);
        setMenuId(null);
    };
    // Échap closes an open « + » menu or block menu, then a move under way (07/11).
    useEffect(() => {
        const onKey = (event) => {
            if (event.key !== 'Escape') return;
            setPickerKey(null);
            setMenuId(null);
            setMovingId(null);
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);

    const pick = (slot, kind) => {
        const id = newId(kind);
        edit(insert(graph, slot, kind, id));
        setSelectedId(id);
    };
    const place = (slot) => {
        edit(move(graph, movingId, slot));
        setMovingId(null);
    };
    const removeNode = async (id) => {
        const { process: next, dropped } = remove(graph, id);
        if (dropped.length && !await confirmWindow({ heading: p__('heading', 'Remove the block'), message: __('Its branches go with it: :count other blocks. Remove them all?', { ':count': dropped.length }), confirm: p__('button', 'Remove') })) return;
        edit(next);
        if (selectedId === id || dropped.includes(selectedId)) setSelectedId(null);
    };
    const act = (id, action) => {
        setMenuId(null);
        if (action === 'edit') choose(id);
        if (action === 'move') { setMovingId(id); setSelectedId(null); }
        if (action === 'copy') edit(copy(graph, id, newId(byId[id].type)));
        if (action === 'remove') removeNode(id);
    };

    // Phases folded on the drawing (08/11), by name: the process itself is never changed.
    const [folded, setFolded] = useState([]);
    const foldable = useMemo(() => [...new Set(graph.nodes.map((node) => (node.config?.phase || '').trim()).filter(Boolean))]
        .filter((name) => fold(graph, name)), [graph]);
    const shownGraph = useMemo(() => folded.reduce((current, name) => fold(current, name) || current, graph), [graph, folded]);
    const toggleFold = (name) => setFolded((list) => (list.includes(name) ? list.filter((one) => one !== name) : [...list, name]));

    const flow = useMemo(() => {
        const drawn = layout(shownGraph);
        const cardKey = new Set(drawn.cards.map((card) => card.id));
        const nodes = [
            ...drawn.cards.map((card) => ({
                id: card.id, type: 'card', position: { x: card.x, y: card.y }, zIndex: menuId === card.id ? 10 : 0,
                // Sizes given, not measured: the layout already knows them, and the nodes show at once.
                width: card.compact ? LEAF.width : CARD.width, height: card.compact ? LEAF.height : CARD.height,
                handles: card.compact ? handles(LEAF.width, LEAF.height) : handles(CARD.width, CARD.height),
                data: {
                    node: card.node, compact: card.compact, line: withStage(card.id === 'start' && (starts || launchedBy.length || ask.length) ? [startsText(starts), launchedBy.some((who) => whoText(who, choices)) && __('Launched by :who', { ':who': launchedBy.map((who) => whoText(who, choices)).filter(Boolean).join(', ') }), ask.length && (ask.length === 1 ? __('Form: 1 question') : __('Form: :count questions', { ':count': ask.length }))].filter(Boolean).join(' · ') : card.node.type === 'end' && then ? '→ ' + (others.find((other) => other.id === then)?.name || '') : adaptive(summary(card.node, choices, agents), card.node.config), card.id === 'start' ? stage : card.node.config?.stage), todo: unfinished(card.node),
                    selected: selectedId === card.id, moving: movingId === card.id, menuOpen: menuId === card.id, canManage: canManage && card.node.type !== 'phase', fresh: Boolean(chatChange?.fresh.includes(card.id)),
                    onMenu: () => { setPickerKey(null); setMenuId(menuId === card.id ? null : card.id); },
                    onAct: (action) => act(card.id, action),
                },
            })),
            ...(canManage ? drawn.adds.filter((add) => !String(add.slot.from).startsWith('fold:')) : []).map((add) => ({
                id: add.key, type: 'add', position: { x: add.x, y: add.y }, zIndex: pickerKey === add.key ? 10 : 1, width: 28, height: 28, handles: handles(28, 28),
                data: {
                    slot: add.slot, nodes: graph.nodes, open: pickerKey === add.key, moving: Boolean(movingId),
                    onOpen: () => {
                        setMenuId(null);
                        setPickerKey(pickerKey === add.key ? null : add.key);
                        // As in the reference: the view comes to the « + », with room below it for its choices.
                        if (pickerKey !== add.key) view?.setCenter(add.x + 14, add.y + 210 / view.getZoom(), { zoom: view.getZoom(), duration: 250 });
                    },
                    onPick: pick, onPlace: place, onGoTo: (slot, target) => edit(goTo(graph, slot, target)),
                },
            })),
            ...drawn.jumps.map((jump) => ({
                id: jump.key, type: 'jump', position: { x: jump.x, y: jump.y }, width: LEAF.width, height: LEAF.height, handles: handles(LEAF.width, LEAF.height),
                data: {
                    name: byId[jump.to]?.label || shownGraph.nodes.find((one) => one.id === jump.to)?.label || blockTitle(byId[jump.to]?.type), canManage,
                    onShow: () => choose(jump.to),
                    onRemove: () => edit(removeArrow(graph, jump.from, jump.port, jump.to)),
                },
            })),
        ];
        // Leaves only exist with « + » shown: without them, lines to them are not drawn.
        const shown = new Set(nodes.map((node) => node.id));
        const edges = drawn.lines.filter((line) => shown.has(line.from) && shown.has(line.to)).map((line, index) => ({
            id: `line-${index}`, source: line.from, target: line.to, type: 'smoothstep',
            label: line.label && cardKey.has(line.from) ? portLabel(line.label, byId[line.from]) : undefined,
            labelBgPadding: [8, 3], labelBgBorderRadius: 999,
            className: line.dashed ? 'process-line-then' : 'process-line',
            selectable: false, focusable: false,
        }));
        return { nodes, edges };
    }, [graph, shownGraph, choices, agents, selectedId, menuId, pickerKey, movingId, canManage, byId, view, launchedBy, then, others, ask, starts, stage, chatChange]);

    // The whole drawing in view, from its laid-out bounds: nothing on the canvas is measured.
    // « See all » shows the whole drawing; on opening, a long one stays readable and starts from its top (07/11).
    const fit = (instance, animate = true, whole = true) => {
        if (!instance || !flow.nodes.length) return;
        const right = Math.max(...flow.nodes.map((node) => node.position.x + node.width));
        const bottom = Math.max(...flow.nodes.map((node) => node.position.y + node.height));
        const left = Math.min(...flow.nodes.map((node) => node.position.x));
        const top = Math.min(...flow.nodes.map((node) => node.position.y));
        const box = canvas.current;
        const begins = flow.nodes.find((node) => node.data?.node?.type === 'start');
        const { zoom, x, y } = framing(
            { left, right, top, bottom }, { width: box.clientWidth, height: box.clientHeight }, whole,
            begins ? begins.position.x + begins.width / 2 : null,
        );
        // Placed from the canvas as it is now: React Flow's own measure lags a frame behind a panel that opens.
        instance.setViewport({ x: box.clientWidth / 2 - x * zoom, y: box.clientHeight / 2 - y * zoom, zoom }, { duration: animate ? 250 : 0 });
    };

    // Recette 09/11: the text and a panel side by side left the drawing out of sight; it is fitted again.
    useEffect(() => {
        if (!view) return undefined;
        const frame = requestAnimationFrame(() => fit(view, true, false));
        return () => cancelAnimationFrame(frame);
    }, [textOpen, settingsOpen, Boolean(selectedId) && textOpen, chatOpen, chatChange]); // eslint-disable-line react-hooks/exhaustive-deps

    // The block chosen stays in sight once the panel has narrowed the drawing (07/11).
    useEffect(() => {
        if (!view || !selectedId) return undefined;
        const frame = requestAnimationFrame(() => {
            const card = flow.nodes.find((node) => node.id === selectedId);
            const box = canvas.current;
            if (!card || !box) return;
            const { x, y, zoom } = view.getViewport();
            const left = card.position.x * zoom + x;
            const top = card.position.y * zoom + y;
            const inside = left >= 0 && top >= 0 && left + card.width * zoom <= box.clientWidth && top + card.height * zoom <= box.clientHeight;
            if (!inside) view.setCenter(card.position.x + card.width / 2, card.position.y + card.height / 2, { zoom, duration: 250 });
        });
        return () => cancelAnimationFrame(frame);
    }, [selectedId, view]); // eslint-disable-line react-hooks/exhaustive-deps

    const head = { launched_by: launchedBy, then, ask, asked: [...ask, ...graph.nodes.filter((one) => one.type === 'ask').flatMap((one) => one.config?.questions || [])], starts, stage, working_days: workingDays, phases: phaseRules, processes: others };
    const change = (changes) => edit({
        ...graph,
        nodes: graph.nodes.map((node) => (node.id === selectedId
            ? { ...node, ...('label' in changes ? { label: changes.label } : {}), ...('config' in changes ? { config: changes.config } : {}) }
            : node)),
    });

    // An answer removed takes its arrow with it; the answers after it move up, and their arrows too.
    const removeOption = (index) => {
        const options = (selectedNode.config.options || []).filter((_, at) => at !== index);
        edit({
            nodes: graph.nodes.map((node) => (node.id === selectedId ? { ...node, config: { ...node.config, options } } : node)),
            edges: graph.edges.flatMap((edge) => {
                if (edge.from !== selectedId || !edge.port.startsWith('option-')) return [edge];
                const at = Number(edge.port.slice(7));
                if (at === index) return [];
                return [at < index ? edge : { ...edge, port: `option-${at - 1}` }];
            }),
        });
    };

    // « See as text »: the text it was written with, or the drawing written back as tags.
    const written = () => (source && !stale ? source : toText({ name, description, launched_by: launchedBy, then, ask, starts, stage, working_days: workingDays, phases: phaseRules, ...graph }, { ...choices, processes, templates }, agents));
    const openText = () => {
        if (!textOpen) setText(written());
        setTextOpen(!textOpen);
    };

    const redraw = async () => {
        if (text.trim() === '' || redrawing) return;
        if (stale && !await confirmWindow({ heading: p__('heading', 'Redraw the process'), message: __('The drawing was changed by hand since it was drawn. Redraw it from the text anyway?'), confirm: p__('button', 'Redraw') })) return;
        await drawFrom(text);
    };

    /** Draws the process a text writes; answers its blocks, or null when it could not be drawn. */
    const drawFrom = async (text) => {
        setRedrawing(true);
        try {
            const body = { description: text, agents: agents.map((agent) => ({ id: agent.id, name: agent.name })) };
            const drawing = (await api.post('/processes/drafts', body, quiet)).data;
            setGraph({
                nodes: drawing.nodes.map(({ id, type, label, config }) => ({ id, type, label: label || '', config: config || {} })),
                edges: drawing.edges.map(({ from, to, port, label }) => ({ from, to, port: port || 'next', ...(label ? { label } : {}) })),
            });
            if (drawing.name) setName(drawing.name);
            if (drawing.description) setDescription(drawing.description);
            setLaunchedBy(drawing.launched_by || []);
            setAsk(drawing.ask || []);
            setThen(drawing.then || '');
            setStarts(drawing.starts || null);
            setStage(drawing.stage || '');
            setWorkingDays(drawing.working_days === true);
            setPhaseRules(drawing.phases || []);
            setNotes(drawing.notes || []);
            setSource(text);
            setStale(false);
            setSelectedId(null);
            return drawing.nodes;
        } catch (error) {
            toast.error(errorText(error));
            return null;
        } finally {
            setRedrawing(false);
        }
    };

    // The side chat (12/11): the app's own panel, docked to the right. It is handed the process as it
    // stands with each message; « Redraw » under an answer draws what the answer wrote, through the
    // same reader as « Text ». What it changed is ringed, and one click takes it back.
    const chat = useMemo(() => Boolean(document.querySelector('[data-testid="brainstorm-panel"]')), []);
    const openChat = () => {
        window.dispatchEvent(new CustomEvent('brainstorm-open', {
            detail: { target: 'process', label: name, dock: true, stay: true, applyText: p__('button', 'Redraw') },
        }));
        setChatOpen(true);
    };
    const applyChat = async (content) => {
        const answer = answerText(content);
        if (!answer) {
            toast.error(__('This answer holds no process to draw.'));
            return;
        }
        const before = { graph, name, description, launchedBy, then, starts, stage, workingDays, ask, phaseRules, notes, source, stale, text };
        const nodes = await drawFrom(answer);
        if (!nodes) return;
        setText(answer);
        setChatChange({ before, fresh: freshIds(graph.nodes, nodes) });
    };
    const undoChat = () => {
        const { before } = chatChange;
        setGraph(before.graph);
        setName(before.name);
        setDescription(before.description);
        setLaunchedBy(before.launchedBy);
        setThen(before.then);
        setStarts(before.starts);
        setStage(before.stage);
        setWorkingDays(before.workingDays);
        setAsk(before.ask);
        setPhaseRules(before.phaseRules);
        setNotes(before.notes);
        setSource(before.source);
        setStale(before.stale);
        setText(before.text);
        setChatChange(null);
    };
    const chatHost = useRef({});
    chatHost.current = { quote: () => chatQuote(written(), choices, agents), apply: applyChat };
    useEffect(() => {
        if (!chat || !canManage) return undefined;
        const onContext = (event) => { if (event.detail) event.detail.quote = chatHost.current.quote(); };
        const onApply = (event) => { if (event.detail?.target === 'process') chatHost.current.apply(event.detail.content); };
        const onClosed = () => setChatOpen(false);
        window.addEventListener('brainstorm-context', onContext);
        window.addEventListener('brainstorm-apply', onApply);
        window.addEventListener('brainstorm-closed', onClosed);
        return () => {
            window.removeEventListener('brainstorm-context', onContext);
            window.removeEventListener('brainstorm-apply', onApply);
            window.removeEventListener('brainstorm-closed', onClosed);
            window.dispatchEvent(new CustomEvent('brainstorm-dismiss'));
        };
    }, [chat, canManage]);

    // Lot 5 (09/11): the draft is kept at each change, a moment after the last one; « Publish » makes it the
    // version runs use. A process never published has no id until its first change is kept.
    const body = useMemo(() => ({
        name, description, launched_by: launchedBy, then, starts, stage, working_days: workingDays, phases: phaseRules, ask, source: stale ? '' : source, ...graph,
    }), [name, description, launchedBy, then, starts, stage, workingDays, phaseRules, ask, source, stale, graph]);
    const latest = useRef(body);
    latest.current = body;
    // A drawing brought by a model or by the AI is kept at once; an empty one once something is drawn.
    const keptJson = useRef(kept.id || !kept.name ? JSON.stringify(body) : '');
    const idRef = useRef(kept.id || null);
    const queue = useRef(Promise.resolve());
    const [keeping, setKeeping] = useState('idle');
    const [published, setPublished] = useState(Boolean(kept.id) && kept.published !== false);
    const [unpublished, setUnpublished] = useState(Boolean(kept.draft) || !kept.id);
    const [publishing, setPublishing] = useState(false);
    const keepDraft = (snapshot) => {
        queue.current = queue.current.then(async () => {
            const json = JSON.stringify(snapshot);
            if (json === keptJson.current) return;
            setKeeping('saving');
            try {
                const draft = (await api.post('/processes/draft', { ...snapshot, id: idRef.current || undefined }, quiet)).data;
                idRef.current = draft.id;
                keptJson.current = json;
                setKeeping('idle');
            } catch (error) {
                setKeeping('error');
                toast.error(errorText(error));
            }
        });
        return queue.current;
    };
    useEffect(() => {
        if (!canManage || JSON.stringify(body) === keptJson.current) return undefined;
        setUnpublished(true);
        setKeeping('waiting');
        const timer = setTimeout(() => keepDraft(body), 800);
        return () => clearTimeout(timer);
    }, [body, canManage]); // eslint-disable-line react-hooks/exhaustive-deps
    const leave = async () => {
        if (canManage) await keepDraft(latest.current);
        onClose();
    };

    const publish = async () => {
        if (publishing) return;
        const dead = deadNo(latest.current);
        if (dead.length && !await confirmWindow({
            heading: p__('heading', 'Publish the process'),
            message: __('The « No » way of :blocks leads nowhere: the process stops there. Publish anyway?', { ':blocks': dead.map((node) => '« ' + (node.label || blockTitle(node.type)) + ' »').join(', ') }),
            confirm: p__('button', 'Publish'),
            danger: false,
        })) return;
        setPublishing(true);
        try {
            await keepDraft(latest.current);
            const current = latest.current;
            const saved = (await api.post('/processes', { ...current, id: idRef.current || undefined, stage: current.stage.trim(), ask: current.ask.filter((question) => question.label.trim()) }, quiet)).data;
            idRef.current = saved.id;
            keptJson.current = JSON.stringify(current);
            setPublished(true);
            setUnpublished(false);
            toast.success(__('The process is published.'));
            onSaved(saved);
        } catch (error) {
            toast.error(errorText(error));
        } finally {
            setPublishing(false);
        }
    };
    const status = {
        waiting: __('Saving…'),
        saving: __('Saving…'),
        error: __('Draft not saved'),
    }[keeping] || (!idRef.current ? __('Not saved yet') : !published ? __('Draft saved, not published yet') : unpublished ? __('Draft saved') : __('Published'));
    const count = suggestions?.length || 0;

    return (
        <div className="flex flex-col h-full min-h-0" data-brainstorm-dock style={{ paddingInlineEnd: 'var(--brainstorm-dock, 0px)' }}>
            {/* Lot 5 (09/11): the V5 head bar. The name renamed in place, its state under it; « Drawing | Text »
                in the middle; one main action, « Publish ». */}
            <div className="flex gap-3 items-center px-4 h-16 border-b border-line-dimmed shrink-0" data-testid="process-head">
                <button type="button" className="flex justify-center items-center rounded-lg size-8 shrink-0 hover:bg-intermediate" aria-label={p__('button', 'Back')} onClick={leave}>
                    <i className="text-xl ti ti-arrow-left"></i>
                </button>
                <div className="flex flex-col min-w-0 grow">
                    <input
                        className="p-0 w-full text-base font-semibold bg-transparent rounded-sm border-0 focus:ring-0 placeholder:text-content-dimmed" placeholder={__('Name of the process')}
                        aria-label={__('Name of the process')} value={name} readOnly={!canManage} onChange={(event) => setName(event.target.value)}
                    />
                    {canManage && (
                        <span className={`flex gap-1.5 items-center text-xs ${keeping === 'error' ? 'text-failure' : 'text-content-dimmed'}`} role="status" data-testid="process-state">
                            <i className={`ti ${keeping === 'error' ? 'ti-alert-circle' : keeping === 'idle' ? (unpublished ? 'ti-pencil' : 'ti-circle-check') : 'ti-loader-2 animate-spin'}`} aria-hidden="true"></i>
                            {status}
                        </span>
                    )}
                </div>
                <div className="hidden sm:flex tabs tabs-sm">
                    <button type="button" className={textOpen ? '' : 'active'} aria-pressed={!textOpen} onClick={() => { if (textOpen) openText(); }}>
                        {p__('process-view', 'Drawing')}
                    </button>
                    <button type="button" className={textOpen ? 'active' : ''} aria-pressed={textOpen} onClick={() => { if (!textOpen) openText(); }}>
                        {p__('process-view', 'Text')}
                    </button>
                </div>
                <div className="flex gap-1 justify-end items-center shrink-0">
                    {published && (
                        <button
                            type="button" className={`flex relative justify-center items-center rounded-lg size-8 hover:bg-intermediate ${suggestionsOpen ? 'bg-intermediate' : ''}`}
                            aria-label={p__('button', 'What Portia proposes')} aria-expanded={suggestionsOpen} title={__('What Portia proposes')} onClick={() => setSuggestionsOpen(!suggestionsOpen)}
                        >
                            <i className="text-lg ti ti-bulb"></i>
                            {count > 0 && <span className="absolute -top-0.5 -end-0.5 flex justify-center items-center px-1 h-4 min-w-4 text-[10px] font-semibold rounded-full bg-content text-main">{count}</span>}
                        </button>
                    )}
                    {canManage && (
                        <button
                            type="button" className={`flex justify-center items-center rounded-lg size-8 hover:bg-intermediate ${settingsOpen ? 'bg-intermediate' : ''}`}
                            aria-label={p__('heading', 'Process settings')} aria-expanded={settingsOpen} onClick={() => { setSelectedId(null); setSettingsOpen(!settingsOpen); }}
                        >
                            <i className="text-lg ti ti-adjustments-horizontal"></i>
                        </button>
                    )}
                    {canManage && chat && (
                        <button type="button" className="ms-2 button button-sm button-outline" data-testid="process-assistant" onClick={openChat}>
                            <i className="ti ti-sparkles"></i> {p__('button', 'Assistant')}
                        </button>
                    )}
                    {canManage && canPublish && (
                        <button type="button" className="ms-2 button button-sm" disabled={publishing || (published && !unpublished)} onClick={publish}>
                            {publishing ? __('Publishing…') : p__('button', 'Publish')}
                        </button>
                    )}
                    {canManage && !canPublish && (
                        <span className="text-xs ms-2 text-content-dimmed" data-testid="process-publish-note">{__('A manager of the workspace publishes it.')}</span>
                    )}
                </div>
            </div>
            {suggestionsOpen && suggestions && (
                <div className="flex flex-col gap-2 px-4 py-3 border-b border-line-dimmed" data-testid="process-suggestions">
                    {suggestions.length === 0 && <p className="text-sm text-content-dimmed">{__('Not enough folders yet: Portia proposes once the process has run on at least two.')}</p>}
                    {suggestions.map((item, index) => (
                        <p key={index} className="flex gap-2 items-start text-sm">
                            <i className="ti ti-bulb text-content-dimmed mt-0.5"></i>{item.text}
                        </p>
                    ))}
                </div>
            )}
            <div className="flex min-h-0 grow">
                {textOpen && (
                    <div className={`flex overflow-y-auto flex-col gap-4 p-4 max-w-[50%] border-e border-line-dimmed shrink-0 ${selectedId || settingsOpen ? 'w-80' : 'w-[30rem]'}`}>
                        <TagEditor value={text} onChange={setText} choices={choices} agents={agents} rows={16} readOnly={!canManage} />
                        {canManage && (
                            <div className="flex gap-3 justify-end items-center">
                                {redrawing && <span className="text-xs text-content-dimmed">{__('The AI is drawing the process…')}</span>}
                                <button type="button" className="button button-sm" disabled={redrawing || text.trim() === ''} onClick={redraw}>
                                    <i className="ti ti-refresh"></i> {p__('button', 'Redraw')}
                                </button>
                            </div>
                        )}
                        <Notes notes={notes} />
                    </div>
                )}
                <div ref={canvas} className="relative min-w-0 grow process-canvas">
                    {foldable.length > 0 && !movingId && (
                        <div className="flex absolute top-3 z-10 flex-wrap gap-1.5 items-center start-3" data-testid="process-folds">
                            {foldable.map((name) => (
                                <button key={name} type="button" className={`button button-sm button-outline ${folded.includes(name) ? 'border-content' : ''}`} onClick={() => toggleFold(name)}>
                                    <i className={`ti ${folded.includes(name) ? 'ti-fold-down' : 'ti-fold'}`}></i>
                                    {folded.includes(name) ? __('Unfold “:name”', { ':name': name }) : __('Fold “:name”', { ':name': name })}
                                </button>
                            ))}
                        </div>
                    )}
                    {chatChange && !movingId && (
                        <div className="flex absolute top-3 left-1/2 z-10 gap-2 items-center py-1.5 ps-4 pe-1.5 text-sm -translate-x-1/2 box" role="status" data-testid="process-chat-change">
                            <i className="ti ti-sparkles text-content-dimmed"></i>
                            <span>{chatChange.fresh.length === 0 ? __('The assistant redrew the process.') : chatChange.fresh.length === 1 ? __('The assistant redrew the process: 1 block changed.') : __('The assistant redrew the process: :count blocks changed.', { ':count': chatChange.fresh.length })}</span>
                            <button type="button" className="button button-sm button-outline" onClick={undoChat}>{p__('button', 'Undo')}</button>
                            <button type="button" className="flex justify-center items-center rounded-lg size-8 hover:bg-intermediate" aria-label={p__('button', 'Close')} onClick={() => setChatChange(null)}><i className="ti ti-x"></i></button>
                        </div>
                    )}
                    {movingId && (
                        <div className="flex absolute top-3 left-1/2 z-10 gap-3 items-center py-1.5 ps-4 pe-1.5 text-sm -translate-x-1/2 box">
                            <i className="ti ti-arrows-move text-content-dimmed"></i>
                            <span>{__('Pick a « + » to put “:name” there.', { ':name': byId[movingId]?.label || blockTitle(byId[movingId]?.type) })}</span>
                            <button type="button" className="button button-sm button-outline" onClick={() => setMovingId(null)}>{p__('button', 'Cancel')}</button>
                        </div>
                    )}
                    <ReactFlow
                        nodes={flow.nodes}
                        edges={flow.edges}
                        nodeTypes={nodeTypes}
                        onNodeClick={(event, node) => {
                            closeAll();
                            // A folded phase opens again on a click (08/11).
                            if (node.id.startsWith('fold:')) {
                                setFolded((list) => list.filter((one) => `fold:${one.trim().toLowerCase()}` !== node.id));
                                return;
                            }
                            if (node.type === 'card' && !movingId) choose(node.id);
                        }}
                        onPaneClick={() => { closeAll(); setSelectedId(null); setSettingsOpen(false); }}
                        nodesDraggable={false}
                        nodesConnectable={false}
                        elementsSelectable={false}
                        deleteKeyCode={null}
                        onInit={(instance) => { setView(instance); fit(instance, false, false); }}
                        minZoom={0.2}
                        maxZoom={1.5}
                        proOptions={{ hideAttribution: true }}
                    >
                        <Background gap={22} size={1.4} color="var(--color-line)" />
                        <Controls showInteractive={false} onFitView={() => fit(view)} />
                    </ReactFlow>
                </div>
                {canManage && selected && selectedNode.type !== 'start' && (
                    <div key={selectedId} className="overflow-y-auto w-96 border-s border-line-dimmed shrink-0">
                        <BlockPanel node={selected} choices={{ ...choices, templates }} roles={roles} agents={agents} phases={[...new Set(graph.nodes.map((one) => (one.config?.phase || '').trim()).filter(Boolean))]} head={head} onHead={onHead} onChange={change} onRemove={() => removeNode(selectedId)} onRemoveOption={removeOption} onClose={() => setSelectedId(null)} />
                    </div>
                )}
                {canManage && !selected && settingsOpen && (
                    <div className="overflow-y-auto w-96 border-s border-line-dimmed shrink-0">
                        <ProcessPanel head={head} description={description} choices={choices} running={kept.running || 0} onDescription={(value) => { setStale(true); setDescription(value); }} onHead={onHead} onClose={() => setSettingsOpen(false)} />
                    </div>
                )}
            </div>
        </div>
    );
}

function ProcessesRoot() {
    const [state, setState] = useState({ loading: true, data: [], can_manage: false, positions: [], people: [] });
    const [agents, setAgents] = useState([]);
    const [open, setOpen] = useState(null);
    const [starting, setStarting] = useState(false);
    const [brief, setBrief] = useState('');
    const [drawing, setDrawing] = useState(false);

    // Trou n°13, lot 4: the AI draws a process from a sentence; it opens in the editor, unsaved.
    const draw = async () => {
        if (brief.trim() === '' || drawing) return;
        setDrawing(true);
        try {
            const body = { description: brief, agents: agents.map((agent) => ({ id: agent.id, name: agent.name })) };
            setOpen({ ...(await api.post('/processes/drafts', body, quiet)).data, source: brief });
            setStarting(false);
            setBrief('');
        } catch (error) {
            toast.error(errorText(error));
        } finally {
            setDrawing(false);
        }
    };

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
            .then((response) => setAgents((response.data?.agents || []).filter((agent) => (agent.automation ? agent.automation.enabled : (agent.modes || []).includes('bypass')))))
            .catch(() => setAgents([]));
    }, []);

    const choices = useMemo(() => ({ positions: state.positions || [], people: state.people || [], teams: state.teams || [], canMakeAgents: state.can_make_agents === true }), [state.positions, state.people, state.teams, state.can_make_agents]);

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
    const [menuId, setMenuId] = useState(null);
    const drafts = state.data.filter((process) => process.published === false).length;
    const views = [
        ['all', __('All')],
        ['running', __('Running')],
        ['alone', __('Start alone')],
        ...(drafts ? [['drafts', __('Drafts')]] : []),
    ];
    const shown = state.data.filter((process) => {
        if (query.trim() && !plain(`${process.name} ${process.description || ''}`).includes(plain(query.trim()))) return false;
        if (view === 'running') return process.running > 0;
        if (view === 'alone') return Boolean(process.starts);
        if (view === 'drafts') return process.published === false;
        return true;
    });
    useEffect(() => {
        if (!menuId) return undefined;
        const away = () => setMenuId(null);
        window.addEventListener('click', away);
        return () => window.removeEventListener('click', away);
    }, [menuId]);
    const closeWindow = useCallback(() => setStarting(false), []);

    if (open) {
        return (
            <Editor
                key={open.id || 'new'} process={open} processes={state.data} choices={choices} agents={agents} canManage={state.can_manage || !open.id || open.editable === true} canPublish={state.can_manage}
                onClose={() => { setOpen(null); load(); }}
                onSaved={(saved) => { setOpen(saved); load(); }}
            />
        );
    }

    // The page does not scroll (the drawing fills it): the list scrolls on its own (09/11).
    return (
        <div className="overflow-y-auto h-full" data-testid="processes-list">
            <div className="flex flex-col gap-6 p-4 mx-auto w-full max-w-4xl lg:px-6 lg:pt-10 lg:pb-8">
                <div className="flex gap-4 justify-between items-start">
                    <div className="flex flex-col gap-1 min-w-0">
                        <h1>{p__('heading', 'Processes')}</h1>
                        <p className="text-sm text-content-dimmed">{__('A process lays out who does what, in what order: tasks, Agents, approvals, the client’s answer. Launch it from a folder’s Activity tab.')}</p>
                    </div>
                    <button type="button" className="button button-sm shrink-0" onClick={() => setStarting(true)}>
                        <i className="ti ti-plus"></i> {p__('button', 'New process')}
                    </button>
                </div>
                <CreateWindow
                    open={starting} brief={brief} drawing={drawing} choices={choices} agents={agents}
                    onBrief={setBrief} onDraw={draw} onClose={closeWindow}
                    onEmpty={() => { setStarting(false); setOpen(blank()); }}
                    onModel={() => { setStarting(false); setOpen(leadStarter(agents)); }}
                    onInstruction={(instruction) => { setStarting(false); setOpen(instructionStarter(instruction.agent, instruction.prompt.trim(), instruction.name.trim())); }}
                />
                {!state.loading && state.data.length > 0 && (
                    <div className="flex flex-wrap gap-3 items-center p-2 box">
                        <div className="flex gap-2 items-center px-2 min-w-48 grow">
                            <i className="ti ti-search text-content-dimmed" aria-hidden="true"></i>
                            <input className="p-0 text-sm bg-transparent border-0 grow focus:ring-0" value={query} placeholder={__('Search…')} aria-label={__('Search…')} onChange={(event) => setQuery(event.target.value)} />
                        </div>
                        <div className="tabs tabs-sm" role="tablist">
                            {views.map(([key, text]) => (
                                <button key={key} type="button" role="tab" aria-selected={view === key} className={view === key ? 'active' : ''} onClick={() => setView(key)}>{text}</button>
                            ))}
                        </div>
                        <span className="pe-2 text-xs text-content-dimmed" role="status">{shown.length === 1 ? __('1 process') : __(':count processes', { ':count': shown.length })}</span>
                    </div>
                )}
                {state.loading && <div className="h-16 box loading"></div>}
                {!state.loading && state.data.length === 0 && (
                    <div className="flex flex-col gap-1 items-center p-8 text-center box">
                        <i className="text-3xl ti ti-sitemap text-content-dimmed"></i>
                        <span className="font-medium">{p__('heading', 'No process yet')}</span>
                        <span className="text-sm text-content-dimmed">
                            {__('Draw the first one: from a new lead to the project’s kick-off, for instance.')}
                        </span>
                    </div>
                )}
                {!state.loading && state.data.length > 0 && (
                    <div className="flex flex-col gap-1 text-sm">
                        <div className="hidden gap-4 px-3 text-xs md:grid md:grid-cols-12 text-content-dimmed">
                            <span className="col-span-5">{p__('label', 'Process')}</span>
                            <span className="col-span-3">{p__('label', 'Starts')}</span>
                            <span className="col-span-2">{p__('label', 'Running')}</span>
                            <span className="col-span-2">{p__('label', 'Last launch')}</span>
                        </div>
                        {shown.length === 0 && <p className="p-6 text-center box text-content-dimmed">{__('No process matches.')}</p>}
                        <ul className="flex flex-col gap-1">
                            {shown.map((process) => {
                                const row = listed(process);
                                const last = launchedText(process.last_run_at);
                                return (
                                    // The whole row opens the process; its name is the button the keyboard reaches.
                                    <li key={process.id} className="gap-4 items-center p-3 cursor-pointer md:grid md:grid-cols-12 box hover:border-line" data-testid="process-row" onClick={() => setOpen(process)}>
                                        <div className="flex gap-3 items-center min-w-0 md:col-span-5">
                                            <span className="flex justify-center items-center rounded-full size-9 shrink-0 bg-line-super-dimmed"><i className="text-lg ti ti-sitemap text-content-dimmed"></i></span>
                                            <button type="button" className="flex flex-col gap-0.5 min-w-0 text-start">
                                                <span className="flex gap-2 items-center min-w-0 font-medium">
                                                    <span className="truncate">{process.name || p__('process', 'Unnamed')}</span>
                                                    {process.published === false ? <span className="badge shrink-0">{__('Draft')}</span> : process.draft && <span className="badge shrink-0">{__('Changes not published')}</span>}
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
                                        <div className="hidden justify-between items-center md:flex md:col-span-2">
                                            <span className={last ? '' : 'text-content-dimmed'}>{last || __('Never launched')}</span>
                                            {(state.can_manage || process.editable === true) && (
                                                <div className="relative" onClick={(event) => event.stopPropagation()}>
                                                    <button type="button" className="flex justify-center items-center rounded-lg size-8 text-content-dimmed hover:bg-intermediate" aria-label={p__('button', 'Options')} onClick={(event) => { event.nativeEvent.stopImmediatePropagation(); setMenuId(menuId === process.id ? null : process.id); }}>
                                                        <i className="text-xl ti ti-dots-vertical"></i>
                                                    </button>
                                                    <ul className="menu" role="menu" data-open={menuId === process.id || undefined}>
                                                        <li role="none"><button type="button" className="menu-item" role="menuitem" onClick={() => setOpen(process)}><i className="ti ti-pencil"></i><span>{p__('button', 'Edit')}</span></button></li>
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
                // Synchronous render, as in the Canva: React Flow's store loops under createRoot inside Alpine.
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
