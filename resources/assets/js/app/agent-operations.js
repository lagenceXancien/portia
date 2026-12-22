/**
 * Ce qu'une action fera, en clair.
 *
 * Les arguments d'un outil sont des structures : destinataires, objet, corps,
 * chemin. Les jeter en JSON demandait à la personne de lire du technique pour
 * autoriser un geste métier. On les aplatit en lignes « intitulé : valeur »,
 * en gardant le chemin quand il y en a un.
 *
 * Ce rendu vit ici parce que deux écrans montrent le même objet : le panneau
 * de la conversation et le suivi des demandes. Ils divergeaient.
 */
import { __, p__ } from '../base/translate';

// Un fichier que l'Agent produit : là où il range ses livrables, ou redirigé par le shell.
const PRODUCED_FILE = /(?:outputs\/|\/workspace\/|>\s*|save\(\s*['"])([^\s'"()]+\.[A-Za-z0-9]{2,5})\b/g;

const fileName = path => String(path || '').split(/[\\/]/).pop();

/**
 * Ce qu'un outil natif de l'Agent fait, dit en une phrase (25/09).
 *
 * Autoriser « bash » devant un bloc de Python demandait de lire du code pour
 * un geste simple. La phrase vient de l'outil et de ses arguments ; le code
 * reste lisible dans le détail. Null quand l'outil n'est pas reconnu.
 */
export function plainAction(name, args = {}) {
    const path = fileName(args.file_path || args.path);
    switch (name) {
        case 'bash': {
            const command = String(args.command || '');
            // Une lecture (cat, ls…) sans redirection n'écrit rien, même sous /workspace/ (recette 26/09).
            const reads = /^\s*(?:ls|find|cat|head|tail|wc|tree|pwd)\b/.test(command);
            if (reads && !/(?:^|[^2&])>\s*[^&\s]/.test(command)) return __('Look through its working files');
            const produced = [...command.matchAll(PRODUCED_FILE)].map(match => fileName(match[1])).at(-1);
            if (produced) return __('Create the file “:name”').replace(':name', produced);
            if (/\b(?:pip3?|npm|apt(?:-get)?|brew)\s+install\b/.test(command)) return __('Install the tools it needs');
            if (/^\s*(?:ls|find|cat|head|tail|wc|tree|pwd)\b/.test(command)) return __('Look through its working files');
            return __('Run a step in its workspace');
        }
        case 'write': return path ? __('Write the file “:name”').replace(':name', path) : __('Write a file');
        case 'edit': return path ? __('Edit the file “:name”').replace(':name', path) : __('Edit a file');
        case 'read': return path ? __('Read the file “:name”').replace(':name', path) : __('Read one of its files');
        case 'glob':
        case 'grep': return __('Search its working files');
        case 'web_fetch': {
            let host = '';
            try { host = new URL(args.url).hostname.replace(/^www\./, ''); } catch { /* adresse illisible */ }
            return host ? __('Read the page :site').replace(':site', host) : __('Read a web page');
        }
        case 'web_search': return args.query ? __('Search the web for “:query”').replace(':query', args.query) : __('Search the web');
        default: return null;
    }
}

// Les réglages d'une génération se lisent dans la langue de la personne, pas par leur clé
// (« model », « params · aspect ratio », « title », « work_folder » s'affichaient).
const KEY_LABELS = {
    model: () => __('Model'), prompt: () => __('Description'), description: () => __('Description'),
    title: () => __('Title'), document_title: () => __('Title'), doc_title: () => __('Title'),
    text: () => __('Text'), content: () => __('Content'), document_content: () => __('Content'), markdown: () => __('Content'),
    name: () => __('Name'), filename: () => __('File'), file_name: () => __('File'), file_path: () => __('File'), path: () => __('File'),
    work_folder: () => __('Folder'), work_folder_name: () => __('Folder'), folder: () => __('Folder'), folder_name: () => __('Folder'),
    project: () => __('Project'), project_name: () => __('Project'),
    url: () => __('Link'), link: () => __('Link'), href: () => __('Link'),
    query: () => __('Search'), search: () => __('Search'),
    due_date: () => __('Due date'), deadline: () => __('Due date'), due_at: () => __('Due date'),
    start_date: () => p__('label', 'Start date'), end_date: () => p__('label', 'End date'),
    assignee: () => __('Assignee'), assignee_name: () => __('Assignee'),
    priority: () => p__('label', 'Priority'), status: () => p__('label', 'Status'),
    tags: () => __('Tags'), visibility: () => __('Visibility'),
    command: () => __('Command'), note: () => p__('label', 'Note'), notes: () => p__('label', 'Note'),
    aspect_ratio: () => __('Format'), duration: () => __('Duration'), resolution: () => __('Resolution'),
    negative_prompt: () => __('To avoid'), style: () => __('Style'), preset: () => __('Preset'),
    frames: () => __('Starting images'), images: () => __('Reference images'), take_ids: () => __('Clips'),
    music_length_ms: () => __('Duration'), instrumental: () => __('Instrumental'), size: () => __('Format'),
    // Un e-mail se lit comme dans une messagerie (11/12), pas par « to recipients » ou « body ».
    to: () => p__('label', 'To'), to_email: () => p__('label', 'To'), recipient_email: () => p__('label', 'To'), to_recipients: () => p__('label', 'To'),
    cc: () => p__('label', 'Cc'), cc_emails: () => p__('label', 'Cc'), bcc: () => p__('label', 'Bcc'), bcc_emails: () => p__('label', 'Bcc'),
    subject: () => p__('label', 'Subject'), body: () => p__('label', 'Message'), message: () => p__('label', 'Message'),
    attachment: () => p__('label', 'Attachments'), attachments: () => p__('label', 'Attachments'),
};
// Ce qu'on lit d'abord, dans l'ordre d'une messagerie.
const FIRST_KEYS = ['to', 'cc', 'bcc', 'subject', 'body'];
const looksLikeMarkdown = (text) => {
    const value = String(text || '');
    return /(^|\n)\s{0,3}#{1,6}\s+\S/.test(value)
        || /\*\*[^*\n]+\*\*/.test(value)
        || /(^|\n)\s{0,3}(?:[-*+]\s+\S|\d+\.\s+\S)/.test(value)
        || /(^|\n)\|.+\|/.test(value);
};
// Une valeur se lit comme on la dit : 30 s plutôt que 30000 ms, oui plutôt que true.
const STATUSES = { todo: () => __('To do'), in_progress: () => __('In progress'), done: () => __('Done') };
const ID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const readableValue = (key, value) => {
    if (key === 'status' && STATUSES[value]) return STATUSES[value]();
    // A day as the person writes it (essai 17/12: « 2027-01-29 »).
    const day = String(value).match(/^(\d{4})-(\d{2})-(\d{2})$/);
    if (day) return new Date(+day[1], day[2] - 1, +day[3]).toLocaleDateString(document.documentElement.lang || undefined);
    if (typeof value === 'boolean') return value ? __('Yes') : __('No');
    if (String(key).endsWith('_ms') && Number.isFinite(Number(value))) return __(':count s').replace(':count', Math.round(Number(value) / 1000));
    if (key === 'duration' && /^\d+(\.\d+)?$/.test(String(value))) return __(':count s').replace(':count', value);
    // « portrait_16_9 » se dit 9:16 ; « square_hd », 1:1.
    const shape = String(value).match(/^(portrait|landscape)_(\d+)_(\d+)$/);
    if (shape) return shape[1] === 'portrait' ? `${shape[3]}:${shape[2]}` : `${shape[2]}:${shape[3]}`;
    if (/^square(_hd)?$/.test(String(value))) return '1:1';
    return String(value);
};
// Des identifiants de prises : leur nombre dit ce qu'il faut, pas leurs numéros.
const COUNTED_KEYS = new Set(['frames', 'images', 'take_ids', 'start_image_id']);

// « deleteFile », « delete-file » and « DELETE_FILE » name the same action.
const wordsOf = name => String(name || '').replace(/([a-z])([A-Z])/g, '$1 $2').toLowerCase().split(/[^a-z]+/);

const VERBS = { GET: 'read', POST: 'create', PUT: 'update', PATCH: 'update', DELETE: 'delete' };
/**
 * A call handed over as « method, path, body » by a generic tool, in what it means: what it does, on what, with
 * which fields. Null for any other call.
 */
export function webCall(args) {
    const entries = Object.entries(args || {});
    const method = entries.find(([, value]) => typeof value === 'string' && VERBS[value.trim().toUpperCase()]);
    const path = entries.find(([key, value]) => typeof value === 'string' && /^(path|chemin|url|endpoint|route)$/i.test(key));
    if (!method || !path) return null;
    const body = entries.find(([key]) => /^(body|corps|data|json|payload)$/i.test(key));
    let fields = body?.[1] ?? {};
    if (typeof fields === 'string') { try { fields = JSON.parse(fields); } catch { fields = { content: fields }; } }
    if (typeof fields !== 'object' || fields === null) fields = { content: fields };
    const rest = entries.filter(entry => ![method, path, body].includes(entry));
    // « /api/projects/019f… » bears on « projects ».
    const target = path[1].replace(/^https?:\/\/[^/]+/, '').split('?')[0].split('/')
        .filter(part => part && !/^(api|v\d+)$/i.test(part) && !/\d/.test(part)).join(' ').replace(/[_-]+/g, ' ');
    return { verb: VERBS[method[1].trim().toUpperCase()], target, fields: { ...Object.fromEntries(rest), ...fields } };
}

// Kept in step with LastingApproval.php, which refuses « always » for these whatever the page sends.
const IRREVERSIBLE = ['delete', 'trash', 'remove', 'destroy', 'purge', 'send', 'forward', 'reply', 'publish', 'pay'];
export function lastingAllowed(name, args = null) {
    return !wordsOf(name).some(word => IRREVERSIBLE.includes(word))
        && !Object.values(args || {}).some(value => typeof value === 'string' && VERBS[value.trim().toUpperCase()]);
}

/**
 * What a connected app's action does, from its name, when only that tells (essai 17/12: a draft asked for approval
 * under « What it will send »). Null when the name does not say.
 */
export function appActionSentence(name, args = null) {
    const call = webCall(args);
    if (call?.verb === 'read') return __('Allow reading this?');
    // A generic tool says nothing by its name: the call does.
    const words = call ? [call.verb, ...wordsOf(call.target)] : wordsOf(name);
    const has = (...any) => any.some(word => words.includes(word));
    if (has('delete', 'trash', 'remove')) return __('Allow a deletion?');
    if (has('send', 'forward') || (has('reply') && !has('draft'))) return __('Allow sending this message?');
    if (has('draft')) return has('create', 'add') ? __('Allow creating this draft? Nothing is sent.') : __('Allow changing this draft?');
    if (has('update', 'edit', 'patch', 'modify', 'move')) return __('Allow this change?');
    if (has('create', 'add', 'insert', 'append', 'upload')) return __('Allow creating this?');
    return null;
}

// The words other software builds its field names from; the ones above already have theirs.
const WORD_LABELS = {
    client: () => __('Client'), customer: () => __('Client'), contact: () => __('Contact'), referent: () => p__('label', 'Referent'),
    profile: () => p__('heading', 'Profile'), company: () => __('Company'), user: () => __('User'), member: () => __('Member'),
    owner: () => __('Owner'), team: () => __('Team'), workspace: () => __('Workspace'), agent: () => __('Agent'),
    email: () => p__('label', 'Email'), mail: () => p__('label', 'Email'), phone: () => p__('label', 'Phone'), address: () => __('Address'),
    country: () => p__('label', 'Country'), city: () => p__('label', 'City'), language: () => p__('label', 'Language'),
    website: () => p__('label', 'Website'), date: () => __('Date'), end: () => __('End'), task: () => __('Task'),
    document: () => __('Document'), file: () => __('File'), image: () => __('Image'), meeting: () => __('Meeting'),
    event: () => p__('label', 'Event'), comment: () => __('Comment'), step: () => __('Step'), template: () => p__('label', 'Template'),
    type: () => __('Type'), category: () => __('Category'), color: () => __('Color'), reference: () => __('Reference'),
    summary: () => __('Summary'), amount: () => p__('label', 'Amount'), price: () => p__('label', 'Price'), currency: () => p__('label', 'Currency'),
};
const wordLabel = word => [word, word.replace(/s$/, '')].map(w => KEY_LABELS[w]?.() || WORD_LABELS[w]?.()).find(Boolean);

/**
 * A field in words, however the other software spells it: « clientReferentEmail » reads « Email (client, referent) »,
 * the thing first, so that it holds in any language.
 */
export function readableKey(key) {
    const words = String(key).replace(/([a-z\d])([A-Z])/g, '$1_$2').split(/[_\s-]+/).filter(Boolean).map(word => word.toLowerCase());
    const known = KEY_LABELS[key]?.() || KEY_LABELS[words.join('_')]?.();
    if (known) return known;
    const labels = words.map(wordLabel);
    if (!labels.length || labels.includes(undefined)) return words.join(' ');
    const thing = labels.pop();
    return labels.length ? `${thing} (${labels.map(label => label.toLowerCase()).join(', ')})` : thing;
}

// Ce qui sert à la machine et ne dit rien à la personne qui autorise.
const TECHNICAL_KEYS = new Set(['key', 'parent_key', 'voice_id', 'brief_override', 'media', 'output_format', 'rendering_speed', 'enable_safety_checker', 'sync_mode', 'num_images', 'seed', 'app', 'action', 'what', 'is_html', 'user_id']);
// Un conteneur dont le nom n'apporte rien : ses champs se lisent directement.
const TRANSPARENT_KEYS = new Set(['blueprint', 'params', 'cinema', 'arguments']);
const SOURCE_KEYS = { source_index: 'target', file_source_index: 'file' };

/**
 * Ce que la personne peut changer avant d'autoriser (27/09) : les textes, nombres et oui/non
 * de la demande, pas le modèle, les images ni les prises (listes et identifiants). Une durée
 * en millisecondes se modifie en secondes.
 */
const NOT_EDITABLE = new Set(['model', 'style', 'preset', 'cinema', 'size', 'output_format', 'rendering_speed']);
export function editableFields(args = {}) {
    const rows = [];
    const walk = (value, path) => {
        for (const [key, entry] of Object.entries(value || {})) {
            if (TECHNICAL_KEYS.has(key) || COUNTED_KEYS.has(key) || NOT_EDITABLE.has(key) || entry === null || Array.isArray(entry)) continue;
            if (typeof entry === 'object') { walk(entry, [...path, key]); continue; }
            const scale = key.endsWith('_ms') && typeof entry === 'number' ? 1000 : 1;
            rows.push({
                id: [...path, key].join('.'), path: [...path, key], label: readableKey(key), scale,
                type: typeof entry === 'boolean' ? 'boolean' : typeof entry === 'number' ? 'number' : String(entry).length > 60 ? 'long' : 'text',
                value: typeof entry === 'number' ? entry / scale : entry,
            });
        }
    };
    walk(args, []);
    return rows;
}

/** Les champs modifiés, remis dans la forme de la demande (le serveur ne garde que les champs existants). */
export function editsFrom(fields = []) {
    const edits = {};
    for (const field of fields) {
        let node = edits;
        field.path.slice(0, -1).forEach(key => { node = (node[key] ||= {}); });
        node[field.path.at(-1)] = field.type === 'number' ? Number(field.value) * field.scale : field.value;
    }
    return edits;
}

export function operationFields(operation) {
    const rows = [];
    const context = operation.context || {};
    // What the action bears on, first (essai 17/12: a move said where to, not what).
    if (context.subject) rows.push({ key: __('Document'), value: String(context.subject) });

    const walk = (value, path, key = null) => {
        if (key !== null && TECHNICAL_KEYS.has(key)) {
            return;
        }

        // « source index 0 » devient le nom de ce qui sera modifié, quand le
        // serveur l'a joint au contexte de l'accord.
        if (path === readableKey(key ?? '') && key in SOURCE_KEYS) {
            const label = context[`${key}_label`];
            if (label) {
                rows.push({ key: __(SOURCE_KEYS[key]), value: String(label) });
                return;
            }
        }

        // An internal number names nobody (essai 17/12: « assignee ids 019f50c7… »).
        if (value === null || value === undefined || value === '' || ID.test(String(value))
            || (Array.isArray(value) && value.length && value.every(entry => ID.test(String(entry))))) {
            return;
        }

        if (key !== null && COUNTED_KEYS.has(key)) {
            const count = Array.isArray(value) ? value.length : 1;
            if (count) rows.push({ key: path, value: String(count) });
            return;
        }

        if (Array.isArray(value)) {
            if (value.every(entry => entry === null || typeof entry !== 'object')) {
                rows.push({ key: path, value: value.filter(entry => entry !== null).join(', ') });
                return;
            }

            value.forEach((entry, index) => walk(entry, `${path} ${index + 1}`));
            return;
        }

        if (typeof value === 'object') {
            Object.entries(value).forEach(([key, entry]) => {
                if (!path && TRANSPARENT_KEYS.has(key)) {
                    walk(entry, '', key);
                    return;
                }
                walk(entry, path ? `${path} · ${readableKey(key)}` : readableKey(key), key);
            });
            return;
        }

        rows.push({ key: path, value: readableValue(key, value) });
    };

    const call = webCall(operation.arguments);
    if (call?.target) rows.push({ key: __('Item'), value: readableKey(call.target) });
    walk(call ? call.fields : operation.arguments || {}, '');

    const isLong = (value) => value.length > 120 || value.includes('\n');
    const first = FIRST_KEYS.map(readableKey);
    const rank = row => {
        const long = isLong(row.value);
        const idx = first.indexOf(row.key);
        if (idx !== -1 && !long) return idx;
        if (!long) return first.length;
        if (idx !== -1) return first.length + 1 + idx;
        return first.length + 1 + first.length;
    };

    // Short metadata rows (Title, Folder, To, Subject) always come before long document/message bodies,
    // and long Markdown/multi-paragraph content renders in a compact collapsible preview.
    return rows.sort((a, b) => rank(a) - rank(b))
        .map((row, index) => {
            const long = isLong(row.value);
            const lines = row.value.split('\n').length;
            return {
                ...row,
                id: `${row.key}-${index}`,
                long,
                markdown: long && looksLikeMarkdown(row.value),
                collapsible: long && (row.value.length > 260 || lines > 6),
            };
        });
}
