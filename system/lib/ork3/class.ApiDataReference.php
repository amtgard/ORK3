<?php

/**
 * Reference-data queries for API v2 (orkservice/Api/src/V2/Resources/ReferenceResource.php). New SQL for the
 * Reference family lives here, never in the API layer: constant SQL or bound parameters only (gate 5), public
 * methods have an underscore in their name, the constructor does no I/O.
 */
class ApiDataReference extends Ork3
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Every pronoun set, in id order. Replaces Pronoun::GetPronounList, which concatenates a caller-supplied id list
     * into its SQL; this query takes no input at all.
     *
     * @return list<array<string,mixed>> pronoun_id, subject, object, possessive, possessivepronoun, reflexive
     */
    public function pronoun_list(): array
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT pronoun_id, subject, object, possessive, possessivepronoun, reflexive'
            . ' FROM ' . DB_PREFIX . 'pronoun ORDER BY pronoun_id ASC'
        );
        return $this->rows($rs, 'pronoun_list');
    }

    /**
     * The global award catalogue (ork_award), ladder awards last, then titles, then by name, as the website's award
     * pickers order it. Replaces Award::GetAwardList, whose SQL uses unset variables and a column it never selects.
     * Both filters are bound parameters.
     *
     * @return list<array<string,mixed>> award_id, name, is_ladder, is_title, title_class, peerage, officer_role, deprecate
     */
    public function award_catalog(?bool $is_ladder, ?bool $is_title): array
    {
        $this->db->Clear();
        if ($is_ladder !== null) {
            $this->db->lad = $is_ladder ? 1 : 0;
        }
        if ($is_title !== null) {
            $this->db->ttl = $is_title ? 1 : 0;
        }
        $rs = $this->db->DataSet(
            'SELECT award_id, name, is_ladder, is_title, title_class, peerage, officer_role, deprecate'
            . ' FROM ' . DB_PREFIX . 'award WHERE 1=1'
            . ($is_ladder !== null ? ' AND is_ladder = :lad' : '')
            . ($is_title !== null ? ' AND is_title = :ttl' : '')
            . ' ORDER BY is_ladder, is_title, title_class DESC, name, award_id'
        );
        return $this->rows($rs, 'award_catalog');
    }

    /**
     * Read every row of a DataSet; a failed query is an exception, never "no rows" (db->query() never returns false).
     *
     * @return list<array<string,mixed>>
     */
    private function rows($rs, string $method): array
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataReference::' . $method . ' failed: SQLSTATE ' . $err[1]);
        }
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
    }
}
