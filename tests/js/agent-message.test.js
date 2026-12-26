import { describe, it, expect } from 'vitest';
import { agentMessageParts, inReadingOrder, agentMessageFiles, agentArtifactLinks, readableCommand, agentStepSegments } from '../../resources/assets/js/app/agent-message.js';

describe('agent output uses the native chat contract', () => {
    it('resolves container links only to accessible artifacts with an exact path', () => {
        const artifacts = [{ path: '/workspace/outputs/result.md', url: '/api/files/1' },
            { path: '/workspace/outputs/private.md', url: '/api/files/2', review_required: true }];
        expect(agentArtifactLinks('[Fichier](file:///workspace/outputs/result.md)', artifacts)).toBe('[Fichier](/api/files/1)');
        expect(agentArtifactLinks('[Fichier](sandbox:/workspace/outputs/result.md)', artifacts)).toBe('[Fichier](/api/files/1)');
        const hidden = '[Fichier](file:///workspace/outputs/private.md)';
        expect(agentArtifactLinks(hidden, artifacts)).toBe(hidden);
    });
    it('shows delegated work as a native tool detail, never as the main answer', () => {
        const parts = agentMessageParts([
            { id: '1', role: 'assistant', text: 'Résultat délégué', subagent_id: 'sub-1' },
            { id: '2', role: 'action', text: 'Vérification', subagent_id: 'sub-1' },
            { id: '3', role: 'assistant', text: 'Réponse principale' },
        ], '', '', [{ id: 'sub-1', name: 'Relecteur', status: 'running' }]);
        expect(parts).toHaveLength(2);
        expect(parts[0]).toMatchObject({ type: 'tool', label: 'Relecteur', detail: 'Résultat délégué\n\nVérification', result: null });
        expect(parts[1]).toMatchObject({ type: 'text', text: 'Réponse principale' });
    });

    it('preserves commentary, tools, reasoning and answer order for the shared renderer', () => {
        const parts = agentMessageParts([
            { id: '1', role: 'commentary', text: 'Je prépare le PDF.' },
            { id: '2', role: 'action', type: 'command_execution', text: 'Créer le PDF', detail: 'PDF créé', status: 'completed' },
            { id: '3', role: 'reasoning', text: 'Vérification du résultat.' },
            { id: '4', role: 'assistant', text: 'Voici **votre PDF**.' },
            { id: '5', role: 'instruction', text: 'Texte utilisateur' },
        ], 'Suite en direct');
        expect(parts.map(part => part.type)).toEqual(['text', 'tool', 'thinking', 'text', 'text']);
        expect(parts[1]).toMatchObject({ label: 'Running a command', result: 'PDF créé', detail: 'Créer le PDF\n\nPDF créé' });
        expect(parts[3].text).toBe('Voici **votre PDF**.');
        expect(parts[4].text).toBe('Suite en direct');
    });

    it('tells the work as sentences, each followed by one box of its tools, same tools folded together', () => {
        const segments = agentStepSegments([
            { id: 's1', type: 'text', text: 'Je lis le `README`.' },
            { id: 't1', type: 'tool', name: 'read' },
            { id: 's2', type: 'text', text: 'Je génère les images.' },
            { id: 't2', type: 'tool', name: 'image' },
            { id: 't3', type: 'tool', name: 'image' },
            { id: 't4', type: 'tool', name: 'command' },
        ]);
        expect(segments.map(s => s.type === 'step' ? s.text : s.rows.map(r => r.name + ':' + r.tools.length).join(',')))
            .toEqual(['Je lis le README.', 'read:1', 'Je génère les images.', 'image:2,command:1']);
    });

    it('lets the person edit texts, numbers and seconds of a request, never the model or the takes', async () => {
        const { editableFields, editsFrom } = await import('../../resources/assets/js/app/agent-operations.js');
        const fields = editableFields({ model: 'fal-ai/x', prompt: 'Un livreur', images: ['a'], params: { music_length_ms: 30000, instrumental: true, output_format: 'mp3' } });
        expect(fields.map(f => [f.id, f.type, f.value])).toEqual([['prompt', 'text', 'Un livreur'], ['params.music_length_ms', 'number', 30], ['params.instrumental', 'boolean', true]]);
        fields[1].value = '20';
        expect(editsFrom(fields)).toEqual({ prompt: 'Un livreur', params: { music_length_ms: 20000, instrumental: true } });
    });

    it('places each creation right after the step that launched it, in one chronological thread', () => {
        const segments = agentStepSegments([
            { id: 's1', type: 'text', text: 'Je génère les images.', at: 100 },
            { id: 't1', type: 'tool', name: 'image', at: 101 },
            { id: 's2', type: 'text', text: 'Je compose la musique.', at: 200 },
            { id: 't2', type: 'tool', name: 'music', at: 201 },
            { id: 'live', type: 'thinking', text: 'Je monte le film.' },
        ], [
            { id: 'm', created_at: 202, type: 'music' },
            { id: 'a', created_at: 102, type: 'image' },
            { id: 'b', created_at: 103, type: 'image' },
        ]);
        expect(segments.map(s => s.type === 'creations' ? s.items.map(c => c.id).join('+') : s.type === 'step' ? s.text : s.rows.map(r => r.name).join(',')))
            .toEqual(['Je génère les images.', 'image', 'a+b', 'Je compose la musique.', 'music', 'm', 'Je monte le film.']);
    });

    it('shows what the person added during the work at its place, but not the platform’s own messages', () => {
        const parts = agentMessageParts([
            { id: 'c1', role: 'commentary', text: 'Je lis.' },
            { id: 'i1', role: 'instruction', text: 'Ajoute les témoignages.', from_person: true },
            { id: 'i2', role: 'instruction', text: 'Résultat confirmé de la validation.', from_person: false },
        ]);
        expect(agentStepSegments(parts).map(s => [s.type, s.text])).toEqual([['step', 'Je lis.'], ['you', 'Ajoute les témoignages.']]);
        // The documents joined to it are named; words the chat passed on are already read in their own message.
        expect(agentMessageParts([{ id: 'i3', role: 'instruction', text: 'Voici.', from_person: true, documents: ['brief.pdf'], via_chat: true }])[0])
            .toMatchObject({ type: 'instruction', documents: ['brief.pdf'], via_chat: true });
    });

    it('puts what the person wrote where the Agent read it, and last until it has', () => {
        const said = (id, over = {}) => ({ id, role: 'instruction', text: id, from_person: true, created_at: 1, ...over });
        const line = (id, role = 'assistant') => ({ id, role, text: id, created_at: 2 });
        const thread = entries => agentMessageParts(inReadingOrder(entries), 'en direct').map(part => part.text);
        // Written while it worked on the first answer, which comes before it as soon as it is read; two at once keep their order.
        expect(thread([said('octobre', { unread: true }), line('étape', 'commentary'), line('novembre')]))
            .toEqual(['étape', 'novembre', 'en direct', 'octobre']);
        expect(thread([said('octobre', { follows: 'novembre' }), said('et l’an dernier', { follows: 'novembre' }),
            line('étape', 'commentary'), line('novembre'), line('les deux')]))
            .toEqual(['étape', 'novembre', 'octobre', 'et l’an dernier', 'les deux', 'en direct']);
        // Read before anything was said, or after a line of a page not loaded.
        expect(thread([line('novembre'), said('vite', { follows: '' }), said('merci', { follows: 'plus haut' })]).slice(0, 3))
            .toEqual(['vite', 'merci', 'novembre']);
        // Another engine, or an older work: at the time it was written.
        expect(thread([said('octobre'), line('novembre')])).toEqual(['octobre', 'novembre', 'en direct']);
    });

    it('reads a question where it was asked: with the choice made, or in its own words before the reply written to it', () => {
        const ask = (id, asked) => ({ id, role: 'action', type: 'mcp_call', text: 'Poser une question', created_at: 1, asked });
        const read = entries => agentMessageParts(inReadingOrder(entries)).filter(part => !part.step || part.type === 'instruction');
        const [chosen, answer] = read([ask('q', [{ question: 'Ton ?', answer: 'Vif' }, { question: 'Sections ?', answer: '' }]),
            { id: 'a', role: 'assistant', text: 'Prêt.', created_at: 2 }]);
        expect(chosen).toMatchObject({ type: 'asked', rows: [{ question: 'Ton ?', answer: 'Vif' }, { question: 'Sections ?', answer: '' }] });
        expect(answer.text).toBe('Prêt.');

        expect(read([ask('q', [{ question: 'Quelle remise ?', answer: '' }]),
            { id: 'm', role: 'instruction', text: 'Aucune', from_person: true, follows: 'q', created_at: 2 }]).map(part => [part.type, part.text]))
            .toEqual([['text', 'Quelle remise ?'], ['instruction', 'Aucune']]);
        // Not answered yet: its card asks it.
        expect(read([ask('q', [])])).toEqual([]);
    });

    it('only creates native downloadable files for accessible artifacts', () => {
        expect(agentMessageFiles([
            { id: 'a', url: '/files/a', path: '/workspace/outputs/rapport.pdf', size: 1030 },
            { id: 'b', url: '/files/b', path: 'restricted.pdf', review_required: true },
            { id: 'c', path: 'unavailable.pdf' },
        ])).toEqual([{ id: 'a', object: 'file', url: '/files/a', missionId: null, name: 'rapport.pdf', fileName: 'rapport.pdf', extension: 'pdf', documentId: null, canvasArtifactId: null, canvasVersion: null, libraryItemId: null, kind: null, editable: false, operations: ['download'], format: 'pdf', version: null, lineageId: null, previousArtifactId: null, size: 1030, generated: true, agent: true }]);
    });

    it('deduplicates deliverables sharing the same filename and version, preferring Canvas-ready cards while preserving distinct versions', () => {
        const files = agentMessageFiles([
            { id: 'a1', url: '/files/1', path: 'recommandation-budget-atelier-nordique.md', version: 1, document_id: 'doc-1' },
            { id: 'a2', url: '/files/2', path: '/workspace/outputs/recommandation-budget-atelier-nordique.md', version: 1, document_id: 'doc-2', canvas_artifact_id: 'canv-2' },
            { id: 'a3', url: '/files/3', path: 'recommandation-budget-atelier-nordique.md', version: 2, document_id: 'doc-3', canvas_artifact_id: 'canv-3' },
        ]);
        expect(files.map(f => [f.id, f.name, f.version, f.canvasArtifactId])).toEqual([
            ['a2', 'recommandation-budget-atelier-nordique', 1, 'canv-2'],
            ['a3', 'recommandation-budget-atelier-nordique', 2, 'canv-3'],
        ]);
    });

    it('shows one card for a deliverable corrected in the same answer: its latest version', () => {
        const files = agentMessageFiles([
            { id: 'v2', url: '/files/2', path: 'devis.docx', version: 2, document_id: 'doc-1', previous_artifact_id: 'v1' },
            { id: 'v1', url: '/files/1', path: '/mnt/session/outputs/devis.docx', version: 1, document_id: 'doc-1' },
            { id: 'n', url: '/files/3', path: 'note.md', version: 1, document_id: 'doc-2' },
        ]);
        expect(files.map(file => [file.id, file.version])).toEqual([['v2', 2], ['n', 1]]);
    });

    it('shows an image the Agent delivered as a thumbnail, and marks a video or a sound to be played', () => {
        const files = agentMessageFiles([
            { id: 'i', url: 'https://cdn/plan.png', path: 'plan-1.png', kind: 'image', size_bytes: 10 },
            { id: 'v', url: 'https://cdn/plan.mp4', path: 'plan-1.mp4', kind: 'video', size_bytes: 20 },
            { id: 'a', url: 'https://cdn/musique.mp3', path: 'musique.mp3', kind: 'audio', size_bytes: 30 },
        ]);
        expect(files.map(file => [file.object, file.extension, file.media ?? null])).toEqual([['image_file', 'png', null], ['file', 'mp4', 'video'], ['file', 'mp3', 'audio']]);
        expect(files[0].operations).toEqual(['download', 'chat_canvas', 'image_studio']);
        expect(files[1].operations).toEqual(['download', 'chat_canvas', 'video_studio']);
    });

    it('marks the Agent’s steps apart from its answer, and reads a command without its shell wrapper', () => {
        const parts = agentMessageParts([
            { id: 'c1', role: 'commentary', text: 'Je lis les notes.' },
            { id: 'a1', role: 'action', type: 'command_execution', text: '/bin/bash -c "mkdir -p /workspace/outputs && cat > a.md"', status: 'completed' },
            { id: 'f1', role: 'assistant', text: 'Voici la synthèse.' },
        ]);
        expect(parts.map(p => [p.type, !!p.step])).toEqual([['text', true], ['tool', true], ['text', false]]);
        expect(parts[1].command).toBe('mkdir -p /workspace/outputs && cat > a.md');
        expect(readableCommand('ls -la')).toBe('ls -la');
    });
});

describe('native agent tools read as one plain sentence', async () => {
    const { plainAction } = await import('../../resources/assets/js/app/agent-operations.js');
    it('names the file a command produces instead of showing the code', () => {
        const command = "pip install python-docx -q 2>/dev/null; python3 -c \"\nfrom docx import Document\ndoc = Document()\ndoc.save('/mnt/session/outputs/test.docx')\n\"";
        expect(plainAction('bash', { command })).toBe('Create the file “test.docx”');
        expect(plainAction('bash', { command: 'pip install pandas' })).toBe('Install the tools it needs');
        expect(plainAction('bash', { command: 'ls -la /workspace' })).toBe('Look through its working files');
        expect(plainAction('bash', { command: 'pandoc -t plain "/mnt/session/uploads/Facture-41bead07.docx"' })).toBe('Read one of its files');
        expect(plainAction('bash', {})).toBe('Run a step in its workspace');
        expect(plainAction('write', { file_path: '/workspace/outputs/rapport.md' })).toBe('Write the file “rapport.md”');
        expect(plainAction('web_fetch', { url: 'https://www.anthropic.com/research' })).toBe('Read the page anthropic.com');
        expect(plainAction('read', {})).toBe('Read one of its files');
        // Only what the person knows is named: what is handed over, spaces included, and what they gave it (25/12).
        const make = "python3 x.py && soffice --convert-to pdf '/mnt/session/outputs/Budget boulangerie Thiès.xlsx'";
        expect(plainAction('bash', { command: make })).toBe('Create the file “Budget boulangerie Thiès.xlsx”');
        expect(plainAction('bash', { command: "pdftoppm -png '/mnt/session/outputs/Résumé.pdf' /tmp/w" })).toBe('Check the file “Résumé.pdf”');
        expect(plainAction('bash', { command: "python3 -c \"img.save('/tmp/all.png')\"" })).toBe('Run a step in its workspace');
        expect(plainAction('write', { file_path: '/tmp/x.py' })).toBe('Prepare its work');
        expect(plainAction('read', { file_path: '/mnt/session/uploads/ventes.xlsx' })).toBe('Read the file “ventes.xlsx”');
        expect(plainAction('read', { file_path: '/tmp/b-1.png' })).toBe('Look at the result');
        expect(plainAction('gmail_send', {})).toBeNull();
        expect(plainAction('write_in_portia', { what: 'Ajouter la tâche « Local ».', path: '/api/x' })).toBe('Ajouter la tâche «\u00a0Local\u00a0»');
        expect(plainAction('write_in_portia', {})).toBeNull();
    });
    it('shows the sentence in the work timeline and keeps the command for the detail', () => {
        const [part] = agentMessageParts([{ id: '1', role: 'action', type: 'mcp_call', text: 'Claude · bash', detail: 'done', status: 'completed',
            tool: { name: 'bash', arguments: { command: "python3 -c \"doc.save('/mnt/session/outputs/test.docx')\"" } } }]);
        expect(part).toMatchObject({ label: 'Create the file “test.docx”', plain: true, output: 'done' });
        // Who let it happen, or refused it, stays beside the step (essai 24/12).
        const step = decision => agentMessageParts([{ id: 'm', role: 'action', type: 'mcp_call', text: 'Créer la tâche', decision }])[0].label;
        expect([null, { allowed: true, by: null }, { allowed: true, by: 'Awa' }, { allowed: false, by: null }].map(step))
            .toEqual(['Créer la tâche', 'Créer la tâche · allowed by you', 'Créer la tâche · allowed by Awa', 'Créer la tâche · declined by you']);
        expect(part.command).toContain('test.docx');
    });
});
