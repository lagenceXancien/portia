'use strict';

import api from './api';
import { confirmWindow } from '../base/confirm';
import { toast } from '../base/toast';
import { __, p__ } from '../base/translate';
import { runMovesOn } from './process-moves.js';

/**
 * Parses and executes server-verified dynamic follow-up actions proposed by the LLM
 * via `suggest_follow_ups` (rendered as Claude-style `↳ ...` rows under the latest reply).
 */
export function parseFollowUpItems(part) {
    if (!part?.result || typeof part.result !== 'string') {
        return [];
    }
    try {
        const payload = JSON.parse(part.result);
        const raw = Array.isArray(payload?.items) ? payload.items : [];
        return raw.filter((item) => item && typeof item.label === 'string' && item.label.trim() !== '' && typeof item.kind === 'string');
    } catch {
        return [];
    }
}

export function followUpsMixin() {
    return {
        followUpBusy: null,

        followUpItems(part) {
            return parseFollowUpItems(part);
        },

        isLatestMessage(message) {
            if (!message?.id || !Array.isArray(this.tree) || this.tree.length === 0) {
                return false;
            }
            const lastNode = this.tree[this.tree.length - 1];
            const lastMsg = lastNode?.children?.[lastNode.index];
            return Boolean(lastMsg && lastMsg.id === message.id);
        },

        async executeFollowUp(item) {
            if (!item || this.followUpBusy) {
                return;
            }

            if (item.kind === 'prompt') {
                if (this.isProcessing || this.hasActiveGeneration || this.canContinueConversation === false) {
                    return;
                }
                // What leaves is what the button says (audit, 22/12), older answers' hidden prompt included.
                this.prompt = String(item.label || '').trim();
                if (this.prompt) {
                    // The Agent the answer named without calling it.
                    if (item.agent_id) this.chooseAgent(item.agent_id);
                    this.$nextTick(() => this.submit());
                }
                return;
            }

            if (item.kind === 'reply') {
                if (item.prefill) {
                    this.prompt = String(item.prefill);
                }
                window.dispatchEvent(new CustomEvent('chat-reply-step', { detail: { prefill: item.prefill || '' } }));
                return;
            }

            if (item.kind === 'open_task' && item.task_id) {
                window.dispatchEvent(new CustomEvent('task-open', { detail: { id: item.task_id } }));
                return;
            }

            if (item.kind === 'open_process' && item.run_id) {
                if (typeof this.focusProcessRun === 'function') {
                    this.focusProcessRun({
                        runId: item.run_id,
                        folderId: item.folder_id || this.selectedWorkFolderId,
                        name: item.name || item.label,
                    });
                }
                return;
            }

            if (item.kind === 'process_adapt' && item.run_id && item.action) {
                this.followUpBusy = item.id;
                runMovesOn(item.run_id, item.folder_id || this.selectedWorkFolderId);
                try {
                    await api.post(`/processes/runs/${item.run_id}/${item.action}`, { node: item.node_id || '' }, { errorHandler: false });
                    window.dispatchEvent(new CustomEvent('process-run-updated', {
                        detail: { runId: item.run_id, folderId: item.folder_id || this.selectedWorkFolderId },
                    }));
                    toast.success(item.action === 'retry' ? __('Step restarted.') : __('Step skipped.'));
                } catch (error) {
                    toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
                } finally {
                    this.followUpBusy = null;
                }
                return;
            }

            if (item.kind === 'process_choose' && item.run_id && item.node_id && Number.isInteger(Number(item.option))) {
                this.followUpBusy = item.id;
                runMovesOn(item.run_id, item.folder_id || this.selectedWorkFolderId);
                try {
                    await api.post(
                        `/processes/runs/${item.run_id}/choose`,
                        { node: item.node_id, option: Number(item.option) },
                        { errorHandler: false },
                    );
                    window.dispatchEvent(new CustomEvent('process-run-updated', {
                        detail: { runId: item.run_id, folderId: item.folder_id || this.selectedWorkFolderId },
                    }));
                    // No message: the thread shows the choice at once, and a floating one covered the head bar.
                } catch (error) {
                    toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
                } finally {
                    this.followUpBusy = null;
                }
                return;
            }

            if (item.kind === 'process_designate' && item.run_id && item.node_id && item.person_id) {
                this.followUpBusy = item.id;
                runMovesOn(item.run_id, item.folder_id || this.selectedWorkFolderId);
                try {
                    await api.post(
                        `/processes/runs/${item.run_id}/designate`,
                        { node: item.node_id, person: item.person_id },
                        { errorHandler: false },
                    );
                    window.dispatchEvent(new CustomEvent('process-run-updated', {
                        detail: { runId: item.run_id, folderId: item.folder_id || this.selectedWorkFolderId },
                    }));
                    toast.success(__('Done. The blocks of this role go to the person you chose.'));
                } catch (error) {
                    toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
                } finally {
                    this.followUpBusy = null;
                }
                return;
            }

            if (item.kind === 'process_client' && item.run_id && item.node_id && item.answer) {
                this.followUpBusy = item.id;
                runMovesOn(item.run_id, item.folder_id || this.selectedWorkFolderId);
                try {
                    await api.post(
                        `/processes/runs/${item.run_id}/client`,
                        { node: item.node_id, answer: item.answer, note: '' },
                        { errorHandler: false },
                    );
                    window.dispatchEvent(new CustomEvent('process-run-updated', {
                        detail: { runId: item.run_id, folderId: item.folder_id || this.selectedWorkFolderId },
                    }));
                    toast.success(__('Answer noted. The process goes on.'));
                } catch (error) {
                    toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
                } finally {
                    this.followUpBusy = null;
                }
                return;
            }

            if (item.kind === 'process_approve' && item.run_id && item.node_id) {
                this.followUpBusy = item.id;
                runMovesOn(item.run_id, item.folder_id || this.selectedWorkFolderId);
                try {
                    await api.post(
                        `/processes/runs/${item.run_id}/approve`,
                        { node: item.node_id, reason: '' },
                        { errorHandler: false },
                    );
                    window.dispatchEvent(new CustomEvent('process-run-updated', {
                        detail: { runId: item.run_id, folderId: item.folder_id || this.selectedWorkFolderId },
                    }));
                    toast.success(__('Approved.'));
                } catch (error) {
                    toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
                } finally {
                    this.followUpBusy = null;
                }
                return;
            }

            if (item.kind === 'stop_process' && item.run_id) {
                const ok = await confirmWindow({
                    heading: p__('heading', 'Stop the process'),
                    message: __('Stop this process? Its open tasks will be cancelled.'),
                    confirm: p__('button', 'Stop'),
                    danger: false,
                });
                if (!ok) {
                    return;
                }
                this.followUpBusy = item.id;
                try {
                    await api.post(`/processes/runs/${item.run_id}/cancel`, { node: '' }, { errorHandler: false });
                    window.dispatchEvent(new CustomEvent('process-run-updated', {
                        detail: { runId: item.run_id, folderId: item.folder_id || this.selectedWorkFolderId },
                    }));
                    toast.success(__('Process stopped.'));
                } catch (error) {
                    toast.error(error?.response?.data?.message || __('Unable to stop this process.'));
                } finally {
                    this.followUpBusy = null;
                }
                return;
            }

            if (item.kind === 'delete_item' && item.target_id && ['task', 'document'].includes(item.target_type)) {
                const ok = await confirmWindow({
                    heading: p__('button', 'Delete'),
                    message: item.target_title
                        ? __('Delete « :name »?').replace(':name', item.target_title)
                        : __('Delete this item?'),
                    confirm: p__('button', 'Delete'),
                    danger: true,
                });
                if (!ok) {
                    return;
                }
                this.followUpBusy = item.id;
                try {
                    const endpoint = item.target_type === 'task'
                        ? `/work-folder-tasks/${item.target_id}`
                        : `/library/${item.target_id}`;
                    await api.delete(endpoint, { errorHandler: false });
                    if (item.target_type === 'task') {
                        window.dispatchEvent(new CustomEvent('task-changed', { detail: { id: item.target_id, deleted: true } }));
                    }
                    toast.success(__('Deleted.'));
                } catch (error) {
                    toast.error(error?.response?.data?.message || __('Unable to delete this item.'));
                } finally {
                    this.followUpBusy = null;
                }
            }
        },
    };
}
