`use strict`;

import Alpine from 'alpinejs';
import Tooltip from '@ryangjchandler/alpine-tooltip';
import { initState } from './state.js';
import { initItemState } from './item-state.js';
import { initMediaDownload } from './media-download.js';
import { initGenerationClock } from './generation-notice.js';
import { initStudioHandoff } from './studio-handoff.js';
import { initInsights } from './insights.js';
import mask from '@alpinejs/mask';
import sort from '@alpinejs/sort';
import api from './api.js';
import { navSectionView } from '../base/nav-section.js';
import { registerAnchored } from '../base/anchored.js';
import { initPerformanceMonitoring } from './performance.js';
import { __, loadLocaleCatalog } from '../base/translate.js';
import { missionPrivacyReviews } from './mission-privacy-reviews.js';
import { workspaceKnowledgeCard, workspaceKnowledgePresentation } from './workspace-knowledge.js';
import { agentAccess, adminAccessLog } from './agent-access.js';
import { agentBuilder, agentSheetCard, agentSheetPane, ownedAgents } from './owned-agents.js';
import { savoirFaireCard, savoirFaireList, savoirFairePane } from './savoir-faire.js';
import { workflowCard, processSidePane } from './process-runs.js';
import { waitingStore, projectsRunsPane } from './chat-home.js';
import { montageFrom, montagePick } from './montage.js';
import { creationCompare } from './creation-compare.js';
import { studioProjectStore } from './studio-project.js';
import { fileIntoSharePoint, sharePointFilingModal } from './sharepoint-filing.js';
import {
    collectAlpineUsage,
    componentNamesInMarkup,
    componentNamesRequiredBeforeStart,
    createComponentLoader,
    selectAlpineIslandRoots,
} from '../base/alpine-islands.js';

window.api = api;

// Templates across PromptKit, the Writer library and the preset cards link to
// the Writer through this helper, and Alpine components load as islands — so it
// belongs to the always-loaded entry, not to any one of those bundles.
window.writerUrl = function writerUrl(path = '/app/writer') {
    const target = new URL(path, window.location.origin);

    return target.pathname + target.search;
};

window.missionPrivacyReviews = missionPrivacyReviews;
window.workspaceKnowledgeCard = workspaceKnowledgeCard;
window.adminAccessLog = adminAccessLog;
window.montageFrom = montageFrom;
window.workspaceKnowledgePresentation = workspaceKnowledgePresentation;
window.fileIntoSharePoint = fileIntoSharePoint;
window.sharePointFilingModal = sharePointFilingModal;

initPerformanceMonitoring();

initState();
initItemState();
initMediaDownload();
initGenerationClock();
initStudioHandoff();
initInsights();
navSectionView();

// The canvas store is read by chat as well as by the canvas pane, so both
// loaders share one registration: a second canvasView() would reset the store.
let canvasLoad = null;
const loadCanvas = () => canvasLoad ??= import('./canvas.js').then(({ canvasView }) => canvasView());

const alpineComponentLoaders = [
    {
        names: ['recents'],
        load: () => import('./recents.js').then(({ recentsView }) => recentsView()),
    },
    {
        names: ['itemHead'],
        load: () => import('./item-head.js').then(({ itemHeadView }) => itemHeadView()),
    },
    {
        names: ['notificationBell'],
        load: () => import('./notification-bell.js').then(({ notificationBellView }) => notificationBellView()),
    },
    {
        names: ['canvas', 'artifactCard', 'canvasCommentBox'],
        load: loadCanvas,
    },
    {
        names: ['mediaCard'],
        load: () => import('./media-card.js').then(({ mediaCardView }) => mediaCardView()),
    },
    {
        names: ['presetWizard'],
        load: () => import('./preset-wizard.js').then(({ presetWizard }) => presetWizard()),
    },
    {
        names: ['questions'],
        load: () => import('./questions.js').then(({ questions }) => questions()),
    },
    {
        names: ['connectorApproval'],
        load: () => import('./connector-approval.js').then(({ connectorApproval }) => connectorApproval()),
    },
    {
        names: ['connectorList', 'connectorRelated', 'connectorForm', 'connectorView'],
        load: () => import('./connectors.js').then(({ connectorsView }) => connectorsView()),
    },
    {
        names: ['shortcutsSettings'],
        load: () => import('./shortcuts-settings.js').then(({ shortcutsSettings }) => shortcutsSettings()),
    },
    {
        names: ['linkedConversation'],
        load: () => import('./linked-conversation.js').then(({ linkedConversation }) => linkedConversation()),
    },
    {
        names: ['voicePicker'],
        load: () => import('./voice-picker.js').then(({ voicePicker }) => voicePicker()),
    },
    { names: ['missions'], load: () => import('./missions.js').then(({ missionsView }) => missionsView()) },
    { names: ['timelineEditor'], load: () => import('./timeline-editor.js').then(({ timelineEditorView }) => timelineEditorView()) },
    { names: ['agentThread', 'agentCall', 'agentSchedule'], load: () => import('./agent-thread.js').then(({ agentThread }) => agentThread()) },
    { names: ['agentDelegations'], load: () => import('./agent-delegations.js').then(({ agentDelegations }) => agentDelegations()) },
    {
        names: ['dashboard', 'quickAccess'],
        load: () => import('./dashboard.js').then(({ dashboardView }) => dashboardView()),
    },
    {
        names: ['lc', 'list', 'masonry'],
        load: () => import('./list.js').then(({ listView }) => listView()),
    },
    {
        names: ['writerPresetLibrary'],
        load: () => import('./preset-library.js').then(({ writerPresetLibraryView }) => writerPresetLibraryView()),
    },
    {
        names: ['imagine'],
        load: () => import('./imagine.js').then(({ imagineView }) => imagineView()),
    },
    {
        names: ['transcriber'],
        load: () => import('./transcriber.js').then(({ transcriberView }) => transcriberView()),
    },
    {
        names: ['billing', 'plans', 'packs', 'customCredits', 'usageCredits'],
        load: () => import('./billing.js').then(({ billingView }) => billingView()),
    },
    {
        names: ['account'],
        load: () => import('./account.js').then(({ accountView }) => accountView()),
    },
    {
        names: ['voiceover', 'clone', 'voice'],
        load: () => import('./voiceover.js').then(({ voiceover }) => voiceover()),
    },
    {
        names: ['audience'],
        load: () => import('./audience.js').then(({ audienceView }) => audienceView()),
    },
    {
        names: ['memoryEditor'],
        load: () => import('./memories.js').then(({ memoriesView }) => memoriesView()),
    },
    {
        names: ['brainstormWidget'],
        load: () => import('./brainstorm.js').then(({ brainstormView }) => brainstormView()),
    },
    {
        names: ['workspace'],
        load: () => import('./workspace.js').then(({ workspace }) => workspace()),
    },
    {
        names: ['composioCatalogue'],
        load: () => import('./composio-catalogue.js').then(({ composioCatalogueView }) => composioCatalogueView()),
    },
    {
        names: ['cardForm', 'stripe', 'checkout'],
        load: () => import('./checkout.js').then(({ checkoutView }) => checkoutView()),
    },
    {
        names: ['chat'],
        load: () => Promise.all([
            loadCanvas(),
            import('./chat.js').then(({ chat }) => chat()),
        ]),
    },
    {
        names: ['voiceIsolator'],
        load: () => import('./voice-isolator.js').then(({ voiceIsolator }) => voiceIsolator()),
    },
    {
        names: ['classifier'],
        load: () => import('./classifier.js').then(({ classifier }) => classifier()),
    },
    {
        names: ['affiliates'],
        load: () => import('./affiliates.js').then(({ affiliatesView }) => affiliatesView()),
    },
    {
        names: ['composer'],
        load: () => import('./composer.js').then(({ composerView }) => composerView()),
    },
    {
        names: ['video'],
        load: () => import('./video.js').then(({ videoView }) => videoView()),
    },
    {
        names: ['processes'],
        load: () => import('./processes.jsx').then(({ processesView }) => processesView()),
    },
    {
        names: ['visualStudio'],
        load: () => import('./visual-studio.jsx').then(({ visualStudioView }) => visualStudioView()),
    },
    {
        names: ['models'],
        load: () => import('./models.js').then(({ modelsView }) => modelsView()),
    },
    {
        names: ['assistant', 'assistants'],
        load: () => import('./assistant.js').then(({ assistantView }) => assistantView()),
    },
    {
        names: ['source'],
        load: () => import('./source.js').then(({ source }) => source()),
    },
    {
        names: ['supercharged'],
        load: () => import('./supercharged.js').then(({ superchargedView }) => superchargedView()),
    },
    {
        names: ['promptkitTemplates', 'promptkitTemplate'],
        load: () => import('./promptkit.js').then(({ promptKitView }) => promptKitView()),
    },
    {
        names: ['promptkitTemplateCreate'],
        load: () => import('./promptkit-template-create.js').then(({ promptKitTemplateCreateView }) => promptKitTemplateCreateView()),
    },
    {
        names: ['documentFile'],
        load: () => import('./document-file.js').then(({ documentFileView }) => documentFileView()),
    },
    {
        names: ['editorView'],
        load: () => import('./editor.js').then(({ editorView }) => editorView()),
    },
    {
        names: ['projectsList', 'workFolderDetail', 'alertStop', 'folderProcesses', 'teamMembers', 'projectShare', 'presentationStart'],
        load: () => import('./work-folder.js').then(({ workFolderView }) => workFolderView()),
    },
    {
        names: ['myTasks'],
        load: () => import('./my-tasks.js').then(({ myTasksView }) => myTasksView()),
    },
    {
        names: ['agentsWaiting', 'agentsAtWork', 'stopEverything'],
        load: () => import('./agents-waiting.js').then(({ agentsWaitingView }) => agentsWaitingView()),
    },
    {
        names: ['taskPane'],
        load: () => import('./task-pane.js').then(({ taskPaneView }) => taskPaneView()),
    },
    {
        names: ['montageDrafts'],
        load: () => import('./montage-drafts.js').then(({ montageDraftsView }) => montageDraftsView()),
    },
    {
        names: ['consumptionReport'],
        load: () => import('./consumption.js').then(({ consumptionView }) => consumptionView()),
    },
    {
        names: ['agentPage'],
        load: () => import('./agent-page.js').then(({ agentPageView }) => agentPageView()),
    },
    {
        names: ['routinesApp'],
        load: () => import('./routines.js').then(({ routinesView }) => routinesView()),
    },
    {
        names: ['palette', 'navProjects'],
        load: () => import('./palette.js').then(({ paletteView }) => paletteView()),
    },
    {
        names: ['resourceAccessPanel'],
        load: () => import('./access.js').then(({ accessView }) => accessView()),
    },
    {
        names: ['clientPresentationView'],
        load: () => import('./client-presentation.js').then(({ clientPresentationView }) => clientPresentationView()),
    },
    {
        names: ['coachApp'],
        load: () => import('./coach.js').then(({ coachView }) => coachView()),
    },
    // One screen each, so they load there and not on every page (17/12, JS budget).
    {
        names: ['processSheetCard'],
        load: () => import('./process-sheet.js').then(({ processSheetCard, processSheetPane }) => {
            Alpine.store('processSheet', processSheetPane());
            Alpine.data('processSheetCard', processSheetCard);
        }),
    },
    {
        names: ['companionApproval'],
        load: () => import('./companion-approval.js').then(({ companionApproval }) => Alpine.data('companionApproval', companionApproval)),
    },
    {
        names: ['companionComputers'],
        load: () => import('./companion-computers.js').then(({ companionComputers }) => Alpine.data('companionComputers', companionComputers)),
    },
    {
        names: ['companionExplorer'],
        load: () => import('./companion-explorer.js').then(({ companionExplorer }) => Alpine.data('companionExplorer', companionExplorer)),
    },
    {
        names: ['sharePointSources', 'sharePointSourcePicker'],
        load: () => import('./sharepoint-sources.js').then(({ sharePointSources, sharePointSourcePicker }) => {
            Alpine.data('sharePointSources', sharePointSources);
            Alpine.data('sharePointSourcePicker', sharePointSourcePicker);
        }),
    },
    {
        names: ['axBrainSettings'],
        load: () => import('./ax-brain.js').then(({ axBrainSettings }) => Alpine.data('axBrainSettings', axBrainSettings)),
    },
    {
        names: ['projectLocalFolders'],
        load: () => import('./project-local-folders.js').then(({ projectLocalFolders }) => Alpine.data('projectLocalFolders', projectLocalFolders)),
    },
];

const loadAlpineComponents = createComponentLoader(alpineComponentLoaders);

function prepareAlpineIslands() {
    const usage = collectAlpineUsage();
    const lazyNames = new Set(alpineComponentLoaders.flatMap(({ names }) => names));
    const roots = selectAlpineIslandRoots(usage.roots, lazyNames);

    roots.forEach((root) => {
        root.setAttribute('x-ignore', '');
        root.dataset.alpineIsland = 'pending';
        root.setAttribute('aria-busy', 'true');
    });

    const blockingNames = componentNamesRequiredBeforeStart(usage);

    return { names: usage.names, blockingNames, roots };
}

function hydrateAlpineIslands(roots) {
    roots.forEach((root) => {
        Alpine.mutateDom(() => {
            root.removeAttribute('x-ignore');
            delete root._x_ignore;
            delete root._x_ignoreSelf;
            root.dataset.alpineIsland = 'ready';
            root.removeAttribute('aria-busy');
            Alpine.initTree(root);
        });
    });
}

async function bootstrap() {
    await (window.avataworkBaseReady || Promise.resolve());
    const islands = prepareAlpineIslands();
    // Source strings are English: the catalogue must be there before any
    // component module builds its labels, and before the first render.
    await loadLocaleCatalog();
    await loadAlpineComponents(islands.blockingNames);

    // Popovers inside a clipping panel position themselves against the
    // viewport instead of being cut at its edge.
    registerAnchored(Alpine);

    Alpine.plugin(mask);
    Alpine.plugin(sort);
    Alpine.plugin(Tooltip.defaultProps({ arrow: false }));
    // Text stored in English (run errors, failure reasons) is translated where it is shown: x-text="$__(value)".
    Alpine.magic('__', () => (value) => __(value || ''));
    // Le fil d'agent courant, lu par le panneau « Activité » du chat.
    Alpine.store('agentThreads', { threads: {} });
    // Positions and who sees which Agent, read by the workspace page (trou n°3).
    Alpine.store('agentAccess', agentAccess());
    Alpine.store('ownedAgents', ownedAgents());
    Alpine.store('agentSheet', agentSheetPane());
    Alpine.store('savoirFaire', savoirFairePane());
    // What waits for me (lot 11.3 of « Projets »): the Chat's home and the sidebar's count read it.
    Alpine.store('waiting', waitingStore());
    // The sidebar's count follows a task answered anywhere: pane, list or Chat (11/12).
    ['task-changed', 'process-run-updated'].forEach((name) => window.addEventListener(name, () => Alpine.store('waiting').load()));
    // The project a Studio files its creations in (lot 2 of « Projets »).
    Alpine.store('studioProject', studioProjectStore());
    // The page where the owner makes or changes an Agent (14/11, after Claude Console).
    Alpine.data('agentBuilder', agentBuilder);
    Alpine.data('agentSheetCard', agentSheetCard);
    Alpine.data('savoirFaireCard', savoirFaireCard);
    Alpine.data('workflowCard', workflowCard);
    Alpine.data('processSidePane', processSidePane);
    Alpine.data('projectsRunsPane', projectsRunsPane);
    Alpine.data('savoirFaireList', savoirFaireList);
    montagePick();
    creationCompare();
    Alpine.start();
    window.Alpine = Alpine;
    // Markup fetched later (the floating chat, 23/11): its on-demand components load first, then it goes in.
    window.avataworkInsertMarkup = async (element, html) => {
        const parsed = document.createElement('template');
        parsed.innerHTML = html;
        await Promise.all([
            loadAlpineComponents(componentNamesInMarkup(html)),
            window.avataworkDefineElements?.(parsed.content),
        ]);
        element.innerHTML = html;
    };

    await Promise.all([
        loadLocaleCatalog(),
        loadAlpineComponents(islands.names),
    ]);
    hydrateAlpineIslands(islands.roots);
}

bootstrap().catch((error) => {
    console.error('Unable to bootstrap app scripts.', error);
});
