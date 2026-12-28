'use strict';

import { __ } from '../base/translate.js';

/** Why a step stopped, in words: the same in a run and in a trial (28/12). */
export const stopReason = (code, detail = '') => {
  if ((code === 'agent_failed' || code === 'agent_blocked') && detail) {
    return __('Agent failed: :reason', { ':reason': detail });
  }
  return {
    no_one: __('No one can take this step: nobody holds the position, or the person cannot see the folder.'),
    no_folder_access: __('The person for this step cannot see this project. Share the project with them or reassign the step.'),
    forbidden: __('Everyone who could take this step is forbidden from it.'),
    agent_failed: __('The Agent could not finish. Look at its work in Agents, then try the step again or skip it.'),
    agent_blocked: __('Agent failed. Look at its work in Agents, then try the step again or skip it.'),
    agent_unavailable: __('Agents are not available in this workspace.'),
    task_missing: __('The step’s task was deleted.'),
    loop_limit: __('This step came back too many times.'),
    no_choice: __('The task was closed without picking an answer.'),
    no_document: __('The task was closed but no document came into the folder.'),
    no_answer: __('The task was closed without the answers.'),
    no_share: __('The task was closed without handing out any task.'),
    no_presentation: __('The task was closed but no presentation was sent to the client.'),
    folder_forbidden: __('Whoever launched may not add subfolders to this folder.'),
    team_missing: __('The team written in the block no longer exists.'),
    team_refused: __('The folder could not be put in the team: a team holds projects only, put there by someone who may move them.'),
  }[code] || detail || __('The process stopped here.');
};
