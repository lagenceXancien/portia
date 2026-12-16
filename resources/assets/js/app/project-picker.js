'use strict';

import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { accessSummary } from './access-summary.js';
import { filedCard, isCreation } from './project-page.js';

/**
 * « Des créations déjà faites » (lot 7 of « Projets », 18/11): choose several creations and file them here at once,
 * after one sentence saying who gains or loses access. It replaces « Un élément déjà dans Portia », which linked one
 * item without filing it. Mixed into workFolderDetail, like projectPage().
 */
export function projectPicker() {
  return {
    pickerScope: 'none',
    pickerQuery: '',
    pickerItems: [],
    pickerLoading: false,
    pickerChosen: [],
    pickerPreview: null,
    pickerBusy: false,
    pickerAsked: 0,
    pickerTimer: null,

    openPicker() {
      this.pickerScope = 'none';
      this.pickerQuery = '';
      this.pickerChosen = [];
      this.pickerPreview = null;
      window.modal.open('project-picker');

      return this.loadPicker();
    },

    /** The latest creations, filed nowhere or anywhere, without those already here. */
    loadPicker() {
      const asked = ++this.pickerAsked;
      this.pickerLoading = true;
      const params = { limit: 48, sort: 'updated_at:desc' };
      if (this.pickerScope === 'none') params.work_folder = 'none';
      if (this.pickerQuery.trim()) params.query = this.pickerQuery.trim();

      return api.get('/library', params, { errorHandler: false })
        .then((response) => {
          if (asked !== this.pickerAsked) return;
          const here = new Set((this.filedItems || []).map((item) => String(item.id)));
          this.pickerItems = (response.data?.data || [])
            .filter((item) => isCreation(item) && !here.has(String(item.id)))
            .map(filedCard);
        })
        .catch(() => {
          if (asked === this.pickerAsked) this.pickerItems = [];
        })
        .finally(() => {
          if (asked === this.pickerAsked) this.pickerLoading = false;
        });
    },

    pickFrom(scope) {
      if (scope === this.pickerScope) return;
      this.pickerScope = scope;
      this.loadPicker();
    },

    pickerTyped() {
      clearTimeout(this.pickerTimer);
      this.pickerTimer = setTimeout(() => this.loadPicker(), 250);
    },

    isChosen(card) {
      return this.pickerChosen.includes(String(card.id));
    },

    choose(card) {
      const id = String(card.id);
      this.pickerChosen = this.isChosen(card) ? this.pickerChosen.filter((item) => item !== id) : [...this.pickerChosen, id];
      if (this.pickerChosen.length === 0) {
        this.pickerPreview = null;
      } else if (this.pickerChosen.length === 1 && this.pickerChosen[0] === id) {
        this.previewPicked(id);
      }
    },

    /** Who gains or loses access, read on the first creation chosen: they all go to the same place. */
    previewPicked(id) {
      this.pickerPreview = null;
      api.post(`/access/library_item/${id}/move-preview`, { folder_id: this.folder.id }, { errorHandler: false })
        .then((response) => {
          if (this.pickerChosen[0] === id) this.pickerPreview = response.data;
        })
        .catch(() => {});
    },

    pickerSummary() {
      return this.pickerPreview ? accessSummary(this.pickerPreview) : '';
    },

    pickerButton() {
      const count = this.pickerChosen.length;

      return count > 1 ? __('File :count creations').replace(':count', count) : __('File it here');
    },

    async filePicked() {
      const ids = [...this.pickerChosen];
      if (!ids.length || this.pickerBusy) return;
      this.pickerBusy = true;
      let filed = 0;
      for (const id of ids) {
        try {
          const preview = (await api.post(`/access/library_item/${id}/move-preview`, { folder_id: this.folder.id }, { errorHandler: false })).data;
          await api.post(`/access/library_item/${id}/move`, { folder_id: this.folder.id, fingerprint: preview.fingerprint }, { errorHandler: false });
          filed += 1;
        } catch {
          // The others still go; the count says how many did.
        }
      }
      this.pickerBusy = false;
      window.modal.close('project-picker');
      await this.fetchFiledItems();
      if (filed === ids.length) {
        toast.success(filed === 1 ? __('1 creation filed here.') : __(':count creations filed here.').replace(':count', filed));
      } else {
        toast.error(__(':done of :total filed. Access changed in the meantime, or the move was refused.')
          .replace(':done', filed).replace(':total', ids.length));
      }
    },
  };
}
