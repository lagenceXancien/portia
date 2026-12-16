import { __, p__ } from '../base/translate';

/**
 * The one project and folder picker's tree (mockup « Ranger dans… », lots 3 and 7 of « Projets »), from
 * `/work-folders/paths`: « Récents », then « À moi », « Partagés avec moi » and each team, each project with its
 * folders under it, folded or not. A search lists the matches flat, with their path. Without DOM: the windows
 * (Ranger, the Studios' project, « Ranger dans un projet ») draw its rows with snippets/project/folder-tree.twig.
 */
const RECENT_KEY = 'avatawork:folder-tree:recent';

export function rememberPlace(id) {
  try {
    const recent = JSON.parse(window.localStorage.getItem(RECENT_KEY) || '[]').filter((item) => item !== id);
    window.localStorage.setItem(RECENT_KEY, JSON.stringify([id, ...recent].slice(0, 3)));
  } catch {
    // A browser that keeps nothing simply has no « Récents ».
  }
}

export function recentPlaces() {
  try {
    return JSON.parse(window.localStorage.getItem(RECENT_KEY) || '[]');
  } catch {
    return [];
  }
}

/**
 * The rows to draw: labels, then folders with their depth, whether they hold folders and whether they are open.
 *
 * @param {Array} entries  the paths list, teams included
 * @param {{me?: string, query?: string, open?: Object<string, boolean>, recent?: string[]}} options
 */
export function folderTreeRows(entries, { me = '', query = '', open = {}, recent = [] } = {}) {
  const folders = (entries || []).filter((entry) => entry.type !== 'team');
  const teams = new Map((entries || []).filter((entry) => entry.type === 'team').map((team) => [team.id, team]));
  const byId = new Map(folders.map((folder) => [folder.id, folder]));
  const children = new Map();
  folders.forEach((folder) => {
    const parent = byId.has(folder.parent_id) ? folder.parent_id : null;
    if (!children.has(parent)) children.set(parent, []);
    children.get(parent).push(folder);
  });
  const row = (folder, depth) => ({
    kind: 'folder',
    key: `${folder.id}-${depth}`,
    id: folder.id,
    folder,
    name: folder.name,
    depth,
    count: Number(folder.count || 0),
    restricted: Boolean(folder.restricted),
    hasChildren: (children.get(folder.id) || []).length > 0,
    open: Boolean(open[folder.id]),
  });

  const words = query.trim().toLocaleLowerCase();
  if (words) {
    return folders
      .filter((folder) => `${folder.path} ${folder.name}`.toLocaleLowerCase().includes(words))
      .map((folder) => ({ ...row(folder, 0), hasChildren: false, path: displayPath(folder) }));
  }

  const rows = [];
  const walk = (folder, depth) => {
    const item = row(folder, depth);
    rows.push(item);
    if (item.open) (children.get(folder.id) || []).forEach((child) => walk(child, depth + 1));
  };

  const places = recent.map((id) => byId.get(id)).filter(Boolean);
  if (places.length) {
    rows.push({ kind: 'label', key: 'label-recent', name: p__('heading', 'Recent') });
    places.forEach((folder) => rows.push({ ...row(folder, 0), key: `recent-${folder.id}`, hasChildren: false, path: displayPath(folder) }));
  }

  const roots = children.get(null) || [];
  const teamOf = (folder) => (folder.ancestor_ids || []).find((id) => teams.has(id)) || null;
  const mine = roots.filter((folder) => !teamOf(folder) && (!me || String(folder.owner_id || '') === String(me)));
  const shared = roots.filter((folder) => !teamOf(folder) && me && String(folder.owner_id || '') !== String(me));
  if (mine.length) {
    rows.push({ kind: 'label', key: 'label-mine', name: p__('heading', 'Mine') });
    mine.forEach((folder) => walk(folder, 0));
  }
  if (shared.length) {
    rows.push({ kind: 'label', key: 'label-shared', name: p__('heading', 'Shared with me') });
    shared.forEach((folder) => walk(folder, 0));
  }
  teams.forEach((team) => {
    const projects = roots.filter((folder) => teamOf(folder) === team.id);
    if (!projects.length) return;
    rows.push({ kind: 'label', key: `label-${team.id}`, name: team.name });
    projects.forEach((folder) => walk(folder, 0));
  });

  return rows;
}

/** « Promo de Noël › Visuels »: a folder's path without its team. */
export function displayPath(folder) {
  return String(folder?.path || folder?.name || '').split(' / ').join(' › ');
}

/** The folders to open so that one shows: the ones above it. */
export function openTowards(entries, id) {
  const open = {};
  const folder = (entries || []).find((entry) => entry.id === id);
  (folder?.ancestor_ids || []).forEach((ancestor) => { open[ancestor] = true; });
  return open;
}

export const folderTreeText = {
  newFolderIn: (name) => __('New folder in « :name »').replace(':name', name),
};
