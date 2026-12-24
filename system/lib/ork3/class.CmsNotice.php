<?php

/**
 * CmsNotice — the one-line notice across the top of a site ("No park day this
 * Sunday"). One per site, plain text, live the moment it is saved.
 */
class CmsNotice extends CmsBase
{
    public const MAX_LENGTH = 160;

    /** The notice showing now, or ''. */
    public function Current($scopeType, $scopeId)
    {
        return (string)($this->Get($scopeType, $scopeId)['body'] ?? '');
    }

    /** @return array|null ['body','ends_at'] while it is showing */
    public function Get($scopeType, $scopeId)
    {
        global $DB;
        $DB->Clear();
        $DB->scope_type = $this->_normalizeScopeType($scopeType);
        $DB->scope_id   = (int)$scopeId;
        return $this->_firstRow($DB->DataSet(
            'SELECT body, ends_at FROM ' . DB_PREFIX . 'cms_notice'
            . ' WHERE scope_type = :scope_type AND scope_id = :scope_id AND (ends_at IS NULL OR ends_at > NOW())'
        ));
    }

    /**
     * Put a notice up, or take it down with an empty text.
     *
     * @param int $days how long it shows; 0 = until it is taken down
     */
    public function Save($scopeType, $scopeId, $text, $days, $actorId)
    {
        global $DB;
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$text)));
        $text = mb_substr($text, 0, self::MAX_LENGTH, 'UTF-8');
        $DB->Clear();
        $DB->scope_type = $this->_normalizeScopeType($scopeType);
        $DB->scope_id   = (int)$scopeId;
        if ($text === '') {
            return (bool)$DB->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'cms_notice WHERE scope_type = :scope_type AND scope_id = :scope_id');
        }
        $DB->body       = $text;
        $DB->updated_by = (int)$actorId;
        $days = max(0, min(365, (int)$days));
        return (bool)$DB->ExecuteChecked(
            'REPLACE INTO ' . DB_PREFIX . 'cms_notice (scope_type, scope_id, body, ends_at, updated_by, updated_at)'
            . ' VALUES (:scope_type, :scope_id, :body, ' . ($days > 0 ? 'DATE_ADD(NOW(), INTERVAL ' . $days . ' DAY)' : 'NULL') . ', :updated_by, NOW())'
        );
    }
}
