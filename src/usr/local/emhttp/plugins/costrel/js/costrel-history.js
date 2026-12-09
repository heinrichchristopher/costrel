/* costrel - the History & Logs tab: per cold disk the last of each kind of event, every event
   newest first (filtered by disk, 200 at a time), and the log files. Data: api.php history, logs,
   log. Handlers get a disk id or a log name from the list the server sent, never free text; every
   value shown passes through esc(). */
var CostrelHistory = (function () {
  var U = Costrel.util, esc = U.esc, t = U.t, N = U.N, get = U.get, bytes = U.bytes;
  var PAGE = 200;
  var H = null, limit = PAGE, logs = [];

  // the history's words: kinds and the statuses only it has (the rest: Costrel.util.word)
  var KIND = { plug: N('plugged in'), run: N('backup run'), verify: N('verify'), restore: N('restore'), setup: N('set up'), finish: N('finishing the restore') };
  var PLUG = { run: N('run started'), restore: N('restore started'), wait: N('nothing started'), off: N('nothing started (automation off)'),
               gone: N('removed again before anything started') };
  var MORE = { refused: N('refused'), partial: N('partly'), nothing: N('nothing to do'), finished: N('finished') };
  var BAD = { brake: 1, nospace: 1, error: 1, interrupted: 1, differs: 1 }, WARN = { warning: 1, stopped: 1, refused: 1, partial: 1, wait: 1, gone: 1 };
  function cls(e) { return BAD[e.status] ? 'is-err' : WARN[e.status] ? 'is-warn' : (e.status === 'ok' || e.status === 'finished') ? 'is-ok' : ''; }
  function statusWord(e) { return e.kind === 'plug' ? t(PLUG[e.status] || e.status) : MORE[e.status] ? t(MORE[e.status]) : U.word(e.status); }
  function when(s) { return U.fmtTs(s); }
  function n(x, one, many) { return x === 1 ? t(one) : t(many, x); }

  // what an event says beyond its status, one line
  function details(e) {
    var a = [];
    if (e.kind === 'run') {
      if (e.mode) a.push(e.mode === 'fast' ? t('fast run') : t('full run'));
      if (e.units != null) a.push(t('%d/%d units copied', e.copied || 0, e.units));
      if (e.deleted) a.push(n(e.deleted, N('1 unit deleted'), N('%d units deleted')));
      if (e.files != null) a.push(n(e.files, N('1 file on the disk'), N('%d files on the disk')));
      if (e.bytes != null) a.push(bytes(e.bytes));
      if (e.brake === 'released') a.push(t('brake released once'));
    } else if (e.kind === 'verify') {
      if (e.units != null) a.push(t('%d/%d units', e.done || 0, e.units));
      if (e.files != null) a.push(n(e.files, N('1 file'), N('%d files')));
      if (e.differs) a.push(n(e.differs, N('1 file differs'), N('%d files differ')));
      if (e.pending) a.push(t('%d not backed up yet', e.pending));
    } else if (e.kind === 'restore') {
      if (e.restored != null) a.push(n(e.restored, N('1 file restored'), N('%d files restored')));
      if (e.bytes) a.push(bytes(e.bytes));
      if (e.missing) a.push(t('%d not readable', e.missing));
      if (e.differs) a.push(n(e.differs, N('1 file differs'), N('%d files differ')));
    } else if (e.kind === 'setup') {
      if (e.capacity) a.push(t('%s free', bytes(e.capacity)));
    } else if (e.kind === 'finish' && e.status === 'finished') {
      a.push(t('%d never backed up, %d not restored', e.never_backed_up || 0, e.not_restored || 0));
    }
    if (e.dur != null && e.kind !== 'plug') a.push(U.dur(e.dur));
    if (e.detached === true) a.push(t('removable'));
    else if (e.detached === false && e.kind !== 'plug') a.push(t('still attached'));
    return a.join(' · ');
  }

  function tile(d) {
    var l = d.last || {}, rows = [], worst = '';
    var tr = function (k, v) { return '<div class="costrel-tile-row"><span class="costrel-hint">' + esc(k) + '</span><span>' + v + '</span></div>'; };
    var lastAny = 0;
    ['plug', 'run', 'verify', 'restore', 'setup'].forEach(function (k) { if (l[k]) lastAny = Math.max(lastAny, l[k].t); });
    rows.push(tr(t('last plugged in'), lastAny ? esc(U.ago(lastAny)) : esc(t('never'))));
    ['run', 'verify', 'restore'].forEach(function (k) {
      var e = l[k];
      if (!e) { if (k !== 'restore') rows.push(tr(t(KIND[k]), '<span class="costrel-hint">' + esc(t('never')) + '</span>')); return; }
      var c = cls(e);
      if (c === 'is-err') worst = 'bad'; else if (c === 'is-warn' && !worst) worst = 'warn';
      rows.push(tr(t(KIND[k]), '<span class="costrel-tag ' + c + '">' + esc(statusWord(e)) + '</span> <span class="costrel-hint">' + esc(U.ago(e.t)) + '</span>'));
    });
    var st = d.state === 'planned' ? t('planned') : d.state === 'retired' ? t('retired') : d.state === 'gone' ? t('removed') : '';
    return '<div class="costrel-tile' + (worst ? ' is-' + worst : '') + '"><div class="costrel-tile-head"><span><b>' + esc(d.label) + '</b> <span class="costrel-mono costrel-hint">#' + esc(d.id) + '</span></span>' +
      (st ? '<span class="costrel-hint">' + esc(st) + '</span>' : '') + '</div>' + rows.join('') + '</div>';
  }

  function render() {
    var disks = H.disks.filter(function (d) { return d.state !== 'planned'; });
    $('#ch-disks').html(disks.length ? disks.map(tile).join('') : '<p class="costrel-hint">' + esc(t('No cold disk yet.')) + '</p>');
    var cur = $('#ch-disk').val() || '';
    $('#ch-disk').html('<option value="">' + esc(t('all cold disks')) + '</option>' + H.disks.map(function (d, i) {
      return '<option value="' + i + '"' + (String(i) === cur ? ' selected' : '') + '>' + esc(d.label) + '</option>';
    }).join(''));
    if ($('#ch-disk').val() !== cur) $('#ch-disk').val('');
    events();
  }

  function events() {
    var i = $('#ch-disk').val(), id = i === '' || i == null ? '' : (H.disks[+i] || {}).id;
    var list = id ? H.events.filter(function (e) { return e.disk === id; }) : H.events;
    $('#ch-count').text(list.length ? n(list.length, N('1 event'), N('%d events')) : '');
    if (!list.length) { $('#ch-events').html('<p class="costrel-hint">' + esc(t('Nothing has happened yet.')) + '</p>'); return; }
    var rows = list.slice(0, limit).map(function (e) {
      var d = details(e);
      return '<tr><td class="costrel-nowrap">' + esc(when(e.t)) + '</td><td>' + esc(e.label || '–') + '</td><td>' + esc(t(KIND[e.kind] || e.kind)) + '</td>' +
        '<td><span class="costrel-tag ' + cls(e) + '">' + esc(statusWord(e)) + '</span>' + (e.reason ? ' <span class="costrel-hint">' + esc(e.reason) + '</span>' : '') +
        (d ? '<div class="costrel-hint">' + esc(d) + '</div>' : '') + '</td></tr>';
    }).join('');
    $('#ch-events').html('<table class="costrel-table costrel-compact ch-events"><thead><tr><th>' + esc(t('Time')) + '</th><th>' + esc(t('Cold disk')) + '</th><th>' + esc(t('Event')) + '</th><th>' + esc(t('Result')) + '</th></tr></thead><tbody>' +
      rows + '</tbody></table>' + (list.length > limit ? '<p><a class="costrel-btn" onclick="CostrelHistory.more()">' + esc(t('Show %d more', Math.min(PAGE, list.length - limit))) + '</a></p>' : ''));
  }

  function refresh() {
    get('history').done(function (r) { H = r; render(); })
      .fail(function (x) { $('#ch-disks').html('<p class="costrel-err">' + esc(U.errOf(x)) + '</p>'); });
    get('logs').done(function (r) {
      logs = r.logs;
      var cur = $('#ch-log').val() || '';
      $('#ch-log').html(logs.length ? logs.map(function (l, i) {
        return '<option value="' + i + '"' + (logs[+cur] && logs[+cur].name === l.name ? ' selected' : '') + '>' + esc(l.file) + ' (' + esc(bytes(l.size)) + ', ' + esc(U.ago(l.mtime)) + ')</option>';
      }).join('') : '<option value="">' + esc(t('no log yet')) + '</option>');
    });
  }

  function log() {
    var l = logs[+($('#ch-log').val() || -1)];
    if (!l) return;
    get('log', { name: l.name }).done(function (r) {
      $('#ch-log-content').text(r.content || t('(empty)')).show();
      $('#ch-log-note').text(r.cut ? t('the end of the file (%s of %s)', bytes(256 * 1024), bytes(r.size)) : '');
      var p = $('#ch-log-content')[0]; p.scrollTop = p.scrollHeight;
    }).fail(function (x) { $('#ch-log-content').text(U.errOf(x)).show(); $('#ch-log-note').text(''); });
  }

  function init() {
    $('#costrel-history').on('change', '#ch-disk', function () { limit = PAGE; events(); });
    refresh();
    Costrel.prog.watch(function () { refresh(); });   // a job began or ended
  }

  return { init: init, refresh: refresh, more: function () { limit += PAGE; events(); }, log: log };
})();
