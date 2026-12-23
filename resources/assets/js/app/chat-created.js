'use strict';

import { __ } from '../base/translate';

const MEDIA = { generate_image: 'image', generate_video: 'video', generate_speech: 'speech', generate_music: 'music' };

const parsed = (value) => {
    if (typeof value !== 'string') return value || null;
    try { return JSON.parse(value); } catch { return null; }
};

/**
 * Everything a conversation has created, in the thread's order: Canvas documents, reports handed over, Agents' files,
 * and the images, videos and sounds Portia generated. Read by « Created here » (Details) and « Deliverables » (Tasks),
 * so that both say the same (audit 22/12: one listed what the other said was missing).
 */
export function createdIn(messages) {
    const rows = new Map();
    const add = (row) => { if (!rows.has(row.key)) rows.set(row.key, row); };

    for (const message of (messages || [])) {
        const items = new Map((message.items || []).map((item) => [item.id, item]));
        for (const part of (message.parts || [])) {
            if (part.type !== 'tool' && part.type !== 'tool_call') continue;
            if (['canvas_create', 'canvas_update'].includes(part.name)) {
                const data = parsed(part.result);
                const id = data?.id || part.params?.id;
                if (id) {
                    add({
                        key: `art:${id}`, kind: 'canvas', id, title: data?.title || part.params?.title || __('Untitled document'),
                        format: data?.format || part.params?.format || 'markdown', raw: { ...data, id },
                    });
                }
            } else if (MEDIA[part.name]) {
                const data = parsed(part.result);
                const url = data?.id && (items.get(data.id)?.output_file?.url || data.url);
                if (url) {
                    const kind = data.kind || MEDIA[part.name];
                    const title = items.get(data.id)?.title || data.title || { image: __('Image'), video: __('Video') }[kind] || __('File');
                    add({ key: `media:${data.id}`, kind: 'media', id: data.id, title, format: kind === 'image' ? 'svg' : kind, media: kind, href: url });
                }
            }
        }
        for (const doc of (message.deliverables || [])) {
            if (doc?.id) {
                add({
                    key: `doc:${doc.id}`, kind: 'document', id: doc.id, title: doc.title || __('Report'),
                    subtitle: doc.subtitle || __('Report'), href: doc.href || `/app/editor/${doc.id}`,
                });
            }
        }
        for (const file of (message.files || []).filter((one) => one?.agent && (one.name || one.url))) {
            const id = file.canvasArtifactId || file.documentId || file.id;
            add({
                key: file.documentId ? `doc:${file.documentId}` : `file:${id || file.url}`,
                kind: file.canvasArtifactId ? 'canvas' : (file.documentId ? 'document' : 'file'),
                id, artifact: file.id, title: file.name || __('File'),
                format: file.object === 'image_file' ? 'svg' : 'markdown',
                subtitle: [(file.extension || file.name?.split('.').pop() || '').toUpperCase(), file.version ? `v${file.version}` : null].filter(Boolean).join(' · '),
                href: file.documentId ? `/app/editor/${file.documentId}` : file.url,
                raw: file.canvasArtifactId ? { id: file.canvasArtifactId, title: file.name } : null,
            });
        }
    }

    return [...rows.values()];
}

/** What « Deliverables » adds to the Agents' files it already lists (`listed`: artifacts of the conversation's work). */
export function createdBeside(messages, listed) {
    const known = new Set((listed || []).flatMap((one) => [one.id, one.document_id, one.canvas_artifact_id, one.library_item_id]).filter(Boolean));
    return createdIn(messages).filter((row) => !known.has(row.id) && !known.has(row.artifact));
}
