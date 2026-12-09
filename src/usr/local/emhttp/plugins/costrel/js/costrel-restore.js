/* costrel - the Restore tab (docs/KONZEPT.md, Restore-Assistent; WebUI: Restore). A failed array
   disk: Unraid's part as steps, then the plan per cold disk (plug in, restore, progress, what came
   back, what differs), what was never backed up (the re-acquire list), the finish. No failed disk:
   "what if diskN fails" (a probe plan that touches no disk). Data: api.php restore, restore_plan,
   restore_run, restore_finish, stop, reacquire. Handlers get a 6-hex disk id or a slot name from
   the last loaded view (checked again by the server), never free text; every value shown passes
   through esc(). */
var CostrelRestore = (function () {
  var U = Costrel.util, esc = U.esc, t = U.t, N = U.N, get = U.get, post = U.post, bytes = U.bytes, btn = U.btn;
  var V = null;                 // last 'restore'
  var busy = false;             // a request of this tab is under way
  var autoPlan = false;         // the provisional plan was asked for once on this page
  var API = '/plugins/costrel/include/api.php';

  // Unraid's part and Costrel's, in the words of Unraid's own pages (German pack: Start, Werkzeuge)
  var STEPS = { assign: N('Replace the failed disk and assign the new one to its slot (Main)'),
                new_config: N('Tools > New Config: keep the current assignments'),
                start: N('Start the array (Main, Array Operation)'),
                format: N('Format the new disk (Main, Array Operation)'),
                costrel: N('Restore from the cold disks, one after the other, then finish') };
  var LINKS = { assign: '/Main', new_config: '/Tools/NewConfig', start: '/Main', format: '/Main' };
  var LAST = { ok: N('restored and checked'), partial: N('partly: some files could not be read'), differs: N('restored, some files differ'),
               stopped: N('stopped'), interrupted: N('interrupted: the disk went away'), error: N('error'), nothing: N('nothing to restore'), refused: N('refused') };

  function n(x, one, many) { return +x === 1 ? t(one) : t(many, x); }
  function diskById(id) { return (V.disks || []).filter(function (d) { return d.id === id; })[0]; }
  function hint(s) { return '<span class="costrel-hint">' + esc(s) + '</span>'; }
  function load() { return get('restore').then(function (r) { V = r; return r; }); }
  function refresh() {
    return load().then(render, function (x) { $('#cr-r-head').html('<p class="costrel-err">' + esc(U.errOf(x)) + '</p>'); });
  }
  function busyForm() { return busy || $('.costrel-modal-wrap, .costrel-menu.open, #costrel-restore details[open]').length > 0; }
  function postThen(op, data, msg) {
    busy = true;
    return post(op, data).done(function () { if (msg) U.toast(msg); }).fail(function (x) { U.toast(U.errOf(x), false); })
      .always(function () { busy = false; setTimeout(refresh, 800); });
  }

  /* ---- what happened, and Unraid's part */
  function head() {
    var h = '';
    if (!V.open) {
      if (V.stage === 'ok') h += '<p class="costrel-ok"><i class="fa fa-check-circle"></i> ' + esc(t('No failed disk: every array disk is in place.')) + '</p>';
      else if (V.md_state !== 'STARTED' && !V.problems.length) h += '<p>' + esc(t('The array is stopped.')) + '</p>';
      else h += '<p class="costrel-warn">' + V.problems.map(function (p) { return esc(p.msg); }).join('<br>') + '</p>';
      h += '<p class="costrel-hint">' + esc(t('If an array disk fails, this tab leads through its restore: first Unraid\'s part, then the cold disks one after the other. Backups pause meanwhile.')) + '</p>';
      $('#cr-r-head').html(h);
      return;
    }
    h += '<div class="costrel-attn"><div class="costrel-attn-head"><i class="fa fa-exclamation-triangle"></i> <b>' +
      esc(V.failed.length === 1 ? t('%s has failed', V.failed[0]) : t('Failed: %s', V.failed.join(', '))) + '</b> ' + hint(t('backups paused')) + '</div>' +
      V.problems.map(function (p) { return '<div class="costrel-attn-row"><span>' + esc(p.msg) + '</span></div>'; }).join('') + '</div>';
    var nowStep = '';
    h += '<ol class="cr-steps">' + V.steps.map(function (s) {
      if (s.state === 'now') nowStep = s.step;
      var link = s.state === 'now' && LINKS[s.step] ? ' <a href="' + LINKS[s.step] + '">' + esc(t('open')) + ' <i class="fa fa-external-link"></i></a>' : '';
      return '<li class="is-' + s.state + '"><span class="cr-step-mark">' + (s.state === 'done' ? '<i class="fa fa-check"></i>' : s.state === 'now' ? '<i class="fa fa-arrow-right"></i>' : '') + '</span>' +
        '<span>' + esc(t(STEPS[s.step])) + link + '</span></li>';
    }).join('') + '</ol>';
    if (nowStep && nowStep !== 'costrel') h += '<p class="costrel-hint">' + esc(t('Costrel does not click anything in Unraid itself; this list follows what Unraid reports.')) + '</p>';
    else if (!nowStep && V.why) h += '<p class="costrel-warn">' + esc(V.why) + '</p>';
    $('#cr-r-head').html(h);
  }

  /* ---- the plan */
  function unitList(g, title) {
    if (!g || !g.units.length) return '';
    return '<details class="cr-r-units"><summary>' + esc(title) + '</summary><div class="cr-pend-list">' + g.units.map(function (u) {
      return '<div class="cr-pend-item"><div class="costrel-mono">' + esc(u.unit) + '</div><div class="costrel-hint">' + esc(n(u.files, N('1 file'), N('%d files')) + ' · ' + bytes(u.bytes)) + '</div></div>';
    }).join('') + (g.more ? '<div class="cr-pend-item costrel-hint">' + esc(t('and %d more', g.more)) + '</div>' : '') + '</div></details>';
  }
  function diskTile(d, no) {
    var p = d.plan, s = d.state, rows = [], foot = '';
    var r = function (k, v) { rows.push('<div class="costrel-tile-row"><span class="costrel-hint">' + esc(k) + '</span><span>' + v + '</span></div>'); };
    var left = p ? p.files : 0;
    r(t('To restore'), left ? esc(n(p.units.length + p.more, N('1 unit'), N('%d units')) + ' · ' + n(left, N('1 file'), N('%d files')) + ' · ' + bytes(p.bytes)) : '<span class="costrel-ok">' + esc(t('nothing left')) + '</span>');
    if (p && p.changed) r(t('Other version'), hint(n(p.changed, N('1 file is backed up in another version (size or time)'), N('%d files are backed up in another version (size or time)'))));
    if (s.units) r(t('Restored'), esc(n(s.restored, N('1 file'), N('%d files')) + ' · ' + bytes(s.bytes)));
    if (s.units) r(t('Checked'), esc(s.units === 1 ? t('%d of 1 unit', s.checked) : t('%d of %d units', s.checked, s.units)) + (s.unchecked ? ' ' + hint(t('the rest is checked when it is plugged in again')) : ''));
    if (s.missing) r(t('Not readable'), '<span class="costrel-warn">' + esc(n(s.missing, N('1 file'), N('%d files'))) + '</span>');
    if (d.last) r(t('Last restore'), '<span class="costrel-tag ' + (d.last.status === 'ok' ? 'is-ok' : d.last.status === 'nothing' ? '' : 'is-err') + '">' + esc(t(LAST[d.last.status] || d.last.status)) + '</span> ' + hint(U.ago(d.last.t)) +
      (d.last.reason ? '<div class="costrel-hint">' + esc(d.last.reason) + '</div>' : ''));
    var short = d.space.filter(function (x) { return x.short; });
    d.space.forEach(function (x) { r(t('Room on %s', x.slot), '<span class="' + (x.short ? 'costrel-warn' : '') + '">' + esc(t('needs %s, %s free', bytes(x.need), bytes(x.free))) + '</span>'); });
    var warn = [];
    if (short.length) warn.push(t('The new disk is too small for these files: restore them through /mnt/user, Unraid then places them by the share\'s rules.'));
    if (d.gone.length) warn.push(t('Files of %s go back only through /mnt/user: the slot has left the array.', d.gone.join(', ')));
    var diffs = s.differs.map(function (x) {
      return '<details class="cr-r-units"><summary>' + esc(x.n === 1 ? t('%s: 1 file differs from the cold disk', x.unit) : t('%s: %d files differ from the cold disk', x.unit, x.n)) + '</summary><div class="cr-pend-list">' +
        x.paths.map(function (pa) { return '<div class="cr-pend-item costrel-mono">' + esc(pa) + '</div>'; }).join('') + '</div></details>';
    });
    if (diffs.length) warn.push(t('Which side is right is open: delete the restored file and restore it again, or keep it.'));
    var userFirst = short.length || d.gone.length;
    if (d.running) {
      foot = btn(t('Stop'), 'CostrelRestore.stop(\'' + d.id + '\')', 'stop', 'danger');
    } else if (V.ready && (left || s.unchecked)) {
      foot = d.attached ? btn(userFirst ? t('Restore through /mnt/user') : t('Restore'), 'CostrelRestore.run(\'' + d.id + '\', ' + (userFirst ? 1 : 0) + ')', 'download') +
          (userFirst ? '' : ' ' + U.menu([[t('Restore through /mnt/user'), 'CostrelRestore.run(\'' + d.id + '\', 1)']]))
        : hint(t('plug it in: the restore starts by itself if "start when plugged in" is on, else here'));
    } else if (!V.ready && left) {
      foot = hint(t('after Unraid\'s part'));
    }
    var state = d.running ? U.word('running') : d.attached ? t('plugged in') : '';
    var cls = d.running ? ' is-run' : (s.differs.length || s.missing || (d.last && ['error', 'interrupted', 'refused'].indexOf(d.last.status) >= 0)) ? ' is-bad' : (left || s.unchecked) ? ' is-warn' : ' is-ok';
    return '<div class="costrel-tile' + cls + '"><div class="costrel-tile-head"><span>' + (no ? '<span class="cr-step-no">' + no + '</span> ' : '') + '<b>' + esc(d.label) + '</b> <span class="costrel-mono costrel-hint">#' + esc(d.id) + '</span></span>' +
      (state ? '<span class="costrel-tag is-on">' + esc(state) + '</span>' : '') + '</div><div data-costrel-prog="disk:' + esc(d.id) + '"></div>' + rows.join('') +
      (warn.length ? '<div class="costrel-tile-warn">' + warn.map(esc).join('<br>') + '</div>' : '') + diffs.join('') +
      (p ? unitList(p, t('Units')) : '') + (foot ? '<div class="costrel-tile-foot">' + foot + '</div>' : '') + '</div>';
  }
  function planBody(P, probe) {
    var h = '<div class="costrel-chips">' +
      '<span class="costrel-chip is-' + (P.lost ? 'err' : 'ok') + '"><span class="costrel-chip-k">' + esc(probe ? t('Would be lost') : t('Lost')) + '</span> ' + esc(n(P.lost, N('1 file'), N('%d files')) + ' · ' + bytes(P.lost_bytes)) + '</span>' +
      '<span class="costrel-chip is-' + (P.none ? 'warn' : 'ok') + '"><span class="costrel-chip-k">' + esc(t('Never backed up')) + '</span> ' + esc(n(P.none, N('1 file'), N('%d files')) + ' · ' + bytes(P.none_bytes)) + '</span></div>';
    var used = V.disks.filter(function (d) { return d.plan && d.plan.files; });
    var other = V.disks.filter(function (d) { return !(d.plan && d.plan.files); });
    if (probe) {
      h += used.length ? '<div class="costrel-tiles wide cr-r-tiles">' + used.map(function (d) {
        return '<div class="costrel-tile"><div class="costrel-tile-head"><span><b>' + esc(d.label) + '</b> <span class="costrel-mono costrel-hint">#' + esc(d.id) + '</span></span></div>' +
          '<div class="costrel-tile-row"><span class="costrel-hint">' + esc(t('Would restore')) + '</span><span>' + esc(n(d.plan.units.length + d.plan.more, N('1 unit'), N('%d units')) + ' · ' + n(d.plan.files, N('1 file'), N('%d files')) + ' · ' + bytes(d.plan.bytes)) + '</span></div>' +
          (d.plan.changed ? '<div class="costrel-tile-row"><span class="costrel-hint">' + esc(t('Other version')) + '</span><span>' + hint(n(d.plan.changed, N('1 file is backed up in another version (size or time)'), N('%d files are backed up in another version (size or time)'))) + '</span></div>' : '') +
          unitList(d.plan, t('Units')) + '</div>';
      }).join('') + '</div>' : '<p class="costrel-hint">' + esc(t('No cold disk holds anything of it.')) + '</p>';
    } else {
      var shown = V.disks.filter(function (d) { return (d.plan && d.plan.files) || d.state.units || d.running; });
      var next = shown.filter(function (d) { return d.plan && d.plan.files && !d.running; })[0];
      if (V.ready && next && !next.attached && !V.job) h += '<div class="costrel-next">' + esc(t('Next: plug in %s', next.label)) + '</div>';
      h += shown.length ? '<div class="costrel-tiles wide cr-r-tiles">' + shown.map(function (d, i) { return diskTile(d, d.plan && d.plan.files ? i + 1 : 0); }).join('') + '</div>' : '';
      other = V.disks.filter(function (d) { return shown.indexOf(d) < 0; });
    }
    if (other.length) h += '<p class="costrel-hint">' + esc(t('Not needed: %s', other.map(function (d) { return d.label; }).join(', '))) + '</p>';
    // what does not come back from a cold disk
    var rows = [];
    if (P.none) rows.push('<div class="cr-r-rest"><div><b>' + esc(n(P.none, N('1 file was never backed up'), N('%d files were never backed up'))) + '</b> ' + hint(bytes(P.none_bytes)) +
      (probe ? '' : ' <a class="costrel-btn" href="' + API + '?op=reacquire&amp;id=current"><i class="fa fa-download"></i> ' + esc(t('Re-acquire list')) + '</a>') + '</div>' +
      '<div class="costrel-hint">' + esc(t('New since the last backup run of its cold disk, or in no cold disk\'s units: it has to come from elsewhere.')) + '</div>' + unitList(P.none_units, t('Units')) + '</div>');
    if (P.unclear) rows.push('<div class="cr-r-rest"><div><b>' + esc(n(P.unclear, N('1 file is unclear'), N('%d files are unclear'))) + '</b></div>' +
      '<div class="costrel-hint">' + esc(t('It was on an array disk that did not fail and is gone from there: deleted or moved on purpose since the last inventory, most likely. It is not restored.')) + '</div>' + unitList(P.unclear_units, t('Units')) + '</div>');
    if (P.excluded.files) rows.push('<div class="cr-r-rest"><div><b>' + esc(n(P.excluded.files, N('1 file is excluded'), N('%d files are excluded'))) + '</b> ' + hint(bytes(P.excluded.bytes)) + '</div>' +
      '<div class="costrel-hint">' + esc(t('Not backed up on purpose (the source\'s exclusions): not on the re-acquire list.')) + '</div></div>');
    if (P.deleted) rows.push('<div class="cr-r-rest"><div>' + esc(n(P.deleted, N('1 file was deleted before the failure (journal): it does not come back.'), N('%d files were deleted before the failure (journal): they do not come back.'))) + '</div></div>');
    if (P.provisional && P.after) rows.push('<div class="cr-r-rest"><div>' + esc(probe
      ? n(P.after, N('1 file came after the last inventory: the plan reads no disk, so it does not know where it lies.'), N('%d files came after the last inventory: the plan reads no disk, so it does not know where they lie.'))
      : n(P.after, N('1 file came after the last inventory: its disk is known only once the array runs.'), N('%d files came after the last inventory: their disk is known only once the array runs.'))) + '</div></div>');
    return h + rows.join('');
  }
  function plan() {
    var P = V.plan, h = '';
    if (!V.open) {
      var opts = V.slots.map(function (s) { return '<option value="' + esc(s.slot) + '"' + (P && P.fits && P.slots[0] === s.slot ? ' selected' : '') + '>' + esc(s.slot + ' · ' + n(s.files, N('1 file'), N('%d files')) + ' · ' + bytes(s.bytes)) + '</option>'; }).join('');
      h = '<div class="costrel-section"><div class="costrel-section-head"><h3><i class="fa fa-question-circle"></i> ' + esc(t('What if a disk fails?')) + '</h3></div>';
      if (!V.slots.length) { $('#cr-r-plan').html(h + '<p class="costrel-hint">' + esc(t('There is no array inventory yet.')) + '</p></div>'); return; }
      h += '<div class="costrel-toolbar"><select id="cr-r-slot">' + opts + '</select>' + btn(t('Show the plan'), 'CostrelRestore.probe()', 'search') +
        hint(t('touches no disk: from the inventory and the cold disks\' lists')) + '</div>';
      // restore mode by hand (KONZEPT): a disk that lost files without Unraid calling it failed
      if (V.md_state === 'STARTED') h += '<div class="costrel-toolbar">' + hint(t('A disk lost files, and Unraid does not report it as failed (after xfs_repair, for example)?')) +
        ' ' + btn(t('Restore the selected disk…'), 'CostrelRestore.mark()', 'life-ring') + '</div>';
      if (P && P.fits) h += '<p class="costrel-hint">' + esc(t('If %s failed now (inventory of %s, plan of %s):', P.slots.join(', '), U.fmtTs(P.inventory), U.fmtTs(P.created))) + '</p>' + planBody(P, true);
      $('#cr-r-plan').html(h + '</div>');
      return;
    }
    h = '<div class="costrel-section"><div class="costrel-section-head"><h3><i class="fa fa-list-ol"></i> ' + esc(t('What is lost, and where it lies')) + '</h3>' +
      btn(P && P.fits ? t('Make the plan again') : t('Make the plan'), 'CostrelRestore.makePlan()', 'refresh') +
      (V.md_state === 'STARTED' ? hint(t('reads /mnt/user: the array disks spin up')) : '') + '</div>';
    if (!P || !P.fits) {
      h += '<p class="costrel-hint">' + esc(t('No plan for this failure yet.')) + '</p>';
    } else {
      h += '<p class="costrel-hint">' + esc(P.provisional ? t('Provisional, from the inventory on the flash (%s): the array is not started. Plan of %s.', U.fmtTs(P.inventory), U.fmtTs(P.created))
                                                       : t('Lost = what the inventory of %s knows and /mnt/user no longer has. Plan of %s.', U.fmtTs(P.inventory), U.fmtTs(P.created))) +
        (P.journal && !P.journal.complete ? ' ' + esc(t('The journal is incomplete: changes since the inventory may be missing.')) : '') + '</p>' + planBody(P, false);
    }
    $('#cr-r-plan').html(h + '</div>');
  }

  /* ---- the finish */
  function finish() {
    if (!V.open || !V.ready) { $('#cr-r-finish').html(''); return; }
    var h = '<div class="costrel-section"><div class="costrel-section-head"><h3><i class="fa fa-flag-checkered"></i> ' + esc(t('Finish')) + '</h3></div>';
    var f = V.finish;
    if (f && f.status === 'refused' && !V.finishing) h += '<p class="costrel-warn">' + esc(t('Finish refused (%s): %s', U.fmtTs(f.t), f.reason)) + '</p>';
    if (V.finishing) {
      h += '<p><i class="fa fa-spinner fa-spin"></i> ' + esc(t('Finishing: the report, the inventory of every array disk…')) + '</p>';
    } else if (V.blockers === null) {
      h += '<p class="costrel-hint">' + esc(t('First make the plan again: the finish compares with what is on the array now.')) + '</p>';
    } else if (!V.blockers.length) {
      h += '<p class="costrel-ok">' + esc(t('Everything is back and checked.')) + '</p>' +
        '<p class="costrel-hint">' + esc(t('Finishing writes the report and the re-acquire list to the flash, takes the new disk into the inventory and allows backup runs again.')) + '</p>' +
        btn(t('Finish the restore'), 'CostrelRestore.finish(0)', 'flag-checkered');
    } else {
      h += '<ul class="cr-r-block">' + V.blockers.map(function (b) {
        var a = [];
        if (b.files) a.push(n(b.files, N('1 file still to restore'), N('%d files still to restore')) + ' (' + bytes(b.bytes) + ')');
        if (b.unchecked) a.push(n(b.unchecked, N('1 unit not checked yet'), N('%d units not checked yet')));
        if (b.differs) a.push(n(b.differs, N('1 restored file differs'), N('%d restored files differ')));
        return '<li><b>' + esc(b.label) + '</b>: ' + esc(a.join(', ')) + '</li>';
      }).join('') + '</ul>' + btn(t('Finish anyway…'), 'CostrelRestore.finish(1)', 'flag-checkered', 'danger');
    }
    $('#cr-r-finish').html(h + '</div>');
  }

  /* ---- earlier restores */
  function done() {
    if (!V.done.length) { $('#cr-r-done').html(''); return; }
    $('#cr-r-done').html('<details class="costrel-section"><summary><h3><i class="fa fa-archive"></i> ' + esc(t('Finished restores')) + ' <span class="costrel-hint">' + V.done.length + '</span></h3></summary>' +
      '<table class="costrel-table costrel-compact"><thead><tr><th>' + esc(t('Finished')) + '</th><th>' + esc(t('Disks')) + '</th><th>' + esc(t('Never backed up')) + '</th><th>' + esc(t('Not restored')) + '</th><th></th></tr></thead><tbody>' +
      V.done.map(function (d) {
        return '<tr><td>' + esc(U.fmtTs(d.finished)) + (d.forced ? ' <span class="costrel-tag is-err">' + esc(t('forced')) + '</span>' : '') + '</td><td>' + esc(d.slots.join(', ')) + '</td><td>' + esc(String(d.never)) + '</td><td>' + esc(String(d.not_restored)) + '</td>' +
          '<td>' + (d.list ? '<a class="costrel-btn" href="' + API + '?op=reacquire&amp;id=' + esc(d.id) + '"><i class="fa fa-download"></i> ' + esc(t('Re-acquire list')) + '</a>' : '') + '</td></tr>';
      }).join('') + '</tbody></table></details>');
  }

  function render() {
    head(); plan(); finish(); done();
    Costrel.prog.set(V.job);
    // made once by itself: before the array runs (from the flash, it wakes no disk), and once
    // Unraid's part is done (the restore reads /mnt/user anyway; after a reboot or an update the plan
    // in RAM is gone)
    if (V.open && (V.md_state !== 'STARTED' || V.ready) && !(V.plan && V.plan.fits) && !autoPlan && !V.job && !V.finishing) { autoPlan = true; makePlan(true); }
  }

  /* ---- actions */
  function probe() {
    var slot = $('#cr-r-slot').val();
    if (!slot) return;
    busy = true;
    $('#cr-r-plan .costrel-toolbar').append(' <i class="fa fa-spinner fa-spin"></i>');
    post('restore_plan', { probe: slot }).fail(function (x) { U.toast(U.errOf(x), false); }).always(function () { busy = false; refresh(); });
  }
  function mark() {
    var slot = $('#cr-r-slot').val();
    if (!slot) return;
    U.confirm(t('Restore %s?', slot), t('%s counts as failed from now on: backup runs pause, the plan compares what the inventory knows of %s with what /mnt/user holds today, and what is missing comes back from the cold disks. Finishing the restore ends it; on a disk that lost nothing the plan is simply empty.', slot, slot), function () {
      busy = true;
      post('restore_mark', { slot: slot }).fail(function (x) { U.toast(U.errOf(x), false); }).always(function () { busy = false; refresh(); });
    }, t('Restore'), 'danger');
  }
  function makePlan(quiet) {
    busy = true;
    $('#cr-r-plan .costrel-section-head').append(' <i class="fa fa-spinner fa-spin"></i>');
    post('restore_plan', {}).fail(function (x) { if (!quiet) U.toast(U.errOf(x), false); }).always(function () { busy = false; refresh(); });
  }
  function run(id, user) {
    var d = diskById(id);
    if (!d) return;
    var go = function () { postThen('restore_run', { disk: id, user: user ? 1 : '' }, t('Restore from %s started', d.label)); };
    if (user) U.confirm(t('Restore through /mnt/user?'), t('The files of %s go to /mnt/user, and Unraid places them by the share\'s rules (allocation method, included disks) - not necessarily on the new disk.', d.label), go, t('Restore'));
    else go();
  }
  function stop(id) {
    var d = diskById(id);
    if (!d) return;
    U.confirm(t('Stop it?'), t('The restore from %s ends after the current step; the next one continues. The disk is unmounted and can be removed.', d.label), function () { postThen('stop', { disk: id }, t('Stopping…')); }, t('Stop'), 'danger');
  }
  function fin(force) {
    var text = force ? t('The files not restored go on the re-acquire list: Costrel forgets them, and the next backup run removes them from their cold disk. Unchecked or differing files stay as they are.')
                     : t('The report and the re-acquire list go to the flash, the new disk becomes the one the inventory knows, and backup runs are allowed again.');
    U.confirm(force ? t('Finish the restore anyway?') : t('Finish the restore?'), text, function () {
      busy = true;
      post('restore_finish', { force: force ? 1 : '' }).done(function () {
        V.finishing = true; finish();
        // every 3 s while it runs; the first seconds also before the process shows up
        var t0 = Date.now();
        var poll = function () {
          load().then(function () { render(); if ((V.finishing || Date.now() - t0 < 8000) && Date.now() - t0 < 30 * 60 * 1000) setTimeout(poll, 3000); });
        };
        setTimeout(poll, 2000);
      }).fail(function (x) { U.toast(U.errOf(x), false); }).always(function () { busy = false; });
    }, force ? t('Finish anyway') : t('Finish'), force ? 'danger' : '');
  }

  function init() {
    refresh();
    U.live('#costrel-restore', refresh, busyForm);
    Costrel.prog.watch(function () { if ($('#costrel-restore').is(':visible')) refresh(); });
    setInterval(function () { if ($('#costrel-restore').is(':visible') && !busyForm()) refresh(); }, 30000);
  }
  return { init: init, refresh: refresh, probe: probe, mark: mark, makePlan: function () { makePlan(false); }, run: run, stop: stop, finish: fin };
})();
