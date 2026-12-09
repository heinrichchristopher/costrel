<?php
/* costrel - shared head of every Costrel tab page (Costrel*.page requires it once at the top of its
   body): stylesheet, CSRF token, the catalog and js/costrel.js. Unraid 7.4 renders all tabs of the
   group in one page view, so this runs once per view, not per tab. */
require_once __DIR__ . '/gui.php';
echo "<link rel='stylesheet' href='" . costrel_asset('css/costrel.css') . "'>\n";
echo '<script>window.COSTREL_CSRF = ' . json_encode(costrel_csrf_token()) . ";</script>\n";
costrel_titles_sync();        // repairs the tab titles if a language pack update removed our file
echo costrel_i18n_script();
echo "<script src='" . costrel_asset('js/costrel.js') . "'></script>\n";
