<?php
/**
 * cms/_trash.tpl — the Trash under the page list and the post list.
 * PLAIN PHP (extract()+include), NEVER Smarty. Filled on open by CmsAdmin.trash().
 *
 * Receives: $trashKind 'page' | 'post'
 */
?>
<div class="cms-trash-section" id="cmsTrash" data-kind="<?= $trashKind === 'post' ? 'post' : 'page' ?>">
    <button type="button" class="cms-btn cms-btn-sm cms-btn-ghost" data-trash-toggle aria-expanded="false" aria-controls="cmsTrashList">
        <i class="fas fa-trash-alt" aria-hidden="true"></i> Trash
    </button>
    <ul class="cms-history" id="cmsTrashList" hidden></ul>
</div>
