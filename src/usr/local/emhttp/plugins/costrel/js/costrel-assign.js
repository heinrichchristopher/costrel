/* costrel - the Assignment tab: the sources, the set of each with the load of every cold disk,
   planned disks (plan, change, remove), every unit with its disk (filter, move, split, join).
   Uses Costrel.util (js/costrel.js). Handlers get an index into the last loaded data (source,
   unit) or a 6-hex disk id, never free text; every value shown passes through esc(). */
var CostrelAssign = (function () {
  var U = Costrel.util, esc = U.esc, t = U.t, get = U.get, post = U.post, bytes = U.bytes, ago = U.ago;
  var btn = U.btn, ico = U.ico, menu = U.menu, row = U.row, form = U.form;
  var A = null;                 // last 'assign'
  var ui = {};                  // per source id: q (filter text), f (filter kind), limit
  var PAGE = 200;               // units shown at once

  function src(si) { return A.sources[si]; }
  function diskOf(s, id) { return s.disks.filter(function (d) { return d.id === id; })[0]; }
  function label(s, id) { var d = id ? diskOf(s, id) : null; return d ? d.label : (id || '–'); }
  function state(s) { return ui[s.id] = ui[s.id] || { q: '', f: '', limit: PAGE }; }
  function busy() { return $('.costrel-modal-wrap, .costrel-menu.open').length > 0 || $('#costrel-assign input:focus, #costrel-assign select:focus, #costrel-assign textarea:focus').length > 0; }
  function load() { return get('assign').then(function (r) { A = r; return r; }); }
  function refresh() { return load().then(render, function (x) { $('#ca-sources').html('<p class="costrel-err">' + esc(U.errOf(x)) + '</p>'); }); }
  // the size of a planned disk as it was typed, for changing it ("8TB", "500GB")
  function sizeText(b) { return b % 1e12 === 0 ? (b / 1e12) + 'TB' : (b % 1e9 === 0 ? (b / 1e9) + 'GB' : String(b)); }
  function note(msg) { $('#ca-note').html(msg ? '<div class="costrel-attn"><div class="costrel-attn-row"><span>' + esc(msg) + '</span></div></div>' : ''); }
  /* a change: POST, then the hint of the assignment (if any) and the new state */
  function change(op, data, done, w) {
    return post(op, data).done(function (r) {
      if (w) w.find('.costrel-actions .costrel-btn').last().trigger('click');   // Cancel closes the dialog cleanly
      U.toast(done); note(r.hint || ''); refresh();
      // a new source: its first inventory read the disks that run; offer the rest at once
      if (op === 'source_add') setTimeout(function () { load().then(function () { if ((A.inventory_missing || []).length) inventory(); }); }, 4000);
    }).fail(function (x) { U.toast(U.errOf(x), false); });
  }

  function render() {
    var h = '';
    if (A.job) h += '<div class="costrel-attn"><div class="costrel-attn-row"><span><i class="fa fa-info-circle"></i> ' +
      esc(t('A job runs on %s: the assignment can be changed when it has ended.', A.job.label)) + '</span></div></div>';
    if ((A.inventory_missing || []).length) h += '<div class="costrel-attn"><div class="costrel-attn-row"><span><i class="fa fa-info-circle"></i> ' +
      esc(t('The array inventory is incomplete: %s were not read, so their units are missing. Cold disks can be planned once every array disk was read.', A.inventory_missing.map(function (m) { return m.slot; }).join(', '))) + '</span>' +
      btn(t('Read the array disks'), 'CostrelAssign.inventory()', 'database') + '</div></div>';
    if (!A.sources.length) h += '<p class="costrel-hint">' + esc(t('No source yet. A source is a share Costrel backs up to its own set of cold disks.')) + '</p>';
    A.sources.forEach(function (s, si) { h += source(s, si); });
    $('#ca-sources').html(h);
    A.sources.forEach(function (s, si) { units(si); });
  }

  function fillBar(d) {
    var pc = function (b) { return d.capacity > 0 ? Math.max(0, Math.min(100, b * 100 / d.capacity)) : 0; };
    var cls = d.over ? 'err' : (d.own + d.held > d.line ? 'warn' : 'ok');
    var own = pc(d.own), held = Math.min(pc(d.held), 100 - own);
    return '<span class="cr-fill" title="' + esc(t('line for new units %s, limit %s', bytes(d.line), bytes(d.hard))) + '">' +
      '<span class="is-' + cls + '" style="left:0;width:' + own + '%"></span>' +
      (held > 0 ? '<span class="is-held" style="left:' + own + '%;width:' + held + '%"></span>' : '') +
      '<i style="left:' + pc(d.line) + '%"></i><i class="is-hard" style="left:' + pc(d.hard) + '%"></i></span>';
  }

  function diskRow(s, si, d) {
    var info = [d.units === 1 ? t('1 unit') : t('%d units', d.units), bytes(d.own)];
    if (d.held) info.push(t('plus %s old copies until the handover', bytes(d.held)));
    if (d.gone_bytes) info.push(t('incl. %s of vanished folders', bytes(d.gone_bytes)));
    var act = '';
    if (d.state === 'planned' && !A.job) act = ico('pencil', t('Change'), 'CostrelAssign.disk.edit(' + si + ',\'' + d.id + '\')') + ico('trash', t('Remove'), 'CostrelAssign.disk.unplan(' + si + ',\'' + d.id + '\')');
    var tags = '<span class="costrel-tag' + (d.state === 'planned' ? '' : ' is-ok') + '">' + esc(d.state === 'planned' ? t('planned') : t('set up')) + '</span>' +
      (d.over ? ' <span class="costrel-tag is-err">' + esc(t('over the limit')) + '</span>' : (d.half ? ' <span class="costrel-tag">' + esc(t('half of the buffer used')) + '</span>' : ''));
    return '<tr><td><b>' + esc(d.label) + '</b> <span class="costrel-mono costrel-hint">#' + esc(d.id) + '</span></td><td>' + tags + '</td>' +
      '<td>' + esc(info.join(' · ')) + '</td><td class="ca-fillcell">' + fillBar(d) + ' <span class="costrel-nowrap">' + esc(t('%s % of %s', U.num(d.pct), bytes(d.capacity))) + '</span></td>' +
      '<td class="costrel-nowrap">' + act + '</td></tr>';
  }

  function source(s, si) {
    var st = state(s);
    var head = '<div class="costrel-section-head"><h3><i class="fa fa-folder-open-o"></i> ' + esc(s.share) +
      ' <span class="costrel-hint">' + esc(s.units_n === 1 ? t('unit = folder at depth %d · 1 unit · %s', s.depth, bytes(s.bytes)) : t('unit = folder at depth %d · %d units · %s', s.depth, s.units_n, bytes(s.bytes))) + '</span></h3><span>' +
      (A.job ? '' : btn(t('Plan a disk'), 'CostrelAssign.disk.plan(' + si + ')', 'plus') +
        menu([[t('Edit the exclusions'), 'CostrelAssign.source.excludes(' + si + ')']]
          .concat(s.disks.length ? [] : [[t('Remove the source'), 'CostrelAssign.source.remove(' + si + ')']]))) + '</span></div>';
    var h = '<div class="costrel-panel ca-src">' + head;
    if (s.excludes.length) h += '<p class="costrel-hint ca-ex-line">' + esc(t('Not backed up (exclusions):')) + ' ' +
      s.excludes.map(function (x) { return '<code>' + esc(x) + '</code>'; }).join(' ') + '</p>';
    if (s.need_disk) h += '<div class="costrel-attn"><div class="costrel-attn-head"><i class="fa fa-exclamation-triangle"></i> <b>' + esc(t('The set of %s needs another disk', s.share)) + '</b></div>' +
      '<div class="costrel-attn-row"><span>' + esc(s.unprotected.n ? (s.unprotected.n === 1 ? t('1 unit (%s) has no cold disk: no disk has room below its line. Plan another disk, or split units that are larger than a disk.', bytes(s.unprotected.bytes))
        : t('%d units (%s) have no cold disk: no disk has room below its line. Plan another disk, or split units that are larger than a disk.', s.unprotected.n, bytes(s.unprotected.bytes)))
        : t('A disk\'s units outgrew its limit and no other disk has room for them. Plan another disk.')) + '</span></div></div>';
    if (s.disks.length) h += '<table class="costrel-table costrel-compact ca-disks"><thead><tr><th>' + esc(t('Cold disk')) + '</th><th></th><th>' + esc(t('Assigned')) + '</th><th>' + esc(t('Fill')) + '</th><th></th></tr></thead><tbody>' +
      s.disks.map(function (d) { return diskRow(s, si, d); }).join('') + '</tbody></table>' +
      '<p class="costrel-hint">' + esc(t('New units go to the first disk with room up to %s % of it, in set order; the rest is room for the growth of its units. No disk is filled beyond %s %.', U.num(Math.round((100 - A.buffer_pct) * 10) / 10), U.num(A.hard_pct))) + '</p>';
    else h += '<p class="costrel-hint">' + esc(t('No cold disk yet: plan the disks of the set here, or set up a disk in the Overview.')) + '</p>';
    var moving = s.units.filter(function (u) { return u.from; });
    if (moving.length) h += '<details class="costrel-more"><summary>' + esc(moving.length === 1 ? t('1 move under way') : t('%d moves under way', moving.length)) + '</summary>' +
      '<table class="costrel-table costrel-compact"><tbody>' + moving.slice(0, PAGE).map(function (u) {
        return '<tr><td class="costrel-mono">' + esc(u.unit) + '</td><td class="costrel-nowrap">' + esc(label(s, u.from) + ' → ' + label(s, u.disk)) + '</td><td>' + esc(bytes(u.size)) + '</td><td class="costrel-hint">' +
          esc(t('the copy on %s stays until %s has backed it up', label(s, u.from), label(s, u.disk))) + '</td></tr>';
      }).join('') + (moving.length > PAGE ? '<tr><td colspan="4" class="costrel-hint">' + esc(t('and %d more', moving.length - PAGE)) + '</td></tr>' : '') + '</tbody></table></details>';
    if (s.units.length) {
      var opts = [['', t('all units')]].concat(s.disks.map(function (d) { return ['d:' + d.id, t('on %s', d.label)]; }))
        .concat([['none', t('without a disk')], ['moving', t('moving')], ['gone', t('vanished from the array')], ['big', t('larger than a disk')], ['split', t('parts of split units')]]);
      h += '<div class="costrel-toolbar"><input type="search" id="ca-q-' + si + '" placeholder="' + esc(t('filter by name')) + '" value="' + esc(st.q) + '" style="width:16rem">' +
        '<select id="ca-f-' + si + '">' + opts.map(function (o) { return '<option value="' + esc(o[0]) + '"' + (o[0] === st.f ? ' selected' : '') + '>' + esc(o[1]) + '</option>'; }).join('') + '</select>' +
        '<span class="costrel-hint" id="ca-n-' + si + '"></span></div><div id="ca-u-' + si + '"></div>';
    } else h += '<p class="costrel-hint">' + esc(t('No units yet: they come with the array inventory of this share.')) + '</p>';
    return h + '</div>';
  }

  function match(s, st) {
    var q = st.q.toLowerCase(), f = st.f;
    return s.units.map(function (u, i) { return i; }).filter(function (i) {
      var u = s.units[i];
      if (q && u.unit.toLowerCase().indexOf(q) < 0) return false;
      if (!f) return true;
      if (f.indexOf('d:') === 0) return u.disk === f.slice(2);
      return f === 'none' ? (!u.disk && !u.gone) : f === 'moving' ? !!u.from : f === 'gone' ? !!u.gone : f === 'big' ? u.big : f === 'split' ? !!u.parent : true;
    });
  }

  function unitMenu(s, si, u, ui_) {
    if (A.job || u.gone) return '';
    var items = [];
    s.disks.forEach(function (d) {
      if (d.id === u.disk) return;
      var room = u.from === d.id || d.own + d.held + u.size <= d.hard;
      if (room) items.push([t('Move to %s', d.label), 'CostrelAssign.unit.move(' + si + ',' + ui_ + ',\'' + d.id + '\')']);
    });
    if (s.disks.length > 1 && !items.length) items.push([t('No other disk has room for it'), '']);
    if (u.unit !== '/' && u.unit.slice(-1) !== '/') items.push([t('Split one level deeper'), 'CostrelAssign.unit.split(' + si + ',' + ui_ + ')']);
    if (u.parent) items.push([t('Join %s again', u.parent), 'CostrelAssign.unit.join(' + si + ',' + ui_ + ')']);
    return items.length ? menu(items) : '';
  }

  function units(si) {
    var s = src(si), st = state(s);
    if (!s.units.length) return;
    var idx = match(s, st), shown = idx.slice(0, st.limit);
    $('#ca-n-' + si).text(idx.length === s.units.length ? (s.units.length === 1 ? t('1 unit') : t('%d units', s.units.length)) : t('%d of %d units', idx.length, s.units.length));
    var rows = shown.map(function (i) {
      var u = s.units[i], tags = [];
      if (u.gone) tags.push('<span class="costrel-tag">' + esc(u.excluded ? t('excluded %s', ago(u.gone)) : t('vanished %s', ago(u.gone))) + '</span>');
      else if (!u.disk) tags.push('<span class="costrel-tag is-err">' + esc(t('no disk')) + '</span>');
      if (u.from) tags.push('<span class="costrel-tag is-new">' + esc(t('moving from %s', label(s, u.from))) + '</span>');
      if (u.big) tags.push('<span class="costrel-tag is-err">' + esc(t('larger than a disk: split it')) + '</span>');
      // no empty cell in the middle of a row: the hints follow the name, the growth the size
      return '<tr><td><span class="costrel-mono">' + esc(u.unit) + '</span>' + (tags.length ? ' ' + tags.join(' ') : '') + '</td><td>' + esc(u.disk ? label(s, u.disk) : '–') + '</td>' +
        '<td class="costrel-nowrap">' + esc(bytes(u.size)) + (u.grow ? ' <span class="costrel-hint" title="' + esc(t('growth since it was placed or moved')) + '">+' + esc(bytes(u.grow)) + '</span>' : '') + '</td><td>' + unitMenu(s, si, u, i) + '</td></tr>';
    });
    var more = idx.length - shown.length;
    $('#ca-u-' + si).html(idx.length ? '<table class="costrel-table costrel-compact ca-units"><thead><tr><th>' + esc(t('Unit')) + '</th><th>' + esc(t('Cold disk')) + '</th><th>' + esc(t('Size')) + '</th><th></th></tr></thead><tbody>' +
      rows.join('') + '</tbody></table>' + (more > 0 ? '<div class="costrel-actions">' + btn(t('Show %d more', Math.min(more, PAGE)), 'CostrelAssign.more(' + si + ')', 'angle-down') + '</div>' : '')
      : '<p class="costrel-hint">' + esc(t('No unit matches.')) + '</p>');
  }
  function more(si) { state(src(si)).limit += PAGE; units(si); }

  /* read the array disks (a dialog), then look again for a while: the scan runs in the background */
  function inventory() {
    U.inventoryDialog(A.inventory_missing, function () {
      var n = 0;
      var look = function () { refresh().always(function () { if (++n < 3 || (n < 24 && (A.inventory_missing || []).length)) setTimeout(look, 5000); }); };
      setTimeout(look, 3000);
    });
  }

  /* ---- sources */
  var source_ = {
    add: function () {
      if (!A.shares.length) { U.toast(t('Every share is a source already (Costrel\'s own share excepted).'), 'info'); return; }
      var body = '<p>' + esc(t('A unit is a folder at the depth you choose; each unit lies whole on one cold disk, and a restore brings back whole units. The share\'s split level is proposed.')) + '</p>' +
        form([row(t('Share'), '<select id="ca-sa-share">' + A.shares.map(function (s, i) { return '<option value="' + i + '">' + esc(s.name) + '</option>'; }).join('') + '</select>', '', 'ca-sa-share'),
              row(t('Depth'), '<input type="number" id="ca-sa-depth" min="1" max="8" style="width:5rem">', '', 'ca-sa-depth')]) +
        '<p class="costrel-hint" id="ca-sa-hint"></p>';
      U.dialog({ title: t('Add a source'), body: body, change: function (w) {
        var s = A.shares[+w.find('#ca-sa-share').val()];
        if (!s) return;
        if (w.data('share') !== s.name) { w.data('share', s.name); w.find('#ca-sa-depth').val(s.depth || ''); }
        w.find('#ca-sa-hint').text(s.depth ? t('split level of %s: %d', s.name, s.depth) : t('%s has no split level: choose the depth (2: a unit is a folder like Movies/Title)', s.name));
      }, buttons: [{ label: t('Add'), icon: 'plus', fn: function (w) {
        var s = A.shares[+w.find('#ca-sa-share').val()], d = String(w.find('#ca-sa-depth').val() || '');
        if (!/^[1-8]$/.test(d)) { U.toast(t('the depth: 1 to 8'), false); return false; }
        change('source_add', { share: s.name, depth: d === String(s.depth) ? '' : d }, t('%s is a source now - the watcher and the inventory read it', s.name), w);
        return false;
      } }] });
    },
    excludes: function (si) {
      var s = src(si);
      var body = '<p>' + esc(t('One pattern per line. What matches is not backed up and never counts as pending; the restore plan shows it as excluded on purpose, not as lost. What a cold disk already has of it is deleted by its next run, like a deleted file (the brake applies); a whole unit keeps the grace period of vanished folders.')) + '</p>' +
        '<ul class="costrel-hint ca-ex-help">' +
        '<li>' + esc(t('a name anywhere: *.partial, .DS_Store, .Trash*')) + '</li>' +
        '<li>' + esc(t('with / : a path from the share\'s root, like Music/Unsorted/ or Movies/*/Extras/')) + '</li>' +
        '<li>' + esc(t('a trailing / : folders only; * any characters but /, ? one character, [abc] one of them')) + '</li></ul>' +
        '<textarea id="ca-ex-text" class="ca-ex" rows="8" spellcheck="false" autocomplete="off"></textarea>';
      var w = U.dialog({ title: t('Exclusions of %s', s.share), body: body, buttons: [{ label: t('Save'), icon: 'check', fn: function (w) {
        change('source_excludes', { source: s.id, excludes: String(w.find('#ca-ex-text').val() || '') }, t('The exclusions of %s are saved', s.share), w);
        return false;
      } }] });
      w.find('#ca-ex-text').val(s.excludes.join('\n')).trigger('focus');
    },
    remove: function (si) {
      var s = src(si);
      U.confirm(t('Remove the source %s?', s.share), A.sources.length === 1
        ? t('Costrel no longer backs up this share; its units leave the assignment. It is the last source: Costrel\'s own share %s with the inventory copies on the array disks is deleted too. The share %s stays as it is, and the inventory on the flash stays.', 'costrel', s.share)
        : t('Costrel no longer backs up this share. Its units leave the assignment; nothing on the array is touched.'),
        function () { change('source_remove', { source: s.id }, t('The source %s is removed', s.share)); }, t('Remove'), 'danger');
    }
  };

  /* ---- planned disks */
  var disk = {
    form: function (si, d) {
      var s = src(si);
      var body = '<p>' + esc(d ? t('A planned disk counts like a real one: units are placed on it, and Set up a disk turns it into the real disk with its real size.')
        : t('The disk joins the end of the set of %s. Units are placed on it at once; Set up a disk turns it into the real disk with its real size.', s.share)) + '</p>' +
        form([row(t('Label'), '<input type="text" id="ca-dp-label" maxlength="12" autocomplete="off" style="width:10rem" value="' + esc(d ? d.label : '') + '">', t('1 to 12 letters, digits, - or _'), 'ca-dp-label'),
              row(t('Size'), '<input type="text" id="ca-dp-size" autocomplete="off" style="width:8rem" value="' + esc(d ? sizeText(d.size) : '') + '">', t('as sold, e.g. 8TB or 500GB'), 'ca-dp-size')]);
      U.dialog({ title: d ? t('Change %s', d.label) : t('Plan a disk for %s', s.share), body: body, buttons: [{ label: d ? t('Save') : t('Plan'), icon: d ? 'check' : 'plus', fn: function (w) {
        var l = String(w.find('#ca-dp-label').val() || ''), z = String(w.find('#ca-dp-size').val() || '');
        if (!l || !z) { U.toast(t('Give the label and the size.'), false); return false; }
        if (d) change('disk_edit', { disk: d.id, label: l, size: z }, t('%s is changed', l), w);
        else change('disk_plan', { source: s.id, label: l, size: z }, t('%s is planned', l), w);
        return false;
      } }] });
    },
    plan: function (si) { disk.form(si, null); },
    edit: function (si, id) { disk.form(si, diskOf(src(si), id)); },
    unplan: function (si, id) {
      var d = diskOf(src(si), id);
      U.confirm(t('Remove the planned disk %s?', d.label), d.units ? (d.units === 1 ? t('Its unit is placed on another disk of the set, or stays without a disk if none has room.') : t('Its %d units are placed on the other disks of the set, or stay without a disk if none has room.', d.units)) : t('No unit is placed on it.'),
        function () { change('disk_unplan', { disk: id }, t('%s is removed', d.label)); }, t('Remove'), 'danger');
    }
  };

  /* ---- units */
  var unit = {
    move: function (si, i, id) {
      var s = src(si), u = s.units[i], d = diskOf(s, id), cur = u.disk ? diskOf(s, u.disk) : null;
      var text = u.from === id ? t('Its copy is still on %s: the move is cancelled.', d.label)
        : (cur && cur.state === 'active' ? t('The next run of %s copies it; the copy on %s stays until then.', d.label, cur.label) : t('The next run of %s copies it.', d.label));
      U.confirm(t('Move %s to %s?', u.unit, d.label), text, function () { change('unit_move', { source: s.id, unit: u.unit, disk: id }, t('%s goes to %s', u.unit, d.label)); }, t('Move'));
    },
    split: function (si, i) {
      var s = src(si), u = s.units[i];
      U.confirm(t('Split %s?', u.unit), t('Each of its folders becomes a unit, its loose files one more. They stay on its disk while there is room; what does not fit is moved, the old copy stays until the handover.'),
        function () { change('unit_split', { source: s.id, unit: u.unit }, t('%s is split', u.unit)); }, t('Split'));
    },
    join: function (si, i) {
      var s = src(si), u = s.units[i];
      U.confirm(t('Join %s again?', u.parent), t('Its parts become one unit again, on the disk that holds most of them if there is room.'),
        function () { change('unit_join', { source: s.id, unit: u.parent }, t('%s is one unit again', u.parent)); }, t('Join'));
    }
  };

  function init() {
    refresh();
    U.live('#costrel-assign', refresh, busy);
    $('#costrel-assign').on('input', 'input[id^="ca-q-"]', function () {
      var si = +this.id.slice(5), st = state(src(si)); st.q = this.value; st.limit = PAGE; units(si);
    }).on('change', 'select[id^="ca-f-"]', function () {
      var si = +this.id.slice(5), st = state(src(si)); st.f = this.value; st.limit = PAGE; units(si);
    });
    Costrel.prog.watch(function () { if ($('#costrel-assign').is(':visible')) refresh(); });
    setInterval(function () { if ($('#costrel-assign').is(':visible') && !busy()) refresh(); }, 60000);
  }
  return { init: init, refresh: refresh, inventory: inventory, more: more, source: source_, disk: disk, unit: unit };
})();
