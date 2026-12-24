<?php
/**
 * cms/_editor_frame.tpl — everything the page editor and the post editor share:
 * the action bar, title, folded settings, block list, live preview and dialogs.
 * PLAIN PHP (extract()+include), NEVER Smarty. Behaviour: script/cms-editor-host.js.
 *
 * Receives $ed from Cms_edit.tpl / Cms_editpost.tpl:
 *   kind 'page'|'post', id, isNew, title, slug, slugLocked, slugPrefix, status,
 *   publishedAt, hasDraft, version, canEdit, canPublish, canDelete,
 *   settings (HTML shown under "Page settings"), before (HTML under the bar),
 *   blockHeading, seed (bool: fill a new page from its type), boot (the block
 *   engine's data, passed to CmsBlockEditor.init).
 */
$edH = function ($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};
$edKind    = $ed['kind'];
$edScopeQ  = isset($CmsScopeQuery) ? (string)$CmsScopeQuery : '';
$edPreview = UIR . ($edKind === 'post' ? 'Cms/previewpost/' : 'Cms/preview/');
?>
<div class="cms-editbar" id="cmsEditBar">
    <div class="cms-editbar-status">
        <span class="ork-badge cms-badge" id="cmsStatusBadge"></span>
        <span class="cms-editbar-hint" id="cmsSavedHint" role="status"></span>
    </div>
    <div class="cms-editbar-actions">
        <?php if ($ed['canEdit']): ?>
            <button type="button" class="cms-btn cms-btn-sm cms-btn-ghost" id="cmsSaveBtn"><i class="fas fa-save" aria-hidden="true"></i> <span>Save</span></button>
        <?php endif; ?>
        <button type="button" class="cms-btn cms-btn-ghost cms-btn-sm" id="cmsPreviewToggle"><i class="fas fa-eye" aria-hidden="true"></i> Preview</button>
        <?php if ($ed['canPublish']): ?>
            <button type="button" class="cms-btn cms-btn-primary cms-btn-sm" id="cmsPubBtn"><i class="fas fa-globe" aria-hidden="true"></i> <span>Publish</span></button>
        <?php endif; ?>
        <div class="cms-overflow">
            <button type="button" class="cms-btn cms-btn-ghost cms-btn-sm" data-overflow-toggle aria-haspopup="true" aria-expanded="false" aria-label="More actions"><i class="fas fa-ellipsis-h" aria-hidden="true"></i></button>
            <div class="cms-overflow-menu" role="menu">
                <button type="button" class="cms-overflow-item" role="menuitem" id="cmsHistoryBtn"><i class="fas fa-history" aria-hidden="true"></i> Earlier versions</button>
                <?php if ($ed['canEdit']): ?>
                    <button type="button" class="cms-overflow-item" role="menuitem" id="cmsDiscardBtn"><i class="fas fa-undo" aria-hidden="true"></i> Discard changes</button>
                <?php endif; ?>
                <?php if ($ed['canPublish']): ?>
                    <button type="button" class="cms-overflow-item" role="menuitem" id="cmsScheduleBtn"><i class="fas fa-clock" aria-hidden="true"></i> Publish later&hellip;</button>
                    <button type="button" class="cms-overflow-item" role="menuitem" id="cmsUnpubBtn"><i class="fas fa-eye-slash" aria-hidden="true"></i> <span>Take offline</span></button>
                <?php endif; ?>
                <?php if ($ed['canDelete']): ?>
                    <div class="cms-overflow-sep"></div>
                    <button type="button" class="cms-overflow-item cms-overflow-danger" role="menuitem" id="cmsDeleteBtn"><i class="fas fa-trash" aria-hidden="true"></i> Move to Trash</button>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="cms-note" role="note" id="cmsEditNote" hidden>
    <i class="fas fa-lock" aria-hidden="true"></i>
    <span id="cmsEditNoteText"></span>
</div>

<?= $ed['before'] ?? '' ?>

<div class="cms-editor cms-editor-haspreview" id="cmsEditorGrid">
    <div class="cms-editor-main">
        <div class="cms-field cms-title-field">
            <label class="cms-label" for="cmsTitle">Title</label>
            <input type="text" class="cms-input" id="cmsTitle" value="<?= $edH($ed['title']) ?>" maxlength="200">
        </div>

        <details class="cms-settings" id="cmsSettings">
            <summary>
                <span class="cms-settings-title"><?= $edKind === 'post' ? 'Post' : 'Page' ?> settings</span>
                <span class="cms-settings-sum" id="cmsSettingsSum"></span>
            </summary>
            <div class="cms-settings-body">
                <div class="cms-field">
                    <label class="cms-label" for="cmsSlug">Web address</label>
                    <input type="text" class="cms-input" id="cmsSlug" value="<?= $edH($ed['slug']) ?>" autocapitalize="off" spellcheck="false" aria-describedby="cmsSlugHelp"<?= $ed['slugLocked'] ? ' readonly' : '' ?>>
                    <div class="cms-help" id="cmsSlugHelp"><?= $edH($ed['slugPrefix']) ?><b id="cmsSlugPreview"></b><span id="cmsSlugFollows"> (follows the title until you change it)</span></div>
                </div>
                <?= $ed['settings'] ?>
            </div>
        </details>

        <?php
        $beHeading = $ed['blockHeading'];
        include DIR_TEMPLATE . 'default/cms/_block_editor.tpl';
        ?>
    </div>

    <aside class="cms-preview-pane" id="cmsPreviewPane" aria-hidden="true">
        <div class="cms-preview-pane-head">
            <span class="cms-preview-pane-title"><i class="fas fa-eye" aria-hidden="true"></i> Preview</span>
            <div class="cms-preview-devtoggle" role="group" aria-label="Preview width">
                <button type="button" class="cms-devbtn cms-devbtn-active" data-device="desktop" data-tip="Computer" aria-label="Show as on a computer"><i class="fas fa-desktop" aria-hidden="true"></i></button>
                <button type="button" class="cms-devbtn" data-device="mobile" data-tip="Phone" aria-label="Show as on a phone"><i class="fas fa-mobile-alt" aria-hidden="true"></i></button>
            </div>
            <span class="cms-spacer"></span>
            <button type="button" class="cms-btn cms-btn-sm cms-btn-ghost" id="cmsPreviewRefresh" data-tip="Update the preview" aria-label="Update the preview"><i class="fas fa-redo" aria-hidden="true"></i></button>
            <a class="cms-btn cms-btn-sm cms-btn-ghost" id="cmsPreviewOpen" href="#" target="_blank" rel="noopener" data-tip="Open what you last saved in a new tab" aria-label="Open the saved preview in a new tab"><i class="fas fa-external-link-alt" aria-hidden="true"></i></a>
            <button type="button" class="cms-btn cms-btn-sm cms-btn-ghost cms-preview-close" id="cmsPreviewClose" data-tip="Close preview" aria-label="Close preview"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <div class="cms-preview-note" id="cmsPreviewNote" role="status" aria-live="polite" style="display:none;"></div>
        <div class="cms-preview-pane-body">
            <div class="cms-preview-frame-wrap" id="cmsPreviewFrameWrap" data-device="desktop">
                <?php /* sandbox WITHOUT allow-same-origin, deliberately: this frame is fed
                         author-written content through srcdoc, and srcdoc otherwise inherits
                         the admin's own origin — one sanitizer bypass away from a script
                         running with the editing officer's session. allow-scripts stays
                         because the preview has to behave like the real page (carousels,
                         lightboxes). The two tokens are only dangerous together, so
                         allow-same-origin must never be added back. */ ?>
                <iframe class="cms-preview-iframe" id="cmsPreviewIframe" title="Preview"
                    sandbox="allow-scripts" src="about:blank"></iframe>
            </div>
        </div>
    </aside>
</div>

<?php include __DIR__ . '/_shell_bottom.tpl'; ?>

<div class="cms-modal-overlay" id="cmsHistoryModal">
    <div class="cms-modal" role="dialog" aria-modal="true" aria-labelledby="cmsHistoryTitle">
        <div class="cms-modal-head">
            <h3 id="cmsHistoryTitle">Earlier versions</h3>
            <button type="button" class="cms-modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <div class="cms-modal-body"><ul class="cms-history" id="cmsHistoryList"></ul></div>
    </div>
</div>

<?php if ($ed['canPublish']): ?>
<div class="cms-modal-overlay" id="cmsScheduleModal">
    <div class="cms-modal cms-modal-sm" role="dialog" aria-modal="true" aria-labelledby="cmsScheduleTitle">
        <div class="cms-modal-head">
            <h3 id="cmsScheduleTitle">Publish later</h3>
            <button type="button" class="cms-modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <div class="cms-modal-body">
            <div class="cms-field">
                <label class="cms-label" for="cmsScheduleWhen">Date and time (your local time)</label>
                <input type="datetime-local" class="cms-input" id="cmsScheduleWhen">
            </div>
        </div>
        <div class="cms-modal-foot">
            <button type="button" class="cms-btn cms-btn-ghost" data-close-modal>Cancel</button>
            <button type="button" class="cms-btn cms-btn-primary" id="cmsScheduleOk">Schedule</button>
        </div>
    </div>
</div>
<?php endif; ?>

<?php
$edConfig = array(
    'kind'        => $edKind,
    'id'          => $ed['id'],
    'isNew'       => $ed['isNew'],
    'status'      => $ed['status'],
    'publishedAt' => $ed['publishedAt'] ? date('c', strtotime($ed['publishedAt'])) : '',
    'hasDraft'    => $ed['hasDraft'],
    'version'     => $ed['version'],
    'slugLocked'  => $ed['slugLocked'],
    'canEdit'     => $ed['canEdit'],
    'canPublish'  => $ed['canPublish'],
    'seed'        => $ed['seed'],
    'previewUrl'  => $edPreview,
    'editUrl'     => UIR . ($edKind === 'post' ? 'Cms/editpost/' : 'Cms/edit/'),
    'listUrl'     => UIR . ($edKind === 'post' ? 'Cms/posts' : 'Cms/index') . $edScopeQ,
    'scopeQuery'  => $edScopeQ,
    'boot'        => $ed['boot'],
);
?>
<script src="<?= HTTP_TEMPLATE ?>default/script/cms-editor-host.js?v=<?= filemtime(__DIR__ . '/../script/cms-editor-host.js') ?>"></script>
<script>
window.CmsEditorHost.init(<?= json_encode($edConfig, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>);
</script>
