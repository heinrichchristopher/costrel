/* costrel - the Overview tab: status bar, what needs attention, a tile per cold disk (pending,
   last run, verify, fill, the job with its progress), "set up a disk". Uses Costrel.util
   (js/costrel.js). Handlers get a 6-hex disk id or an index into the last loaded data, never
   free text; every value shown passes through esc(). */
var CostrelOverview = (function () {
  var U = Costrel.util, esc = U.esc, t = U.t, N = U.N, get = U.get, post = U.post, bytes = U.bytes, ago = U.ago;
  var btn = U.btn, menu = U.menu, row = U.row, form = U.form, actions = U.actions;
  var S = null;                 // last 'status'
  var KIND = { new: N('new'), changed: N('changed') };
  var MODE = { fast: N('fast run'), full: N('full comparison') };

  function diskById(id) { return (S.disks || []).filter(function (d) { return d.id === id; })[0]; }
  function load() { return get('status').then(function (r) { S = r; return r; }); }
  function refresh() { return load().then(render, function (x) { $('#cr-bar').html('<span class="costrel-err">' + esc(U.errOf(x)) + '</span>'); }); }
  function busyForm() { return $('#cr-setup:visible, .costrel-menu.open, details.cr-pend[open]').length > 0; }
  function postThen(op, data, msg) {
    return post(op, data).done(function () { U.toast(msg); setTimeout(refresh, 800); }).fail(function (x) { U.toast(U.errOf(x), false); });
  }
  function render() {
    var h = '<div class="costrel-chips">' +
      U.statusChips(S, { auto: 'CostrelOverview.auto(' + (S.auto ? 0 : 1) + ')', inventory: 'CostrelOverview.inventory()' }) + '</div>' +
      '<div class="costrel-chips-act">' + U.ico('refresh', t('Refresh'), 'CostrelOverview.refresh()') + '</div>';
    $('#cr-bar').html(h);
    renderStart(); renderAttention(); renderDisks(); renderMissing();
    Costrel.prog.set(S.job);
  }

  function renderStart() {
    var steps = [];
    if (!S.sources.length) steps.push('<li>' + t('Add a source (a share to back up) in the <b>Sources & Assignment</b> tab.') + '</li>');
    var miss = S.inventory.missing || [];
    if (S.sources.length && miss.length) steps.push('<li>' + esc(S.inventory.created ? t('The array inventory is incomplete: %s were not read, so their units are missing. Cold disks can be planned once every array disk was read.', miss.map(function (m) { return m.slot; }).join(', '))
      : t('The array inventory has not been made yet. Cold disks can be planned once every array disk was read.')) + ' ' + btn(t('Read the array disks'), 'CostrelOverview.inventory()', 'database') + '</li>');
    else if (S.sources.length && !S.inventory.created) steps.push('<li>' + esc(t('The first array inventory has not been made yet: it starts with the array.')) + '</li>');
    if (S.sources.length && !miss.length && !S.disks.length) steps.push('<li>' + t('Plan the cold disks of the set in the <b>Sources & Assignment</b> tab, or plug in a blank USB disk and choose <b>Set up a disk</b>.') + '</li>');
    $('#cr-start').html(steps.length ? '<div class="costrel-panel"><h3>' + esc(t('Getting started')) + '</h3><ol>' + steps.join('') + '</ol></div>' : '');
  }

  /* what needs a decision or a hand: overall problems, then each cold disk in trouble */
  function renderAttention() {
    var h = '';
    var global = S.alerts.filter(function (r) { return ['restore_mode', 'array', 'unprotected'].indexOf(r[0]) >= 0; });
    if (global.length) h += '<div class="costrel-attn"><div class="costrel-attn-head"><i class="fa fa-exclamation-triangle"></i> <b>' + esc(t('Costrel needs attention')) + '</b></div>' +
      global.map(function (r) {
        // a failed disk: the Restore tab leads through it (the array check says whether it is one)
        var go = r[0] === 'restore_mode' || (r[0] === 'array' && S.array.check.restore);
        return '<div class="costrel-attn-row"><span>' + esc(U.note(r)) + (go ? ' <span class="costrel-hint">' + esc(t('The Restore tab leads through it.')) + '</span>' : '') + '</span></div>';
      }).join('') + '</div>';
    S.disks.forEach(function (d) {
      if (d.health !== 'err' || d.running) return;
      var rows = '';
      if (d.brake) {
        var b = d.brake, top = (b.top || []).slice(0, 3).map(function (x) { return x.files === 1 ? t('%s (1 file)', x.unit) : t('%s (%d files)', x.unit, x.files); }).join(', ');
        rows += '<div class="costrel-attn-row"><span>' + esc(t('Brake: %s % of the files and %s % of the data would be deleted or overwritten - nothing was written.', U.num(b.files_pct), U.num(b.bytes_pct))) +
          (top ? ' <span class="costrel-hint">' + esc(t('Most affected: %s', top)) + '</span>' : '') + '</span>' +
          (d.attached ? btn(t('Release once and run'), 'CostrelOverview.release(\'' + d.id + '\')', 'unlock') : '<span class="costrel-hint">' + esc(t('plug it in again to release the brake')) + '</span>') + '</div>';
      }
      d.notes.forEach(function (n) {
        if (n[0] === 'run_brake' && d.brake) return;
        // braked, but its details went with a reboot or an update (RAM): a new run stops at the brake
        // again before it writes and brings them back, with the release
        if (n[0] === 'run_brake') {
          rows += '<div class="costrel-attn-row"><span>' + esc(U.note(n)) + ' <span class="costrel-hint">' + esc(t('Its details are gone (restart or update): a new run stops at the brake again before it writes anything and shows them.')) + '</span></span>' +
            (d.attached ? btn(t('Run again'), 'CostrelOverview.run(\'' + d.id + '\')', 'play') : '<span class="costrel-hint">' + esc(t('plug it in again to release the brake')) + '</span>') + '</div>';
          return;
        }
        rows += '<div class="costrel-attn-row"><span>' + esc(U.note(n)) + '</span>' + (n[0] === 'verify_differs' ? '<span class="costrel-hint">' + esc(t('costrel-verify show %s lists them', d.label)) + '</span>' : '') + '</div>';
      });
      h += '<div class="costrel-attn"><div class="costrel-attn-head"><i class="fa fa-exclamation-triangle"></i> <b>' + esc(d.label) + '</b>' +
        (d.last_run ? ' <span class="costrel-hint">' + esc(t('last run %s', U.fmtTs(d.last_run.time))) + '</span>' : '') + '</div>' + rows + '</div>';
    });
    $('#cr-attn').html(h);
  }

  /* the row "Pending" of a tile; with units waiting the whole row is the summary of a list that opens
     under it at the tile's full width (r: the tile's row builder) */
  function pendingRow(d, r) {
    var p = d.pending, label = t('Pending');
    var v = function (h) { return r(label, h); };
    if (d.state === 'planned') return v('<span class="costrel-hint">' + esc(t('not set up yet')) + '</span>');
    if (!d.last_run) return v('<span class="costrel-warn">' + esc(t('never backed up')) + '</span>');
    var ex = p && p.excl ? '<div class="costrel-hint">' + esc(t('The exclusions changed: the next run compares every unit.')) + '</div>' : '';
    if (p && p.excl && !p.new && !p.changed && !p.busy) return v(ex);
    if (!p || (!p.new && !p.changed && !p.busy)) return v('<span class="costrel-ok">' + esc(S.watch.complete ? t('up to date') : t('probably up to date')) + '</span>');
    var txt = U.pendingText(p) || t('%d being written', p.busy);
    // one unit on two lines (name; kind · size · since): a tile is too narrow for four columns
    var list = '<div class="cr-pend-list">' + p.units.map(function (u) {
      var k = u.busy ? t('being written') : t(KIND[u.kind] || u.kind);
      var extra = u.deleted && !u.files ? t('%d deleted', u.deleted) : (u.moved && !u.files ? t('%d moved', u.moved) : bytes(u.bytes));
      return '<div class="cr-pend-item"><div class="costrel-mono">' + esc(u.unit) + '</div><div><span class="costrel-tag' + (u.kind === 'new' ? ' is-new' : '') + '">' + esc(k) + '</span> ' +
        esc(extra) + ' <span class="costrel-hint">· ' + esc(ago(u.last)) + '</span></div></div>';
    }).join('') + (p.more ? '<div class="cr-pend-item costrel-hint">' + esc(t('and %d more', p.more)) + '</div>' : '') + '</div>';
    return '<details class="cr-pend"><summary class="costrel-tile-row"><span class="costrel-hint">' + esc(label) + '</span><span>' + esc((S.watch.complete ? '' : t('at least') + ' ') + txt) +
      ' <i class="fa fa-caret-down" aria-hidden="true"></i></span></summary>' + list + '</details>' + ex;
  }

  function tile(d) {
    var lr = d.last_run, lv = d.last_verify;
    var cls = d.running ? 'run' : ({ err: 'bad', warn: 'warn', off: 'off' }[d.health] || '');
    var state = d.running ? U.word('running') : d.waiting ? U.word('waiting') : d.attached ? t('plugged in') : '';
    var head = '<div class="costrel-tile-head"><span>' + U.light(d.running ? 'ok' : d.health) + ' <b>' + esc(d.label) + '</b> <span class="costrel-mono costrel-hint">#' + esc(d.id) + '</span></span>' +
      '<span>' + (state ? '<span class="costrel-tag is-on">' + esc(state) + '</span> ' : '') + diskMenu(d) + '</span></div>';
    var fill = d.fill_pct == null ? '–' : '<span class="costrel-bar"><span class="is-' + (d.fill_pct >= +S.hard ? 'err' : d.fill_pct >= 90 ? 'warn' : 'ok') + '" style="width:' + Math.max(1, Math.min(100, d.fill_pct)) + '%"></span></span> ' + esc(t('%s % of %s', U.num(d.fill_pct), bytes(d.capacity)));
    var r = function (k, v) { return '<div class="costrel-tile-row"><span class="costrel-hint">' + esc(k) + '</span><span>' + v + '</span></div>'; };
    var h = '<div class="costrel-tile' + (cls ? ' is-' + cls : '') + '">' + head + '<div data-costrel-prog="disk:' + esc(d.id) + '"></div>';
    if (d.state === 'planned') {
      h += r(t('Planned size'), esc(bytes(d.capacity))) + r(t('Units'), esc(t('%d · %s', d.assigned_units, bytes(d.assigned_bytes))));
      h += '<div class="costrel-tile-foot">' + btn(t('Set up…'), 'CostrelOverview.setup.open(\'' + d.id + '\')', 'magic') + '</div></div>';
      return h;
    }
    h += pendingRow(d, r) +
      r(t('Last plugged in'), esc(ago(d.seen))) +
      r(t('Last run'), lr ? esc(U.word(lr.status) + ' · ' + ago(lr.time) + (lr.mode ? ' · ' + t(MODE[lr.mode] || lr.mode) : '')) : '<span class="costrel-hint">' + esc(t('never')) + '</span>') +
      // the last run did not handle every unit (brake, stop, error): when everything was last backed up
      (lr && +lr.synced !== +lr.started ? r(t('Last complete run'), lr.synced ? esc(ago(lr.synced)) : '<span class="costrel-hint">' + esc(t('never')) + '</span>') : '') +
      r(t('Last verify'), lv ? esc(U.word(lv.status) + ' · ' + ago(lv.time)) : '<span class="costrel-hint">' + esc(t('never')) + '</span>') +
      // a verify that was stopped: "Verify" continues it, the menu discards it
      (d.verify_open && !verifying(d) ? r(t('Open verify'), esc(t('paused · begun %s', ago(d.verify_open)))) : '') +
      r(t('Fill'), fill) +
      r(t('Units'), esc(t('%d · %s', d.assigned_units, bytes(d.assigned_bytes)))) +
      r(t('Serial'), '<span class="costrel-mono">' + esc(d.serial) + '</span>');
    var notes = d.notes.filter(function (n) { return d.health !== 'err' || ['never_run', 'unseen'].indexOf(n[0]) >= 0; });
    if (notes.length && d.health !== 'err') h += '<div class="costrel-tile-warn">' + notes.map(function (n) { return esc(U.note(n)); }).join('<br>') + '</div>';
    if (d.attached && !d.running) h += '<div class="costrel-tile-foot">' + btn(t('Start backup'), 'CostrelOverview.run(\'' + d.id + '\',0)', 'play') + btn(t('Verify'), 'CostrelOverview.verify(\'' + d.id + '\',0)', 'check-square-o') +
      (d.waiting ? '' : btn(t('Eject'), 'CostrelOverview.eject(\'' + d.id + '\')', 'eject')) + '</div>';
    else if (d.running) h += '<div class="costrel-tile-foot">' + btn(t('Stop'), 'CostrelOverview.stop(\'' + d.id + '\')', 'stop', 'danger') + '</div>';
    return h + '</div>';
  }
  function verifying(d) { return d.running && S.job && S.job.disk === d.id && S.job.kind === 'verify'; }
  function diskMenu(d) {
    if (d.state !== 'active') return '';
    var items = d.attached && !d.running ? [[t('Back up with a full comparison'), 'CostrelOverview.run(\'' + d.id + '\',1)'], [t('Verify from the start'), 'CostrelOverview.verify(\'' + d.id + '\',1)']] : [];
    if (verifying(d) || (d.verify_open && !d.running)) items.push([t('Discard the verify'), 'CostrelOverview.discardVerify(\'' + d.id + '\')']);
    return items.length ? menu(items) : '';
  }

  function renderDisks() {
    var h = '';
    S.sources.forEach(function (src) {
      var set = S.disks.filter(function (d) { return d.source === src.id; });
      h += '<h4 class="cr-source">' + esc(src.share) + ' <span class="costrel-hint">' + esc(set.length === 1 ? t('1 disk') : t('%d disks', set.length)) + '</span></h4>' +
        (set.length ? '<div class="costrel-tiles wide">' + set.map(tile).join('') + '</div>' : '<p class="costrel-hint">' + esc(t('No cold disk yet.')) + '</p>');
    });
    $('#cr-disks').html(h || '<p class="costrel-hint">' + esc(t('No source yet.')) + '</p>');
  }

  /* what is in no cold backup at all: units without a disk (the set is full) and new ones the
     next assignment places */
  function renderMissing() {
    if (!S.unprotected_n && !S.new_units.length) { $('#cr-missing').html(''); return; }
    var rows = S.unprotected.map(function (u) { return '<tr><td><span class="costrel-tag is-err">' + esc(t('no disk')) + '</span></td><td class="costrel-mono">' + esc(u.unit) + '</td><td>' + esc(bytes(u.bytes)) + '</td></tr>'; })
      .concat(S.new_units.map(function (u) { return '<tr><td><span class="costrel-tag is-new">' + esc(t('new')) + '</span></td><td class="costrel-mono">' + esc(u.share + '/' + u.unit) + '</td><td>' + esc(bytes(u.bytes)) + '</td></tr>'; }));
    var more = S.unprotected_n - S.unprotected.length + S.new_more;
    $('#cr-missing').html('<details class="costrel-section"><summary><h3><i class="fa fa-exclamation-circle"></i> ' + esc(t('In no cold backup')) + ' <span class="costrel-hint">' + (S.unprotected_n + S.new_units.length + S.new_more) + '</span></h3></summary>' +
      '<p class="costrel-hint">' + esc(t('Units without a cold disk: the set has no room for them (plan another disk in the Sources & Assignment tab), or they are new and are placed with the next assignment.')) + '</p>' +
      '<table class="costrel-table costrel-compact"><tbody>' + rows.join('') + (more > 0 ? '<tr><td colspan="3" class="costrel-hint">' + esc(t('and %d more', more)) + '</td></tr>' : '') + '</tbody></table></details>');
  }

  /* ---- actions */
  function run(id, full) { var d = diskById(id); postThen('run', { disk: id, full: full ? 1 : '' }, full ? t('Backup of %s with a full comparison started', d.label) : t('Backup of %s started', d.label)); }
  function verify(id, restart) { var d = diskById(id); postThen('verify', { disk: id, restart: restart ? 1 : '' }, t('Verify of %s started', d.label)); }
  /* a plugged-in disk without a job: asleep and detached, like at the end of a run */
  function eject(id) {
    var d = diskById(id);
    post('eject', { disk: id }).done(function () { U.toast(t('%s is asleep and detached: it can be removed', d.label)); setTimeout(refresh, 800); })
      .fail(function (x) { U.toast(U.errOf(x), false); });
  }
  /* the open verify goes: the next one starts from the beginning; one that runs is stopped first */
  function discardVerify(id) {
    var d = diskById(id), run = verifying(d);
    U.confirm(t('Discard the verify of %s?', d.label),
      (run ? t('The verify that runs now is stopped after the current unit.') + ' ' : '') +
      t('Its progress is dropped and the next verify starts from the beginning. The last complete verify stays, and so do the differences found.'),
      function () {
        post('verify_discard', { disk: id }).done(function (r) {
          U.toast(r.later ? t('Stopping… the verify is discarded when it has ended.') : t('The verify of %s was discarded', d.label));
          setTimeout(refresh, 800);
        }).fail(function (x) { U.toast(U.errOf(x), false); });
      }, t('Discard'), 'danger');
  }
  function stop(id) {
    var d = diskById(id);
    U.confirm(t('Stop it?'), t('The job on %s ends after the current step; the next one continues. The disk is unmounted and can be removed.', d.label), function () { postThen('stop', { disk: id }, t('Stopping…')); }, t('Stop'), 'danger');
  }
  function release(id) {
    var d = diskById(id);
    U.confirm(t('Release the brake once?'), t('The next run of %s deletes and overwrites as the brake reported. Only do this if the change on the array was intended.', d.label), function () { postThen('release', { disk: id }, t('Released - the backup runs now')); }, t('Release and back up'), 'danger');
  }
  /* the array disks are read in the background: look again until the inventory is complete (about 10 min at most) */
  function inventory() {
    var miss = (S && S.inventory.missing) || [], t0 = S ? S.inventory.created : 0, n = 0;
    U.inventoryDialog(miss, function () {
      var look = function () {
        refresh().always(function () {
          // until a new generation shows or nothing is missing any more (a few looks at least: the scan takes a moment to start)
          var again = ++n < 3 || (n < 240 && S && ((S.inventory.last && S.inventory.last.running) || ((S.inventory.missing || []).length > 0 && S.inventory.created === t0)));
          if (again) setTimeout(look, 5000);
        });
      };
      setTimeout(look, 3000);
    });
  }
  function auto(on) {
    U.confirm(on ? t('Start backups when a disk is plugged in?') : t('Stop starting backups when a disk is plugged in?'),
      on ? t('Plugging in a cold disk then starts its run.') : t('Plugging in starts nothing; start a backup here.'), function () {
        post('config_save', { config: JSON.stringify({ AUTO_RUN: on ? 'yes' : 'no' }) }).done(function () { refresh(); }).fail(function (x) { U.toast(U.errOf(x), false); });
      }, on ? t('Turn on') : t('Turn off'));
  }

  /* ---- set up a disk: erases a blank (or retired) USB disk and makes it a cold disk */
  var setup = {
    list: [],
    open: function (planned) {
      // the state may be older than a change in another tab: look again before deciding
      load().then(function () { setup.open2(planned); }, function (x) { U.toast(U.errOf(x), false); });
    },
    open2: function (planned) {
      render();
      if (!S.sources.length) { U.toast(t('Add a source first (Sources & Assignment tab).'), 'info'); return; }
      setup.planned = planned || '';
      $('#cr-setup').html('<p><i class="fa fa-spinner fa-spin"></i> ' + esc(t('looking for USB disks…')) + '</p>').show();
      get('setup_list').done(function (r) { setup.list = r.disks; setup.render(); })
        .fail(function (x) { $('#cr-setup').html('<p class="costrel-err">' + esc(U.errOf(x)) + '</p>' + actions(btn(t('Close'), 'CostrelOverview.setup.close()'))); });
    },
    close: function () { $('#cr-setup').hide().empty(); },
    render: function () {
      var ok = setup.list.filter(function (d) { return d.ok; }), no = setup.list.filter(function (d) { return !d.ok && d.content !== 'active'; });
      var h = '<h3>' + esc(t('Set up a disk')) + '</h3><p>' + esc(t('The disk is erased: one partition, XFS that any Linux from kernel 5.15 reads, the label you choose. Only USB disks that are blank or a retired cold disk of Costrel can be chosen.')) + '</p>';
      if (!ok.length) h += '<p class="costrel-warn">' + esc(t('No disk can be set up now. Plug in a blank USB disk and look again.')) + '</p>';
      else {
        h += U.choice('cr-su-disk', ok.map(function (d, i) {
          return [String(setup.list.indexOf(d)), '<b class="costrel-mono">' + esc(d.serial) + '</b> · ' + esc(bytes(d.size)) + ' · ' + esc(d.content === 'retired' ? t('retired cold disk %s', d.disk) : t('blank')), i === 0];
        }));
        var planned = S.disks.filter(function (d) { return d.state === 'planned'; });
        var targets = planned.map(function (d) { return '<option value="p:' + esc(d.id) + '"' + (d.id === setup.planned ? ' selected' : '') + '>' + esc(t('planned disk %s (%s, %s)', d.label, d.share, bytes(d.capacity))) + '</option>'; })
          .concat(S.sources.map(function (s, i) { return '<option value="s:' + i + '"' + (!setup.planned && !planned.length && i === 0 ? ' selected' : '') + '>' + esc(t('a new disk of %s', s.share)) + '</option>'; }));
        h += form([row(t('Becomes'), '<select id="cr-su-target">' + targets.join('') + '</select>'),
                   row(t('Label'), '<input type="text" id="cr-su-label" maxlength="12" autocomplete="off" style="width:10rem">', t('1 to 12 letters, digits, - or _'), 'cr-su-label'),
                   row(t('Type the label'), '<input type="text" id="cr-su-confirm" maxlength="12" autocomplete="off" style="width:10rem">', t('to confirm: the disk is erased'), 'cr-su-confirm')]);
      }
      if (no.length) h += '<details class="costrel-sub"><summary>' + esc(no.length === 1 ? t('1 other disk cannot be chosen') : t('%d other disks cannot be chosen', no.length)) + '</summary><ul>' +
        no.map(function (d) { return '<li><span class="costrel-mono">' + esc(d.serial || d.name) + '</span> · ' + esc(bytes(d.size)) + ': ' + esc(d.reason) + '</li>'; }).join('') + '</ul></details>';
      h += actions((ok.length ? btn(t('Erase and set up'), 'CostrelOverview.setup.go()', 'magic', 'danger') : btn(t('Look again'), 'CostrelOverview.setup.open()', 'refresh')) + btn(t('Close'), 'CostrelOverview.setup.close()'));
      $('#cr-setup').html(h).show();
      $('#cr-su-target').on('change', setup.target); setup.target();
    },
    target: function () {   // a planned disk brings its label
      var v = String($('#cr-su-target').val() || '');
      if (v.indexOf('p:') === 0) { var d = diskById(v.slice(2)); $('#cr-su-label').val(d.label).prop('disabled', true); }
      else $('#cr-su-label').prop('disabled', false);
    },
    go: function () {
      var d = setup.list[+$('input[name=cr-su-disk]:checked').val()], v = String($('#cr-su-target').val() || ''), data = { serial: d.serial, confirm: $('#cr-su-confirm').val() };
      if (v.indexOf('p:') === 0) data.disk = v.slice(2); else { data.source = S.sources[+v.slice(2)].id; data.label = $('#cr-su-label').val(); }
      var label = data.disk ? diskById(data.disk).label : data.label;
      if (!label) { U.toast(t('Choose a label.'), false); return; }
      if (data.confirm !== label) { U.toast(t('Type the label %s exactly - the disk is erased.', label), false); $('#cr-su-confirm').focus(); return; }
      $('#cr-setup').html('<p><i class="fa fa-spinner fa-spin"></i> ' + esc(t('erasing and setting up %s…', d.serial)) + '</p>');
      post('setup', data).done(function (r) {
        setup.close();
        load().then(function () {
          render();
          var nd = r.disk && r.disk.id ? diskById(r.disk.id) : null;
          if (nd) U.dialog({ title: t('%s is set up', nd.label), body: '<p>' + esc(t('Start its first backup now? It copies every unit assigned to it.')) + '</p>',
                             buttons: [{ label: t('Start backup'), icon: 'play', fn: function () { run(nd.id, 0); } }] });
          else U.toast(t('The disk is set up'));
        });
      }).fail(function (x) { setup.render(); U.toast(U.errOf(x), false); });
    }
  };

  function init() {
    refresh();
    U.live('#costrel-overview', refresh, busyForm);
    Costrel.prog.watch(function () { if ($('#costrel-overview').is(':visible')) refresh(); });
    setInterval(function () { if ($('#costrel-overview').is(':visible') && !busyForm()) refresh(); }, 30000);
  }
  return { init: init, refresh: refresh, run: run, verify: verify, eject: eject, discardVerify: discardVerify, stop: stop, release: release, auto: auto, inventory: inventory, setup: setup };
})();
