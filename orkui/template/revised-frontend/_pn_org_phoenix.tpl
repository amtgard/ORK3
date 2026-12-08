<?php
/*
 * The Amtgard International phoenix for a player who holds an org seat, with
 * its thank-you tooltip. Included twice on the profile hero: perched on each
 * seat pill (desktop) and beside the persona like a knight's belt (phones);
 * CSS shows one or the other. Vars: $Player['Persona'], $_osPhoenixWhere
 * ('pill' | 'name').
 */
$_osPhName  = trim((string)($Player['Persona'] ?? ''));
$_osPhThank = htmlspecialchars('Amtgard International thanks ' . ($_osPhName !== '' ? $_osPhName : 'this player') . ' for serving Amtgard at large in this position!', ENT_QUOTES, 'UTF-8');
$_osPhWhere = (($_osPhoenixWhere ?? 'pill') === 'name') ? 'name' : 'pill';
?><span class="pn-org-phoenix pn-org-phoenix-<?= $_osPhWhere ?>" role="img" aria-label="<?= $_osPhThank ?>" data-tip="<?= $_osPhThank ?>"></span>