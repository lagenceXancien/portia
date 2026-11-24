import { __ } from '../base/translate';

/**
 * What a move changes for people, in one line (« 1 person gains access · … »): the folders' « Move… »
 * and the Chat's « put this conversation in a folder » read the same preview (/access/…/move-preview).
 */
export function accessSummary(preview) {
    if (!preview) {
        return '';
    }
    const gained = (preview.gained || []).length;
    const lost = (preview.lost || []).length;
    const changed = (preview.changed || []).length;
    if (!gained && !lost && !changed) {
        return __('Access stays the same.');
    }
    const say = (count, one, many) => (count === 1 ? one : many.replace(':count', count));
    return [
        gained ? say(gained, __('1 person gains access'), __(':count people gain access')) : null,
        lost ? say(lost, __('1 person loses access'), __(':count people lose access')) : null,
        changed ? say(changed, __('1 person changes role'), __(':count people change role')) : null,
    ].filter(Boolean).join(' · ');
}
