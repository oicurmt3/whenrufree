/**
 * save-kit.js - Copy, share, email, download and poster for a calendar link.
 * Used by the create page (index.js) and the profile page (account.js). Load it after
 * emoji.js and before the page script, which must define showToast(message).
 * meta: { token, title, url?, hub_title?, access_emoji?, access_hub?, booking?, created_at? }
 */
'use strict';

function toPlainAscii(str) {
  return String(str ?? '')
    .replace(/\u2014/g, '-')
    .replace(/\u2013/g, '-')
    .replace(/[\u2018\u2019]/g, "'")
    .replace(/[\u201C\u201D]/g, '"')
    .replace(/\u2026/g, '...')
    .replace(/\u00A0/g, ' ');
}

// -------------------------
// Calendar Save Kit
// -------------------------

const calendarSaveKit = {
  buildCalendarUrl(token) {
    return new URL(`calendar.html?c=${encodeURIComponent(token)}`, window.location.href).href;
  },

  buildGoCalendarUrl(token) {
    return new URL(`go/?c=${encodeURIComponent(token)}`, window.location.href).href;
  },

  sanitiseFilename(title) {
    const s = (title || 'Calendar').replace(/[^a-zA-Z0-9 _-]/g, '').trim().replace(/\s+/g, '-');
    return (s || 'Calendar').substring(0, 40);
  },

  /** Created date for the poster and text file: the server's "YYYY-MM-DD ...", else today. */
  formatDateForFile(created) {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(created || ''));
    const date = m ? new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3])) : new Date();
    return date.toLocaleDateString('en-AU', {
      day: 'numeric', month: 'long', year: 'numeric'
    });
  },

  /** "Emoji: ..." line when the calendar has its own emoji or uses its Hub's, else ''. */
  emojiLine(meta) {
    return window.AccessEmoji ? AccessEmoji.shareLine(meta.access_emoji, meta.access_hub === true) : '';
  },

  /** Link for the clipboard, with the emoji on the next line when there is one. */
  buildCopyText(meta) {
    const url = meta.url || this.buildCalendarUrl(meta.token);
    const line = this.emojiLine(meta);
    return line ? `${url}\n${line}` : url;
  },

  buildCalendarDetailsText(meta) {
    const url = meta.url || this.buildCalendarUrl(meta.token);
    const goUrl = this.buildGoCalendarUrl(meta.token);
    const title = toPlainAscii(meta.title || 'When RU Free');
    const emojiLine = this.emojiLine(meta);
    const lines = [
      'When RU Free - Calendar details',
      `Created: ${this.formatDateForFile(meta.created_at)}`,
      '',
      `Calendar title:  ${title}`,
      `Calendar link:   ${url}`,
      `Calendar code:   ${meta.token}`,
      ...(emojiLine ? [emojiLine, '(Pick this emoji before the calendar opens.)'] : []),
      ''
    ];
    if (meta.hub_title) {
      lines.push(`Part of Hub:       ${toPlainAscii(meta.hub_title)}`);
      lines.push('');
    }
    lines.push(
      'Go page (enter code if you lose the full link):',
      goUrl,
      '',
      'INSTRUCTIONS',
      meta.booking
        ? '- Share the calendar link with participants so they can sign in, join and book a slot.'
        : '- Share the calendar link with participants so they can sign in, join and mark availability.',
      '- Bookmark this link. While signed in, you can also find it on your profile page.',
      emojiLine
        ? '- People need to sign in, have the link and pick the emoji to open this calendar.'
        : '- Anyone who signs in with the link can view and join this calendar.',
      '',
      window.location.origin
    );
    return lines.join('\n');
  },

  downloadCalendarDetailsTxt(meta) {
    const content = this.buildCalendarDetailsText(meta);
    const blob = new Blob([content], { type: 'text/plain;charset=utf-8' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `WhenRUFree-Calendar-${this.sanitiseFilename(meta.title)}.txt`;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    URL.revokeObjectURL(a.href);
  },

  async copyCalendarUrl(url) {
    try {
      await navigator.clipboard.writeText(url);
      showToast('Link copied to clipboard');
      return true;
    } catch (e) {
      return false;
    }
  },

  buildEmailContent(meta) {
    const url = meta.url || this.buildCalendarUrl(meta.token);
    const goUrl = this.buildGoCalendarUrl(meta.token);
    const title = toPlainAscii(meta.title || 'When RU Free');
    const subject = `When RU Free: ${title}`;
    const emojiLine = this.emojiLine(meta);
    const body = [
      meta.booking
        ? 'Save this calendar link for our booking calendar:'
        : 'Save this calendar link for our group availability poll:',
      '',
      url,
      '',
      `Calendar code: ${meta.token}`,
      ...(emojiLine ? [emojiLine, '(Pick this emoji before the calendar opens.)'] : []),
      '',
      'If you lose the full link, enter the code on the Go page:',
      goUrl,
      '',
      'Sign in with the same account to manage the calendar.',
      '',
      meta.booking
        ? 'Share this link with participants so they can book a slot.'
        : 'Share this link with participants so they can mark their availability.'
    ];
    return { subject, body };
  },

  emailCalendarLink(meta) {
    const { subject, body } = this.buildEmailContent(meta);
    window.location.href = `mailto:?subject=${encodeURIComponent(subject)}&body=${encodeURIComponent(body)}`;
  },

  async shareCalendarLink(meta) {
    const url = meta.url || this.buildCalendarUrl(meta.token);
    const title = toPlainAscii(meta.title || 'When RU Free');
    const shareTitle = `${title} - When RU Free`;
    const emojiLine = this.emojiLine(meta);
    const shareText = (meta.booking
      ? `Use this link to book a slot for ${title}: ${url}`
      : `Use this link to mark your availability for ${title}: ${url}`)
      + (emojiLine ? `\n${emojiLine}` : '');
    try {
      if (navigator.share) {
        await navigator.share({ title: shareTitle, text: shareText });
        return;
      }
    } catch (e) { /* cancelled */ }
    const ok = await this.copyCalendarUrl(shareText);
    if (!ok) showToast('Share not available - use Copy link');
  },

  buildCalendarPosterHtml(meta, options = {}) {
    const { showToolbar = false } = options;
    const url = meta.url || this.buildCalendarUrl(meta.token);
    const title = toPlainAscii(meta.title || 'When RU Free');
    const token = meta.token || '';
    const siteUrl = 'https://whenrufree.net';
    const esc = s => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    const created = this.formatDateForFile(meta.created_at);
    const hasOwnEmoji = !!window.AccessEmoji && AccessEmoji.valid(meta.access_emoji);
    const emojiHtml = hasOwnEmoji
      ? `<div class="emoji-block"><div class="code-label">Calendar emoji</div><div class="emoji-glyph">${esc(AccessEmoji.glyph(meta.access_emoji))}</div><div class="emoji-name">${esc(AccessEmoji.name(meta.access_emoji))}</div><p class="emoji-note">Pick this emoji when the calendar asks for it.</p></div>`
      : (meta.access_hub === true
        ? `<div class="emoji-block"><div class="code-label">Emoji</div><p class="emoji-note">Pick the Hub's emoji when the calendar asks for it.</p></div>`
        : '');

    const toolbarHtml = showToolbar ? `
  <div class="toolbar no-print">
    <span class="toolbar-label">Calendar poster</span>
    <div class="toolbar-actions">
      <button type="button" id="posterCopyCodeBtn" class="tb-btn">Copy code</button>
      <button type="button" id="posterCopyLinkBtn" class="tb-btn">Copy link</button>
      <button type="button" id="posterPrintBtn" class="tb-btn tb-btn-primary">Print</button>
    </div>
  </div>` : '';

    const posterOrigin = window.location.origin;
    const onloadScript = showToolbar
      ? `<script src="${esc(posterOrigin)}/poster.js"><\/script>`
      : '';
    const posterData = showToolbar
      ? ` data-copy-link="${esc(this.buildCopyText(meta))}" data-copy-code="${esc(token)}"`
      : '';

    return `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>When RU Free - ${esc(title)}</title>
<style>
  *{box-sizing:border-box;margin:0;padding:0;}
  body{
    font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif;
    background:linear-gradient(145deg,#e8eaf6 0%,#f5f5f5 45%,#eceff1 100%);
    color:#333;min-height:100vh;padding:20px;
  }
  .page-wrap{max-width:760px;margin:0 auto;display:flex;flex-direction:column;gap:16px;}
  .toolbar{
    display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;
    background:#fff;border:1px solid #c5cae9;border-radius:10px;
    padding:12px 16px;box-shadow:0 4px 16px rgba(63,81,181,0.1);
  }
  .toolbar-label{font-weight:700;color:#283593;font-size:0.95rem;}
  .toolbar-actions{display:flex;flex-wrap:wrap;gap:8px;}
  .tb-btn{padding:9px 14px;border:1px solid #ccc;background:#fff;border-radius:6px;font-weight:600;font-size:0.88rem;cursor:pointer;min-height:40px;}
  .tb-btn:hover{background:#f5f5f5;}
  .tb-btn-primary{background:#880000;color:#fff;border-color:#880000;}
  .tb-btn-primary:hover{background:#6d0000;}
  .poster{background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 16px 48px rgba(0,0,0,0.14);border:1px solid rgba(63,81,181,0.15);}
  .brand-header{background:linear-gradient(135deg,#3f51b5 0%,#283593 100%);color:#fff;padding:32px 28px 28px;text-align:center;position:relative;}
  .brand-header::after{content:'';position:absolute;bottom:0;left:0;right:0;height:4px;background:linear-gradient(90deg,#880000,#c62828,#880000);}
  .brand-badge{display:inline-block;background:rgba(255,255,255,0.15);border:1px solid rgba(255,255,255,0.35);border-radius:999px;padding:6px 14px;font-size:0.75rem;font-weight:700;letter-spacing:0.14em;text-transform:uppercase;margin-bottom:14px;}
  .brand-header .app-name{font-size:2.2rem;font-weight:800;letter-spacing:-0.02em;margin-bottom:8px;}
  .brand-header .tagline{font-size:1.05rem;opacity:0.94;font-weight:500;}
  .poster-body{padding:36px 32px 30px;text-align:center;}
  .cal-label{font-size:0.8rem;font-weight:700;text-transform:uppercase;letter-spacing:0.14em;color:#888;margin-bottom:8px;}
  .cal-name{font-size:1.75rem;font-weight:800;color:#222;margin-bottom:6px;line-height:1.25;}
  .cal-created{font-size:0.85rem;color:#888;margin-bottom:26px;}
  .code-block{background:linear-gradient(180deg,#fafafa 0%,#f0f0f0 100%);border:3px solid #3f51b5;border-radius:14px;padding:32px 24px 28px;margin:0 auto 26px;max-width:100%;box-shadow:0 8px 24px rgba(63,81,181,0.12),inset 0 1px 0 #fff;}
  .code-label{font-size:0.85rem;font-weight:700;text-transform:uppercase;letter-spacing:0.12em;color:#3f51b5;margin-bottom:14px;}
  .cal-code{font-family:Consolas,'Courier New',monospace;font-size:clamp(2.6rem,11vw,4.8rem);font-weight:800;letter-spacing:0.2em;color:#111;line-height:1.1;word-break:break-all;}
  .go-instruction{font-size:1.08rem;font-weight:600;color:#444;line-height:1.45;margin:0 auto 26px;max-width:520px;}
  .emoji-block{border:2px dashed #9fa8da;border-radius:14px;padding:18px 16px;margin:0 auto 26px;background:#f5f6fc;}
  .emoji-block .code-label{font-size:1.05rem;}
  .emoji-glyph{font-size:6.5rem;line-height:1.1;font-family:'Apple Color Emoji','Segoe UI Emoji','Noto Color Emoji',sans-serif;}
  .emoji-name{font-size:1.8rem;font-weight:800;color:#222;margin-top:4px;}
  .emoji-note{font-size:1.15rem;font-weight:600;color:#444;margin-top:8px;}
  .link-section{text-align:left;margin-top:4px;}
  .link-section p{font-size:0.92rem;color:#555;line-height:1.55;margin-bottom:10px;}
  .link-box{font-family:Consolas,'Courier New',monospace;font-size:0.84rem;background:#e8eaf6;border:1px solid #c5cae9;border-radius:8px;padding:14px 16px;word-break:break-all;color:#283593;}
  .promo{background:linear-gradient(135deg,#880000 0%,#6d0000 100%);color:#fff;padding:26px 32px;text-align:center;}
  .promo .site{font-size:1.45rem;font-weight:800;letter-spacing:0.02em;margin-bottom:8px;}
  .promo .pitch{font-size:0.98rem;opacity:0.96;line-height:1.45;}
  .promo .cta{font-size:0.84rem;margin-top:12px;opacity:0.88;padding-top:12px;border-top:1px solid rgba(255,255,255,0.25);}
  @page{margin:10mm;}
  @media print{
    body{background:#fff;padding:0;min-height:0;}
    .no-print{display:none !important;}
    .page-wrap{max-width:none;gap:0;}
    .poster{box-shadow:none;border-radius:0;border:none;break-inside:avoid;page-break-inside:avoid;}
    .brand-header,.promo,.code-block{-webkit-print-color-adjust:exact;print-color-adjust:exact;}
    .brand-header{padding:20px 24px 18px;}
    .brand-badge{margin-bottom:8px;}
    .poster-body{padding:22px 28px 18px;}
    .cal-created{margin-bottom:16px;}
    .code-block{padding:20px 20px 18px;margin-bottom:16px;}
    .cal-code{font-size:4.2rem;}
    .go-instruction{margin-bottom:16px;}
    .emoji-block{padding:12px 16px;margin-bottom:16px;}
    .emoji-glyph{font-size:5.5rem;}
    .promo{padding:16px 28px;}
    .promo .cta{margin-top:8px;padding-top:8px;}
  }
</style>
</head>
<body${posterData}>
  <div class="page-wrap">
    ${toolbarHtml}
    <div class="poster">
      <div class="brand-header">
        <div class="brand-badge">whenrufree.net</div>
        <div class="app-name">When RU Free?</div>
        <div class="tagline">${meta.booking ? 'Book a Slot' : 'Group Availability Calendar'}</div>
      </div>
      <div class="poster-body">
        <div class="cal-label">Your calendar</div>
        <div class="cal-name">${esc(title)}</div>
        <div class="cal-created">Created ${esc(created)}</div>
        <div class="code-block">
          <div class="code-label">Calendar code</div>
          <div class="cal-code">${esc(token)}</div>
        </div>
        <p class="go-instruction">Go to whenrufree.net/go and enter this calendar code</p>
        ${emojiHtml}
        <div class="link-section">
          <p><strong>Full link</strong> - share with your group:</p>
          <div class="link-box">${esc(url)}</div>
        </div>
      </div>
      <div class="promo">
        <div class="site">${esc(siteUrl)}</div>
        <div class="pitch">Find a time when everyone in your group is available.<br>Free shared calendars for clubs, teams, and events.</div>
        <div class="cta">Created with When RU Free - whenrufree.net</div>
      </div>
    </div>
  </div>
  ${onloadScript}
</body>
</html>`;
  },

  openCalendarPosterPopup(meta) {
    const html = this.buildCalendarPosterHtml(meta, { showToolbar: true });
    const blob = new Blob([html], { type: 'text/html;charset=utf-8' });
    const blobUrl = URL.createObjectURL(blob);
    // Not 'noopener': that makes window.open return null even when the poster opened
    const w = window.open(blobUrl, '_blank', 'width=920,height=900');
    if (!w) {
      URL.revokeObjectURL(blobUrl);
      showToast('Allow pop-ups to open poster');
      return;
    }
    w.opener = null;
    setTimeout(() => URL.revokeObjectURL(blobUrl), 60000);
  }
};
