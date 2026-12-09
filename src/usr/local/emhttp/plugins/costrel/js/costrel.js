/* costrel - WebGUI client (Shive's model: js/shive.js). Depends on jQuery + swal (both provided by
   the Unraid webGUI). Text: every visible string goes through t() - include/lang/de_DE.json,
   delivered by head.php as window.COSTREL_I18N only when Unraid's German language pack is active.
   t() returns plain text, esc() makes it HTML. N() marks a string for the catalog that is
   translated later, where it is shown.
   Free text (labels, folder names, share names) never goes into handler code: handlers get an
   index into the last loaded data or a 6-hex id, and every value shown passes through esc(). */
var Costrel = (function () {
  var API = '/plugins/costrel/include/api.php';
  // HTML-escapes text for element content AND for quoted attribute values (quotes included)
  function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html().replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }
  var I18N = window.COSTREL_I18N || {};
  function t(fmt) {   // %s / %d are filled in order; any other "%" is literal
    var a = arguments, i = 1;
    return String(I18N[fmt] || fmt).replace(/%[sd]/g, function () { var v = a[i++]; return v == null ? '' : String(v); });
  }
  function N(s) { return s; }
  function get(op, data) { return $.getJSON(API, $.extend({ op: op }, data || {})); }
  function token() {
    var k = window.COSTREL_CSRF || (typeof csrf_token !== 'undefined' ? csrf_token : '');
    if (!k) console.warn('costrel: no csrf token available on this page');
    return String(k);
  }
  function post(op, data) {
    return $.ajax({ url: API, type: 'POST', dataType: 'json', headers: { 'X-Costrel-Csrf': token() },
      data: $.extend({ op: op, csrf_token: token() }, data || {}) }).done(changed);
  }
  function errOf(x, fallback) { return (x && x.responseJSON && x.responseJSON.error) || fallback || t('request failed (HTTP %s)', x ? x.status : '?'); }
  /* ok: true/undefined a success that goes by itself, false an error, 'info' a hint (both stay until OK) */
  function toast(msg, ok) {
    var err = ok === false, info = ok === 'info';
    swal({ title: err ? t('Error') : 'Costrel', text: msg, type: err ? 'error' : (info ? 'info' : 'success'), timer: err || info ? undefined : 2500, showConfirmButton: err || info, confirmButtonText: t('OK') });
  }
  function fmtTs(s) { return s ? new Date(s * 1000).toLocaleString() : '–'; }
  function day(s) { return s ? new Date(s * 1000).toLocaleDateString() : '–'; }
  // bytes as people read disk sizes: decimal units (an "8 TB" disk), one decimal below 10
  // a decimal number as the language writes it (German: comma)
  function num(x) { var s = String(x); return window.COSTREL_LANG === 'de' ? s.replace('.', ',') : s; }
  function bytes(b) {
    if (b == null) return '–';
    var u = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'], i = 0;
    while (Math.abs(b) >= 1000 && i < u.length - 1) { b /= 1000; i++; }
    return num(i && Math.abs(b) < 10 ? Math.round(b * 10) / 10 : Math.round(b)) + ' ' + u[i];
  }
  function ago(s) {
    if (!s) return t('never');
    // rounded first, then compared: 59.6 min is "1 h ago", not "60 min ago"
    var d = Date.now() / 1000 - s, m = Math.max(1, Math.round(d / 60)), h = Math.round(d / 3600);
    if (m < 60) return t('%d min ago', m);
    if (h < 24) return t('%d h ago', h);
    var n = Math.round(d / 86400); return n === 1 ? t('1 day ago') : t('%d days ago', n);
  }
  function dur(s) {
    s = Math.max(0, Math.round(s));
    if (s < 60) return t('%d s', s);
    var m = Math.round(s / 60);   // whole minutes first: 7170 s is "2 h 0 min", not "1 h 60 min"
    if (m < 60) return t('%d min', m);
    return t('%d h %d min', Math.floor(m / 60), m % 60);
  }

  /* ---- layout primitives shared by every tab (css: costrel-btn, costrel-ico, costrel-menu,
     costrel-form, costrel-tile …). `js` arguments are trusted handler code built from ids or
     indices, never free text. */
  function btn(label, js, icon, cls) { return '<a class="costrel-btn' + (cls ? ' ' + cls : '') + '" onclick="' + js + '">' + (icon ? '<i class="fa fa-' + icon + '"></i> ' : '') + esc(label) + '</a>'; }
  function ico(icon, title, js) { return '<a class="costrel-ico" title="' + esc(title) + '" onclick="' + js + '"><i class="fa fa-' + icon + '"></i></a>'; }
  function menu(items) {   // [[label, js], ...] -> "..." menu; null entries are skipped
    items = items.filter(Boolean);
    return '<span class="costrel-menu"><a class="costrel-ico" title="' + esc(t('More actions')) + '" onclick="Costrel.util.menuToggle(event,this)"><i class="fa fa-ellipsis-h"></i></a><span class="costrel-menu-list">' +
      items.map(function (i) { return '<a onclick="' + i[1] + '">' + esc(i[0]) + '</a>'; }).join('') + '</span></span>';
  }
  function menuClose() { $('.costrel-menu.open').removeClass('open'); }
  function menuToggle(ev, el) {
    ev.stopPropagation();
    var m = $(el).closest('.costrel-menu'), open = m.hasClass('open');
    menuClose();
    if (open) return;
    m.addClass('open');
    // position:fixed - Unraid's .content clips an absolutely placed menu at the panel's edge;
    // opens upwards when there is no room below
    var l = m.find('.costrel-menu-list'), r = el.getBoundingClientRect(), h = l.outerHeight(), w = l.outerWidth();
    var top = r.bottom + 2;
    if (top + h > window.innerHeight - 8 && r.top - h - 2 > 8) top = r.top - h - 2;
    l.css({ top: top, left: Math.max(8, Math.min(r.right - w, window.innerWidth - w - 8)) });
  }
  $(document).on('click', menuClose);
  window.addEventListener('scroll', menuClose, true);   // a fixed menu would drift away from its button
  function row(label, content, hint, forId) { return '<label class="costrel-form-l"' + (forId ? ' for="' + forId + '"' : '') + '>' + esc(label) + '</label><div>' + content + (hint ? ' <span class="costrel-hint">' + esc(hint) + '</span>' : '') + '</div>'; }
  function form(rows) { return '<div class="costrel-form">' + rows.join('') + '</div>'; }
  function actions(html) { return '<div class="costrel-actions">' + html + '</div>'; }
  function choice(name, opts) {   // radio list: [[value, label html, checked], ...]
    return '<div class="costrel-choice">' + opts.map(function (o) {
      return '<label><input type="radio" name="' + name + '" value="' + esc(o[0]) + '"' + (o[2] ? ' checked' : '') + '> <span>' + o[1] + '</span></label>';
    }).join('') + '</div>';
  }
  // In-page modal instead of window.confirm/prompt: every choice is a labelled control.
  // buttons: [{label, icon, cls, fn(box)}]; fn returning false keeps the dialog open.
  function dialog(o) {
    $('.costrel-modal-wrap').remove();
    var w = $('<div class="costrel costrel-modal-wrap"><div class="costrel-modal" role="dialog" aria-modal="true"><h3></h3><div class="costrel-modal-body"></div><div class="costrel-actions"></div></div></div>');
    var close = function () { w.remove(); $(document).off('keydown.costreldlg'); };
    w.find('h3').text(o.title); w.find('.costrel-modal-body').html(o.body);
    (o.buttons || []).forEach(function (b, i) {
      $('<a class="costrel-btn" data-b="' + i + '"></a>').addClass(b.cls || '').html((b.icon ? '<i class="fa fa-' + b.icon + '"></i> ' : '') + esc(b.label))
        .on('click', function () { if (b.fn(w) !== false) close(); }).appendTo(w.find('.costrel-actions'));
    });
    $('<a class="costrel-btn"></a>').text(t('Cancel')).on('click', close).appendTo(w.find('.costrel-actions'));
    w.on('mousedown', function (e) { if (e.target === w[0]) close(); });
    $(document).on('keydown.costreldlg', function (e) { if (e.key === 'Escape') close(); });
    $('body').append(w);
    if (o.change) { w.on('change input', function () { o.change(w); }); o.change(w); }
    w.find('input[type=text],input:not([type])').first().trigger('focus');
    return w;
  }
  /* Read the array disks (api op "inventory"). missing: the slots the inventory never read
     ([{slot, asleep}]); after(): the request went out (the caller looks again for a while). */
  /* What the inventory the button started found (status: inventory.last, a report from `since` on):
     looked at every 3 s until it ended, at most 20 min. An unchanged array gives no new generation,
     so without this the button seemed to do nothing ("inventory 4 days ago" stayed). */
  function inventoryResult(since, wake) {
    var n = 0;
    var look = function () {
      get('status').done(function (S) {
        var L = S.inventory && S.inventory.last;
        if (!L || L.started < since || L.running) { if (++n < 400) setTimeout(look, 3000); return; }
        changed();
        if (!L.finished) { toast(t('The array inventory ended without a result (see the log).'), false); return; }
        if (L.refused) { toast(t('The array inventory was refused: the array check failed (Restore tab).'), false); return; }
        var p = [L.read.length ? t('read: %s', L.read.join(', ')) : t('no disk read')];
        if (L.read.length) p.push(L.changed.length ? t('new version (%s changed)', L.changed.join(', ')) : t('unchanged'));
        if (L.failed.length) p.push(t('could not be read: %s', L.failed.join(', ')));
        var asleep = Object.keys(S.inventory.scans || {}).filter(function (s) { return L.read.indexOf(s) < 0 && L.failed.indexOf(s) < 0; });
        if (asleep.length && !wake) p.push(t('asleep, not read: %s', asleep.join(', ')));
        toast(t('Array inventory done') + ': ' + p.join(' · '), L.failed.length ? false : 'info');
      }).fail(function () { if (++n < 400) setTimeout(look, 3000); });
    };
    // not before the "Reading…" toast is gone (2.5 s): swal is one box, and its timer closed the
    // result too when a quick scan (an unchanged array: under a second) ended before it
    setTimeout(look, 3000);
  }
  function inventoryDialog(missing, after) {
    var names = (missing || []).map(function (m) { return m.slot + (m.asleep ? ' (' + t('asleep') + ')' : ''); }).join(', ');
    var go = function (wake) {
      post('inventory', { wake: wake ? 1 : '' }).done(function (r) {
        toast(wake ? t('Reading all array disks…') : t('Reading the array disks that run…'));
        if (after) after();
        inventoryResult(r.since, !!r.wake);
      }).fail(function (x) { toast(errOf(x), false); });
    };
    dialog({ title: t('Read the array disks'),
      body: '<p>' + esc(t('Lists which source files lie on which array disk. The units of a disk that was not read are missing from the assignment, and no cold disk can be planned before every array disk was read.')) + '</p>' +
            (names ? '<p>' + esc(t('Not read yet: %s', names)) + '</p>' : '') +
            '<p class="costrel-hint">' + esc(t('A sleeping disk is spun up for it; reading takes a few minutes per disk, depending on the number of files.')) + '</p>',
      buttons: [{ label: t('All disks (wakes sleeping ones)'), icon: 'power-off', fn: function () { go(true); } },
                { label: t('Disks that run'), icon: 'play', fn: function () { go(false); } }] });
  }
  /* Unraid's tabs are one page: a tab must not show what it loaded before another tab changed
     things (a source added, then "Set up a disk"; a disk set up, then the Assignment tab). Every
     POST that succeeds marks every tab stale (changed); live() reloads a tab (fn) when it is stale
     or becomes visible, as soon as busy() lets it (a dialog or menu open, a field in use). */
  var tabs = [];
  function changed() { tabs.forEach(function (x) { x.stale = true; }); }
  function live(sel, fn, busy) {
    var x = { stale: false, shown: $(sel).is(':visible') };
    tabs.push(x);
    setInterval(function () {
      var v = $(sel).is(':visible');
      if ((x.stale || (v && !x.shown)) && !(busy && busy())) { x.stale = false; fn(); }
      x.shown = v;
    }, 1000);
  }
  function confirm(title, text, cb, label, cls) {
    dialog({ title: title, body: '<p>' + esc(text).replace(/\n/g, '<br>') + '</p>', buttons: [{ label: label || t('Proceed'), cls: cls || '', fn: function () { cb(); } }] });
  }

  /* ---- words shared by the Overview and the dashboard tile. Status values are data (English
     keys); they are worded here. */
  var STATUS = { ok: N('ok'), warning: N('warning'), brake: N('brake'), nospace: N('no space'), error: N('error'), stopped: N('stopped'),
                 interrupted: N('interrupted'), differs: N('differences'), running: N('running'), waiting: N('waiting'), never: N('never') };
  function word(s) { return t(STATUS[s] || s); }
  var LV = { ok: 'ok', warn: 'warn', err: 'err', off: 'off' };
  function light(h, title) { return '<span class="costrel-light costrel-light-' + (LV[h] || 'off') + '"' + (title ? ' title="' + esc(title) + '"' : '') + '></span>'; }
  var PHASES = { start: N('starting'), scan: N('reading the disk'), rename: N('renaming on the disk'), compare: N('comparing'), delete: N('deleting'),
                 copy: N('copying'), finish: N('recording the result'), verify: N('verifying'), check: N('checking') };
  var KINDS = { run: N('backup run'), verify: N('verify'), restore: N('restore') };
  function phaseLabel(j) { return j.kind === 'restore' && j.phase === 'copy' ? t('restoring') : t(PHASES[j.phase] || j.phase); }
  // pending of a cold disk in one line: "3 new · 1 changed · 142 GB"
  function pendingText(p) {
    if (!p) return '';
    var a = [];
    if (p.new) a.push(t('%d new', p.new));
    if (p.changed) a.push(t('%d changed', p.changed));
    if (p.bytes) a.push(bytes(p.bytes));
    return a.join(' · ');
  }
  // the notes of a cold disk and the alerts of the overall light: [code, value] from status.php
  var NOTES = { planned: N('planned, not set up yet'), run_brake: N('the last run was stopped by the brake'), run_nospace: N('the last run ran out of space'),
                run_error: N('the last run failed'), run_warning: N('the last run ended with a warning'), run_stopped: N('the last run was stopped'),
                run_interrupted: N('the last run was interrupted'), verify_differs: [N('the last verify found 1 differing file'), N('the last verify found %d differing files')],
                overdue: [N('changes wait for it for 1 day'), N('changes wait for it for %d days')], never_run: N('never backed up'),
                unseen: [N('not plugged in for 1 day'), N('not plugged in for %d days')],
                restore_mode: N('restore mode: %s'), array: N('the array check fails (%s)'), unprotected: [N('1 unit has no cold disk - the set is full'), N('%d units have no cold disk - the set is full')],
                disk_err: N('a cold disk needs attention'), watch_off: N('the watcher does not run'), journal_incomplete: N('the journal is incomplete'),
                inventory_stale: N('old inventory: %s'), inventory_partial: N('the array inventory is incomplete: %s were not read'), disk_warn: N('a cold disk has a warning'), no_source: N('no source yet') };
  // the array check's stage (include/array.php) in words
  var STAGES = { unreadable: N('the array state is not readable'), new_config: N('New Config, the array is not started'),
                 disk_missing: N('a disk is missing'), disk_wrong: N('a disk is not the one before'), array_error: N('the array is not started'),
                 stopped: N('the array is stopped'), replaced_unformatted: N('a new disk is not formatted yet'), unmountable: N('a disk is not mounted'),
                 disk_error: N('a disk is not healthy'), replaced: N('a disk was replaced'), disk_empty: N('a disk is empty'),
                 slot_gone: N('a disk left the array'), restoring: N('a disk is being restored') };
  function stage(s) { return t(STAGES[s] || s); }
  // a note with a count is [one, many]: the text for 1 has no %d; the array note carries a stage
  function note(n) {
    var e = NOTES[n[0]] || n[0], v = n[0] === 'array' ? stage(n[1]) : n[1];
    if ($.isArray(e)) e = +v === 1 ? e[0] : e[1];
    return t(e, v);
  }
  /* the status chips of the Overview and the dashboard tile, from 'status' (S). act: what a click on the
     two chips that do something does ({auto, inventory}: JS of our own, never free text; tip: the hint
     in their tooltip in place of the Overview's). The Overview changes the setting or opens the
     inventory dialog, the tile opens the Overview. A chip with a click looks like one (is-act, an
     arrow), the others are status only. opt.restore false: no chip for the restore mode (the tile
     shows it as a banner) */
  function chip(cls, k, v, js, title) {
    return '<span class="costrel-chip is-' + cls + (js ? ' is-act" onclick="' + js + '"' : '"') + (title ? ' title="' + esc(title) + '"' : '') + '><span class="costrel-chip-k">' + esc(k) + '</span> <span class="costrel-chip-v">' + v + '</span>' +
      (js ? ' <i class="fa fa-angle-right costrel-chip-go" aria-hidden="true"></i>' : '') + '</span>';
  }
  function statusChips(S, act, opt) {
    act = act || {}; opt = opt || {};
    var w = S.watch, j = S.job, inv = S.inventory;
    // the journal matters from a cold disk's first complete run on: before, a waiting or incomplete watcher is no warning
    var watch = !S.array.started ? ['off', t('array stopped')] : !S.sources.length ? ['off', t('off')] : w.running && w.complete ? ['ok', t('active')]
      : !w.needed ? ['off', w.running ? t('ready') : t('waiting')] : !w.running ? ['warn', t('off')] : ['warn', t('incomplete')];
    var watchTip = w.needed || !S.sources.length || !S.array.started ? (w.since ? cause(w) : '')
      : (w.running ? t('Needed from the first backup on: it records what changes meanwhile.') : t('It starts once every array disk with source files runs: starting it earlier would wake them.'));
    var miss = inv.missing || [];
    // the inventory: when it was read (the oldest disk's scan), not when it last changed - an unchanged
    // array keeps its generation, and the chip said "4 days ago" right after every press of it
    var invRun = !!(inv.last && inv.last.running);
    var invTip = Object.keys(inv.scans || {}).sort(function (a, b) { return a.localeCompare(b, undefined, { numeric: true }); })
      .map(function (s) { return t('%s read %s', s, ago(inv.scans[s])); })
      .concat(inv.created ? [t('last changed %s', ago(inv.created))] : [], act.inventory ? [act.tip || t('click to read the array disks')] : []).join('\n');
    var atLeast = miss.length || (w.needed && !w.complete);
    var now = j ? esc(j.label + ': ' + t(KINDS[j.kind] || j.kind)) : (S.queue.length ? esc(S.queue.length === 1 ? t('1 waiting') : t('%d waiting', S.queue.length)) : esc(t('idle')));
    return (S.restore.length && opt.restore !== false ? chip('err', t('Restore mode'), esc(S.restore.join(', '))) : '') +
      (S.array.started && !S.array.check.ok && !S.restore.length ? chip('err', t('Array'), esc(t('check fails (%s)', stage(S.array.check.stage)))) : '') +
      chip(S.auto ? 'ok' : 'off', t('Start when plugged in'), esc(S.auto ? t('on') : t('off')), act.auto, act.auto ? act.tip || t('click to change') : '') +
      chip(watch[0], t('Watcher'), esc(watch[1]), null, watchTip) +
      chip(invRun ? 'run' : miss.length || inv.stale.length ? 'warn' : (inv.created ? 'ok' : 'off'), t('Inventory'),
           esc(invRun ? t('running…') : miss.length ? t('incomplete: %s', miss.map(function (m) { return m.slot; }).join(', '))
             : inv.scanned ? t('read %s', ago(inv.scanned)) : (inv.created ? ago(inv.created) : t('none yet'))),
           act.inventory, invTip) +
      chip(S.not_backed ? 'warn' : 'ok', t('Not in the cold backup'), esc((atLeast && S.not_backed ? t('at least') + ' ' : '') + bytes(S.not_backed))) +
      chip(j ? 'run' : 'off', t('Now'), now);
  }
  // since when the journal is complete, and why from then (journal.php: since, why)
  var CAUSES = { start: N('journal since the watcher started %s'), starting: N('journal since the watcher started %s'),
                 overflow: N('journal since %s: events were lost before (inotify overflow)'), full: N('journal since %s: it was full and dropped older entries') };
  function cause(w) { return CAUSES[w.cause] ? t(CAUSES[w.cause], fmtTs(w.since)) : t('journal since %s', fmtTs(w.since)); }
  function progHtml(j) {
    var parts = [phaseLabel(j)];
    if (j.item) parts.push(j.item);
    if (j.step && j.step[1] > 1) parts.push(t('unit %d of %d', j.step[0], j.step[1]));
    if (j.pct != null) parts.push(Math.floor(j.pct) + ' %');
    if (j.done != null && j.total) parts.push(bytes(j.done) + ' / ' + bytes(j.total));
    if (j.rate) parts.push(bytes(j.rate) + '/s');
    if (j.eta != null) parts.push(j.eta < 60 ? t('under 1 min left') : t('about %s left', dur(j.eta)));
    var ind = j.pct == null;
    return '<div class="costrel-prog"><div class="costrel-prog-bar' + (ind ? ' is-ind' : '') + '"><span' + (ind ? '' : ' style="width:' + Math.max(1, Math.min(100, j.pct)) + '%"') + '></span></div>' +
      // each part stays in one piece ("1,5 MB/s" broke after the slash), the line wraps between parts;
      // the unit's name may wrap inside (a long one would stick out of a narrow tile)
      '<div class="costrel-prog-text">' + parts.map(function (p, i) { return '<span' + (j.item && i === 1 ? ' class="is-name"' : '') + '>' + esc(p) + '</span>'; }).join(' · ') + '</div></div>';
  }
  /* The running job (api op "progress"): every element with data-costrel-prog="disk:<id>" gets its
     bar, every 3 s while a job runs and every 15 s otherwise. When a job starts or ends, the
     subscribers (the Overview, the tile) reload. */
  var prog = {
    job: null, subs: [], key: undefined, timer: null,
    watch: function (cb) { if (cb) prog.subs.push(cb); if (!prog.timer) prog.poll(); },
    set: function (job) { prog.job = job || null; if (prog.key === undefined) prog.key = prog.sig(); prog.fill(); },
    sig: function () { return prog.job ? prog.job.kind + ':' + prog.job.disk : ''; },
    poll: function () {
      clearTimeout(prog.timer);
      var next = function () { prog.timer = setTimeout(prog.poll, prog.job ? 3000 : 15000); };
      if (document.hidden) return next();
      get('progress').done(function (r) {
        prog.job = r.job || null;
        var sig = prog.sig(), changed = prog.key !== undefined && sig !== prog.key;
        prog.key = sig; prog.fill();
        if (changed) prog.subs.forEach(function (cb) { cb(prog.job); });
      }).always(next);
    },
    fill: function () {
      // our own attribute: Shive's tile on the same dashboard fills every [data-prog-for] and emptied
      // our bar every 15 s, ours emptied its bars (owner's screen recording, 09.12.2026)
      $('[data-costrel-prog]').each(function () {
        var j = prog.job;
        $(this).html(j && 'disk:' + j.disk === $(this).attr('data-costrel-prog') ? progHtml(j) : '');
      });
    }
  };

  // Tab titles come from Unraid (its _() reads <pack>/costrel.txt, written by costrel_titles_sync()).
  // That file can be missing when the nav is rendered (first view after a boot, a language pack
  // update), so the labels are also translated here, from the same catalog. No-op once translated.
  var TABS = [N('Overview'), N('Sources & Assignment'), N('Restore'), N('History & Logs'), N('Options')];
  $(function () {
    $('.tabs [role="tab"]').find('*').addBack().contents().filter(function () { return this.nodeType === 3; }).each(function () {
      var k = $.trim(this.nodeValue);
      if (TABS.indexOf(k) >= 0 && I18N[k]) this.nodeValue = this.nodeValue.replace(k, I18N[k]);
    });
  });

  /* ------------------------------------------------------------ Options tab */
  var cfg = {
    data: null,
    load: function () {
      get('config').done(function (r) { cfg.data = r; cfg.render(); })
        .fail(function (x) { $('#costrel-cfg').html('<p class="costrel-err">' + esc(errOf(x)) + '</p>'); });
    },
    render: function () {
      var r = cfg.data, rows = [];
      r.form.forEach(function (g) {
        rows.push('<h4 class="costrel-form-sec">' + esc(t(g.group)) + '</h4>');
        $.each(g.keys, function (k, f) {
          var id = 'c-' + k, v = r.config[k], input;
          if (f.kind === 'yesno') input = '<select id="' + id + '"><option value="yes"' + (v === 'yes' ? ' selected' : '') + '>' + esc(t('yes')) + '</option><option value="no"' + (v === 'no' ? ' selected' : '') + '>' + esc(t('no')) + '</option></select>';
          else input = '<input type="number" id="' + id + '" value="' + esc(v) + '" min="0"' + (f.step ? ' step="' + esc(f.step) + '"' : '') + ' style="width:6rem">' + (f.unit ? ' ' + esc(t(f.unit)) : '');
          rows.push(row(t(f.label), input, t(f.hint) + ' (' + t('default %s', f.kind === 'yesno' ? t(r.spec[k]['default']) : num(r.spec[k]['default'])) + ')', id));
        });
      });
      $('#costrel-cfg').html(form(rows));
    },
    save: function () {
      var c = {};
      $.each(cfg.data.config, function (k, v) { var n = $('#c-' + k).val(); if (n != null && String(n) !== String(v)) c[k] = n; });
      if ($.isEmptyObject(c)) { $('#costrel-cfg-msg').removeClass('costrel-err').text(t('nothing changed')); return; }
      $('#costrel-cfg-msg').removeClass('costrel-err').text(t('saving…'));
      post('config_save', { config: JSON.stringify(c) })
        .done(function (r) { cfg.data.config = r.config; $('#costrel-cfg-msg').text(t('saved %s', new Date().toLocaleTimeString())); })
        .fail(function (x) { $('#costrel-cfg-msg').addClass('costrel-err').text(t('not saved: %s', errOf(x))); });
    }
  };

  var util = { stage: stage, esc: esc, t: t, N: N, get: get, post: post, errOf: errOf, toast: toast, confirm: confirm, dialog: dialog, inventoryDialog: inventoryDialog, live: live, fmtTs: fmtTs, day: day, num: num, bytes: bytes, ago: ago, dur: dur,
               btn: btn, ico: ico, menu: menu, menuToggle: menuToggle, row: row, form: form, actions: actions, choice: choice,
               word: word, light: light, phaseLabel: phaseLabel, kind: function (k) { return t(KINDS[k] || k); }, pendingText: pendingText, note: note, cause: cause, progHtml: progHtml, statusChips: statusChips };
  return { util: util, cfg: cfg, prog: prog };
})();
