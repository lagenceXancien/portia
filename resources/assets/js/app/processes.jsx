'use strict';

// Trou n°13: the processes of a workspace, drawn as blocks joined by arrows (React Flow,
// like the Canva). The owner and the managers draw them; everyone reads them, and launches
// them from a folder's « Processes » tab.

import Alpine from 'alpinejs';
import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { render, unmountComponentAtNode } from 'react-dom';
import {
    Background,
    Controls,
    Handle,
    MarkerType,
    Position,
    ReactFlow,
    addEdge,
    useEdgesState,
    useNodesState,
} from '@xyflow/react';
import '@xyflow/react/dist/style.css';
import './processes.css';

import api from './api';
import agentApi from './agent-api.js';
import { toast } from '../base/toast';
import { __, p__ } from '../base/translate';
import { BLOCKS, approvalModes, blockTitle, leadStarter, waitEvents, whoText } from './process-blocks.js';
import { Notes, TagEditor, toText } from './process-text.jsx';

const quiet = { errorHandler: false };
const errorText = (error) => error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.');
const newId = (kind) => kind + '-' + Math.random().toString(36).slice(2, 8);

/** A block on the canvas: its icon, its title, who does it; two exits for a yes / no block. */
function BlockNode({ data, selected }) {
    const block = BLOCKS[data.kind];
    const gate = data.kind === 'approval' || data.kind === 'client';
    const options = data.kind === 'choice' ? (data.config.options || []) : [];
    const todo = data.kind === 'todo';
    const frame = todo ? 'border-dashed border-failure bg-failure/10 text-failure' : 'bg-main';
    return (
        <div className={`box px-3 py-2 w-56 text-sm ${frame} ${selected ? 'border-content' : ''}`}>
            {data.kind !== 'start' && <Handle type="target" position={Position.Left} />}
            <div className="flex gap-2 items-center text-content-dimmed text-xs">
                <i className={`ti ti-${block.icon}`}></i>
                <span>{todo ? `${data.config.title} · ${blockTitle(data.kind)}` : blockTitle(data.kind)}</span>
            </div>
            <div className="mt-1 font-medium break-words">{data.label || blockTitle(data.kind)}</div>
            {todo && data.config.why && <div className="mt-1 text-xs">{data.config.why}</div>}
            {data.who && (
                <div className="mt-1 text-xs text-content-dimmed">
                    {data.who}
                    {data.kind === 'approval' && data.config.mode && data.config.mode !== 'one' && `${(data.config.others || []).length ? ` +${data.config.others.length}` : ''} · ${approvalModes()[data.config.mode][0]}`}
                    {data.kind === 'notify' && (data.config.others || []).length > 0 && ` +${data.config.others.length}`}
                </div>
            )}
            {data.kind === 'designate' && data.config.becomes && (
                <div className="mt-1 text-xs text-content-dimmed">→ @{data.config.becomes}</div>
            )}
            {gate && (
                <>
                    <Handle id="yes" type="source" position={Position.Right} style={{ top: '35%' }} />
                    <Handle id="no" type="source" position={Position.Right} style={{ top: '75%' }} />
                    <div className="flex absolute top-0 flex-col justify-around h-full text-[10px] text-content-dimmed -end-8">
                        <span>{p__('process', 'Yes')}</span>
                        <span>{p__('process', 'No')}</span>
                    </div>
                </>
            )}
            {options.length > 0 && (
                <div className="flex flex-col gap-1 mt-2">
                    {options.map((option, index) => (
                        <div key={index} className="relative pe-3 text-xs text-end text-content-dimmed truncate">
                            {option}
                            <Handle id={`option-${index}`} type="source" position={Position.Right} style={{ top: '50%', right: -13 }} />
                        </div>
                    ))}
                </div>
            )}
            {data.kind === 'together' && (
                <>
                    <Handle type="source" position={Position.Right} style={{ top: '35%' }} />
                    <Handle id="after" type="source" position={Position.Right} style={{ top: '75%' }} />
                    <div className="flex absolute top-0 flex-col justify-around h-full text-[10px] text-content-dimmed -end-12">
                        <span>{p__('process', 'At once')}</span>
                        <span>{p__('process', 'Then')}</span>
                    </div>
                </>
            )}
            {!gate && !['end', 'choice', 'together'].includes(data.kind) && <Handle type="source" position={Position.Right} />}
        </div>
    );
}

const nodeTypes = { block: BlockNode };

function edgeLabel(port, node) {
    if (port?.startsWith('option-')) return node?.data.config.options?.[Number(port.slice(7))];
    if (port === 'after') return p__('process', 'Then');
    return port === 'yes' ? p__('process', 'Yes') : port === 'no' ? p__('process', 'No') : undefined;
}

function toFlow(process, choices) {
    const nodes = (process.nodes || []).map((node) => ({
        id: node.id,
        type: 'block',
        position: { x: node.x || 0, y: node.y || 0 },
        data: { kind: node.type, label: node.label, config: node.config || {}, who: whoText(node.config?.who, choices) },
    }));
    const edges = (process.edges || []).map((edge) => ({
        id: `${edge.from}-${edge.port}-${edge.to}`,
        source: edge.from,
        target: edge.to,
        sourceHandle: edge.port === 'next' ? null : edge.port,
        label: edge.label || edgeLabel(edge.port),
        data: edge.label ? { label: edge.label } : undefined,
        markerEnd: { type: MarkerType.ArrowClosed },
    }));
    return { nodes, edges };
}

function fromFlow(nodes, edges) {
    return {
        nodes: nodes.map((node) => ({
            id: node.id, type: node.data.kind, label: node.data.label || '', config: node.data.config || {},
            x: Math.round(node.position.x), y: Math.round(node.position.y),
        })),
        edges: edges.map((edge) => ({
            from: edge.source, to: edge.target, port: edge.sourceHandle || 'next',
            ...(edge.data?.label ? { label: edge.data.label } : {}),
        })),
    };
}

const blank = () => ({
    name: '',
    description: '',
    nodes: [
        { id: 'start', type: 'start', label: '', config: {}, x: 0, y: 120 },
        { id: 'end', type: 'end', label: '', config: {}, x: 720, y: 120 },
    ],
    edges: [],
});

/**
 * Who handles a block: a position, a named person, whoever launches the process, or the person
 * a « Designate » block of the drawing names (its roles).
 */
function WhoField({ who, choices, roles = [], label = p__('label', 'Who'), onChange }) {
    const type = who?.type || 'launcher';
    const list = type === 'position' ? choices.positions : type === 'user' ? choices.people : type === 'role' ? roles.map((role) => ({ id: role, name: '@' + role })) : [];
    return (
        <div className="flex flex-col gap-2">
            {label && <label className="label">{label}</label>}
            <select className="input nodrag" value={type} onChange={(event) => onChange({ type: event.target.value, id: null })}>
                <option value="launcher">{__('Whoever launches the process')}</option>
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
            <p className="text-xs text-content-dimmed">{__('Join each answer to the block it leads to.')}</p>
        </div>
    );
}

/** The people a « Designate » block offers (05/11), or the others who approve (06/11): 1 to 12. */
function AmongField({ among, choices, onChange, label = p__('label', 'Among'), min = 1, max = 12 }) {
    const set = (index, who) => onChange(among.map((current, at) => (at === index ? who : current)));
    return (
        <div className="flex flex-col gap-2">
            <label className="label">{label}</label>
            {among.map((who, index) => (
                <div key={index} className="flex gap-2 items-start">
                    <div className="grow"><WhoField who={who} choices={choices} label={null} onChange={(next) => set(index, next)} /></div>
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

/** The settings of the chosen block, beside the canvas. */
function BlockPanel({ node, choices, roles, agents, onChange, onRemove, onRemoveOption }) {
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
            {kind !== 'start' && kind !== 'end' && kind !== 'todo' && (
                <div className="flex flex-col gap-2">
                    <label className="label">{p__('label', 'Name')}</label>
                    <input className="input nodrag" value={label} maxLength={120} onChange={(event) => onChange({ label: event.target.value })} />
                </div>
            )}
            {(kind === 'task' || kind === 'approval' || kind === 'choice' || kind === 'designate' || kind === 'notify') && (
                <WhoField who={config.who} choices={choices} roles={kind === 'designate' ? [] : roles} onChange={(who) => set({ who })} />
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
            {(kind === 'task' || kind === 'approval' || kind === 'choice' || kind === 'designate') && (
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
            {kind === 'notify' && (
                <AmongField among={config.others || []} choices={choices} label={p__('label', 'And')} min={0} max={11} onChange={(others) => set({ others })} />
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
            {kind !== 'start' && (
                <button type="button" className="button button-outline button-sm" onClick={onRemove}>
                    <i className="ti ti-trash"></i> {p__('button', 'Remove the block')}
                </button>
            )}
        </div>
    );
}

function Editor({ process, choices, agents, canManage, onClose, onSaved }) {
    const initial = useMemo(() => toFlow(process, choices), [process, choices]);
    const [nodes, setNodes, onNodesChangeBase] = useNodesState(initial.nodes);
    const [edges, setEdges, onEdgesChangeBase] = useEdgesState(initial.edges);
    // The text the drawing was made from (05/11): kept while the drawing still matches it.
    const [source, setSource] = useState(process.source || '');
    const [stale, setStale] = useState(false);
    const [notes, setNotes] = useState(process.notes || []);
    const [textOpen, setTextOpen] = useState(Boolean(process.notes?.length));
    const [text, setText] = useState(process.notes?.length ? process.source || '' : '');
    const [redrawing, setRedrawing] = useState(false);
    const edited = () => setStale(true);
    const onNodesChange = (changes) => {
        if (changes.some((change) => change.type === 'remove' || change.type === 'add')) edited();
        onNodesChangeBase(changes);
    };
    const onEdgesChange = (changes) => {
        if (changes.some((change) => change.type === 'remove' || change.type === 'add')) edited();
        onEdgesChangeBase(changes);
    };
    const [name, setName] = useState(process.name || '');
    const [description, setDescription] = useState(process.description || '');
    const [selectedId, setSelectedId] = useState(null);
    const [saving, setSaving] = useState(false);
    const selected = nodes.find((node) => node.id === selectedId);
    // The roles the « Designate » blocks give: later blocks may be handed to them.
    const roles = useMemo(() => [...new Set(nodes.filter((node) => node.data.kind === 'designate').map((node) => (node.data.config.becomes || '').trim()).filter(Boolean))], [nodes]);
    // A choice's arrows read its answers as they are now, renamed or not.
    const shownEdges = useMemo(() => edges.map((edge) => (edge.sourceHandle?.startsWith('option-')
        ? { ...edge, label: edgeLabel(edge.sourceHandle, nodes.find((node) => node.id === edge.source)) }
        : edge)), [edges, nodes]);

    const onConnect = useCallback((connection) => setStale(true) || setEdges((current) => addEdge({
        ...connection,
        id: `${connection.source}-${connection.sourceHandle || 'next'}-${connection.target}`,
        label: edgeLabel(connection.sourceHandle, nodes.find((node) => node.id === connection.source)),
        markerEnd: { type: MarkerType.ArrowClosed },
    }, current)), [setEdges, nodes]);

    const add = (kind) => {
        const count = nodes.length;
        const node = {
            id: newId(kind), type: 'block', position: { x: 240 + (count % 4) * 40, y: 40 + (count % 6) * 50 },
            data: { kind, label: '', config: { wait: { days: 1, hours: 0 }, choice: { options: ['', ''] }, designate: { among: [{ type: 'launcher' }], becomes: '' } }[kind] || {}, who: null },
        };
        setNodes((current) => [...current, node]);
        setSelectedId(node.id);
        edited();
    };

    const change = (changes) => edited() || setNodes((current) => current.map((node) => {
        if (node.id !== selectedId) return node;
        const data = { ...node.data, ...changes };
        return { ...node, data: { ...data, who: whoText(data.config?.who, choices) } };
    }));

    // An answer removed takes its arrow with it; the answers after it move up, and their arrows too.
    const removeOption = (index) => {
        const options = (selected.data.config.options || []).filter((_, at) => at !== index);
        change({ config: { ...selected.data.config, options } });
        setEdges((current) => current.flatMap((edge) => {
            if (edge.source !== selectedId || !edge.sourceHandle?.startsWith('option-')) return [edge];
            const at = Number(edge.sourceHandle.slice(7));
            if (at === index) return [];
            if (at < index) return [edge];
            const port = `option-${at - 1}`;
            return [{ ...edge, sourceHandle: port, id: `${edge.source}-${port}-${edge.target}` }];
        }));
    };

    const remove = () => {
        setNodes((current) => current.filter((node) => node.id !== selectedId));
        setEdges((current) => current.filter((edge) => edge.source !== selectedId && edge.target !== selectedId));
        setSelectedId(null);
        edited();
    };

    // « See as text »: the text it was written with, or the drawing written back as tags.
    const openText = () => {
        if (!textOpen) {
            const drawing = { name, description, ...fromFlow(nodes, edges) };
            setText(source && !stale ? source : toText(drawing, choices, agents));
        }
        setTextOpen(!textOpen);
    };

    const redraw = async () => {
        if (text.trim() === '' || redrawing) return;
        if (stale && !window.confirm(__('The drawing was changed by hand since it was drawn. Redraw it from the text anyway?'))) return;
        setRedrawing(true);
        try {
            const body = { description: text, agents: agents.map((agent) => ({ id: agent.id, name: agent.name })) };
            const drawing = (await api.post('/processes/drafts', body, quiet)).data;
            const flow = toFlow(drawing, choices);
            setNodes(flow.nodes);
            setEdges(flow.edges);
            if (drawing.name) setName(drawing.name);
            if (drawing.description) setDescription(drawing.description);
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
            const body = { id: process.id || undefined, name, description, source: stale ? '' : source, ...fromFlow(nodes, edges) };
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
                {canManage && (
                    <button type="button" className="button button-sm shrink-0" disabled={saving} onClick={save}>
                        {saving ? __('Saving…') : p__('button', 'Save')}
                    </button>
                )}
            </div>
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
                {canManage && !textOpen && (
                    <div className="flex flex-col gap-1 p-3 w-44 border-e border-line-dimmed shrink-0">
                        <span className="px-2 pb-1 text-xs text-content-dimmed">{__('Add a block')}</span>
                        {Object.keys(BLOCKS).filter((kind) => kind !== 'start' && kind !== 'todo').map((kind) => (
                            <button key={kind} type="button" className="flex gap-2 items-center px-2 py-1.5 text-sm rounded-lg text-start hover:bg-line-dimmed" onClick={() => add(kind)}>
                                <i className={`ti ti-${BLOCKS[kind].icon} text-content-dimmed`}></i>
                                <span>{blockTitle(kind)}</span>
                            </button>
                        ))}
                    </div>
                )}
                <div className="min-w-0 grow process-canvas">
                    <ReactFlow
                        nodes={nodes}
                        edges={shownEdges}
                        nodeTypes={nodeTypes}
                        onNodesChange={canManage ? onNodesChange : undefined}
                        onEdgesChange={canManage ? onEdgesChange : undefined}
                        onConnect={canManage ? onConnect : undefined}
                        onNodeClick={(event, node) => setSelectedId(node.id)}
                        onPaneClick={() => setSelectedId(null)}
                        nodesDraggable={canManage}
                        nodesConnectable={canManage}
                        deleteKeyCode={canManage ? ['Backspace', 'Delete'] : null}
                        fitView
                        fitViewOptions={{ padding: 0.2, maxZoom: 1 }}
                        minZoom={0.2}
                        proOptions={{ hideAttribution: true }}
                    >
                        <Background gap={20} />
                        <Controls showInteractive={false} />
                    </ReactFlow>
                </div>
                {canManage && selected && (
                    <div className="overflow-y-auto w-80 border-s border-line-dimmed shrink-0">
                        <BlockPanel node={selected} choices={choices} roles={roles} agents={agents} onChange={change} onRemove={remove} onRemoveOption={removeOption} />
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

    const choices = useMemo(() => ({ positions: state.positions || [], people: state.people || [] }), [state.positions, state.people]);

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
                key={open.id || 'new'} process={open} choices={choices} agents={agents} canManage={state.can_manage}
                onClose={() => setOpen(null)}
                onSaved={(saved) => { setOpen(saved); load(); }}
            />
        );
    }

    return (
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
