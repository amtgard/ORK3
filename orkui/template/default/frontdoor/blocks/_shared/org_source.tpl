<?php
/**
 * Shared partial: _shared/org_source.tpl — the data half of the two org blocks
 * (org_roster.tpl, org_chart.tpl): parse the block's options, read the public
 * projection through Model_OrgStructure, and cache it.
 *
 * Caller sets, before including:
 *   $fdOrgKind   'roster' | 'chart'
 * Receives from render_blocks.tpl: $blockFields.
 * Leaves behind:
 *   $fdOrgOpts   ['body_slugs' => string[], 'show_vacant' => bool, 'show_contact' => bool]
 *   $fdOrgData   the OrgPublic payload (Roster or Chart shape); [] on failure
 *
 * Public view only — this file never decides who may see what. Name consent,
 * restricted players, the personal-email opt-in and photo URL filtering all live
 * in OrgPublic. show_contact is also enforced by each template (see org_roster,
 * org_chart): with it off, no contact value is emitted anywhere.
 *
 * v1 org data is global only, so the scope is fixed at ('global', 0) whatever
 * site the block is placed on.
 *
 * Caching follows the reader contract in CmsRenderCache (ORG STRUCTURE): the
 * version stamp is read BEFORE the data it versions and is part of the payload
 * key, so an OrgManage write (BustOrg) makes every older payload unreachable at
 * once. A caught Throwable sets $fdOrgFailed and vetoes the store through
 * $storeIf, so a transient failure is retried on the next hit instead of pinning
 * an empty block; a genuinely empty org is cached on the short TTL_EMPTY clock
 * by Remember() itself.
 */
$fdOrgOpts = array(
    'body_slugs'   => class_exists('CmsRenderCache') ? CmsRenderCache::OrgBodySlugs($blockFields) : array(),
    'show_vacant'  => !empty($blockFields['show_vacant']) && $blockFields['show_vacant'] !== '0',
    // Defaults ON for both blocks (the registry's starter value), so a block saved
    // before the toggle existed shows the same published role addresses the
    // roster always has. It is part of the payload key (OrgOptionsSig), and
    // OrgPublic::Chart blanks contact itself when it is off.
    'show_contact' => !array_key_exists('show_contact', $blockFields)
        || (!empty($blockFields['show_contact']) && $blockFields['show_contact'] !== '0'),
);

$fdOrgFailed = false;
$fdOrgModel  = null;
$fdOrgVersion = null;
try {
    if (!class_exists('Model_OrgStructure')) {
        require_once DIR_MODEL . 'model.OrgStructure.php';
    }
    $fdOrgModel   = new Model_OrgStructure();
    $fdOrgVersion = $fdOrgModel->org_version('global', 0);
} catch (\Throwable $e) {
    $fdOrgFailed = true;
}

if ($fdOrgFailed || $fdOrgModel === null) {
    $fdOrgData = array();
} else {
    $fdOrgBuild = function () use ($fdOrgModel, $fdOrgKind, $fdOrgOpts, &$fdOrgFailed) {
        try {
            $rows = $fdOrgKind === 'chart'
                ? $fdOrgModel->public_chart('global', 0, $fdOrgOpts)
                : $fdOrgModel->public_roster('global', 0, $fdOrgOpts);
        } catch (\Throwable $e) {
            $fdOrgFailed = true;
            return array();
        }
        return is_array($rows) ? $rows : array();
    };
    if ($fdOrgVersion === null) {
        // No cache configured: nothing to key on, so do not cache.
        $fdOrgData = $fdOrgBuild();
    } else {
        $fdOrgData = fdBlockCache(
            $fdOrgKind === 'chart' ? CmsRenderCache::NS_ORG_CHART : CmsRenderCache::NS_ORG_ROSTER,
            $fdOrgKind === 'chart'
                ? CmsRenderCache::OrgChartKey('global', 0, $fdOrgVersion, $fdOrgOpts)
                : CmsRenderCache::OrgRosterKey('global', 0, $fdOrgVersion, $fdOrgOpts),
            CmsRenderCache::TTL,
            $fdOrgBuild,
            function ($built) use (&$fdOrgFailed) {
                return !$fdOrgFailed && is_array($built);
            }
        );
    }
    if (!is_array($fdOrgData)) {
        $fdOrgData = array();
    }
}
