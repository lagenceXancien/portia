import api from './agent-api.js';
import { __, p__ } from '../base/translate.js';
import { stopReason } from './process-reasons.js';

/**
 * A sheet tried before anything of it is made (lot D2, 28/12): the part of the process pane that plays it, with
 * invented data, on the server. Nothing is sent, written or planned, and no Agent works. `contentOf` tells one version
 * of the sheet from another: a result is only worth something for the version it was made with.
 */
export const processSimulation = (contentOf) => ({
    simulation: null,
    simulating: false,
    simulationError: '',
    shownCase: 0,
    // What the person gave instead of the examples, by name; and how they made steps end, in the case they looked at.
    examples: {},
    chosen: null,
    triedWith: '',

    caseName(name) {
        return {
            success: p__('process-trial', 'All goes well'),
            anomaly: p__('process-trial', 'Another answer'),
            refusal: p__('process-trial', 'Refusal'),
            missing: p__('process-trial', 'Something is missing'),
            failure: p__('process-trial', 'Application down'),
            silence: p__('process-trial', 'No answer'),
            chosen: p__('process-trial', 'Your choices'),
        }[name] || name;
    },
    trialState(state) {
        return {
            done: { text: p__('process-trial', 'Goes to its end'), tone: 'badge-success' },
            blocked: { text: p__('process-trial', 'Stops'), tone: 'badge-failure' },
            failed: { text: p__('process-trial', 'Fails'), tone: 'badge-failure' },
            waiting: { text: p__('process-trial', 'Stays waiting'), tone: 'badge-alert' },
            interrupted: { text: p__('process-trial', 'Trial cut short'), tone: 'badge-alert' },
            skipped: { text: p__('process-trial', 'Skipped'), tone: 'badge-alert' },
        }[state] || { text: '', tone: '' };
    },
    trialCase() { return this.simulation?.cases?.[this.shownCase] || null; },
    // What a step read or gave, in a line; a name that never came is said, never left blank.
    trialValue(one) {
        const value = one.value ?? p__('process-trial', 'missing');
        return `${one.name} = ${value === '' ? p__('process-trial', 'empty') : value}`;
    },
    trialRead(one) {
        return one.step ? __(':value, given by “:step”', { ':value': this.trialValue(one), ':step': one.step }) : __(':value, given at launch', { ':value': this.trialValue(one) });
    },
    trialStop(step) { return step.reason || step.why ? stopReason(step.reason, step.why) : ''; },
    untriedWays() { return (this.simulation?.ways || []).filter((way) => !way.followed); },
    // The sheet, or an example, has changed since: the result no longer speaks of what is on screen.
    isTrialOld() { return !!this.simulation && this.triedWith !== this.trialKey(); },
    trialKey() { return JSON.stringify([contentOf(this.sheet), this.examples]); },

    forgetTrial() {
        Object.assign(this, { simulation: null, simulationError: '', shownCase: 0, examples: {}, chosen: null, triedWith: '' });
    },
    async simulate() {
        if (this.simulating || !this.sheet) return;
        this.simulating = true;
        this.simulationError = '';
        const tried = this.trialKey();
        const shown = this.trialCase()?.name;
        try {
            const result = (await api.post('/processes/dry-run-preview', { sheet: this.sheet, values: this.examples, ...(this.chosen || {}) })).data;
            this.simulation = result;
            this.triedWith = tried;
            const at = result.cases.findIndex((one) => one.name === (this.chosen ? 'chosen' : shown));
            this.shownCase = Math.max(0, at);
        } catch (error) {
            this.simulationError = error?.response?.data?.message || __('The simulation could not run. Try again.');
        } finally {
            this.simulating = false;
        }
    },
    // Tried again after a change: the steps may be others, so the ends chosen for the old ones are let go.
    simulateAgain() {
        this.chosen = null;
        return this.simulate();
    },
    // One step ends otherwise: all that came before it goes as it did in the case on screen.
    endStep(index, end) {
        const steps = this.trialCase().steps.slice(0, index + 1);
        const ends = {};
        steps.forEach((step, place) => { if (step.end) (ends[step.node] ||= []).push(place === index ? end : step.end); });
        const from = this.trialCase().name === 'chosen' ? this.chosen.from : this.trialCase().name;
        this.chosen = { ends, from };
        return this.simulate();
    },
    tryWay(way) {
        this.chosen = { ends: { [way.node]: [way.end] }, from: 'success' };
        return this.simulate();
    },
});
