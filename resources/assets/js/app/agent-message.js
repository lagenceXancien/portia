import { __ } from '../base/translate';
import { plainAction } from './agent-operations.js';

/** Translate durable agent output into the ordinary chat message contract. */
export function agentArtifactLinks(text, artifacts = []) {
    const paths = new Map(artifacts.filter(a => !a.review_required && a.url && a.path).map(a => [a.path, a.url]));
    return text.replace(/\]\((?:file:\/\/|sandbox:)?(\/workspace\/[^)]+)\)/g, (match, path) => {
        const url = paths.get(path);
        return url ? `](${url})` : match;
    });
}

/** Une commande telle qu'on la lit : sans l'enveloppe du shell qui la lance. */
export function readableCommand(text = '') {
    const inner = String(text).trim().replace(/^\/(?:usr\/)?bin\/(?:ba|z)?sh\s+-l?c\s+/, '');
    return /^(["']).*\1$/s.test(inner) ? inner.slice(1, -1) : inner;
}

/** Who let an action happen, or refused it: a trace beside its step, once its card is gone (essai 24/12). */
const decisionNote = decision => {
    if (!decision) return '';
    if (!decision.by) return decision.allowed ? __('allowed by you') : __('declined by you');
    return (decision.allowed ? __('allowed by :name') : __('declined by :name')).replace(':name', decision.by);
};

export function agentMessageParts(history, liveText = '', liveDetail = '', subagents = []) {
    const parts = [];
    const unread = [];
    const delegates = new Map();
    for (const entry of history) {
        // L'heure de chaque morceau du fil : les créations s'y placent à leur moment réel (27/09).
        const at = Number(entry.created_at) || null;
        if (entry.subagent_id) {
            const agent = subagents.find(row => row.id === entry.subagent_id);
            let part = delegates.get(entry.subagent_id);
            if (!part) {
                part = { id: 'delegate-' + entry.subagent_id, type: 'tool', name: 'delegate', label: agent?.name || __('Delegated assistant'), params: {}, detail: '', step: true, result: ['queued', 'running', 'in_progress'].includes(agent?.status) ? null : true };
                delegates.set(entry.subagent_id, part);
                parts.push(part);
            }
            part.detail = part.output = [part.detail, entry.text, entry.detail].filter(Boolean).join('\n\n');
            continue;
        }
        if (entry.role === 'instruction' && entry.from_person && entry.text) {
            // Ce que la personne a précisé pendant le travail, là où l'Agent l'a lu ; en dernier tant qu'il ne l'a pas lu.
            (entry.unread ? unread : parts).push({
                id: entry.id, type: 'instruction', text: entry.text, step: true, at: entry.unread ? null : at,
                documents: entry.documents || [], via_chat: entry.via_chat === true, author: entry.author || null,
            });
        } else if (entry.role === 'commentary' && entry.text) {
            // Une étape (« je vais d'abord lire… ») se lit comme une étape, pas
            // comme la réponse : le fil la montre en petit, comme Claude Code.
            parts.push({ id: entry.id, type: 'text', text: entry.text, step: true, at });
        } else if (entry.role === 'assistant' && entry.text) {
            parts.push({ id: entry.id, type: 'text', text: entry.text, at });
        } else if (entry.role === 'reasoning' && entry.text) {
            parts.push({ id: entry.id, type: 'thinking', text: entry.text, step: true, at });
        } else if (entry.role === 'action' && (entry.text || entry.detail)) {
            // Un outil natif se dit en une phrase (« Créer le fichier test.docx ») ; son code reste dans le détail (25/09).
            // Une action d'Avatawork ou d'une connexion se dit par son libellé (« Déposer un livrable »),
            // pas « Utilisation d'un outil » au-dessus du libellé (recette 27/09).
            const plain = (entry.tool ? (plainAction(entry.tool.name, entry.tool.arguments || {}) || entry.tool.label || null) : null)
                || (entry.type === 'mcp_call' && entry.text ? entry.text : null);
            const label = plain || ({ command_execution: __('Running a command'), shell_call: __('Running a command'), web_search_call: __('Searching the web'), file_search_call: __('Searching documents'), mcp_call: __('Using a tool') })[entry.type] || __('Using a tool');
            parts.push({
                id: entry.id, type: 'tool', name: entry.type || 'agent_tool', at,
                label: [label, decisionNote(entry.decision)].filter(Boolean).join(' · '), plain: Boolean(plain), params: {}, detail: [entry.text, entry.detail].filter(Boolean).join('\n\n'),
                command: readableCommand(entry.tool?.arguments?.command || entry.text || ''), output: entry.detail || '', agentOutput: true, step: true,
                result: ['running', 'in_progress', 'queued'].includes(entry.status) ? null : (entry.detail || true),
            });
        }
        if (entry.asked?.length) {
            // Its question, once answered: with the choice made on its card, or as its own words when the person
            // answered by writing, which the thread shows next.
            const id = 'asked-' + entry.id;
            parts.push(entry.asked.some(row => row.answer)
                ? { id, type: 'asked', rows: entry.asked, at }
                : { id, type: 'text', text: entry.asked.map(row => row.question).join('\n\n'), at });
        }
    }
    if (liveDetail) parts.push({ id: 'agent-live-activity', type: 'thinking', text: liveDetail, step: true });
    if (liveText) parts.push({ id: 'agent-live-text', type: 'text', text: liveText });
    return [...parts, ...unread];
}

/** A thread in the order it happened: a message of the person comes right after the line its Agent read it after. */
export function inReadingOrder(entries) {
    const lines = entries.filter(entry => entry.follows == null);
    for (const entry of entries.filter(entry => entry.follows != null).reverse()) {
        // Read after a line of an older page, not loaded: it opens this one.
        lines.splice(lines.findIndex(line => line.id === entry.follows) + 1, 0, entry);
    }
    return lines;
}

/**
 * Le déroulé d'un Agent à la manière d'Atoms (25/09) : chaque phrase d'étape,
 * puis les outils qu'elle a lancés dans un même encadré, où les outils
 * consécutifs de même nature se replient en une ligne « N de plus ».
 */
export function agentStepSegments(steps = [], creations = []) {
    const segments = [];
    // Ses créations prennent leur place réelle dans le fil, juste après l'étape qui les a lancées,
    // au lieu d'un bloc à part en bas du message (recette 27/09). Celles qui se suivent forment une galerie.
    const queue = [...creations].sort((a, b) => (Number(a.created_at) || 0) - (Number(b.created_at) || 0));
    const place = (until) => {
        while (queue.length && (until === null || (Number(queue[0].created_at) || 0) < until)) {
            const creation = queue.shift();
            const last = segments.at(-1);
            if (last?.type === 'creations') last.items.push(creation);
            else segments.push({ id: 'creations-' + creation.id, type: 'creations', items: [creation] });
        }
    };
    for (const step of steps) {
        // Un morceau sans heure est le direct, toujours en dernier : les créations passent avant.
        place(step.at ? step.at : null);
        if (step.type === 'instruction') {
            segments.push({ id: step.id, type: 'you', text: String(step.text || '') });
            continue;
        }
        if (step.type !== 'tool') {
            segments.push({ id: step.id, type: 'step', text: String(step.text || '').replace(/\*\*|`/g, '') });
            continue;
        }
        let box = segments.at(-1);
        if (box?.type !== 'tools') {
            box = { id: 'tools-' + step.id, type: 'tools', rows: [] };
            segments.push(box);
        }
        const row = box.rows.at(-1);
        if (row?.name === step.name) row.tools.push(step);
        else box.rows.push({ id: step.id, name: step.name, tools: [step] });
    }
    place(null);
    return segments;
}

/** A message as it reads, for « Replying to: »: its words on one line, without the Markdown signs. */
export function quoteText(markdown) {
    return String(markdown || '')
        .replace(/^\s*```.*$/gm, '')
        .replace(/^\s*\|?[\s:|-]*-{3,}[\s:|-]*$/gm, '')
        .replace(/^\s{0,3}(?:#{1,6}\s+|>\s?|[-*+]\s+(?:\[[ xX]\]\s+)?)/gm, '')
        .replace(/!?\[([^\]]*)\]\([^)]*\)/g, '$1')
        .replace(/(\*\*|__|~~|`)(.*?)\1/g, '$2')
        .replace(/(?<![\w*])\*(\S(?:.*?\S)?)\*(?![\w*])/g, '$1')
        .replace(/\s*\|\s*/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();
}

/**
 * Merge consecutive activity groups (e.g. two reasoning blocks that became adjacent once
 * call_agent moved after the Chat's intro text) and drop empty finished reasoning rows.
 */
export function normalizeMessageGroups(groups = [], isProcessing = false) {
    const hasVisiblePart = (part) => {
        if (!part) return false;
        if (part.type !== 'reasoning') return true;
        if (Array.isArray(part.sections) && part.sections.length > 0) {
            return part.sections.some(section => (section?.text || '').trim().length > 0 || Boolean(section?.title));
        }
        return (part.text || '').trim().length > 0;
    };

    const normalized = [];
    for (const group of groups) {
        if (!group) continue;
        if (group.type === 'activity') {
            const parts = group.parts || [];
            const visible = isProcessing ? parts : parts.filter(hasVisiblePart);
            if (!visible.length) continue;
            const prev = normalized.at(-1);
            if (prev?.type === 'activity') {
                prev.parts = [...prev.parts, ...visible];
                continue;
            }
            normalized.push({ ...group, parts: visible });
            continue;
        }
        normalized.push(group);
    }
    return normalized;
}

/** Turn the called Agent's name in the Chat's prose into a clickable @mention. */
export function linkAgentMentions(text, message) {
    const raw = String(text || '');
    if (!raw) return raw;
    const call = (message?.parts || []).find(part => part?.name === 'call_agent' && part?.result);
    if (!call) return raw;
    let agentName = '';
    try { agentName = String(JSON.parse(call.result)?.agent || '').trim(); } catch { agentName = ''; }
    if (!agentName) return raw;
    const escaped = agentName.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/['’]/g, "['’]");
    const pattern = new RegExp(`(\\[[^\\]]*\\]\\([^)]*\\))|(?<![\\p{L}\\p{N}_])(\\*\\*|\`)?@?(${escaped})\\2(?![\\p{L}\\p{N}_])`, 'gu');
    return raw.replace(pattern, (_match, existingLink, _wrap, name) => existingLink || `[@${name}](#open:agent)`);
}

/** Find the launched workflow run payload inside a message (skipping earlier list/status workflow tool calls). */
export function launchedWorkflowRun(message) {
    for (const part of (message?.parts || [])) {
        if (part?.name !== 'workflow' || !part?.result) continue;
        try {
            const parsed = JSON.parse(part.result);
            if (parsed?.status === 'launched' && parsed?.run?.id) return parsed.run;
        } catch {
            // Ignore malformed tool payload.
        }
    }
    return null;
}

/** Turn a launched process's name in the Chat's prose into a clickable @mention opening the right pane. */
export function linkProcessMentions(text, message) {
    const raw = String(text || '');
    if (!raw) return raw;
    const run = launchedWorkflowRun(message);
    const processName = String(run?.name || '').trim();
    if (!processName) return raw;
    const escaped = processName.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/['’]/g, "['’]");
    const pattern = new RegExp(`(\\[[^\\]]*\\]\\([^)]*\\))|(?<![\\p{L}\\p{N}_])(\\*\\*|\`)?@?(${escaped})\\2(?![\\p{L}\\p{N}_])`, 'gu');
    return raw.replace(pattern, (_match, existingLink, _wrap, name) => existingLink || `[@${name}](#open:process)`);
}

/** A text goes by its title (« Proposition de prix Marc »), any other file by its name (25/12). */
export const deliverableTitle = path => String(path || '').split('/').pop().replace(/\.(?:md|txt)$/i, '');

/** The icon and plain name of a deliverable's type, shared by every card that shows one. */
export function deliverableType(file) {
    const extension = String(file?.extension || file?.format || file?.name?.split('.').pop() || '').toLowerCase();
    if (file?.kind === 'image' || file?.object === 'image_file') return { icon: 'ti-photo', label: __('Image') };
    if (file?.media === 'video' || file?.kind === 'video') return { icon: 'ti-movie', label: __('Video') };
    if (file?.media === 'audio' || file?.kind === 'audio') return { icon: 'ti-music', label: __('Audio') };
    const [icon, label] = {
        md: ['ti-file-text', __('Text')], txt: ['ti-file-text', __('Text')], pdf: ['ti-file-type-pdf', 'PDF'],
        doc: ['ti-file-type-doc', 'Word'], docx: ['ti-file-type-doc', 'Word'],
        xls: ['ti-file-spreadsheet', 'Excel'], xlsx: ['ti-file-spreadsheet', 'Excel'], csv: ['ti-file-spreadsheet', 'CSV'],
        ppt: ['ti-presentation', 'PowerPoint'], pptx: ['ti-presentation', 'PowerPoint'],
        html: ['ti-file-code', 'HTML'], json: ['ti-braces', 'JSON'], zip: ['ti-file-zip', 'ZIP'],
    }[extension] || ['ti-file', extension.toUpperCase() || __('File')];
    return { icon, label };
}

export function agentMessageFiles(artifacts = []) {
    const mapped = artifacts.filter(artifact => !artifact.review_required && artifact.url).map(artifact => ({
        // Une image remise par l'Agent (un storyboard) s'affiche en vignette, comme dans le chat.
        id: artifact.id, object: artifact.kind === 'image' ? 'image_file' : 'file', url: artifact.url,
        missionId: artifact.origin?.id || null,
        name: deliverableTitle(artifact.path), fileName: artifact.path?.split('/').pop() || '',
        extension: artifact.path?.split('.').pop() || '',
        documentId: artifact.document_id || null,
        ...(artifact.excerpt ? { excerpt: artifact.excerpt } : {}),
        canvasArtifactId: artifact.canvas_artifact_id || null,
        canvasVersion: artifact.canvas_version || null,
        libraryItemId: artifact.library_item_id || null,
        kind: artifact.kind || null,
        editable: artifact.editable === true,
        operations: artifact.operations || (artifact.kind === 'image' ? ['download', 'chat_canvas', 'image_studio']
            : artifact.kind === 'video' ? ['download', 'chat_canvas', 'video_studio']
                : artifact.editable ? ['download', 'edit'] : ['download']),
        format: artifact.format || artifact.path?.split('.').pop()?.toLowerCase() || null,
        version: Number(artifact.version) || null,
        lineageId: artifact.lineage_id || null,
        previousArtifactId: artifact.previous_artifact_id || null,
        size: artifact.size_bytes ?? artifact.size ?? null, generated: true,
        // Rendu dans le bloc de travail de l'Agent, pas en tête du message.
        agent: true,
        ...(artifact.width ? { width: artifact.width, height: artifact.height } : {}),
        // Un plan ou un son livré se lit dans le message (cards/message.twig).
        ...(['video', 'audio'].includes(artifact.kind) ? { media: artifact.kind } : {}),
        // A rendered film plays from its light copy (t24); url stays the original, for download.
        ...(artifact.preview_url ? { previewUrl: artifact.preview_url } : {}),
        // An image or a video of the Library downloads through its route, which names it (#718).
        ...(artifact.download_url ? { downloadUrl: artifact.download_url } : {}),
    }));

    // Deduplicate deliverables representing the same file & version (e.g. a file both deposited
    // via a tool call and captured from the sandbox output directory), preferring Canvas-ready cards.
    const unique = [];
    const seen = new Map();
    // One card per deliverable: a version the Agent corrected in the same answer gives way to the next.
    const corrected = new Set(mapped.map(file => file.previousArtifactId));
    for (const file of mapped.filter(({ id }) => !corrected.has(id))) {
        const key = file.name
            ? `${file.name.toLowerCase()}::v${file.version || 1}`
            : `url:${file.url}`;
        const existingIndex = seen.get(key);
        if (existingIndex === undefined) {
            seen.set(key, unique.length);
            unique.push(file);
            continue;
        }
        const existing = unique[existingIndex];
        const preferIncoming = Boolean(file.canvasArtifactId) && !existing.canvasArtifactId
            || (Boolean(file.canvasArtifactId) === Boolean(existing.canvasArtifactId) && Boolean(file.documentId) && !existing.documentId);
        if (preferIncoming) {
            unique[existingIndex] = file;
        }
    }
    return unique;
}
