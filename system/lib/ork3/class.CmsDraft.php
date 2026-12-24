<?php

/**
 * CmsDraft — the private working copy of a page or post that is already public.
 *
 * A page nobody can see yet is edited in place. Once it is published (or
 * scheduled), saving writes here instead, so the public page only changes when
 * someone who may publish says so. One working copy per page: the last save
 * wins, guarded by Token().
 */
class CmsDraft extends CmsBase
{
    /** Settings carried by a working copy, per owner kind. */
    private const META = array(
        'page' => array('title', 'slug', 'type', 'meta_description', 'hero_media_id', 'noindex'),
        'post' => array('title', 'slug', 'excerpt', 'hero_media_id', 'tags'),
    );

    private function _pages()
    {
        return new CmsPage();
    }

    /**
     * @return array|null ['version','meta','blocks','updated_by','updated_at']
     */
    public function Get($ownerType, $ownerId)
    {
        global $DB;
        if (!$this->_tableExists(DB_PREFIX . 'cms_draft')) {
            return null;
        }
        $DB->Clear();
        $DB->owner_type = $this->_normalizeOwnerType($ownerType);
        $DB->owner_id   = (int)$ownerId;
        $row = $this->_firstRow($DB->DataSet(
            'SELECT version, meta_json, blocks_json, updated_by, updated_at FROM ' . DB_PREFIX . 'cms_draft'
            . ' WHERE owner_type = :owner_type AND owner_id = :owner_id LIMIT 1'
        ));
        if ($row === null) {
            return null;
        }
        $meta   = json_decode((string)$row['meta_json'], true);
        $blocks = json_decode((string)$row['blocks_json'], true);
        return array(
            'version'    => (string)$row['version'],
            'meta'       => is_array($meta) ? $meta : array(),
            'blocks'     => is_array($blocks) ? $blocks : array(),
            'updated_by' => (int)$row['updated_by'],
            'updated_at' => (string)$row['updated_at'],
        );
    }

    /**
     * Store the working copy. Blocks go through the same cleaning as a live
     * save, so a preview of the copy shows what will be published.
     *
     * @return bool false when the write did not land
     */
    public function Save($ownerType, $ownerId, $meta, $blocks, $uid)
    {
        global $DB;
        $ownerType = $this->_normalizeOwnerType($ownerType);
        // Unique per save and always rising, so a copy that is discarded and
        // started again can never repeat a token an open editor still holds.
        $version = (string)(int)(microtime(true) * 1000);

        $DB->Clear();
        $DB->owner_type  = $ownerType;
        $DB->owner_id    = (int)$ownerId;
        $DB->version     = $version;
        $DB->meta_json   = json_encode(
            array_intersect_key((array)$meta, array_flip(self::META[$ownerType])),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        $DB->blocks_json = json_encode(
            $this->_pages()->SanitizeBlocksForRender($blocks),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        $DB->updated_by  = (int)$uid;
        $DB->updated_at  = date('Y-m-d H:i:s');
        $DB->Execute(
            'REPLACE INTO ' . DB_PREFIX . 'cms_draft'
            . ' (owner_type, owner_id, version, meta_json, blocks_json, updated_by, updated_at)'
            . ' VALUES (:owner_type, :owner_id, :version, :meta_json, :blocks_json, :updated_by, :updated_at)'
        );
        $stored = $this->Get($ownerType, $ownerId);
        return $stored !== null && $stored['version'] === $version;
    }

    public function Discard($ownerType, $ownerId)
    {
        global $DB;
        if (!$this->_tableExists(DB_PREFIX . 'cms_draft')) {
            return true;
        }
        $DB->Clear();
        $DB->owner_type = $this->_normalizeOwnerType($ownerType);
        $DB->owner_id   = (int)$ownerId;
        $DB->Execute(
            'DELETE FROM ' . DB_PREFIX . 'cms_draft WHERE owner_type = :owner_type AND owner_id = :owner_id'
        );
        return true;
    }

    /**
     * Copy the working copy onto the page or post and remove it. Nothing changes
     * when it cannot be applied, and the working copy stays.
     *
     * @return string '' on success (or when there was nothing to apply), else
     *                a message for the author
     */
    public function Apply($ownerType, $ownerId, $uid)
    {
        $ownerType = $this->_normalizeOwnerType($ownerType);
        $ownerId   = (int)$ownerId;
        $draft     = $this->Get($ownerType, $ownerId);
        if ($draft === null) {
            return '';
        }

        $pages = $this->_pages();
        $meta  = $draft['meta'];
        $tags  = isset($meta['tags']) && is_array($meta['tags']) ? $meta['tags'] : null;
        unset($meta['tags']);
        $meta['updated_by'] = (int)$uid;

        // Settings first: a taken address is the one likely refusal, and it has
        // to be caught before any of the page has changed.
        if ($ownerType === 'post') {
            $posts = new CmsPost();
            $ok = $posts->UpdatePost($ownerId, $meta);
            if ($ok && $tags !== null) {
                $ok = $posts->SetTags($ownerId, $tags);
            }
        } else {
            $ok = $pages->UpdatePage($ownerId, $meta);
        }
        if (!$ok) {
            return 'Another ' . $ownerType . ' already uses this web address. Change the address, save, and try again.';
        }
        if ($pages->ReplaceBlocks($ownerType, $ownerId, $draft['blocks'], (int)$uid, 'publish') < 0) {
            return 'The changes could not be published. Nothing was lost: they are still saved here.';
        }
        $this->Discard($ownerType, $ownerId);
        return '';
    }

    /**
     * What an open editor compares to find out whether someone else has saved:
     * "w<version>" while there is a working copy, else the latest revision id.
     */
    public function Token($ownerType, $ownerId)
    {
        $draft = $this->Get($ownerType, $ownerId);
        if ($draft !== null) {
            return 'w' . $draft['version'];
        }
        $latest = $this->_pages()->ListRevisions($ownerType, (int)$ownerId, 1);
        return isset($latest[0]) ? (string)$latest[0]['revision_id'] : '0';
    }

    /**
     * Ids in a site that have changes waiting to go live.
     *
     * @return array<int,int> owner_id => owner_id
     */
    public function PendingIds($ownerType, $scopeType, $scopeId)
    {
        global $DB;
        if (!$this->_tableExists(DB_PREFIX . 'cms_draft')) {
            return array();
        }
        $ownerType = $this->_normalizeOwnerType($ownerType);
        $owner     = $this->_ownerTable($ownerType);
        $DB->Clear();
        $DB->owner_type = $ownerType;
        $DB->scope_type = $this->_normalizeScopeType($scopeType);
        $DB->scope_id   = (int)$scopeId;
        $out = array();
        foreach ($this->_eachRow($DB->DataSet(
            'SELECT d.owner_id FROM ' . DB_PREFIX . 'cms_draft d'
            . ' JOIN ' . DB_PREFIX . $owner['table'] . ' o ON o.' . $owner['pk'] . ' = d.owner_id'
            . ' WHERE d.owner_type = :owner_type AND o.scope_type = :scope_type AND o.scope_id = :scope_id'
            . ' AND o.deleted_at IS NULL'
        )) as $row) {
            $out[(int)$row['owner_id']] = (int)$row['owner_id'];
        }
        return $out;
    }
}
