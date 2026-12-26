'use strict';

/**
 * A step was just answered: its run is read again right away, while the answer of that request still waits for
 * Portia's sentence (audit 22/12: the banner asked for the step done for 9 seconds).
 */
export function runMovesOn(runId, folderId = '') {
  if (!runId) return;
  [400, 1500].forEach((delay) => setTimeout(() => window.dispatchEvent(new CustomEvent('process-run-updated', { detail: { runId, folderId } })), delay));
}
