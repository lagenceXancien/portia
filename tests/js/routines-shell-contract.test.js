import fs from 'node:fs';
import path from 'node:path';
import { describe, expect, it } from 'vitest';

const root = process.cwd();
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');
const template = read('resources/views/templates/app/routines.twig');
const variables = read('resources/views/snippets/css-variables.twig');
const luminance = ([red, green, blue]) => [red, green, blue]
  .map((channel) => channel / 255)
  .map((channel) => channel <= 0.03928 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4)
  .reduce((sum, channel, index) => sum + channel * [0.2126, 0.7152, 0.0722][index], 0);
const contrast = (left, right) => {
  const [lighter, darker] = [luminance(left), luminance(right)].sort((a, b) => b - a);
  return (lighter + 0.05) / (darker + 0.05);
};

describe('Routines page shell', () => {
  it('shows only the Agent routines, nothing of the old watch', () => {
    for (const gone of ['selectedWatch', 'watch_enabled', 'openCreate', 'watch-create-modal', 'watch-settings-modal',
      'watch-archive-modal', 'sorted(watches', 'signalGroups', 'composer-host', 'head/veille', 'details/veille', 'New watch']) {
      expect(template).not.toContain(gone);
    }
    expect(template).toContain('x-for="routine in sorted(visibleAgentRoutines(), (routine) => routineName(routine))"');
  });

  it('opens the Agent routine form straight from « New routine », without a menu', () => {
    expect(template).toContain('@click="openRoutineForm()"><i class="ti ti-plus"></i>{{ p__(\'button\', \'New routine\') }}</button>');
    expect(template).not.toContain('x-ref="newRoutine"');
    expect(template).toContain('<template x-if="routineForm && !routineFormLeaving">');
  });

  it('lists routines as the V5 library does: skeletons, rows, empty state', () => {
    expect(template).toContain('class="group/list"');
    expect(template).toContain(':data-state="listState()"');
    // Empty, it is the design system's empty page, then the templates under a small-caps title.
    expect(template).toContain("p__('heading', 'No Routine yet')");
    expect(template).toContain('{{ templates_grid }}');
    expect(template).toContain("{{ __('No routines match this search.') }}");
    expect(template).toContain('@click="resetFilters()"');
  });

  it('keeps Claude toolbar: tabs, search, state and sort filtering in place', () => {
    expect(template).toContain("routinesTab === 'templates'");
    expect(template).toContain('x-ref="stateMenu"');
    expect(template).toContain('x-ref="sortMenu"');
    // Only the states a routine can be in.
    for (const state of ['active', 'attention', 'paused', 'error']) expect(template).toContain(`value: '${state}'`);
    for (const state of ['overdue', 'degraded', 'archived']) expect(template).not.toContain(`value: '${state}'`);
    expect(template).not.toContain('reloadOverview');
    expect(template).not.toContain('loadMore');
  });

  it('keeps the routine modals: API token and delete confirmation', () => {
    expect(template).toContain('<modal-element name="routine-token-modal">');
    expect(template).toContain("name: 'routine-delete-modal'");
    expect(template.match(/<h1[\s>]/g)).toHaveLength(1);
  });

  it('reads secondary text at 4.5:1 or more, now app-wide (design system V2)', () => {
    expect(variables).toContain('--color-content-dimmed: rgb(107, 110, 114)');
    expect(contrast([107, 110, 114], [255, 255, 255])).toBeGreaterThanOrEqual(4.5);
    expect(contrast([107, 110, 114], [245, 246, 246])).toBeGreaterThanOrEqual(4.5);
    expect(contrast([172, 174, 175], [25, 26, 28])).toBeGreaterThanOrEqual(4.5);
  });
});
