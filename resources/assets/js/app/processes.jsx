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
import { __, p__ } from '../base/translate';
import { BLOCKS, approvalModes, blockTitle, conditionText, leadStarter, operators, startsChoices, startsKey, startsText, waitEvents, whoText, eachModes } from './process-blocks.js';
import { Notes, TagEditor, toText } from './process-text.jsx';
import { CARD, LEAF, copy, fold, goTo, insert, isLinear, layout, move, remove, removeArrow, unfinished } from './process-layout.js';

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
            <div className={`process-pill text-sm ${selected ? 'process-selected' : ''}`} data-kind={kind}>
                <Ends />
                <KindIcon kind={kind} small />
                <span className="font-medium">{node.label || blockTitle(kind)}</span>
                {data.line && <span className="truncate text-content-dimmed">{data.line}</span>}
            </div>
        );
    }
    return (
        <div className={`process-card ${todo ? 'process-card-todo' : ''} ${selected ? 'process-selected' : ''} ${moving ? 'process-moving' : ''}`} data-kind={todo ? 'todo' : kind}>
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

/** A « + »: the blocks that may go there, or « Go to » a block already drawn. */
function AddNode({ data }) {
    const { open, slot, nodes, onOpen, onPick, onGoTo, moving, onPlace } = data;
    const [going, setGoing] = useState(false);
    const kinds = Object.keys(BLOCKS).filter((kind) => !['start', 'todo'].includes(kind) && (kind !== 'end' || slot.to === null));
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
            <ul className={`menu menu-b ${going ? '' : 'data-open:grid grid-cols-2 w-[27rem]'}`} role="menu" data-open={open || undefined} onClick={(event) => event.stopPropagation()}>
                {!going && kinds.map((kind) => (
                    <li key={kind} role="none">
                        <button type="button" className="menu-item" role="menuitem" onClick={() => onPick(slot, kind)}>
                            <KindIcon kind={kind} small /><span className="text-start leading-tight">{blockTitle(kind)}</span>
                        </button>
                    </li>
                ))}
                {!going && slot.to === null && (
                    <li role="none" className="col-span-2 pt-1 mt-1 border-t border-line-dimmed">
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
    return { yes: p__('process', 'Yes'), no: p__('process', 'No'), after: p__('process', 'Then') }[port];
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
    const type = who?.type || 'launcher';
    const list = type === 'position' ? choices.positions : type === 'user' ? choices.people : type === 'role' ? roles.map((role) => ({ id: role, name: '@' + role })) : [];
    return (
        <div className="flex flex-col gap-2">
            {label && <label className="label">{label}</label>}
            <select className="input nodrag" value={type} onChange={(event) => onChange({ type: event.target.value, id: null })}>
                {anyone && <option value="launcher">{__('Whoever launches the process')}</option>}
                <option value="position">{__('A position')}</option>
                <option value="user">{__('A person')}</option>
                {(roles.length > 0 || type === 'role') && <option value="role">{__('The person a Designate block names')}</option>}
            </select>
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
            <label className="label">{label}</label>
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
            <label className="label">{label}</label>
            <select className="input nodrag" value={who ? 'someone' : ''} onChange={(event) => onChange(event.target.value ? { type: 'launcher' } : null)}>
                <option value="">{nobody}</option>
                <option value="someone">{__('Someone')}</option>
            </select>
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
                <div key={index} className="flex gap-2 items-center">
                    <input className="input nodrag grow" value={question.label} maxLength={60} placeholder={__('A question, e.g. sector')} onChange={(event) => set(index, { label: event.target.value })} />
                    <select className="input nodrag w-32 shrink-0" value={question.type} onChange={(event) => set(index, { type: event.target.value })}>
                        <option value="text">{__('Words')}</option>
                        <option value="yesno">{__('Yes / no')}</option>
                    </select>
                    <button type="button" className="flex justify-center items-center rounded-lg size-8 shrink-0 hover:bg-intermediate" aria-label={p__('button', 'Remove')} onClick={() => onChange(ask.filter((_, at) => at !== index))}>
                        <i className="ti ti-x"></i>
                    </button>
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

/** Where the folder stands (07/11): a few words, shown at the top of the folder. Empty: unchanged. */
function StageField({ label, value, onChange }) {
    return (
        <div className="flex flex-col gap-2">
            <label className="label">{label}</label>
            <input className="input nodrag" value={value} maxLength={60} placeholder={__('e.g. Proposal sent (empty: unchanged)')} onChange={(event) => onChange(event.target.value)} />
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

/** The settings of the chosen block, beside the canvas. */
function BlockPanel({ node, choices, roles, agents, head, phases = [], onHead, onChange, onRemove, onRemoveOption }) {
    const { kind, label, config } = node.data;
    const set = (changes) => onChange({ config: { ...config, ...changes } });
    return (
        <div className="flex flex-col gap-4 p-4 text-sm">
            <div className="flex gap-2 items-center font-medium">
                <i className={`ti ti-${BLOCKS[kind].icon}`}></i>
                <span>{blockTitle(kind)}</span>
            </div>
            <p className="text-xs text-content-dimmed">{BLOCKS[kind].help()}</p>
            {kind === 'todo' && (
                <div className="flex flex-col gap-2">
                    <p className="text-failure">{config.why}</p>
                    <code className="p-2 text-xs whitespace-pre-wrap break-words rounded-lg bg-line-super-dimmed">{config.tag}</code>
                </div>
            )}
            {kind === 'start' && head && (
                <>
                    <div className="flex flex-col gap-2">
                        <label className="label">{p__('label', 'Starts')}</label>
                        <select
                            className="input nodrag" value={startsKey(head.starts)}
                            onChange={(event) => {
                                const [what, type] = event.target.value.split('|');
                                if (what === 'schedule') {
                                    onHead({ starts: { event: 'schedule', folder_type: '', at: new Date().toISOString().slice(0, 10), every: '', on: '' } });
                                    return;
                                }
                                onHead({ starts: what ? { event: what, folder_type: type || '', ...(head.starts?.in ? { in: head.starts.in } : {}) } : null });
                            }}
                        >
                            {startsChoices().map(([value, text]) => <option key={value} value={value}>{text}</option>)}
                        </select>
                        {head.starts && <p className="text-xs text-content-dimmed">{__('It starts alone on that folder, for whoever created the folder. It may still be launched by hand.')}</p>}
                    </div>
                    {head.starts?.event === 'schedule' && (
                        <>
                            <div className="grid grid-cols-2 gap-2">
                                <div className="flex flex-col gap-2">
                                    <label className="label">{p__('label', 'Date')}</label>
                                    <DateField value={head.starts.at || ''} onChange={(at) => onHead({ starts: { ...head.starts, at } })} />
                                </div>
                                <div className="flex flex-col gap-2">
                                    <label className="label">{p__('label', 'Again')}</label>
                                    <select className="input nodrag" value={head.starts.every || ''} onChange={(event) => onHead({ starts: { ...head.starts, every: event.target.value } })}>
                                        <option value="">{__('Once')}</option>
                                        <option value="week">{__('Every week')}</option>
                                        <option value="month">{__('Every month')}</option>
                                    </select>
                                </div>
                            </div>
                            <div className="flex flex-col gap-2">
                                <label className="label">{p__('label', 'On the folder')}</label>
                                <input className="input nodrag" value={head.starts.on || ''} maxLength={120} placeholder={__('e.g. HR / Payroll')} onChange={(event) => onHead({ starts: { ...head.starts, on: event.target.value } })} />
                                <p className="text-xs text-content-dimmed">{__('Its name, or its path from the top with « / ». It starts at 8 a.m., for whoever owns the folder.')}</p>
                            </div>
                        </>
                    )}
                    {head.starts && head.starts.event !== 'schedule' && (
                        <div className="flex flex-col gap-2">
                            <label className="label">{p__('label', 'Only in the folder')}</label>
                            <input className="input nodrag" value={head.starts.in || ''} maxLength={120} placeholder={__('e.g. HR / Job descriptions (empty: anywhere)')} onChange={(event) => onHead({ starts: { ...head.starts, in: event.target.value } })} />
                            <p className="text-xs text-content-dimmed">{__('Its name, or its path from the top with « / ». Its subfolders count too.')}</p>
                        </div>
                    )}
                    <StageField label={p__('label', 'Folder stage at launch')} value={head.stage} onChange={(stage) => onHead({ stage })} />
                    <AmongField
                        label={p__('label', 'Launched by')} among={head.launched_by} choices={choices} min={0} anyone={false}
                        onChange={(launched_by) => onHead({ launched_by })}
                    />
                    <p className="text-xs text-content-dimmed -mt-2">{head.launched_by.length ? __('Only they see this process in a folder.') : __('Anyone who works on the folder may launch it.')}</p>
                    <AskField ask={head.ask} onChange={(ask) => onHead({ ask })} />
                    <div className="flex flex-col gap-2">
                        <label className="label">{p__('label', 'Then')}</label>
                        <select className="input nodrag" value={head.then} onChange={(event) => onHead({ then: event.target.value })}>
                            <option value="">{__('Nothing: it stops at its end')}</option>
                            {head.processes.map((other) => <option key={other.id} value={other.id}>{other.name}</option>)}
                        </select>
                        <p className="text-xs text-content-dimmed">{__('This process starts on its own on the same folder once this one reaches its end.')}</p>
                    </div>
                </>
            )}
            {kind === 'each' && head && <EachField config={config} ask={head.asked || head.ask} onChange={(next) => onChange({ config: next, label: next.list ? `{${next.list}}` : '' })} />}
            {kind === 'if' && head && <IfField config={config} ask={head.asked || head.ask} onChange={(next) => onChange({ config: next, label: conditionText(next) })} />}
            {!['start', 'end', 'todo', 'if', 'each'].includes(kind) && (
                <div className="flex flex-col gap-2">
                    <label className="label">{p__('label', 'Name')}</label>
                    <input className="input nodrag" value={label} maxLength={120} onChange={(event) => onChange({ label: event.target.value })} />
                </div>
            )}
            {kind === 'ask' && <AskField ask={config.questions || []} label={p__('label', 'Questions asked')} onChange={(questions) => set({ questions })} />}
            {['task', 'meeting', 'document', 'present', 'ask', 'approval', 'choice', 'designate', 'notify'].includes(kind) && (
                <WhoField who={config.who} choices={choices} roles={kind === 'designate' ? [] : roles} onChange={(who) => set({ who })} />
            )}
            {['notify', 'task', 'meeting', 'document', 'present', 'choice', 'designate'].includes(kind) && (
                <>
                    <AmongField among={config.others || []} choices={choices} label={p__('label', 'And')} min={0} max={11} onChange={(others) => set({ others })} />
                    {kind !== 'notify' && (config.others || []).length > 0 && (
                        <p className="-mt-2 text-xs text-content-dimmed">{['task', 'meeting', 'document', 'present'].includes(kind) ? __('Each one gets the task; the block ends once all of them are done.') : __('Each one gets the task; the first answer counts and closes the others.')}</p>
                    )}
                </>
            )}
            {kind === 'approval' && (
                <>
                    <div className="flex flex-col gap-2">
                        <label className="label">{p__('label', 'How they answer')}</label>
                        <select className="input nodrag" value={config.mode || 'one'} onChange={(event) => set({ mode: event.target.value, others: event.target.value === 'one' ? [] : config.others || [] })}>
                            {Object.entries(approvalModes()).map(([mode, [text]]) => <option key={mode} value={mode}>{text}</option>)}
                        </select>
                        {config.mode && config.mode !== 'one' && <p className="text-xs text-content-dimmed">{approvalModes()[config.mode][1]}</p>}
                    </div>
                    {config.mode && config.mode !== 'one' && (
                        <AmongField among={config.others || []} choices={choices} label={p__('label', 'And')} min={0} max={11} onChange={(others) => set({ others })} />
                    )}
                </>
            )}
            {kind === 'choice' && <OptionsField options={config.options || []} onChange={(options) => set({ options })} onRemove={onRemoveOption} />}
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
            {['task', 'meeting', 'document', 'present', 'ask', 'approval', 'choice', 'designate'].includes(kind) && (
                <>
                    <NumberField label={__('Due in (days, 0 = no date)')} value={config.due_days ?? 0} max={365} onChange={(value) => set({ due_days: value ?? 0, ...(value ? {} : { late_who: null }) })} />
                    {config.due_days > 0 && (
                        <OptionalWho who={config.late_who} choices={choices} roles={roles} label={p__('label', 'If late, tell')} nobody={__('No one')} onChange={(late_who) => set({ late_who })} />
                    )}
                    <NumberField label={__('Remind every (days, 0 = never)')} value={config.remind_days ?? 0} max={30} onChange={(value) => set({ remind_days: value ?? 0 })} />
                    {config.remind_days > 0 && <p className="-mt-2 text-xs text-content-dimmed">{__('The reminder goes to the people it still waits for.')}</p>}
                    <AmongField among={config.forbidden || []} choices={choices} label={p__('label', 'Never given to')} min={0} onChange={(forbidden) => set({ forbidden })} />
                    {(config.forbidden || []).length > 0 && <p className="-mt-2 text-xs text-content-dimmed">{__('Not even whoever launches may answer in their place.')}</p>}
                </>
            )}
            {['task', 'meeting', 'document', 'present', 'agent', 'notify', 'wait', 'folder'].includes(kind) && (
                <div className="flex flex-col gap-2">
                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" className="checkbox nodrag" checked={!!config.optional} onChange={(event) => set({ optional: event.target.checked })} />
                        {__('Optional: may be skipped in the folder')}
                    </label>
                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" className="checkbox nodrag" checked={!!config.on_demand} onChange={(event) => set({ on_demand: event.target.checked })} />
                        {__('On demand: left out unless asked for in the folder')}
                    </label>
                    <label className="label mt-1">{p__('label', 'Opens when')}</label>
                    <select className="input nodrag" value={config.when || ''} onChange={(event) => set({ when: event.target.value })}>
                        <option value="">{__('At once, when reached')}</option>
                        {waitEvents().map(([value, text]) => <option key={value} value={value}>{text}</option>)}
                    </select>
                </div>
            )}
            {kind === 'meeting' && (
                <div className="grid grid-cols-2 gap-2">
                    <NumberField label={__('Planned in (days, empty = no date)')} value={config.meet?.days} max={60} onChange={(value) => set({ meet: value === null || value === undefined ? undefined : { days: value, hour: config.meet?.hour ?? 10 } })} />
                    {config.meet && <NumberField label={__('At (hour)')} value={config.meet.hour ?? 10} max={23} onChange={(value) => set({ meet: { ...config.meet, hour: value ?? 10 } })} />}
                </div>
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
                            {[...new Set([...(choices.teams || []), config.team].filter(Boolean))].map((team) => <option key={team} value={team}>{team}</option>)}
                        </select>
                        {config.team && <p className="text-xs text-content-dimmed">{__('Only a client folder goes in a team. Who sees it changes as when it is moved by hand.')}</p>}
                    </div>
                </>
            )}
            {kind === 'client' && (
                <>
                    <NumberField label={__('Answer awaited within (days, 0 = no limit)')} value={config.due_days ?? 0} max={365} onChange={(value) => set({ due_days: value ?? 0, ...(value ? {} : { late_who: null, silent: '' }) })} />
                    {config.due_days > 0 && (
                        <div className="flex flex-col gap-2">
                            <label className="label">{p__('label', 'If no answer by then')}</label>
                            <select className="input nodrag" value={config.silent || ''} onChange={(event) => set({ silent: event.target.value })}>
                                <option value="">{__('Keep waiting')}</option>
                                <option value="yes">{__('Go on as approved')}</option>
                                <option value="no">{__('Go on as changes asked')}</option>
                            </select>
                        </div>
                    )}
                    {config.due_days > 0 && (
                        <OptionalWho who={config.late_who} choices={choices} roles={roles} label={p__('label', 'If late, tell')} nobody={__('No one')} onChange={(late_who) => set({ late_who })} />
                    )}
                </>
            )}
            {(kind === 'wait' || kind === 'client') && (
                <>
                    <NumberField label={__('Remind every (days, 0 = never)')} value={config.remind_days ?? 0} max={30} onChange={(value) => set({ remind_days: value ?? 0 })} />
                    {config.remind_days > 0 && (
                        <WhoField who={config.remind_who || { type: 'launcher' }} choices={choices} roles={roles} label={p__('label', 'Who is reminded')} onChange={(remind_who) => set({ remind_who })} />
                    )}
                </>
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
                    </div>
                    <div className="flex flex-col gap-2">
                        <label className="label">{p__('label', 'Instruction')}</label>
                        <textarea className="input nodrag" rows={5} value={config.prompt || ''} onChange={(event) => set({ prompt: event.target.value })} />
                    </div>
                    <NumberField label={__('Credit limit (empty = sized by Portia)')} value={config.credit_cap} min={1} onChange={(value) => set({ credit_cap: value })} />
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
            {kind !== 'start' && kind !== 'todo' && (
                <div className="flex flex-col gap-2">
                    <label className="label">{p__('label', 'Phase')}</label>
                    <input className="input nodrag" list="process-phases" value={config.phase || ''} maxLength={60} placeholder={__('e.g. Recommendation (empty: none)')} onChange={(event) => set({ phase: event.target.value })} />
                    <datalist id="process-phases">{phases.map((phase) => <option key={phase} value={phase} />)}</datalist>
                    <p className="text-xs text-content-dimmed">{__('Blocks with the same phase are grouped under its name, in the folder and in the text.')}</p>
                </div>
            )}
            {kind !== 'start' && kind !== 'todo' && head && config.phase?.trim() && (() => {
                // The deadline of the whole phase (08/11), shared by its blocks.
                const key = config.phase.trim().toLowerCase();
                const rule = (head.phases || []).find((one) => one.name.trim().toLowerCase() === key) || { name: config.phase.trim(), due_days: 0 };
                const put = (changes) => onHead({ phases: [...(head.phases || []).filter((one) => one.name.trim().toLowerCase() !== key), { ...rule, ...changes }] });
                return (
                    <>
                        <NumberField label={__('Deadline of the whole phase (days, 0 = none)')} value={rule.due_days || 0} max={365} onChange={(value) => put({ due_days: value ?? 0 })} />
                        {rule.due_days > 0 && <OptionalWho who={rule.late_who} choices={choices} roles={roles} label={p__('label', 'If the phase is late, tell')} nobody={__('No one')} onChange={(late_who) => put({ late_who })} />}
                    </>
                );
            })()}
            {kind !== 'start' && kind !== 'todo' && (
                <StageField
                    label={kind === 'end' ? p__('label', 'Folder stage at the end') : p__('label', 'Folder stage once done')}
                    value={config.stage || ''} onChange={(stage) => set({ stage })}
                />
            )}
            {kind !== 'start' && (
                <button type="button" className="button button-outline button-sm" onClick={onRemove}>
                    <i className="ti ti-trash"></i> {p__('button', 'Remove the block')}
                </button>
            )}
        </div>
    );
}

function Editor({ process, processes = [], choices, agents, canManage, onClose, onSaved }) {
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
    // The Editor's models (08/11), for a « Document » made from one.
    const [templates, setTemplates] = useState([]);
    useEffect(() => {
        api.get('/editor/documents/templates', {}, { errorHandler: false })
            .then((response) => setTemplates((response.data.data || []).map(({ key, title }) => ({ key, title }))))
            .catch(() => setTemplates([]));
    }, []);
    // What Portia proposes (08/11), read from the folders the process ran on.
    const [suggestions, setSuggestions] = useState(null);
    const openSuggestions = async () => {
        if (suggestions) {
            setSuggestions(null);
            return;
        }
        try {
            setSuggestions((await api.get(`/processes/${process.id}/suggestions`, {}, { errorHandler: false })).data.data || []);
        } catch (error) {
            toast.error(errorText(error));
        }
    };
    const [name, setName] = useState(process.name || '');
    const [description, setDescription] = useState(process.description || '');
    // The head (07/11): who may launch it, and the process that follows it.
    const [launchedBy, setLaunchedBy] = useState(process.launched_by || []);
    const [then, setThen] = useState(process.then || '');
    const [starts, setStarts] = useState(process.starts || null);
    const [stage, setStage] = useState(process.stage || '');
    const [ask, setAsk] = useState(process.ask || []);
    // A deadline for a whole phase (08/11).
    const [phaseRules, setPhaseRules] = useState(process.phases || []);
    const others = useMemo(() => processes.filter((other) => other.id !== process.id), [processes, process.id]);
    const onHead = (changes) => {
        setStale(true);
        if ('launched_by' in changes) setLaunchedBy(changes.launched_by);
        if ('then' in changes) setThen(changes.then);
        if ('starts' in changes) setStarts(changes.starts);
        if ('stage' in changes) setStage(changes.stage);
        if ('ask' in changes) setAsk(changes.ask);
        if ('phases' in changes) setPhaseRules(changes.phases);
    };
    const [selectedId, setSelectedId] = useState(null);
    const [menuId, setMenuId] = useState(null);
    const [pickerKey, setPickerKey] = useState(null);
    const [movingId, setMovingId] = useState(null);
    const [saving, setSaving] = useState(false);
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
    const removeNode = (id) => {
        const { process: next, dropped } = remove(graph, id);
        if (dropped.length && !window.confirm(__('Its branches go with it: :count other blocks. Remove them all?', { ':count': dropped.length }))) return;
        edit(next);
        if (selectedId === id || dropped.includes(selectedId)) setSelectedId(null);
    };
    const act = (id, action) => {
        setMenuId(null);
        if (action === 'edit') setSelectedId(id);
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
                    node: card.node, compact: card.compact, line: withStage(card.id === 'start' && (starts || launchedBy.length || ask.length) ? [startsText(starts), launchedBy.length && __('Launched by :who', { ':who': launchedBy.map((who) => whoText(who, choices)).join(', ') }), ask.length && (ask.length === 1 ? __('Form: 1 question') : __('Form: :count questions', { ':count': ask.length }))].filter(Boolean).join(' · ') : card.node.type === 'end' && then ? '→ ' + (others.find((other) => other.id === then)?.name || '') : adaptive(summary(card.node, choices, agents), card.node.config), card.id === 'start' ? stage : card.node.config?.stage), todo: unfinished(card.node),
                    selected: selectedId === card.id, moving: movingId === card.id, menuOpen: menuId === card.id, canManage: canManage && card.node.type !== 'phase',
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
                        if (pickerKey !== add.key) view?.setCenter(add.x + 14, add.y + 150, { zoom: view.getZoom(), duration: 250 });
                    },
                    onPick: pick, onPlace: place, onGoTo: (slot, target) => edit(goTo(graph, slot, target)),
                },
            })),
            ...drawn.jumps.map((jump) => ({
                id: jump.key, type: 'jump', position: { x: jump.x, y: jump.y }, width: LEAF.width, height: LEAF.height, handles: handles(LEAF.width, LEAF.height),
                data: {
                    name: byId[jump.to]?.label || shownGraph.nodes.find((one) => one.id === jump.to)?.label || blockTitle(byId[jump.to]?.type), canManage,
                    onShow: () => setSelectedId(jump.to),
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
    }, [graph, shownGraph, choices, agents, selectedId, menuId, pickerKey, movingId, canManage, byId, view, launchedBy, then, others, ask, starts, stage]);

    // The whole drawing in view, from its laid-out bounds: nothing on the canvas is measured.
    // « See all » shows the whole drawing; on opening, a long one stays readable and starts from its top (07/11).
    const fit = (instance, animate = true, whole = true) => {
        if (!instance || !flow.nodes.length) return;
        const right = Math.max(...flow.nodes.map((node) => node.position.x + node.width));
        const bottom = Math.max(...flow.nodes.map((node) => node.position.y + node.height));
        const left = Math.min(...flow.nodes.map((node) => node.position.x));
        const top = Math.min(...flow.nodes.map((node) => node.position.y));
        const box = canvas.current;
        const all = Math.min(box.clientWidth / ((right - left) * 1.2), box.clientHeight / ((bottom - top) * 1.2));
        const zoom = Math.min(1, Math.max(whole ? 0.2 : 0.75, all));
        const y = whole || (bottom - top + 80) * zoom <= box.clientHeight ? (top + bottom) / 2 : top - 40 + box.clientHeight / 2 / zoom;
        instance.setCenter((left + right) / 2, y, { zoom, duration: animate ? 250 : 0 });
    };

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
    const openText = () => {
        if (!textOpen) setText(source && !stale ? source : toText({ name, description, launched_by: launchedBy, then, ask, starts, stage, phases: phaseRules, ...graph }, { ...choices, processes, templates }, agents));
        setTextOpen(!textOpen);
    };

    const redraw = async () => {
        if (text.trim() === '' || redrawing) return;
        if (stale && !window.confirm(__('The drawing was changed by hand since it was drawn. Redraw it from the text anyway?'))) return;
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
            setPhaseRules(drawing.phases || []);
            setNotes(drawing.notes || []);
            setSource(text);
            setStale(false);
            setSelectedId(null);
        } catch (error) {
            toast.error(errorText(error));
        } finally {
            setRedrawing(false);
        }
    };

    const save = async () => {
        setSaving(true);
        try {
            const body = { id: process.id || undefined, name, description, launched_by: launchedBy, then, starts, stage: stage.trim(), phases: phaseRules, ask: ask.filter((question) => question.label.trim()), source: stale ? '' : source, ...graph };
            const saved = (await api.post('/processes', body, quiet)).data;
            toast.success(__('The process is saved.'));
            onSaved(saved);
        } catch (error) {
            toast.error(errorText(error));
        } finally {
            setSaving(false);
        }
    };

    return (
        <div className="flex flex-col h-full min-h-0">
            <div className="flex gap-3 items-center px-4 py-3 border-b border-line-dimmed">
                <button type="button" className="flex justify-center items-center rounded-lg size-8 hover:bg-intermediate" aria-label={p__('button', 'Back')} onClick={onClose}>
                    <i className="ti ti-arrow-left text-xl"></i>
                </button>
                <input className="input flex-1 min-w-0" placeholder={__('Name of the process')} value={name} readOnly={!canManage} onChange={(event) => setName(event.target.value)} />
                <input className="hidden flex-1 min-w-0 md:block input" placeholder={__('What it is for (optional)')} value={description} readOnly={!canManage} onChange={(event) => setDescription(event.target.value)} />
                <button type="button" className={`button button-sm button-outline shrink-0 ${textOpen ? 'border-content' : ''}`} onClick={openText}>
                    <i className="ti ti-file-text"></i> {p__('button', 'See as text')}
                </button>
                {process.id && (
                    <button type="button" className={`button button-sm button-outline shrink-0 ${suggestions ? 'border-content' : ''}`} onClick={openSuggestions}>
                        <i className="ti ti-bulb"></i> {p__('button', 'What Portia proposes')}
                    </button>
                )}
                {canManage && (
                    <button type="button" className="button button-sm shrink-0" disabled={saving} onClick={save}>
                        {saving ? __('Saving…') : p__('button', 'Save')}
                    </button>
                )}
            </div>
            {suggestions && (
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
                    <div className="flex overflow-y-auto flex-col gap-4 p-4 w-[30rem] max-w-[50%] border-e border-line-dimmed shrink-0">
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
                            if (node.type === 'card' && !movingId) setSelectedId(node.id);
                        }}
                        onPaneClick={() => { closeAll(); setSelectedId(null); }}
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
                {canManage && selected && (
                    <div className="overflow-y-auto w-96 border-s border-line-dimmed shrink-0">
                        <BlockPanel node={selected} choices={{ ...choices, templates }} roles={roles} agents={agents} phases={[...new Set(graph.nodes.map((one) => (one.config?.phase || '').trim()).filter(Boolean))]} head={{ launched_by: launchedBy, then, ask, asked: [...ask, ...graph.nodes.filter((one) => one.type === 'ask').flatMap((one) => one.config?.questions || [])], starts, stage, phases: phaseRules, processes: others }} onHead={onHead} onChange={change} onRemove={() => removeNode(selectedId)} onRemoveOption={removeOption} />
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
        if (!state.can_manage) return;
        agentApi.get('/missions/catalogue')
            .then((response) => setAgents((response.data?.agents || []).filter((agent) => (agent.automation ? agent.automation.enabled : (agent.modes || []).includes('bypass')))))
            .catch(() => setAgents([]));
    }, [state.can_manage]);

    const choices = useMemo(() => ({ positions: state.positions || [], people: state.people || [], teams: state.teams || [] }), [state.positions, state.people, state.teams]);

    const removeProcess = async (process) => {
        if (!window.confirm(__('Remove “:name”? The runs already launched go on.', { ':name': process.name }))) return;
        try {
            await api.delete('/processes/' + process.id, quiet);
            load();
        } catch (error) {
            toast.error(errorText(error));
        }
    };

    if (open) {
        return (
            <Editor
                key={open.id || 'new'} process={open} processes={state.data} choices={choices} agents={agents} canManage={state.can_manage}
                onClose={() => setOpen(null)}
                onSaved={(saved) => { setOpen(saved); load(); }}
            />
        );
    }

    // The page does not scroll (the drawing fills it): the list scrolls on its own (09/11).
    return (
        <div className="overflow-y-auto h-full" data-testid="processes-list">
            <div className="flex flex-col gap-6 p-4 mx-auto w-full max-w-4xl lg:p-8">
                <div className="flex flex-wrap gap-4 justify-between items-start">
                    <div className="flex flex-col gap-1">
                        <h1>{p__('heading', 'Processes')}</h1>
                        <p className="text-sm text-content-dimmed">{__('A process lays out who does what, in what order: tasks, Agents, approvals, the client’s answer. Launch it from a folder’s Processes tab.')}</p>
                    </div>
                    {state.can_manage && (
                        <button type="button" className="button button-sm" onClick={() => setStarting(!starting)}>
                            <i className="ti ti-plus"></i> {p__('button', 'New process')}
                        </button>
                    )}
                </div>
                {starting && (
                    <div className="flex flex-col gap-4 p-4 box">
                        <div className="grid gap-2 sm:grid-cols-2">
                            <button type="button" className="flex gap-3 items-start p-3 rounded-xl border text-start border-line-dimmed hover:border-line" onClick={() => setOpen(blank())}>
                                <i className="text-xl ti ti-square-plus text-content-dimmed"></i>
                                <span className="flex flex-col gap-1">
                                    <span className="font-medium">{p__('process-starter', 'Empty drawing')}</span>
                                    <span className="text-xs text-content-dimmed">{__('A start and an end: add the blocks yourself.')}</span>
                                </span>
                            </button>
                            <button type="button" className="flex gap-3 items-start p-3 rounded-xl border text-start border-line-dimmed hover:border-line" onClick={() => setOpen(leadStarter(agents))}>
                                <i className="text-xl ti ti-user-plus text-content-dimmed"></i>
                                <span className="flex flex-col gap-1">
                                    <span className="font-medium">{p__('process-starter', 'From a new lead to the project’s kick-off')}</span>
                                    <span className="text-xs text-content-dimmed">{__('Qualify the lead, prepare and approve the proposal, wait for the client’s answer, then launch the project.')}</span>
                                </span>
                            </button>
                        </div>
                        <div className="flex flex-col gap-2">
                            <label className="label" htmlFor="process-brief">{__('Or describe it, and the AI draws it')}</label>
                            <TagEditor
                                id="process-brief" rows={6} value={brief} onChange={setBrief} choices={choices} agents={agents}
                                placeholder={__('For instance: when a client signs, the project manager opens the project, an Agent drafts the schedule, the director approves it, then the client is told.')}
                            />
                            <div className="flex gap-3 justify-end items-center">
                                {drawing && <span className="text-xs text-content-dimmed">{__('The AI is drawing the process…')}</span>}
                                <button type="button" className="button button-sm" disabled={drawing || brief.trim() === ''} onClick={draw}>
                                    <i className="ti ti-sparkles"></i> {p__('button', 'Draw it')}
                                </button>
                            </div>
                        </div>
                    </div>
                )}
                {state.loading && <div className="h-16 box loading"></div>}
                {!state.loading && state.data.length === 0 && (
                    <div className="flex flex-col gap-1 items-center p-8 text-center box">
                        <i className="text-3xl ti ti-sitemap text-content-dimmed"></i>
                        <span className="font-medium">{p__('heading', 'No process yet')}</span>
                        <span className="text-sm text-content-dimmed">
                            {state.can_manage ? __('Draw the first one: from a new lead to the project’s kick-off, for instance.') : __('The workspace’s managers draw them.')}
                        </span>
                    </div>
                )}
                <ul className="flex flex-col gap-1 text-sm">
                    {state.data.map((process) => (
                        <li key={process.id} className="flex gap-3 items-center p-3 box hover:border-line">
                            <i className="text-xl ti ti-sitemap text-content-dimmed"></i>
                            <button type="button" className="flex flex-col gap-1 min-w-0 text-start grow" onClick={() => setOpen(process)}>
                                <span className="font-medium break-words">{process.name}</span>
                                {process.description && <span className="text-xs text-content-dimmed">{process.description}</span>}
                                <span className="text-xs text-content-dimmed">{__(':count blocks', { ':count': process.nodes.length })}</span>
                            </button>
                            {state.can_manage && (
                                <button type="button" className="flex justify-center items-center rounded-lg size-8 text-content-dimmed hover:bg-line-dimmed" aria-label={p__('button', 'Remove')} onClick={() => removeProcess(process)}>
                                    <i className="ti ti-trash"></i>
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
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
