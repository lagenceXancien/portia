'use strict';

// A process written as text with tags (05/11, lot 1): the text box that colours the tags and
// suggests blocks, people and marks, and the way back from a drawing to its text.

import React, { useMemo, useRef, useState } from 'react';
import { __, p__ } from '../base/translate';
import { BLOCKS, blockTitle, startsText } from './process-blocks.js';

const KINDS = ['task', 'meeting', 'document', 'present', 'ask', 'folder', 'milestone', 'agent', 'approval', 'choice', 'designate', 'share', 'if', 'client', 'notify', 'wait', 'race', 'together', 'each', 'end'];
const KIND_CLASS = {
    task: 'text-blue-600 bg-blue-500/10', meeting: 'text-cyan-700 bg-cyan-500/10', document: 'text-lime-700 bg-lime-500/15', folder: 'text-yellow-800 bg-yellow-500/15', present: 'text-teal-700 bg-teal-500/10', milestone: 'text-gray-700 bg-gray-500/10', ask: 'text-fuchsia-700 bg-fuchsia-500/10', agent: 'text-purple-600 bg-purple-500/10',
    approval: 'text-amber-700 bg-amber-500/15', choice: 'text-amber-700 bg-amber-500/15', designate: 'text-amber-700 bg-amber-500/15', share: 'text-amber-700 bg-amber-500/15', if: 'text-pink-700 bg-pink-500/10', client: 'text-teal-700 bg-teal-500/10',
    notify: 'text-content-dimmed bg-line-dimmed', wait: 'text-content-dimmed bg-line-dimmed', race: 'text-content-dimmed bg-line-dimmed',
    together: 'text-content-dimmed bg-line-dimmed', each: 'text-indigo-700 bg-indigo-500/10',
    end: 'text-content-dimmed bg-line-dimmed', process: 'text-content-dimmed bg-line-dimmed',
};

const plain = (text) => (text || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/’/g, "'").trim();

/** An event of the folder, as a tag writes it. */
const eventWords = () => ({ 'folder.document_added': __('a document added'), 'meeting.transcribed': __('a meeting transcribed'), 'task.completed': __('a task completed'), 'folder.created': __('a folder created') });

/** The words a tag is read with, in the person's language: the same the server reads. */
export function words() {
    return {
        process: p__('process-tag', 'Process'),
        who: p__('process-tag', 'who'),
        due: p__('process-tag', 'due'),
        agent: p__('process-tag', 'agent'),
        instruction: p__('process-tag', 'instruction'),
        message: p__('process-tag', 'message'),
        description: p__('process-tag', 'description'),
        launchedBy: p__('process-tag', 'launched by'),
        starts: p__('process-tag', 'starts'),
        ask: p__('process-tag', 'ask at launch'),
        yesNo: p__('process-tag', 'yes/no'),
        then: p__('process-tag', 'next process'),
        for: p__('process-tag', 'for'),
        waitAll: p__('process-tag', 'wait for all'),
        yes: p__('process-tag', 'if yes'),
        no: p__('process-tag', 'if no'),
        refused: p__('process-tag', 'if refused'),
        if: p__('process-tag', 'if'),
        among: p__('process-tag', 'among'),
        becomes: p__('process-tag', 'becomes'),
        type: p__('process-tag', 'type'),
        modes: { chain: p__('process-tag', 'in turn'), all: p__('process-tag', 'everyone'), first: p__('process-tag', 'first') },
        launcher: p__('process-tag', 'launcher'),
        remind: p__('process-tag', 'reminder'),
        every: p__('process-tag', 'every'),
        late: p__('process-tag', 'if late'),
        silent: p__('process-tag', 'if no answer'),
        subfolders: p__('process-tag', 'subfolders'),
        questions: p__('process-tag', 'questions'),
        template: p__('process-tag', 'model'),
        optional: p__('process-tag', 'optional'),
        onDemand: p__('process-tag', 'on demand'),
        when: p__('process-tag', 'when'),
        meetIn: (days, hour) => p__('process-tag', 'in :days days at :hour h').replace(':days', days).replace(':hour', hour),
        yesWord: p__('process-tag', 'yes'),
        team: p__('process-tag', 'put in'),
        silentWays: { yes: p__('process-tag', 'approved'), no: p__('process-tag', 'changes asked'), refused: p__('process-tag', 'refused') },
        forbidden: p__('process-tag', 'forbidden'),
        stage: p__('process-tag', 'folder stage'),
        deadlines: p__('process-tag', 'deadlines'),
        workingDays: p__('process-tag', 'working days'),
        phase: p__('process-tag', 'Phase'),
        enough: (count) => p__('process-tag', 'once :count are over').replace(':count', count),
        eachModes: { together: p__('process-tag', 'at the same time'), one_by_one: p__('process-tag', 'one after the other') },
        days: (count) => (count === 1 ? __('1 day') : __(':count days', { ':count': count })),
        hours: (count) => (count === 1 ? __('1 hour') : __(':count hours', { ':count': count })),
    };
}

function kindOf(name) {
    const wanted = plain(name);
    if (wanted === plain(words().process) || wanted === 'processus' || wanted === 'process') return 'process';
    return KINDS.find((kind) => plain(blockTitle(kind)) === wanted || kind === wanted) || null;
}

const escape = (text) => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

/** The text as HTML: each tag's name coloured by its block (red when not built), @names, #marks, arrows. */
export function highlighted(text) {
    return escape(text)
        .replace(/\[(\s*)([^\[\]:#;\n]+?)(?=\s*[:#;\]\n]|$)/g, (match, space, name) => {
            const kind = kindOf(name);
            const tone = kind ? KIND_CLASS[kind] : 'text-failure bg-failure/10';
            return `<span class="rounded ${tone}">[${space}${name}</span>`;
        })
        .replace(/(^|[\s,(:])@([^;,\]\n]+?)(?=\s*[;,\]\n]|\s→|$)/gu, '$1<span class="font-semibold text-blue-600">@$2</span>')
        .replace(/(^|[\s(])#([\p{L}\p{N}_-]+)/gu, '$1<span class="font-semibold text-teal-700">#$2</span>')
        .replace(/(→|-&gt;)/g, '<span class="font-bold text-failure">$1</span>')
        + '\n';
}

/** What to suggest for the word being typed: blocks after « [ » or « / », people after « @ », marks after « # ». */
function suggestions(text, caret, choices, agents) {
    const before = text.slice(0, caret);
    const block = before.match(/(^|\s)([[/])([\p{L} ’']{0,20})$/u);
    if (block) {
        return {
            from: caret - block[2].length - block[3].length,
            items: KINDS.filter((kind) => plain(blockTitle(kind)).startsWith(plain(block[3])))
                .map((kind) => ({ key: kind, label: blockTitle(kind), hint: BLOCKS[kind].help(), insert: `[${blockTitle(kind)} : ` })),
        };
    }
    const who = before.match(/@([\p{L}\p{N} ’'-]{0,30})$/u);
    if (who) {
        const people = [
            { name: words().launcher, hint: __('Whoever launches the process') },
            ...choices.positions.map((item) => ({ name: item.name, hint: __('A position') })),
            ...choices.people.map((item) => ({ name: item.name, hint: __('A person') })),
            ...agents.map((item) => ({ name: item.name, hint: p__('process-block', 'Agent') })),
        ];
        return {
            from: caret - who[0].length,
            items: people.filter((item) => plain(item.name).includes(plain(who[1])))
                .slice(0, 8).map((item, index) => ({ key: index + item.name, label: item.name, hint: item.hint, insert: '@' + item.name })),
        };
    }
    const mark = before.match(/(^|\s)#([\p{L}\p{N}_-]{0,30})$/u);
    if (mark) {
        const marks = [...new Set([...text.matchAll(/\[[^\]#\n]*#([\p{L}\p{N}_-]+)/gu)].map((match) => match[1]))];
        return {
            from: caret - mark[2].length - 1,
            items: marks.filter((name) => plain(name).startsWith(plain(mark[2])))
                .map((name) => ({ key: name, label: '#' + name, hint: __('A mark set in the text'), insert: '#' + name })),
        };
    }
    return null;
}

/** The text box: coloured tags under a transparent textarea, and the suggestions below it. */
export function TagEditor({ value, onChange, choices, agents, rows = 10, placeholder, id, readOnly = false }) {
    const area = useRef(null);
    const layer = useRef(null);
    const [menu, setMenu] = useState(null);
    const [active, setActive] = useState(0);
    const html = useMemo(() => highlighted(value), [value]);

    const look = (target) => {
        const found = suggestions(target.value, target.selectionStart, choices, agents);
        setMenu(found && found.items.length ? found : null);
        setActive(0);
    };
    const pick = (item) => {
        const caret = area.current.selectionStart;
        const next = value.slice(0, menu.from) + item.insert + value.slice(caret);
        onChange(next);
        setMenu(null);
        const at = menu.from + item.insert.length;
        requestAnimationFrame(() => { area.current.focus(); area.current.setSelectionRange(at, at); });
    };
    const keys = (event) => {
        if (!menu) return;
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const step = event.key === 'ArrowDown' ? 1 : -1;
            setActive((current) => (current + step + menu.items.length) % menu.items.length);
        } else if (event.key === 'Enter' || event.key === 'Tab') {
            event.preventDefault();
            pick(menu.items[active]);
        } else if (event.key === 'Escape') {
            setMenu(null);
        }
    };
    const shared = 'px-3 py-2 font-mono text-sm leading-6 whitespace-pre-wrap break-words';

    return (
        <div className="flex flex-col gap-2">
            <div className="relative">
                <div ref={layer} aria-hidden="true" className={`overflow-hidden absolute inset-0 rounded-lg border border-transparent pointer-events-none ${shared}`} dangerouslySetInnerHTML={{ __html: html }} />
                <textarea
                    ref={area} id={id} rows={rows} value={value} placeholder={placeholder} readOnly={readOnly} spellCheck={false}
                    className={`input relative w-full bg-transparent text-transparent caret-content resize-y ${shared}`}
                    style={{ WebkitTextFillColor: 'transparent' }}
                    onChange={(event) => { onChange(event.target.value); look(event.target); }}
                    onKeyDown={keys}
                    onClick={(event) => look(event.target)}
                    onBlur={() => setTimeout(() => setMenu(null), 150)}
                    onScroll={(event) => { layer.current.scrollTop = event.target.scrollTop; }}
                />
            </div>
            {menu && (
                <div className="overflow-hidden text-sm box" role="listbox">
                    {menu.items.map((item, index) => (
                        <button
                            key={item.key} type="button" role="option" aria-selected={index === active}
                            className={`flex gap-3 justify-between items-baseline px-3 py-1.5 w-full text-start ${index === active ? 'bg-line-dimmed' : ''}`}
                            onMouseDown={(event) => { event.preventDefault(); pick(item); }}
                        >
                            <span className="font-medium">{item.label}</span>
                            <span className="text-xs truncate text-content-dimmed">{item.hint}</span>
                        </button>
                    ))}
                </div>
            )}
            <p className="text-xs text-content-dimmed">
                {__('Write in sentences; where you want to be exact, add a tag: [ or / for a block, @ for who, # for a mark to come back to. A tag is applied as written.')}
            </p>
        </div>
    );
}

/** What Portia understood: what was read, what it was unsure of, what is not built yet. */
export function Notes({ notes }) {
    if (!notes?.length) return null;
    const icon = { ok: ['ti-check', 'text-success'], warn: ['ti-alert-triangle', 'text-amber-600'], todo: ['ti-hammer', 'text-failure'] };
    return (
        <div className="flex flex-col gap-2">
            <span className="text-sm font-medium">{__('What Portia understood')}</span>
            <ul className="flex flex-col gap-1.5 text-sm">
                {notes.map((note, index) => (
                    <li key={index} className="flex gap-2 items-start">
                        <i className={`ti ${icon[note.level]?.join(' ') || 'ti-point'} mt-0.5`}></i>
                        <span>{note.text}</span>
                    </li>
                ))}
            </ul>
            {notes.some((note) => note.level === 'todo') && (
                <p className="text-xs text-content-dimmed">{__('Blocks in red are not built yet: the process can be saved, not launched, until they are replaced or removed.')}</p>
            )}
        </div>
    );
}

/** A mark to come back to: the one already written, else the label's first words, made unique. */
function marks(nodes, preset) {
    const taken = new Set(Object.values(preset));
    const result = { ...preset };
    nodes.forEach((node) => {
        if (result[node.id]) return;
        let base = plain(node.label || blockTitle(node.type)).replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').split('-').slice(0, 2).join('-') || node.type;
        let name = base;
        for (let count = 2; taken.has(name); count += 1) name = base + '-' + count;
        taken.add(name);
        result[node.id] = name;
    });
    return result;
}

/** A drawing back to text: one tag per block, in reading order, arrows written only where they jump. */
export function toText(process, choices, agents) {
    const w = words();
    const nodes = process.nodes || [];
    const edges = process.edges || [];
    const byId = Object.fromEntries(nodes.map((node) => [node.id, node]));
    const out = (id) => edges.filter((edge) => edge.from === id);

    // Reading order: the main line first (next, then yes), branches after.
    const order = [];
    const seen = new Set(['start']);
    const walk = (id) => {
        const late = (edge) => (edge.port === 'no' ? 1 : 0) + (byId[edge.to]?.type === 'end' ? 2 : 0) + (edge.port === 'after' ? 4 : 0);
        [...out(id)].sort((left, right) => late(left) - late(right)).forEach((edge) => {
            if (seen.has(edge.to) || !byId[edge.to]) return;
            seen.add(edge.to);
            order.push(byId[edge.to]);
            walk(edge.to);
        });
    };
    walk('start');
    nodes.forEach((node) => { if (!seen.has(node.id) && node.type !== 'start') order.push(node); });

    // « The first to come » (06/11) and « at the same time » (07/11) hold the blocks they start, written
    // inside their tag, each with its arrow.
    const holds = (node) => node.type === 'race' || node.type === 'together' || node.type === 'each';
    const inRace = new Set(order.filter((node) => holds(node) && node.type !== 'each').flatMap((node) => out(node.id).filter((edge) => edge.port === 'next').map((edge) => edge.to)));
    // « For each » (08/11): the blocks it repeats, written inside it one after the other.
    const bodies = {};
    order.filter((node) => node.type === 'each').forEach((node) => {
        const inside = new Set();
        const queue = out(node.id).filter((edge) => edge.port === 'next').map((edge) => edge.to);
        while (queue.length) {
            const id = queue.shift();
            if (id === node.id || inside.has(id) || !byId[id]) continue;
            inside.add(id);
            out(id).forEach((edge) => queue.push(edge.to));
        }
        bodies[node.id] = order.filter((one) => inside.has(one.id));
    });
    const inEach = new Set(Object.values(bodies).flat().map((node) => node.id));
    const written = order.filter((node) => !inRace.has(node.id) && !inEach.has(node.id));
    const following = Object.fromEntries([written, ...Object.values(bodies)].flatMap((list) => list.map((node, index) => [node.id, list[index + 1]?.id])));
    const jumpedTo = new Set(edges.filter((edge) => edge.from !== 'start' && !(holds(byId[edge.from] || {}) && edge.port === 'next')
        && (!['next', 'after'].includes(edge.port) || following[edge.from] !== edge.to || inRace.has(edge.from))).map((edge) => edge.to));
    // A block not built yet is written back as it was typed: the marks its arrows name are kept.
    const preset = {};
    order.filter((node) => node.type === 'todo').forEach((node) => {
        const tag = node.config?.tag || '';
        const own = tag.match(/^\[[^\]#:;]*#([\p{L}\p{N}_-]+)/u);
        if (own) preset[node.id] = own[1];
        out(node.id).forEach((edge) => {
            const label = (edge.label || '').replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            const ref = label
                ? tag.match(new RegExp(`«\\s*${label}\\s*»\\s*(?:→|->)\\s*#([\\p{L}\\p{N}_-]+)`, 'u'))
                : tag.match(/(?:→|->)\s*#([\p{L}\p{N}_-]+)\s*\]?\s*$/u);
            if (ref && !preset[edge.to]) preset[edge.to] = ref[1];
        });
    });
    const mark = marks(order.filter((node) => jumpedTo.has(node.id)), preset);
    const named = (who) => {
        if (!who || who.type === 'launcher') return '@' + w.launcher;
        if (who.type === 'role') return '@' + who.id;
        const list = who.type === 'position' ? choices.positions : choices.people;
        return '@' + (list.find((item) => item.id === who.id)?.name || w.launcher);
    };
    const quote = (text) => `« ${(text || '').replace(/«\s*/g, '"').replace(/\s*»/g, '"')} »`;

    // A question as written: « label », « label oui/non », or « label (A / B) » for a list (11/11).
    const asQuestion = (question) => {
        if (question.type === 'yesno') return `${question.label.trim()} ${w.yesNo}`;
        if (question.type === 'choice' && question.options?.length) return `${question.label.trim()} (${question.options.join(' / ')})`;
        if (question.type === 'date') return `${question.label.trim()} (date)`;
        return question.label.trim();
    };
    const lines = [];
    const head = [`${w.process} : ${process.name || ''}`];
    if (process.description) head.push(`${w.description} : ${process.description}`);
    const alone = startsText(process.starts);
    if (alone) head.push(`${w.starts} : ${alone.charAt(0).toLowerCase()}${alone.slice(1)}`);
    if (process.stage?.trim()) head.push(`${w.stage} : ${process.stage.trim()}`);
    if (process.working_days) head.push(`${w.deadlines} : ${w.workingDays}`);
    if (process.launched_by?.length) head.push(`${w.launchedBy} : ${process.launched_by.map(named).join(', ')}`);
    const next = process.then && (choices.processes || []).find((other) => other.id === process.then);
    if (next) head.push(`${w.then} : ${quote(next.name)}`);
    const asked = (process.ask || []).filter((question) => question.label?.trim());
    if (asked.length) head.push(`${w.ask} : ${asked.map(asQuestion).join(', ')}`);
    lines.push(`[${head.join(' ; ')}]`, '');
    const tagOf = (node) => {
        if (node.type === 'todo') {
            const tag = node.config?.tag || `[${node.config?.title || node.label}]`;
            const needsMark = mark[node.id] && !/^\[[^\]#:;]*#/.test(tag);
            return needsMark ? tag.replace(/^\[([^\]#:;]*?)(\s*[:;\]])/, `[$1 #${mark[node.id]}$2`) : tag;
        }
        const config = node.config || {};
        let title = blockTitle(node.type) + (mark[node.id] ? ' #' + mark[node.id] : '');
        if (node.label) title += ' : ' + node.label;
        const parts = [title];
        const several = node.type === 'approval' && config.mode && config.mode !== 'one';
        if (several) parts.push(`${w.type} : ${w.modes[config.mode]}`);
        if (['task', 'meeting', 'document', 'present', 'ask', 'approval', 'choice', 'designate', 'share', 'notify'].includes(node.type)) {
            const others = several || node.type !== 'approval' ? config.others || [] : [];
            parts.push(`${w.who} : ${[config.who, ...others].map(named).join(', ')}`);
        }
        if (node.type === 'share' && (config.among || []).length) parts.push(`${w.among} : ${config.among.map(named).join(', ')}`);
        if (node.type === 'designate') {
            parts.push(`${w.among} : ${(config.among || []).map(named).join(', ')}`);
            if (config.becomes) parts.push(`${w.becomes} : @${config.becomes}`);
        }
        if (config.due_days) parts.push(`${w.due} : ${w.days(config.due_days)}`);
        // Reminder, lateness and people forbidden (06/11).
        if (config.remind_days) parts.push(`${w.remind} : ${w.every} ${w.days(config.remind_days)}` + (config.remind_who ? ` → ${named(config.remind_who)}` : ''));
        if (config.late_who && config.due_days) parts.push(`${w.late} : → ${named(config.late_who)}`);
        if (node.type === 'client' && config.due_days && config.silent) parts.push(`${w.silent} : ${w.silentWays[config.silent]}`);
        if (config.forbidden?.length) parts.push(`${w.forbidden} : ${config.forbidden.map(named).join(', ')}`);
        if (node.type === 'agent') {
            const agent = agents.find((item) => item.id === config.agent_id);
            if (agent) parts.push(`${w.agent} : @${agent.name}`);
            if (config.prompt) parts.push(`${w.instruction} : ${quote(config.prompt)}`);
        }
        if ((node.type === 'notify' || node.type === 'task') && config.message) parts.push(`${w.message} : ${quote(config.message)}`);
        if (node.type === 'meeting' && config.meet) parts.push(`${w.when} : ${w.meetIn(config.meet.days, config.meet.hour ?? 10)}`);
        if (node.type === 'document' && config.template) {
            const model = (choices.templates || []).find((template) => template.key === config.template);
            parts.push(`${w.template} : ${model?.title || config.template}`);
        }
        if (node.type === 'ask') {
            const asked = (config.questions || []).filter((question) => question.label?.trim());
            if (asked.length) parts.push(`${w.questions} : ${asked.map(asQuestion).join(', ')}`);
        }
        if (node.type === 'folder') {
            const names = (config.subfolders || []).map((name) => name.trim()).filter(Boolean);
            if (names.length) parts.push(`${w.subfolders} : ${names.join(', ')}`);
            if (config.team) parts.push(`${w.team} : ${config.team}`);
        }
        if (config.optional) parts.push(`${w.optional} : ${w.yesWord}`);
        if (config.on_demand) parts.push(`${w.onDemand} : ${w.yesWord}`);
        if (config.when) parts.push(`${w.when} : ${eventWords()[config.when]}`);
        if (config.stage?.trim()) parts.push(`${w.stage} : ${config.stage.trim()}`);
        if (node.type === 'wait') {
            const what = config.event
                ? eventWords()[config.event]
                : config.hours ? w.hours((config.days || 0) * 24 + config.hours) : w.days(config.days || 1);
            parts.push(`${w.for} : ${what}`);
        }
        out(node.id).forEach((edge) => {
            if (!mark[edge.to] && edge.port === 'next') return;
            if (edge.port.startsWith('option-')) {
                const answer = (config.options || [])[Number(edge.port.slice(7))] || edge.label || '';
                parts.push(`${w.if} ${quote(answer)}` + (mark[edge.to] ? ` → #${mark[edge.to]}` : ''));
            } else if (edge.port === 'yes') parts.push(`${w.yes} → #${mark[edge.to]}`);
            else if (edge.port === 'no') parts.push(`${w.no} → #${mark[edge.to]}`);
            else if (edge.port === 'refused') parts.push(`${w.refused} → #${mark[edge.to]}`);
            else if (following[node.id] !== edge.to || inRace.has(node.id)) parts.push(`→ #${mark[edge.to]}`);
        });
        return `[${parts.join(' ; ')}]`;
    };
    // A phase (07/11) holds the blocks written one after the other with its name.
    let phase = '';
    const close = () => { if (phase) lines.push(']'); phase = ''; };
    written.forEach((node) => {
        const own = (node.config?.phase || '').trim();
        if (own !== phase) {
            close();
            // Its deadline and who is told (08/11).
            const rule = (process.phases || []).find((one) => one.name.trim().toLowerCase() === own.toLowerCase());
            const settings = rule?.due_days ? ` ; ${w.due} : ${w.days(rule.due_days)}` + (rule.late_who ? ` ; ${w.late} : → ${named(rule.late_who)}` : '') : '';
            if (own) lines.push(`[${w.phase} : ${own}${settings}`);
            phase = own;
        }
        const before = lines.length;
        write(node);
        if (phase) for (let index = before; index < lines.length; index += 1) lines[index] = '  ' + lines[index];
    });
    close();
    return lines.join('\n');

    function write(node) {
        if (!holds(node)) {
            lines.push(tagOf(node));
            return;
        }
        const label = {
            together: [w.waitAll, node.label].filter(Boolean).join(' ; '),
            each: `{${node.config?.list || ''}} ; ${w.eachModes[node.config?.mode] || w.eachModes.together}` + (node.config?.enough > 0 ? ` ; ${w.enough(node.config.enough)}` : ''),
        }[node.type] ?? (node.label || '');
        lines.push(`[${blockTitle(node.type)}${mark[node.id] ? ' #' + mark[node.id] : ''} : ${label}`);
        if (node.type === 'each') bodies[node.id].forEach((one) => lines.push('  ' + tagOf(one)));
        else out(node.id).forEach((edge) => { if (edge.port === 'next' && byId[edge.to]) lines.push('  ' + tagOf(byId[edge.to])); });
        // « Then » leads elsewhere than the block written next: its mark follows the tag.
        const then = out(node.id).find((edge) => edge.port === 'after');
        lines.push(then && following[node.id] !== then.to && mark[then.to] ? `] → #${mark[then.to]}` : ']');
    }
}
