'use strict';

import React, { memo, useMemo } from 'react';
import { render } from 'react-dom';
import {
    Background,
    Controls,
    Handle,
    MarkerType,
    Position,
    ReactFlow,
} from '@xyflow/react';
import { __ } from './base/translate';

const ROLE_LABELS = {
    finalOutput: __('Output'),
    groupFrame: __('Frame'),
    imageGeneration: __('Image generation'),
    imageInput: __('Image input'),
    motionPrompt: __('Motion prompt'),
    prompt: __('Prompt'),
    referenceImage: __('Reference'),
    videoGeneration: __('Video generation'),
};

const ROLE_ICONS = {
    finalOutput: 'ti-package-export',
    groupFrame: 'ti-border-dashed',
    imageGeneration: 'ti-photo-spark',
    imageInput: 'ti-photo',
    motionPrompt: 'ti-movie',
    prompt: 'ti-message-2',
    referenceImage: 'ti-library-photo',
    videoGeneration: 'ti-video',
};

const DEFAULT_VIEWPORT = {
    x: 40,
    y: 40,
    zoom: 0.72,
};

function SharedVisualStudioViewer({ project }) {
    const flow = useMemo(() => normalizeSharedFlow(project?.flow), [project?.flow]);

    if (!flow.nodes.length) {
        return (
            <div className="avs-shared-empty">
                <div>
                    <strong>Aucun canva disponible</strong>
                    <p>Ce canva partagé ne contient aucun bloc.</p>
                </div>
            </div>
        );
    }

    return (
        <div className="avs-shared">
            <header className="avs-shared-header">
                <div className="avs-shared-title">
                    <span>Canva</span>
                    <strong>{project?.title || 'Canva partagé'}</strong>
                </div>
                <div className="avs-shared-actions">
                    <span className="avs-shared-pill">
                        <i className="ti ti-eye"></i>
                        {__('Read-only')}
                    </span>
                    <span className="avs-shared-pill">
                        <i className="ti ti-route"></i>
                        {flow.nodes.length} {__('nodes')} / {flow.edges.length} {__('links')}
                    </span>
                    <a href={getSnapshotUrl()} target="_blank" rel="noreferrer">
                        <i className="ti ti-json"></i>
                        JSON
                    </a>
                </div>
            </header>

            <div className="avs-shared-canvas">
                <ReactFlow
                    nodes={flow.nodes}
                    edges={flow.edges}
                    nodeTypes={{ sharedNode: SharedNode }}
                    defaultViewport={flow.viewport}
                    fitView
                    fitViewOptions={{ padding: 0.18, includeHiddenNodes: false }}
                    minZoom={0.2}
                    maxZoom={1.4}
                    nodesDraggable={false}
                    nodesConnectable={false}
                    elementsSelectable={false}
                    panOnScroll
                    proOptions={{ hideAttribution: true }}
                >
                    <Background color="currentColor" gap={24} size={1} />
                    <Controls showInteractive={false} />
                </ReactFlow>
            </div>
        </div>
    );
}

const SharedNode = memo(function SharedNode({ data }) {
    const role = data?.role || 'prompt';
    const label = ROLE_LABELS[role] || __('Node');
    const icon = ROLE_ICONS[role] || 'ti-circle';
    const media = getNodeMedia(data);
    const text = getNodeText(data);
    const reviewComments = normalizeReviewComments(data?.reviewComments);

    return (
        <article className="avs-shared-node" data-role={role}>
            <Handle type="target" position={Position.Left} isConnectable={false} />
            <div className="avs-shared-node-head">
                <span className="avs-shared-node-icon">
                    <i className={`ti ${icon}`}></i>
                </span>
                <strong>{data?.title || label}</strong>
                <span className="avs-shared-node-kind">{label}</span>
            </div>
            <div className="avs-shared-node-body">
                {media ? (
                    <div className="avs-shared-media">
                        {media.type === 'video'
                            ? <video src={media.url} poster={media.poster || ''} controls muted />
                            : <img src={media.url} alt="" />}
                    </div>
                ) : (
                    <div className="avs-shared-media">
                        <i className={`ti ${icon}`}></i>
                    </div>
                )}
                {text && <p>{text}</p>}
                {reviewComments.length > 0 && (
                    <div className="avs-shared-review-comments">
                        {reviewComments.slice(-2).map((comment) => (
                            <div key={comment.id}>
                                <span className="avs-shared-review-avatar" aria-hidden="true">
                                    {comment.authorAvatar
                                        ? <img src={comment.authorAvatar} alt="" />
                                        : getInitials(comment.author)}
                                </span>
                                <strong>{comment.author}</strong>
                                <p>{comment.body}</p>
                            </div>
                        ))}
                    </div>
                )}
                <div className="avs-shared-meta">
                    {data?.status && <span>{data.status}</span>}
                    {data?.ratio && <span>{data.ratio}</span>}
                    {data?.aspectRatio && <span>{data.aspectRatio}</span>}
                    {data?.duration && <span>{data.duration}s</span>}
                    {data?.reviewStatus && data.reviewStatus !== 'open' && <span>{data.reviewStatus}</span>}
                    {reviewComments.length > 0 && <span>{reviewComments.length} {__('comments')}</span>}
                </div>
            </div>
            <Handle type="source" position={Position.Right} isConnectable={false} />
        </article>
    );
});

function normalizeSharedFlow(flow = {}) {
    const nodes = Array.isArray(flow.nodes)
        ? flow.nodes.map(normalizeSharedNode).filter(Boolean)
        : [];
    const nodeIds = new Set(nodes.map((node) => node.id));
    const edges = Array.isArray(flow.edges)
        ? flow.edges
            .map((edge) => normalizeSharedEdge(edge, nodeIds))
            .filter(Boolean)
        : [];

    return {
        edges,
        nodes,
        viewport: sanitizeViewport(flow.viewport),
    };
}

function normalizeSharedNode(node) {
    if (!node?.id) {
        return null;
    }

    return {
        ...node,
        data: node.data || {},
        draggable: false,
        id: String(node.id),
        position: {
            x: Number(node.position?.x || 0),
            y: Number(node.position?.y || 0),
        },
        selectable: false,
        type: 'sharedNode',
    };
}

function normalizeSharedEdge(edge, nodeIds) {
    if (!edge?.id || !nodeIds.has(edge.source) || !nodeIds.has(edge.target)) {
        return null;
    }

    return {
        ...edge,
        animated: false,
        id: String(edge.id),
        markerEnd: { type: MarkerType.ArrowClosed },
        selectable: false,
        source: String(edge.source),
        target: String(edge.target),
        type: 'smoothstep',
    };
}

function sanitizeViewport(viewport) {
    return {
        x: Number(viewport?.x ?? DEFAULT_VIEWPORT.x),
        y: Number(viewport?.y ?? DEFAULT_VIEWPORT.y),
        zoom: Number(viewport?.zoom ?? DEFAULT_VIEWPORT.zoom),
    };
}

function getNodeMedia(data = {}) {
    if (data.video?.url || data.output?.type === 'video') {
        return {
            poster: data.video?.poster || data.output?.poster || '',
            type: 'video',
            url: data.video?.url || data.output?.url,
        };
    }

    const url = data.imageUrl
        || data.image?.url
        || (data.output?.type === 'image' ? data.output?.url : '')
        || data.output?.imageUrl
        || '';

    return url ? { type: 'image', url } : null;
}

function getNodeText(data = {}) {
    return data.prompt
        || data.description
        || data.decisionNote
        || data.outputName
        || data.sourceImageTitle
        || data.reviewNote
        || '';
}

function normalizeReviewComments(comments) {
    if (!Array.isArray(comments)) {
        return [];
    }

    return comments
        .map((comment, index) => {
            const body = String(comment?.body || comment?.comment || '').trim();

            if (!body) {
                return null;
            }

            return {
                author: String(comment?.author || 'Reviewer').trim().slice(0, 80) || 'Reviewer',
                authorAvatar: comment?.authorAvatar || comment?.author_avatar || '',
                body: body.slice(0, 240),
                id: String(comment?.id || `review-${index}`),
            };
        })
        .filter(Boolean)
        .slice(-50);
}

function getInitials(value) {
    return String(value || 'U')
        .split(/[\s._@-]+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase())
        .join('') || 'U';
}

function getSnapshotUrl() {
    const root = document.getElementById('visual-studio-shared-root');

    return root?.dataset.snapshotUrl || `${window.location.pathname}?format=json`;
}

function readProjectPayload() {
    const script = document.getElementById('visual-studio-shared-project');

    if (!script?.textContent) {
        return null;
    }

    try {
        return JSON.parse(script.textContent);
    } catch (error) {
        return null;
    }
}

const mount = document.getElementById('visual-studio-shared-root');

if (mount) {
    render(<SharedVisualStudioViewer project={readProjectPayload()} />, mount);
}
