/* costrel - dashboard tile (loaded by CostrelDashboard.page after js/costrel.js and the catalog).
   One line per cold disk: light, when it was plugged in last, what is pending, fill; the bar of a
   running job. Above: the Overview's status chips (start when plugged in, watcher, inventory, what
   is in no cold backup, now).
   Below: which disk to plug in next. */
(function () {
  var U = Costrel.util, t = U.t, esc = U.esc, bytes = U.bytes, ago = U.ago;
  var ICON = { ok: 'fa-check-circle', warn: 'fa-exclamation-triangle', err: 'fa-times-circle', off: 'fa-circle-o' };
  function icon(h, title) { return '<i class="fa ' + (ICON[h] || ICON.off) + ' costrel-health-' + esc(h) + '"' + (title ? ' title="' + esc(title) + '"' : '') + '></i>'; }
  // the parts of a status line (html, escaped), each in one piece; the line wraps between them (css).
  // A part given as [html, true] holds names and may wrap inside: Unraid's dashboard cell is nowrap
  function pieces(a) { return a.map(function (p) { p = [].concat(p); return '<span' + (p[1] ? ' class="is-name"' : '') + '>' + p[0] + '</span>'; }).join(' · '); }
  function meta(d, S) {
    if (d.running) return pieces(['<b>' + esc(U.kind(S.job.kind)) + '</b>']);
    if (d.waiting) return pieces(['<b>' + esc(t('plugged in · waiting')) + '</b>']);
    if (d.state === 'planned') return pieces([esc(t('planned · %s', bytes(d.capacity)))]);
    var m = [esc(d.seen ? ago(d.seen) : t('never'))];
    var bad = d.notes.filter(function (n) { return d.health === 'err' && n[0] !== 'never_run' && n[0] !== 'unseen'; })[0];
    if (bad) m.push(['<b>' + esc(U.note(bad)) + '</b>', true]);
    else if (!d.last_run) m.push(esc(t('never backed up')));
    else if (d.pending && (d.pending.new || d.pending.changed)) m.push('<span class="costrel-pill">' + esc((S.watch.complete ? '' : t('at least') + ' ') + U.pendingText(d.pending)) + '</span>');
    else m.push('<span class="costrel-uptodate">' + esc(S.watch.complete ? t('up to date') : t('probably up to date')) + '</span>');
    if (d.fill_pct != null) m.push(esc(t('%s % full', U.num(d.fill_pct))));
    return pieces(m);
  }
  function render(S) {
    $('#costrel-tile-health').html(icon(S.health, S.alerts.map(U.note).join('\n')));
    if (!S.sources.length) { $('#costrel-tile-body').html('<span class="costrel-meta">' + esc(t('No source yet.')) + ' <a href="/Settings/Costrel">' + esc(t('Set up Costrel')) + '</a></span>'); return; }
    var h = '';
    if (S.restore.length) h += '<div class="costrel-banner"><b>' + esc(t('Restore mode: %s', S.restore.join(', '))) + '</b> · ' + esc(t('backups paused')) + '</div>';
    // the status chips of the Overview; the two that do something there open it; the restore mode is the banner above
    var go = "location.href='/Settings/Costrel'";
    h += '<div class="costrel-chips">' + U.statusChips(S, { auto: go, inventory: go, tip: t('click to open the Overview') }, { restore: false }) + '</div>';
    S.sources.forEach(function (src) {
      var set = S.disks.filter(function (d) { return d.source === src.id; });
      h += '<div class="costrel-src">' + esc(src.share) + ' <span class="costrel-meta">· ' + esc(set.length === 1 ? t('1 disk') : t('%d disks', set.length)) + '</span></div>';
      set.forEach(function (d) {
        h += '<div class="costrel-row"><span>' + icon(d.running ? 'ok' : d.health) + ' <a href="/Settings/Costrel">' + esc(d.label) + '</a></span><span class="costrel-meta">' + meta(d, S) + '</span></div>' +
          '<div data-costrel-prog="disk:' + esc(d.id) + '"></div>';
      });
    });
    // next: the active disk whose oldest pending change waits longest
    var next = null;
    S.disks.forEach(function (d) { if (d.state === 'active' && !d.running && d.pending && d.pending.oldest && (!next || d.pending.oldest < next.pending.oldest)) next = d; });
    if (next && !S.restore.length) h += '<div class="costrel-next">' + esc(t('Next: plug in %s · its oldest pending change is %s', next.label, ago(next.pending.oldest))) + '</div>';
    $('#costrel-tile-body').html(h);
    Costrel.prog.set(S.job);
  }
  function refresh() {
    U.get('status').done(render).fail(function () { $('#costrel-tile-body').html('<span class="costrel-meta">' + esc(t('status unavailable')) + '</span>'); });
  }
  $(function () { refresh(); setInterval(refresh, 30000); Costrel.prog.watch(refresh); });
})();
