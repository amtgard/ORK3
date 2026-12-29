<?php
/**
 * Pinned DataTables + Flatpickr for the API key pages (F-22/F-23, F-32) and the docs
 * explorer (F-26). These pages load no third-party script (spec U18), so they take the
 * libraries from the local copies in script/vendor/ instead of cdn.datatables.net and
 * cdn.jsdelivr.net, which other house pages still use. Needs jQuery, which orkui.js
 * (loaded by the shell) already bundles; include this partial after the shell's scripts
 * are available, e.g. at the top of the page template.
 *
 * Source of each file (a changed file needs a new integrity value):
 *   jquery.dataTables-1.13.8.min.js   https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js
 *   jquery.dataTables-1.13.8.min.css  https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css
 *   flatpickr-4.6.13.min.js           https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.js  (same bytes as the npm tarball)
 *   flatpickr-4.6.13.min.css          https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.css (same bytes as the npm tarball)
 * Check:  openssl dgst -sha384 -binary <file> | openssl base64 -A
 */
$__kpv = HTTP_TEMPLATE . 'revised-frontend/script/vendor/';
?>
<link rel="stylesheet" href="<?= $__kpv ?>jquery.dataTables-1.13.8.min.css" integrity="sha384-cya1SKeBBe5YTpHgx4WoICmzqkoHTxoGqjPySUq2nLksbJ/JiKXX2RmhyLz6jwST">
<link rel="stylesheet" href="<?= $__kpv ?>flatpickr-4.6.13.min.css" integrity="sha384-RkASv+6KfBMW9eknReJIJ6b3UnjKOKC5bOUaNgIY778NFbQ8MtWq9Lr/khUgqtTt">
<script src="<?= $__kpv ?>jquery.dataTables-1.13.8.min.js" integrity="sha384-Udt767MMeKelGRBxaCfxX88YDLbViYdQ7T/gkRoB197Jf+OviZ+lsaRAOpS/MIjf"></script>
<script src="<?= $__kpv ?>flatpickr-4.6.13.min.js" integrity="sha384-5JqMv4L/Xa0hfvtF06qboNdhvuYXUku9ZrhZh3bSk8VXF0A/RuSLHpLsSV9Zqhl6"></script>
