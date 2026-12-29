/**
 * export.js - Downloads organisers' results as a spreadsheet (POST export_results, includes/export.php).
 * Used by the profile, calendar and Hub pages.
 */
(function () {
  'use strict';

  const DISCLAIMER = "WhenRUFree doesn't keep backups for you. Keep your own copy of anything important.";
  const APP_NOTE = 'To export results, open whenrufree.net in your web browser.';
  let busy = false;

  /**
   * @param {HTMLButtonElement} btn
   * @param {'calendar'|'hub'|'all'} scope
   * @param {string} [token] calendar or hub token
   */
  async function download(btn, scope, token) {
    if (Account.inApp()) { Account.toast(APP_NOTE); return; }
    if (busy) return;
    busy = true;
    const body = { scope };
    if (scope !== 'all') body[scope] = token;
    btn.disabled = true;
    btn.setAttribute('aria-busy', 'true');
    try {
      const r = await Account.postJson('export_results', body);
      if (!r.ok || r.data.status !== 'success') {
        if (!Account.handleApiError(r.data)) Account.toast(r.data.message || 'Could not export results. Please try again.');
        return;
      }
      const url = URL.createObjectURL(new Blob([r.data.csv], { type: 'text/csv;charset=utf-8' }));
      const a = document.createElement('a');
      a.href = url;
      a.download = r.data.filename || 'results.csv';
      document.body.appendChild(a);
      a.click();
      a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 60000);
      const n = r.data.skipped || 0;
      if (n > 0) Account.toast(`${n} calendar${n === 1 ? '' : 's'} made by someone else ${n === 1 ? 'was' : 'were'} left out.`);
    } catch (e) {
      Account.toast('Could not export results. Please try again.');
    } finally {
      busy = false;
      btn.disabled = false;
      btn.removeAttribute('aria-busy');
    }
  }

  window.ResultsExport = { DISCLAIMER, APP_NOTE, download };
})();
