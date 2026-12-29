/**
 * calendar-users.js - Calendar page people: meta load, your name (signed-in account), people modal, submit/user UI, Hub bar, settings, join/rename, claiming an old PIN name.
 * Classic script sharing global scope. Load order: passkey.js, account-core.js, emoji.js, calendar-core.js, calendar-users.js, calendar-grid.js, calendar-rank.js, calendar-booking.js, calendar-main.js.
 */
'use strict';

/*** Load meta incl. slots and date range */
async function loadCalendarMeta(){
  const pageUrl = new URL(window.location.href);
  const metaParams = {};
  if (pageUrl.searchParams.get('from_hub') === '1') {
    metaParams.from_hub = '1';
    const hubTok = pageUrl.searchParams.get('g');
    if (hubTok) metaParams.g = hubTok;
  }
  const meta = await apiGet('calendar_meta', metaParams);
  if(meta.status==='success' && meta.calendar){
    const t=(meta.calendar.title??'').toString().trim();
    const cat=meta.calendar.category ?? 'groups';
    state.calendarTitle=t;
    state.calendarCategories=parseCategories(cat);
    state.accessAvailable = meta.calendar.access?.available === true;
    state.account = meta.account || { profile_name: '', me: null, claimable: false };
    applyMe(state.account.me);
    setCalendarHeading(t, cat);
    const slots = Array.isArray(meta.calendar.slots) ? meta.calendar.slots : null;
    if(slots && slots.length){ TIME_SLOTS = slots.map(s=>({id:s, label:s})); }

    // Booking mode must be known before the legend is drawn
    const cap = parseInt(meta.calendar.slot_capacity, 10);
    const per = parseInt(meta.calendar.max_per_user, 10);
    state.booking = cap >= 1
      ? {
          capacity: cap,
          perUser: per >= 1 ? per : null,
          perUserTotal: per >= 1 && meta.calendar.per_user_total === true,
          closed: meta.calendar.bookings_closed === true,
          partialLabel: bookingStateName(meta.calendar.partial_label, 'Partly booked'),
          fullLabel: bookingStateName(meta.calendar.full_label, 'Full')
        }
      : null;
    if(state.booking){
      applyBookingColors(meta.calendar.partial_color, meta.calendar.full_color);
      applyBookingChrome();
    }

    // Custom status options (1..5). Falls back to defaults if absent/invalid.
    applyStatusOptions(meta.calendar.statuses ?? null);
    state.startDate = meta.calendar.start_date ?? null;
    state.endDate = meta.calendar.end_date ?? null;
    state.maxEndDate = meta.calendar.max_end_date ?? null;
    state.plan = meta.calendar.plan ?? null;
    state.finished = meta.calendar.finished === true;
    state.finishedBefore = meta.calendar.finished_before ?? null;
    state.canExport = meta.calendar.can_export === true;

    // FIX: coerce exclude_weekends correctly (PHP may send "0"/"1" as strings)
    const exw = meta.calendar.exclude_weekends;
    state.excludeWeekends = (exw === 1 || exw === '1' || exw === true);

    // Date filter mode and selected dates
    const dfm = (meta.calendar.date_filter_mode || 'all').toString();
    state.dateFilterMode = ['all', 'only', 'except'].includes(dfm) ? dfm : 'all';
    state.dateFilterDates = Array.isArray(meta.calendar.date_filter_dates)
      ? meta.calendar.date_filter_dates.filter(d => /^\d{4}-\d{2}-\d{2}$/.test(d))
      : [];
    state.dateFilterDirty = false;

    // Privacy mode: 0=open, 1=hidden, 2=blind
    const priv = meta.calendar.is_private;
    if (priv === 2 || priv === '2') {
      state.privacyMode = 'blind';
    } else if (priv === 1 || priv === '1') {
      state.privacyMode = 'hidden';
    } else {
      state.privacyMode = 'open';
    }
    // Private names (Blind, or Hidden unless the organiser showed who has joined); set at creation
    state.namesPrivate = meta.calendar.names_private === true;
    state.organiserMarks = meta.calendar.organiser_marks !== false;
    state.organiserMarksAvailable = meta.calendar.organiser_marks_available === true;
    // Colour of Slots nobody has answered yet (migrations/012); null = the default light grey
    state.nullColor = typeof meta.calendar.null_color === 'string' ? meta.calendar.null_color : null;
    applyNullColor(state.nullColor);
    // Option all Slots begin with (migrations/013); 0 = none, so Slots start un-answered
    state.defaultStatus = Number.isInteger(meta.calendar.default_status) ? meta.calendar.default_status : 0;
    // Blocking can offer a report once the reports table exists (migrations/011)
    state.reportsAvailable = meta.calendar.reports_available === true;
    state.reportReasons = meta.calendar.report_reasons && typeof meta.calendar.report_reasons === 'object'
      ? meta.calendar.report_reasons : null;
    // Reports waiting for this calendar's organiser (0 for everyone else)
    state.openReports = Number(meta.calendar.open_reports) || 0;
    updateReportsButton();
    updatePrivacyIndicator();

    // Rank sort order: 'score' (default) or 'date' (chronological)
    const rso = (meta.calendar.rank_sort_order || 'score').toString();
    state.rankSortOrder = (rso === 'date') ? 'date' : 'score';
    updateSortToggleUI();

    // Organiser message and max length (limit defined server-side)
    state.organiserMessage = (meta.calendar.organiser_message || '').toString().trim();
    const msgMax = parseInt(meta.calendar.organiser_message_max, 10);
    if(msgMax > 0) state.organiserMessageMax = msgMax;
    updateOrganiserMessageUI();

    // Chosen (locked-in) date+slot: null if calendar is still open
    state.chosenDate = meta.calendar.chosen_date || null;
    state.chosenSlot = meta.calendar.chosen_slot || null;

    // Hub membership breadcrumb
    state.hubGroup = (meta.calendar.group && meta.calendar.group.token)
      ? { token: meta.calendar.group.token, title: meta.calendar.group.title || 'Hub' }
      : null;
    updateHubBarUI();

    if(state.startDate && state.endDate){
      els.monthLabel.textContent = formatDateRange(state.startDate, state.endDate);
    }
    // Toggle grid class to switch to 5 columns only when excluding weekends
    if (state.excludeWeekends) {
      els.calendarGrid.classList.add('weekdays-only');
    } else {
      els.calendarGrid.classList.remove('weekdays-only');
    }
  }
}

/**
 * Makes the signed-in account's name on this calendar the current user (or clears it).
 * @param {{id:number, display_name:string, role:string, name_custom:boolean}|null} me
 */
function applyMe(me){
  state.auth = new Map();
  if(!me){
    state.currentUserId = null;
    state.currentUserName = '';
    state.currentUserRole = null;
    state.nameCustom = false;
    return;
  }
  const id = Number(me.id);
  state.currentUserId = id;
  state.currentUserName = me.role === 'admin' ? `${me.display_name} (organiser)` : me.display_name;
  state.currentUserRole = me.role;
  state.nameCustom = me.name_custom === true;
  state.auth.set(id, { token: true, role: me.role });
}

/** Opens the Join window when you have no name on this calendar yet. */
function promptJoin(){
  if(state.currentUserId) return;
  openUserModal('add');
}

/*** Users include role; the organiser first with "(organiser)" */
async function loadUsers(){
  const data = await apiGet('users');
  if(data.status!=='success') throw new Error('Failed to load users');
  state.users = (data.users??[]).map(u => ({
    id:Number(u.id), display_name:u.display_name, role:(u.role??'member'), mine:u.mine === true, claimable:u.claimable === true,
    blocked:u.blocked === true
  }));
  // Private names: the list only has you, the organisers and old names; total counts everyone
  state.usersTotal = Number.isInteger(data.total) ? data.total : state.users.length;
  state.namesHidden = data.names_hidden === true;
  // organiser first
  state.users.sort((a,b)=> (a.role==='admin'? -1:0) + (b.role==='admin'? 1:0));
  // Cache the organiser's user ID for organiser dots
  const admin = state.users.find(u => u.role === 'admin');
  state.adminUserId = admin ? admin.id : null;
  // Keep the read-only view only while that person can still be viewed
  if(state.viewUserId){
    const viewed = state.users.find(u => u.id === state.viewUserId);
    if(canViewUser(viewed)) setViewBarText(viewed);
    else closeUserView();
  }
}

/*** Read-only view of someone else's calendar (People list) */
function setViewBarText(u){
  const text = document.getElementById('viewBarText');
  const name = document.createElement('b');
  name.textContent = u.display_name;
  text.textContent = '';
  text.append('Viewing ', name);
  // The hint only applies once you have a name here, otherwise there is no edge to compare
  const hint = document.getElementById('viewBarHint');
  if(hint) hint.hidden = !state.currentUserId;
}

function openUserView(u){
  if(!canViewUser(u)) return;
  state.viewUserId = u.id;
  setViewBarText(u);
  document.getElementById('viewBar').hidden = false;
  const section = document.querySelector('.calendar-section');
  section.classList.add('is-viewing');
  refreshCalendarValues();
  section.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function closeUserView(){
  if(!state.viewUserId) return;
  state.viewUserId = null;
  document.getElementById('viewBar').hidden = true;
  document.querySelector('.calendar-section').classList.remove('is-viewing');
  refreshCalendarValues();
}

/*** Header state for your name here: People button tooltip, organiser marker, join banner */
function updateCurrentUserDisplay(){
  const u = state.currentUserId ? state.users.find(x => x.id === state.currentUserId) : null;
  if(u){
    const displayText = u.role === 'admin' ? `${u.display_name} (organiser)` : u.display_name;
    els.userSelectBtn.classList.add('has-user');
    els.userSelectBtn.title = `People and your name (${displayText})`;
  } else {
    els.userSelectBtn.classList.remove('has-user');
    els.userSelectBtn.title = 'People';
  }
  markBadgeOrganiser(!!u && u.role === 'admin');
  // Join banner until you have a name here
  els.nameBanner.style.display = state.currentUserId ? 'none' : '';
  if(isCalendarFinished() && !state.currentUserId){
    els.nameBanner.querySelector('h3').textContent = 'You can still join';
    els.nameBanner.querySelector('p').textContent = 'This calendar has finished, and joining adds it to your profile.';
  }
}

/** Account badge: organiser icon and tint while you organise this calendar. */
function markBadgeOrganiser(isOrganiser){
  const badge = els.accountBadge && els.accountBadge.querySelector('.acct-badge');
  if(!badge) return;
  if(badge.dataset.label === undefined) badge.dataset.label = badge.getAttribute('aria-label') || '';
  badge.classList.toggle('is-organiser', isOrganiser);
  const icon = badge.querySelector('.material-symbols-outlined');
  if(icon) icon.textContent = isOrganiser ? 'admin_panel_settings' : 'account_circle';
  badge.setAttribute('aria-label', badge.dataset.label + (isOrganiser ? ', organiser of this calendar' : ''));
  badge.title = isOrganiser
    ? "You're the organiser of this calendar. Tap for your profile, calendars and Hubs"
    : 'Your profile, calendars and Hubs';
}

/*** People modal: everyone on the calendar, your name first */
function populateUserSelectModal(){
  els.userSelectList.innerHTML = '';
  els.userSelectAddLink.style.display = state.currentUserId ? 'none' : '';
  const introText = document.getElementById('userSelectIntroText');
  if(state.namesHidden){
    const n = state.usersTotal;
    const verb = state.booking ? 'booked' : 'joined';
    introText.textContent = `Names are private on this calendar. ${n} ${n === 1 ? 'person has' : 'people have'} ${verb}.`;
  } else {
    introText.textContent = 'Everyone on this calendar.';
  }

  if(state.users.length === 0){
    const empty = document.createElement('div');
    empty.className = 'user-select-empty';
    empty.textContent = 'Nobody has joined yet.';
    els.userSelectList.appendChild(empty);
    return;
  }

  const isOrganiser = isCurrentUserOrganiser();
  const canClaim = !state.currentUserId;

  // You first, then the organiser, then alphabetical
  const sortedUsers = [...state.users].sort((a, b) => {
    if(a.mine !== b.mine) return a.mine ? -1 : 1;
    if(a.role === 'admin' && b.role !== 'admin') return -1;
    if(a.role !== 'admin' && b.role === 'admin') return 1;
    return (a.display_name || '').localeCompare(b.display_name || '');
  });

  for(const u of sortedUsers){
    const item = document.createElement('div');
    item.className = 'user-select-item';
    if(u.mine) item.classList.add('selected');
    if(u.blocked) item.classList.add('is-blocked');
    item.dataset.userId = u.id;

    const avatar = document.createElement('div');
    avatar.className = 'user-select-avatar';
    if(u.role === 'admin') avatar.classList.add('admin');
    avatar.textContent = (u.display_name || '?').charAt(0).toUpperCase();

    const info = document.createElement('div');
    info.className = 'user-select-info';
    const name = document.createElement('div');
    name.className = 'user-select-name';
    name.textContent = u.mine ? `${u.display_name} (you)` : u.display_name;
    info.appendChild(name);

    const canView = canViewUser(u);
    const roleText = u.role === 'admin' ? 'Organiser' : (u.blocked ? 'Blocked' : '');
    const claimText = canClaim && u.claimable ? 'Yours from before? Tap to claim it' : '';
    const viewing = canView && u.id === state.viewUserId;
    const viewText = viewing ? 'Showing' : '';
    if(roleText || claimText || viewText){
      const role = document.createElement('div');
      role.className = 'user-select-role';
      role.textContent = [roleText, claimText, viewText].filter(Boolean).join(' - ');
      info.appendChild(role);
    }

    item.appendChild(avatar);
    item.appendChild(info);

    if(u.mine){
      const editBtn = document.createElement('button');
      editBtn.className = 'user-select-edit';
      editBtn.type = 'button';
      editBtn.title = 'Change your name on this calendar';
      editBtn.setAttribute('aria-label', editBtn.title);
      editBtn.innerHTML = '<span class="material-symbols-outlined" aria-hidden="true">person_edit</span>';
      editBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        closeUserSelectModal();
        openUserModal('rename');
      });
      item.appendChild(editBtn);
    } else if(canView){
      const viewBtn = document.createElement('button');
      viewBtn.className = 'user-select-view' + (viewing ? ' is-on' : '');
      viewBtn.type = 'button';
      viewBtn.title = (viewing ? 'Hide ' : 'Show ') + u.display_name + "'s Slots";
      viewBtn.setAttribute('aria-label', viewBtn.title);
      viewBtn.setAttribute('aria-pressed', viewing ? 'true' : 'false');
      viewBtn.innerHTML = `<span class="material-symbols-outlined" aria-hidden="true">${viewing ? 'visibility_off' : 'visibility'}</span>`;
      viewBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        toggleUserView(u);
      });
      item.appendChild(viewBtn);
    }

    // Organiser: one control for everything about this person (block / unblock, delete, report)
    if(isOrganiser && u.role !== 'admin'){
      const manageBtn = document.createElement('button');
      manageBtn.className = 'user-select-manage';
      manageBtn.type = 'button';
      manageBtn.title = 'Manage ' + u.display_name;
      manageBtn.setAttribute('aria-label', manageBtn.title);
      manageBtn.innerHTML = '<span class="material-symbols-outlined" aria-hidden="true">more_vert</span>';
      manageBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        openManageModal(u);
      });
      item.appendChild(manageBtn);
    }

    // Everyone else: report a person they can see. Reports about the organiser go to the WhenRUFree
    // admin, so this is offered on the organiser's row too (including on Blind calendars, where
    // the organisers are the only other people a member can see).
    if(canReportUser(u, isOrganiser)){
      const reportBtn = document.createElement('button');
      reportBtn.className = 'user-select-report';
      reportBtn.type = 'button';
      reportBtn.title = 'Report ' + u.display_name;
      reportBtn.setAttribute('aria-label', reportBtn.title);
      reportBtn.innerHTML = '<span class="material-symbols-outlined" aria-hidden="true">flag</span>';
      reportBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        openReportModal(u);
      });
      item.appendChild(reportBtn);
    }

    if(u.mine || (canClaim && u.claimable) || canView){
      item.classList.add('is-clickable');
      item.addEventListener('click', () => onUserSelectItemClick(u.id));
    }

    els.userSelectList.appendChild(item);
  }
}

function openUserSelectModal(){
  populateUserSelectModal();
  els.userSelectModal.classList.add('active');
}

/** After a change to who is in: reload people, answers and Best Match. */
async function refreshPeopleAndViews(){
  await loadUsers();
  populateUserSelectModal();
  await ensureDateRangeLoaded();
  renderDateRangeSkeleton();
  refreshCalendarValues();
  renderRankings();
}

// -------------------------
// Manage one person (organiser): block / unblock, delete, report
// -------------------------

/**
 * Open the manage modal for one person. The toggle starts on their current status, so the hint
 * reads as a statement of where they stand and moving it is the change; delete and report are
 * opt-in extras.
 */
function openManageModal(u){
  if(!els.manageUserModal) return;
  state.manage = {
    user: u,
    currentBlocked: u.blocked === true,
    blocked: u.blocked === true ? 1 : 0, // Starts on their current status
    delete: false,
    reason: '',
    details: '',
  };
  const name = u.display_name;
  els.manageUserTitle.textContent = `Manage ${name}`;
  els.manageUserText.textContent = `Block or unblock ${name}, delete them from this calendar, or report them to the WhenRUFree admin. You can combine these.`;
  els.manageDelete.checked = false;
  els.manageReason.value = '';
  els.manageDetails.value = '';
  els.manageUserError.textContent = '';

  // Reporting only exists once migrations/011 has been applied
  const reportable = state.reportsAvailable === true;
  els.manageReportRow.hidden = !reportable;
  els.manageReportFields.hidden = !reportable;
  els.manageReportNone.hidden = reportable;
  if(reportable) fillManageReasons();

  setManageBlock(u.blocked ? 1 : 0);
  updateManageState();
  els.manageUserModal.classList.add('active');
  els.manageUserCancel.focus();
}

function closeManageModal(){
  if(els.manageUserModal) els.manageUserModal.classList.remove('active');
  state.manage = null;
}

/** Two-way toggle: the button you press is the status that will be applied. */
function setManageBlock(value){
  const v = Number(value) === 1 ? 1 : 0;
  if(state.manage) state.manage.blocked = v;
  els.manageBlockToggle.querySelectorAll('.block-mode').forEach(b => {
    const on = Number(b.dataset.blocked) === v;
    b.classList.toggle('active', on);
    b.setAttribute('aria-checked', on ? 'true' : 'false');
  });
  updateManageState();
}

/** Reason options come from the server (includes/reports.php) so both sides agree. */
function fillManageReasons(){
  const sel = els.manageReason;
  if(!sel || sel.dataset.filled === '1') return;
  sel.textContent = '';
  const none = document.createElement('option');
  none.value = '';
  none.textContent = 'No report';
  sel.appendChild(none);
  const reasons = state.reportReasons;
  const entries = reasons && typeof reasons === 'object' ? Object.entries(reasons) : [];
  for(const [key, label] of entries){
    const o = document.createElement('option');
    o.value = key;
    o.textContent = String(label);
    sel.appendChild(o);
  }
  sel.dataset.filled = '1';
}

/**
 * Reflect the choices. Block and Delete are independent, so the toggle stays live even when
 * deleting (a change of mind is one tap away). The toggle opens on the person's current status,
 * so Confirm lights up once something would actually happen: a delete, a report, or a block
 * choice that differs from where they stand. The line under the toggle names the selected status.
 */
function updateManageState(){
  const m = state.manage;
  if(!m) return;
  const name = m.user.display_name;
  els.manageBlockHint.textContent = m.blocked === 1
    ? `${name} is blocked and their answers are hidden.`
    : `${name} can use this calendar as normal.`;
  els.manageDeleteHint.hidden = !m.delete;
  const currentAsInt = m.currentBlocked ? 1 : 0;
  const changes = m.delete || m.reason !== '' || m.blocked !== currentAsInt;
  els.manageUserConfirm.disabled = !changes;
  els.manageUserConfirm.classList.toggle('btn-danger', m.delete);
  els.manageUserConfirm.classList.toggle('btn-confirm', !m.delete);
}

/**
 * Plain sentences for the review popup: only what will actually happen. Delete wins over block,
 * because a deleted person has no row left to block, and the block line only appears when their
 * access really changes.
 */
function manageChoiceLines(){
  const m = state.manage;
  if(!m) return [];
  const name = m.user.display_name;
  const lines = [];
  if(m.delete){
    lines.push({ danger: true, text: `Delete: Permanently remove ${name} and their answers.` });
  } else if(m.blocked !== (m.currentBlocked ? 1 : 0)){
    if(m.blocked === 1){
      lines.push({ text: `Block: ${name} is blocked from this calendar and their answers are hidden. You can Unblock them.` });
    } else {
      lines.push({ text: `Unblock: ${name} can open this calendar again.` });
    }
  }
  if(m.reason !== ''){
    const label = (state.reportReasons && state.reportReasons[m.reason]) || m.reason;
    lines.push({ text: `Report to the WhenRUFree admin: ${label}${m.details ? ` - "${m.details}"` : ''}` });
  }
  return lines;
}

/** Second level: show the choices before anything is applied. */
function openConfirmChoices(){
  const m = state.manage;
  if(!m) return;
  els.choiceList.textContent = '';
  for(const line of manageChoiceLines()){
    const li = document.createElement('li');
    li.className = line.danger ? 'choice-item choice-danger' : 'choice-item';
    li.textContent = line.text;
    els.choiceList.appendChild(li);
  }
  els.choiceError.textContent = '';
  els.choiceApply.classList.toggle('btn-danger', m.delete);
  els.choiceApply.classList.toggle('btn-confirm', !m.delete);
  els.choiceModal.classList.add('active');
  els.choiceBack.focus();
}

/** Back returns to the manage modal with every choice still in place. */
function closeConfirmChoices(){
  if(els.choiceModal) els.choiceModal.classList.remove('active');
}

/**
 * Apply the choices in one call. The server writes the report first, then the block, then the
 * delete (which removes the row). A failure keeps the popup open so nothing is half-guessed.
 */
async function applyManageChoices(){
  const m = state.manage;
  if(!m) return;
  const btn = els.choiceApply;
  btn.disabled = true;
  els.choiceError.textContent = '';
  try{
    const body = { user_id: m.user.id };
    if(m.delete) body.delete = 1;
    else body.blocked = m.blocked;
    if(m.reason !== ''){
      body.report_reason = m.reason;
      if(m.details) body.report_details = m.details;
    }
    const res = await apiPost('manage_calendar_user', body);
    if(res.status !== 'success'){
      els.choiceError.textContent = res.message || 'Could not save that.';
      return;
    }
    const name = m.user.display_name;
    const parts = [];
    if(res.deleted) parts.push('deleted');
    else if(res.blocked !== m.currentBlocked) parts.push(res.blocked ? 'blocked' : 'unblocked');
    if(res.reported) parts.push('reported');
    if(parts.length === 0) parts.push('left unchanged');
    closeConfirmChoices();
    closeManageModal();
    showToast(`${name} ${parts.join(' and ')}`);
    await refreshPeopleAndViews();
  } catch(e){
    console.error('Error managing person:', e);
    els.choiceError.textContent = 'Could not save that.';
  } finally {
    btn.disabled = false;
  }
}

function closeUserSelectModal(){
  els.userSelectModal.classList.remove('active');
}

// -------------------------
// Report a person (everyone): member-to-member goes to the organiser, anything involving the
// organiser goes to the WhenRUFree admin
// -------------------------

/** Whether this row offers Report: anyone you can see, except yourself and an unclaimed old name. */
function canReportUser(u, isOrganiser){
  if(state.reportsAvailable !== true) return false;
  if(!u || u.mine || u.claimable) return false;
  if(isOrganiser) return false; // the organiser uses Manage on that row instead
  return true;
}

/** Reasons come from the server (includes/reports.php) so both sides agree. */
function fillReportReasons(){
  const sel = els.reportReason;
  if(!sel) return;
  sel.textContent = '';
  const choose = document.createElement('option');
  choose.value = '';
  choose.textContent = 'Choose a reason';
  sel.appendChild(choose);
  const reasons = state.reportReasons;
  for(const [key, label] of (reasons && typeof reasons === 'object' ? Object.entries(reasons) : [])){
    const o = document.createElement('option');
    o.value = key;
    o.textContent = String(label);
    sel.appendChild(o);
  }
}

function openReportModal(u){
  if(!els.reportUserModal || !u) return;
  state.reportTarget = u;
  const aboutOrganiser = u.role === 'admin';
  els.reportUserTitle.textContent = `Report ${u.display_name}`;
  els.reportUserText.textContent = aboutOrganiser
    ? `Tell the WhenRUFree admin about the organiser of this calendar. The organiser does not see this report.`
    : `Tell the organiser about ${u.display_name}. The organiser decides what happens; ${u.display_name} will not be told who reported them.`;
  els.reportWhoSees.textContent = aboutOrganiser
    ? 'This report goes straight to the WhenRUFree admin, because an organiser cannot decide a complaint about themselves.'
    : 'This report goes to the organiser of this calendar.';
  fillReportReasons();
  els.reportReason.value = '';
  els.reportDetails.value = '';
  els.reportError.textContent = '';
  els.reportSend.disabled = true;
  els.reportUserModal.classList.add('active');
  els.reportReason.focus();
}

function closeReportModal(){
  if(els.reportUserModal) els.reportUserModal.classList.remove('active');
  state.reportTarget = null;
}

async function submitReport(){
  const u = state.reportTarget;
  if(!u) return;
  const reason = els.reportReason.value;
  if(!reason){
    els.reportError.textContent = 'Choose a reason for the report.';
    return;
  }
  els.reportError.textContent = '';
  els.reportSend.disabled = true;
  try{
    const body = { user_id: u.id, reason };
    const details = els.reportDetails.value.trim();
    if(details) body.details = details;
    const res = await apiPost('report_user', body);
    if(res.status !== 'success'){
      els.reportError.textContent = res.message || 'Could not send that report.';
      els.reportSend.disabled = false;
      return;
    }
    closeReportModal();
    showToast(res.message || 'Report sent');
  }catch(e){
    console.error('Error reporting person:', e);
    els.reportError.textContent = 'Could not send that report.';
  }finally{
    els.reportSend.disabled = false;
  }
}

// -------------------------
// Reports inbox (organiser only)
// -------------------------

/** Toolbar button and its count: organisers only, and only once the reports table exists. */
function updateReportsButton(){
  if(!els.reportsBtn) return;
  const isOrganiser = isCurrentUserOrganiser();
  const show = isOrganiser && state.reportsAvailable === true;
  els.reportsBtn.style.display = show ? 'inline-flex' : 'none';
  const n = Number(state.openReports) || 0;
  els.reportsBtnBadge.textContent = n > 99 ? '99+' : String(n);
  els.reportsBtnBadge.hidden = n === 0;
  els.reportsBtn.title = n ? `Reports (${n} waiting)` : 'Reports';
  els.reportsBtn.setAttribute('aria-label', els.reportsBtn.title);
}

function openReportsModal(){
  if(!els.reportsModal) return;
  els.reportsError.textContent = '';
  els.reportsModal.classList.add('active');
  loadCalendarReports();
}

function closeReportsModal(){
  if(els.reportsModal) els.reportsModal.classList.remove('active');
}

async function loadCalendarReports(){
  els.reportsList.textContent = '';
  els.reportsEmpty.hidden = true;
  els.reportsError.textContent = '';
  try{
    const data = await apiGet('calendar_reports');
    if(data.status !== 'success'){
      els.reportsError.textContent = data.message || 'Could not load the reports.';
      return;
    }
    if(!data.available){
      els.reportsError.textContent = 'Reports are not available yet. Run migrations/011 and 016.';
      return;
    }
    state.calendarReports = Array.isArray(data.reports) ? data.reports : [];
    state.openReports = Number(data.open) || 0;
    updateReportsButton();
    renderCalendarReports();
  }catch(e){
    console.error('Error loading reports:', e);
    els.reportsError.textContent = 'Could not load the reports.';
  }
}

function reportReasonLabel(key){
  return (state.reportReasons && state.reportReasons[key]) || String(key || 'Other');
}

/** "2026-10-17 11:05:00" -> "17 Oct 2026, 11:05". */
function reportWhen(value){
  const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(String(value || ''));
  if(!m) return '';
  const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
  return `${Number(m[3])} ${months[Number(m[2]) - 1]} ${m[1]}, ${m[4]}:${m[5]}`;
}

/** One entry per report, with the four things the organiser can do about it. */
function renderCalendarReports(){
  els.reportsList.textContent = '';
  const list = state.calendarReports;
  els.reportsEmpty.hidden = list.length > 0;
  for(const r of list){
    const item = document.createElement('div');
    item.className = 'report-item';

    const head = document.createElement('div');
    head.className = 'report-item-head';
    const who = document.createElement('span');
    const reporter = document.createElement('b');
    reporter.textContent = r.reporter_name || 'Someone';
    const target = document.createElement('b');
    target.textContent = r.display_name || 'someone';
    who.append(reporter, ' reported ', target);
    head.appendChild(who);
    const when = document.createElement('span');
    when.className = 'report-item-when';
    when.textContent = reportWhen(r.created_at);
    head.appendChild(when);
    item.appendChild(head);

    const reason = document.createElement('p');
    reason.className = 'report-item-reason';
    reason.textContent = reportReasonLabel(r.reason);
    item.appendChild(reason);

    if(r.details){
      const details = document.createElement('p');
      details.className = 'report-item-details';
      details.textContent = `"${r.details}"`;
      item.appendChild(details);
    }

    const actions = document.createElement('div');
    actions.className = 'report-item-actions';
    const add = (decision, label, cls) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = cls ? `btn btn-ghost btn-sm ${cls}` : 'btn btn-ghost btn-sm';
      b.dataset.decision = decision;
      b.dataset.reportId = String(r.id);
      b.textContent = label;
      actions.appendChild(b);
    };
    add('dismiss', 'Dismiss', 'report-dismiss');
    add('block', 'Block', '');
    add('remove', 'Remove', 'report-remove');
    add('escalate', 'Send to WhenRUFree admin', '');
    item.appendChild(actions);

    els.reportsList.appendChild(item);
  }
}

async function decideCalendarReport(reportId, decision, btn){
  const r = state.calendarReports.find(x => x.id === reportId);
  if(!r) return;
  const name = r.display_name || 'this person';
  let question = '';
  if(decision === 'dismiss') question = `Dismiss this report about ${name}?\n\nNothing happens to ${name} and ${r.reporter_name || 'the reporter'} is not told.`;
  else if(decision === 'block') question = `Block ${name}?\n\nThey can no longer open this calendar and their answers are hidden from views and Best Match. You can unblock them later.`;
  else if(decision === 'remove') question = `Remove ${name} from this calendar?\n\nTheir name and every answer they gave are deleted. This cannot be undone.`;
  else question = `Send this report about ${name} to the WhenRUFree admin?\n\nThe WhenRUFree admin decides it from now on.`;
  if(!confirm(question)) return;

  btn.disabled = true;
  els.reportsError.textContent = '';
  try{
    const res = await apiPost('decide_calendar_report', { report_id: reportId, decision });
    if(res.status !== 'success'){
      els.reportsError.textContent = res.message || 'Could not save that.';
      btn.disabled = false;
      return;
    }
    state.openReports = Number(res.open) || 0;
    updateReportsButton();
    await loadCalendarReports();
    if(decision === 'block' || decision === 'remove'){
      await refreshPeopleAndViews();
      showToast(decision === 'block' ? `${name} blocked` : `${name} removed`);
    } else if(decision === 'escalate'){
      showToast('Sent to the WhenRUFree admin');
    } else {
      showToast('Report dismissed');
    }
  }catch(e){
    console.error('Error deciding report:', e);
    els.reportsError.textContent = 'Could not save that.';
    btn.disabled = false;
  }
}


/*** People modal: tap your name to see your own Slots, an old name to claim it, or someone else to see theirs */
function onUserSelectItemClick(userId){
  const uid = Number(userId);
  const u = state.users.find(x => x.id === uid);
  if(!u) return;
  if(u.mine){
    closeUserSelectModal();
    closeUserView();
    document.querySelector('.calendar-section').scrollIntoView({ behavior: 'smooth', block: 'start' });
  } else if(!state.currentUserId && u.claimable){
    closeUserSelectModal();
    openClaimModal(u);
  } else if(canViewUser(u)){
    toggleUserView(u);
  }
}

/** Show someone's Slots (closes the People list), or hide them again (list stays open). */
function toggleUserView(u){
  if(state.viewUserId === u.id){
    closeUserView();
    populateUserSelectModal();
  } else {
    closeUserSelectModal();
    openUserView(u);
  }
}

/*** UI state */
function updateSubmitButtonState(){
  const hasAnyPending = Object.keys(state.pending).length > 0;
  if(hasAnyPending){
    els.submitBtn.disabled=false;
    els.submitBtn.classList.remove('is-saved'); els.submitBtn.classList.add('is-submit','unsaved');
    els.submitBtnIcon.textContent='check';
    els.submitBtn.title='Submit'; els.submitBtn.setAttribute('aria-label','Submit');
  } else {
    els.submitBtn.disabled=true;
    els.submitBtn.classList.remove('is-submit','unsaved'); els.submitBtn.classList.add('is-saved');
    els.submitBtnIcon.textContent='lock';
    els.submitBtn.title='Saved'; els.submitBtn.setAttribute('aria-label','Saved');
  }
}

/**
 * Sets loading state for actions that update availability (eg save).
 * Disables submit while loading and animates the icon.
 * @param {boolean} isLoading
 * @param {string} message
 */
function setLoading(isLoading, message='Loading...'){
  if(isLoading){
    els.submitBtn.disabled = true;
    els.submitBtn.classList.add('loading');
    els.submitBtnIcon.textContent = 'hourglass_empty';
    els.submitBtn.title = message;
    els.submitBtn.setAttribute('aria-label', message);
  } else {
    els.submitBtn.classList.remove('loading');
    updateSubmitButtonState();
  }
}

/**
 * Updates UI elements based on current user authentication state.
 * - Submit/Save button: visible only when authenticated
 * - Reset Mine button: visible for all authenticated users
 * - Reset All button: visible only for the authenticated organiser
 * - Share: organiser only
 */
function updateUserUI(){
  const hasUser = !!state.currentUserId;
  const auth = state.auth.get(state.currentUserId || -1);
  const isAuthenticated = !!auth;
  const isAdmin = auth && auth.role==='admin';
  
  // Update userSelectBtn to show logged-in state
  els.userSelectBtn.classList.toggle('authenticated', isAuthenticated);
  
  // Submit/Save button: only visible when authenticated and calendar is not frozen
  // Remove init-hidden class now that we know the correct state (prevents initial flash)
  els.submitBtn.classList.remove('init-hidden');
  const finished = isCalendarFinished();
  const showSubmit = isAuthenticated && !finished && !isCalendarFrozen() && !(isBookingClosed() && !isAdmin);
  els.submitBtn.style.display = showSubmit ? 'inline-flex' : 'none';
  
  // Share: organiser only (your own name is changed from your row in the People list)
  els.shareBtn.style.display = isAdmin ? 'inline-flex' : 'none';
  els.settingsBtn.style.display = isAdmin ? 'inline-flex' : 'none';
  if(isAdmin && state.accessAvailable && !state.accessEmojiLoaded) loadAccessEmoji();
  if(!isAdmin) state.accessEmojiLoaded = false;
  
  // Reset Mine: visible for ALL authenticated users
  els.resetMineBtn.style.display = isAuthenticated && !finished ? 'inline-flex' : 'none';
  
  // Reset All: visible only for the organiser
  els.resetAllBtn.style.display = isAdmin && !finished ? 'inline-flex' : 'none';

  // Reports inbox: organiser only, once the reports table exists
  updateReportsButton();

  // Update sort toggle clickable state based on current user role
  updateSortToggleUI();

  // Refresh organiser message (edit vs read-only) based on role
  updateOrganiserMessageUI();
  updateHubBarUI();

  // Decided banner: Reopen appears/disappears as the organiser logs in or out
  updateChosenBanner();
  updateFinishedBanner();
  updateDateFilterIndicators();
}

/** Banner for a finished calendar, with the organiser's ways to carry on. */
function updateFinishedBanner(){
  const banner = document.getElementById('finishedBanner');
  const finished = isCalendarFinished();
  banner.hidden = !finished;
  els.calendarGrid.classList.toggle('calendar-finished', finished);
  if(!finished) return;
  const section = banner.parentElement;
  if(section.firstElementChild !== banner) section.prepend(banner);
  const isAdmin = isAuthedOrganiser();
  const extend = isAdmin && canExtendFinished();
  let text = 'It is view only now.';
  if(extend && isCalendarFrozen()) text += ' Reopen it below to extend the end date.';
  else if(extend) text += ' Extend the end date to use it again.';
  document.getElementById('finishedBannerText').textContent = text;
  document.getElementById('finishedActions').hidden = !isAdmin;
  document.getElementById('finishedExtendBtn').hidden = !extend || isCalendarFrozen();
  const copy = document.getElementById('finishedCopyBtn');
  copy.hidden = !isAdmin || extend;
  copy.href = `index.html?copy=${encodeURIComponent(state.token)}`;
  const inApp = Account.inApp();
  document.getElementById('finishedExportBtn').hidden = !isAdmin || !state.canExport || inApp;
  const note = document.getElementById('finishedNote');
  note.hidden = !isAdmin;
  if(isAdmin){
    note.textContent = ResultsExport.DISCLAIMER;
    if(state.canExport && inApp) note.textContent += ` ${ResultsExport.APP_NOTE}`;
    else if(!state.canExport && state.plan && !inApp){
      const a = document.createElement('a');
      a.href = 'plans.html';
      a.textContent = 'See plans to export results';
      note.append(' ', a);
    }
  }
}

/** Opens the create page with this calendar's setup, in the same Hub when you may add to it. */
async function makeCalendarLikeThis(event){
  if(!state.hubGroup) return;
  event.preventDefault();
  let url = `index.html?copy=${encodeURIComponent(state.token)}`;
  try{
    const r = await Account.getJson('group_meta', { g: state.hubGroup.token });
    if(r.ok && (r.data.group?.is_organiser || r.data.group?.allow_member_calendars)) url += `&g=${encodeURIComponent(state.hubGroup.token)}`;
  }catch(e){ /* the copy is made outside the Hub */ }
  window.location.href = url;
}

/**
 * Shows Hub breadcrumb and organiser add/remove controls.
 */
function updateHubBarUI(){
  const bar = document.getElementById('hubBar');
  if(!bar) return;

  const auth = state.auth.get(state.currentUserId || -1);
  const isAdmin = auth && auth.role === 'admin';

  const link = document.getElementById('hubBarLink');
  const text = document.getElementById('hubBarText');
  const addBtn = document.getElementById('hubAddBtn');
  const removeBtn = document.getElementById('hubRemoveBtn');

  if(state.hubGroup){
    bar.style.display = 'flex';
    text.textContent = `Part of Hub: ${state.hubGroup.title || 'Hub'}`;
    if(link){
      link.href = `hub.html?g=${encodeURIComponent(state.hubGroup.token)}`;
      link.style.display = 'inline';
    }
    if(addBtn) addBtn.style.display = 'none';
    if(removeBtn) removeBtn.style.display = isAdmin ? 'inline-flex' : 'none';
  } else if(isAdmin){
    bar.style.display = 'flex';
    text.textContent = 'Not in a Hub';
    if(link) link.style.display = 'none';
    if(addBtn) addBtn.style.display = 'inline-flex';
    if(removeBtn) removeBtn.style.display = 'none';
  } else {
    bar.style.display = 'none';
  }
}

function extractHubToken(raw){
  let str = (raw || '').trim();
  if(!str) return null;
  if(str.includes('hub.html') || str.includes('?g=')){
    try{
      const url = new URL(str, window.location.href);
      const t = url.searchParams.get('g');
      if(t) str = t.trim();
    }catch(e){
      const match = str.match(/[?&]g=([A-Za-z0-9_-]+)/);
      if(match) str = match[1];
    }
  }
  if(/^[A-Za-z0-9_-]{8,64}$/.test(str)) return str;
  return null;
}

function showHubModal(){
  const m = document.getElementById('hubModal');
  if(!m) return;
  document.getElementById('hubTokenInput').value = '';
  document.getElementById('hubModalError').textContent = '';
  m.classList.add('active');
}

function hideHubModal(){
  document.getElementById('hubModal')?.classList.remove('active');
}

async function confirmAddToHub(){
  const auth = state.auth.get(state.currentUserId || -1);
  if(!auth || auth.role !== 'admin'){
    showToast('Organiser auth required');
    return;
  }
  const raw = document.getElementById('hubTokenInput')?.value || '';
  const groupToken = extractHubToken(raw);
  if(!groupToken){
    document.getElementById('hubModalError').textContent = 'Enter a valid Hub code or link';
    return;
  }
  const res = await apiPost('add_calendar_to_group', { group_token: groupToken }, auth.token, groupToken);
  if(res.status !== 'success'){
    document.getElementById('hubModalError').textContent = res.message || 'Failed to add to Hub';
    return;
  }
  hideHubModal();
  state.hubGroup = res.group ? { token: res.group.token, title: res.group.title } : { token: groupToken, title: 'Hub' };
  updateHubBarUI();
  showToast('Added to Hub');
}

async function removeFromHub(){
  const auth = state.auth.get(state.currentUserId || -1);
  if(!auth || auth.role !== 'admin'){
    showToast('Organiser auth required');
    return;
  }
  if(!confirm('Remove this calendar from the Hub? The calendar will still work at its own link.')) return;
  const res = await apiPost('remove_calendar_from_group', {}, auth.token);
  if(res.status !== 'success'){
    showToast(res.message || 'Failed to remove');
    return;
  }
  state.hubGroup = null;
  updateHubBarUI();
  showToast('Removed from Hub');
}

/*** Calendar settings (organiser): access emoji */
function applyAccessSettings(data){
  state.accessEmoji = (window.AccessEmoji && AccessEmoji.valid(data.emoji)) ? data.emoji : null;
  state.accessHubEmoji = data.hub_emoji === true;
  state.accessEmojiLoaded = true;
}

/** Loads the emoji for the organiser's Share button. */
async function loadAccessEmoji(){
  state.accessEmojiLoaded = true;
  try{
    const data = await apiGet('access_settings');
    if(data.status === 'success' && data.available) applyAccessSettings(data);
  }catch(e){ /* Share falls back to the link only */ }
}

async function openSettingsModal(){
  const auth = state.auth.get(state.currentUserId || -1);
  if(!auth || auth.role !== 'admin'){
    showToast('Organiser auth required');
    return;
  }
  els.settingsError.textContent = '';
  renderSettingsDetails();
  const finished = isCalendarFinished();
  document.getElementById('settingsMarksField').hidden = finished || !organiserMarksSettingShown();
  document.getElementById('organiserMarksInput').checked = state.organiserMarks;
  renderSettingsExport();
  els.settingsAccessField.innerHTML = '';
  els.settingsModal.classList.add('active');
  if(finished || !state.accessAvailable || !window.AccessEmoji) return;
  els.settingsAccessField.innerHTML = '<p class="ae-note">Loading...</p>';

  const data = await apiGet('access_settings');
  if(data.status !== 'success' || !data.available){
    els.settingsAccessField.innerHTML = '';
    els.settingsError.textContent = data.message || 'Settings are not available yet.';
    return;
  }

  applyAccessSettings(data);
  let saved = state.accessEmoji;
  AccessEmoji.field(els.settingsAccessField, {
    label: 'Access emoji',
    pickerTitle: 'Choose calendar emoji',
    pickerHint: 'Use this emoji to access the calendar.',
    onHint: 'Use this emoji to access the calendar.',
    offHint: data.hub_emoji
      ? "Uses the Hub's emoji. Switch on to give this calendar its own."
      : 'Optional emoji for calendar access',
    value: saved,
    onChange: async (next) => {
      els.settingsError.textContent = '';
      if(next === null){
        const after = data.hub_emoji ? "People will need the Hub's emoji instead." : 'Anyone with the link will be able to open this calendar.';
        if(!confirm(`Remove the emoji? ${after}`)) return false;
      } else if(saved !== null && !confirm('Change the emoji? Everyone will need to pick the new one.')){
        return false;
      }
      const res = await apiPost('set_access_emoji', { emoji: next }, auth.token);
      if(res.status !== 'success'){
        els.settingsError.textContent = res.message || 'Could not save the emoji.';
        return false;
      }
      if(res.access_grant) AccessEmoji.saveGrant('c_' + state.token, res.access_grant, res.expires_at);
      saved = next;
      state.accessEmoji = next;
      showToast(next === null ? 'Emoji removed' : `Emoji set: ${AccessEmoji.name(next)}`);
      return true;
    }
  });
}

function renderSettingsExport(){
  document.getElementById('settingsExportField').hidden = !state.canExport;
  const inApp = Account.inApp();
  document.getElementById('settingsExportBtn').hidden = inApp;
  document.getElementById('settingsExportNote').textContent = inApp ? ResultsExport.APP_NOTE : 'Downloads the results as a spreadsheet.';
}

function hideSettingsModal(){
  els.settingsModal.classList.remove('active');
}

/** Calendar settings: what the date hint says for this calendar, most important reason first. */
function settingsEndHintText(){
  if(isCalendarFrozen()) return 'Reopen the calendar to add dates.';
  const freeEnd = state.plan?.free_end_date ?? null;
  const passEnd = !!state.plan?.pass_end;
  if(state.maxEndDate <= state.endDate || (isCalendarFinished() && !canExtendFinished())){
    if(passEnd) return Account.inApp()
      ? "The Monthly pass doesn't cover later dates right now."
      : "The Monthly pass doesn't cover later dates right now. Renewing the pass makes room for more.";
    return freeEnd ? "This calendar is at the free limit, so it can't have later dates right now." : 'This calendar is already as long as it can be.';
  }
  const {dayNum, monthName} = formatDayHeader(state.maxEndDate);
  let hint = `You can add dates up to ${dayNum} ${monthName} ${state.maxEndDate.slice(0, 4)}. Dates can't be removed.`;
  if(passEnd && state.maxEndDate === state.plan.pass_end) hint += ' That is as far as the Monthly pass covers.';
  if(freeEnd && freeEnd < state.maxEndDate){
    const free = formatDayHeader(freeEnd);
    hint += freeEnd > state.endDate
      ? ` Dates after ${free.dayNum} ${free.monthName} ${freeEnd.slice(0, 4)} use an extra calendar.`
      : ' Adding dates uses an extra calendar.';
  }
  if(state.dateFilterMode === 'only') hint += ' New dates stay hidden until you tap their headers.';
  const dflt = isBookingMode() ? STATUS_NULL : defaultSlotStatus();
  if(dflt !== STATUS_NULL) hint += ` New dates show as "${STATUS_OPTIONS[dflt - 1].label}" but don't count in Best Match until people answer.`;
  return hint;
}

/** Calendar settings: title and last date, as they are saved now. */
function renderSettingsDetails(){
  const endInput = document.getElementById('settingsEndInput');
  const hasDates = !!(state.startDate && state.endDate && state.maxEndDate);
  const finished = isCalendarFinished();
  const titleInput = document.getElementById('settingsTitleInput');
  titleInput.value = state.calendarTitle;
  titleInput.disabled = finished;
  titleInput.title = finished ? 'Extend the end date to change the title' : '';
  document.getElementById('settingsEndField').hidden = !hasDates;
  if(hasDates){
    const reopenable = finished && canExtendFinished();
    endInput.min = reopenable ? state.finishedBefore : state.endDate;
    endInput.max = state.maxEndDate;
    endInput.value = reopenable && !isCalendarFrozen() ? '' : state.endDate;
    endInput.disabled = isCalendarFrozen() || state.maxEndDate <= state.endDate || (finished && !reopenable);
    document.getElementById('settingsEndHint').textContent = settingsEndHintText();
  }
  updateSettingsDetailsSave();
}

/** Only the fields that differ from what is saved. */
function settingsDetailsChanges(){
  const title = document.getElementById('settingsTitleInput').value.trim().replace(/\s+/g, ' ');
  const endInput = document.getElementById('settingsEndInput');
  const changes = {};
  const finished = isCalendarFinished();
  if(!finished && title !== state.calendarTitle) changes.title = title;
  if(finished && !endInput.value) return changes;
  if(state.endDate && !endInput.disabled && endInput.value !== state.endDate) changes.end_date = endInput.value;
  return changes;
}

function updateSettingsDetailsSave(){
  document.getElementById('settingsDetailsSave').disabled = !Object.keys(settingsDetailsChanges()).length;
}

/** Saves a new title and/or a later last date, then redraws what changed. Unsaved answers are kept. */
async function saveSettingsDetails(){
  const changes = settingsDetailsChanges();
  els.settingsError.textContent = '';
  if(changes.title === ''){ els.settingsError.textContent = 'Enter a title for this calendar.'; return; }
  if('end_date' in changes && !(changes.end_date > state.endDate && changes.end_date <= state.maxEndDate)){
    els.settingsError.textContent = 'Choose a later last date, within the limit shown.';
    return;
  }
  if(changes.end_date && isCalendarFinished() && changes.end_date < state.finishedBefore){
    els.settingsError.textContent = `Choose ${formatFriendlyDate(state.finishedBefore)} or later.`;
    return;
  }
  if(changes.end_date && state.plan?.free_end_date && changes.end_date > state.plan.free_end_date){
    const left = state.plan.credits;
    if(!confirm(`This uses ${left === 1 ? 'your extra calendar' : `1 of your ${left} extra calendars`}. Continue?`)) return;
    changes.use_credit = 1;
  }
  const btn = document.getElementById('settingsDetailsSave');
  btn.disabled = true;
  try{
    const res = await apiPost('update_calendar_details', changes);
    if(res.status !== 'success'){
      els.settingsError.textContent = res.message || 'Could not save that.';
      return;
    }
    state.calendarTitle = res.title;
    setCalendarHeading(res.title, state.calendarCategories);
    if(isBookingMode()) setBookingPageTitle();
    if(res.plan){
      state.plan = res.plan;
      state.maxEndDate = res.plan.max_end_date;
    }
    if(res.can_export === true){
      state.canExport = true;
      renderSettingsExport();
    }
    if(res.end_date !== state.endDate){
      state.endDate = res.end_date;
      const reopened = isCalendarFinished() && res.finished === false;
      if(reopened){
        state.finished = false;
        state.hidePastDates = true;
      }
      els.monthLabel.textContent = formatDateRange(state.startDate, state.endDate);
      renderDateRangeSkeleton();
      await reloadAvailability();
      if(reopened){
        updateUserUI();
        hideSettingsModal();
        showToast('Calendar is open again');
        return;
      }
    }
    renderSettingsDetails();
    showToast('Calendar updated');
  } catch(e){
    console.error('Error saving calendar details:', e);
    els.settingsError.textContent = 'Could not save that.';
  } finally {
    updateSettingsDetailsSave();
  }
}

/** Calendar settings: show or hide your answers as a coloured edge on everyone's slots. */
async function saveOrganiserMarks(input){
  const on = input.checked;
  els.settingsError.textContent = '';
  input.disabled = true;
  try{
    const res = await apiPost('set_organiser_marks', { on: on ? 1 : 0 });
    if(res.status !== 'success'){
      input.checked = !on;
      els.settingsError.textContent = res.message || 'Could not save that.';
      return;
    }
    state.organiserMarks = res.organiser_marks === true;
    refreshCalendarValues();
    showToast(state.organiserMarks ? 'Coloured edge on' : 'Coloured edge off');
  } catch(e){
    console.error('Error saving organiser marks:', e);
    input.checked = !on;
    els.settingsError.textContent = 'Could not save that.';
  } finally {
    input.disabled = false;
  }
}

/*** Join / change your name on this calendar (your profile name is the default) */
function openUserModal(mode){
  if(mode === 'add' && state.currentUserId) mode = 'rename';
  if(mode === 'rename' && !state.currentUserId) mode = 'add';
  const profileName = state.account?.profile_name || '';
  els.userModalError.style.display='none';
  els.userNameErr.style.display='none';
  els.userModalConfirm.dataset.mode = mode;
  if(mode==='add'){
    els.userModalTitle.textContent='Join this calendar';
    els.userModalText.textContent='This is the name others will see on this calendar. It starts as your profile name; change it here if you like.';
    els.userModalConfirm.textContent='Join';
    els.userNameInput.value = profileName;
    els.userUseProfileBtn.hidden = true;
    els.userClaimHint.hidden = !state.account?.claimable;
  } else {
    const current = state.users.find(u => u.id === state.currentUserId);
    els.userModalTitle.textContent='Your name on this calendar';
    els.userModalText.textContent='Only changes your name here. Your saved availability stays the same.';
    els.userModalConfirm.textContent='Save';
    els.userNameInput.value = current ? current.display_name : '';
    els.userUseProfileBtn.hidden = !state.nameCustom || !profileName;
    els.userClaimHint.hidden = true;
  }
  els.userModal.classList.add('active');
  setTimeout(()=> els.userNameInput.focus(), 50);
}
function closeUserModal(){ els.userModal.classList.remove('active'); }
function validateName(name){
  if(!name) return {ok:false, msg:'Name is required.'};
  if(name.length>32) return {ok:false, msg:'Max 32 characters.'};
  if(!/^[A-Za-z0-9][A-Za-z0-9'\- ]*$/.test(name)) return {ok:false, msg:"Use letters, numbers, spaces, apostrophes and hyphens only."};
  return {ok:true, name};
}
function validatePin4(s){ return /^\d{4}$/.test(s); }

/** Shows a join/rename API error under the name field or the whole form. */
function showUserModalError(res, fallback){
  if(res.code === 'NAME_TAKEN'){
    els.userNameErr.textContent = res.message || 'Someone on this calendar already uses that name.';
    els.userNameErr.style.display='block';
    return;
  }
  els.userModalError.textContent = res.message || fallback;
  els.userModalError.style.display='block';
}

/** Reloads people and availability after your name on this calendar changes. */
async function afterMyNameChanged(){
  await loadUsers();
  updateCurrentUserDisplay();
  updateUserUI();
  await ensureDateRangeLoaded();
  renderDateRangeSkeleton();
  updateDateFilterPill();
  refreshCalendarValues();
  await ensureCalendarLoadedAllDates();
  renderRankings();
}

/** Called after joining or claiming a name. */
async function becomeUser(user){
  applyMe(user);
  state.account = { ...state.account, me: user, claimable: false };
  state.pending = restorePendingForUser(state.currentUserId);
  updateSubmitButtonState();
  await afterMyNameChanged();
}

async function saveMyName(useProfile){
  const mode = els.userModalConfirm.dataset.mode;
  els.userNameErr.style.display='none';
  els.userModalError.style.display='none';
  let name = '';
  if(!useProfile){
    const nv = validateName((els.userNameInput.value??'').trim().replace(/\s+/g,' '));
    if(!nv.ok){
      els.userNameErr.textContent = nv.msg;
      els.userNameErr.style.display='block';
      return;
    }
    name = nv.name;
  }
  const profileName = state.account?.profile_name || '';
  els.userModalConfirm.disabled = true;
  try{
    if(mode==='add'){
      const res = await apiPost('join_calendar', { display_name: name === profileName ? '' : name });
      if(res.status!=='success'){
        if(res.code === 'ALREADY_JOINED'){ closeUserModal(); location.reload(); return; }
        showUserModalError(res, 'Could not join this calendar.');
        return;
      }
      closeUserModal();
      await becomeUser(res.user);
      showToast('Joined');
    } else {
      const body = useProfile ? { use_profile: 1 } : { display_name: name };
      const res = await apiPost('rename_user', { user_id: state.currentUserId, ...body });
      if(res.status!=='success'){
        showUserModalError(res, 'Could not change your name.');
        return;
      }
      state.nameCustom = res.name_custom === true;
      state.currentUserName = state.currentUserRole === 'admin' ? `${res.display_name} (organiser)` : res.display_name;
      closeUserModal();
      await afterMyNameChanged();
      showToast('Name updated');
    }
  }catch(e){
    console.error('User modal error:', e);
    els.userModalError.textContent = e.message || 'An error occurred. Try again.';
    els.userModalError.style.display='block';
  }finally{
    els.userModalConfirm.disabled = false;
  }
}
els.userModalCancel.addEventListener('click', closeUserModal);
els.userModalConfirm.addEventListener('click', () => saveMyName(false));
els.userUseProfileBtn.addEventListener('click', () => saveMyName(true));
els.userNameInput.addEventListener('keydown', (e) => { if(e.key === 'Enter') saveMyName(false); });
els.userClaimLink.addEventListener('click', (e) => {
  e.preventDefault();
  closeUserModal();
  openUserSelectModal();
});

/*** Claim an old name (from before sign-in accounts) with its PIN, once */
function openClaimModal(user){
  els.pinModalError.style.display='none';
  els.pinInput.value='';
  els.pinModalTitle.textContent = `Claim "${user.display_name}"`;
  els.pinModal.classList.add('active');
  setTimeout(() => els.pinInput.focus(), 50);

  const submit = async () => {
    const pin = (els.pinInput.value??'').trim();
    if(!validatePin4(pin)){
      els.pinModalError.textContent='PIN must be exactly 4 digits.';
      els.pinModalError.style.display='block';
      return;
    }
    els.pinConfirm.disabled = true;
    try{
      const res = await apiPost('claim_name', { user_id: user.id, pin });
      if(res.status!=='success'){
        els.pinModalError.textContent = res.message || 'Could not claim that name.';
        els.pinModalError.style.display='block';
        return;
      }
      els.pinModal.classList.remove('active');
      await becomeUser(res.user);
      showToast('Name claimed - it now belongs to your account');
    }catch(e){
      els.pinModalError.textContent='Could not claim that name. Try again.';
      els.pinModalError.style.display='block';
    }finally{
      els.pinConfirm.disabled = false;
    }
  };
  els.pinConfirm.onclick = submit;
  els.pinInput.onkeydown = (e) => { if(e.key === 'Enter') submit(); };
}
els.pinCancel.addEventListener('click', () => els.pinModal.classList.remove('active'));

/*** Eye toggle for the claim PIN */
function wirePinToggle(inputEl, btnEl){
  const icon = btnEl.querySelector('.material-symbols-outlined');
  btnEl.addEventListener('click', ()=>{
    const nowText = inputEl.type === 'password';
    inputEl.type = nowText ? 'text' : 'password';
    icon.textContent = nowText ? 'visibility_off' : 'visibility';
    btnEl.setAttribute('aria-label', nowText ? 'Hide PIN' : 'Show PIN');
  });
}
wirePinToggle(els.pinInput, els.toggleUnlockPin);

/**
 * Returns your calendar auth when userId is your own name. Otherwise opens the Join
 * window (if you have no name yet) and throws, so callers stop.
 */
async function ensureAuthedForUser(userId){
  const auth = state.auth.get(userId);
  if(auth) return auth;
  promptJoin();
  throw new Error('Join this calendar first');
}
