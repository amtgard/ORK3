<?php

/**
 * Verified, transactional writes for the per-org record modules (Treasury, Inventory).
 *
 * PDO errors are silent in this codebase and lastInsertId() can be stale, so every write is re-read and
 * compared before it is reported as saved, and a record and its audit row share one transaction.
 *
 * The including class must have an $audit yapo object. The file name has no "class." prefix so that
 * startup.php doesn't try to instantiate it; the classes that use it require it themselves.
 */
trait VerifiedWrites
{
    /** True while the open transaction belongs to a caller (RemoveItem -> SaveEntry). */
    private $txNested = false;

    /** True once a read() failed: its empty answer means "unknown", not "none". beginTx() clears it. */
    private $readFailed = false;

    /** Run a SELECT and note when it fails, because a failed query looks just like one with no rows. */
    private function read($sql)
    {
        global $DB;
        $DB->Clear();
        $rs = $DB->DataSet($sql);
        if (!$rs || ($rs->__ERROR[0][1] ?? '') !== '00000') {
            $this->readFailed = true;
        }
        return $rs;
    }

    /** $response, unless something it was built from could not be read. */
    private function ifRead(array $response, $msg = 'This could not be read. Please try again.')
    {
        return $this->readFailed ? ProcessingError($msg) : $response;
    }

    /** Start a transaction, or join the one the caller already opened. */
    private function beginTx()
    {
        global $DB;
        $this->readFailed = false;
        $this->txNested = $DB->InTrans();
        if (!$this->txNested) {
            $DB->Clear();
            $DB->Execute('START TRANSACTION');
        }
    }

    /** False when a read failed or the COMMIT itself did. A joined transaction is left for its owner to commit. */
    private function commitTx()
    {
        global $DB;
        if ($this->readFailed) {
            return false;
        }
        if ($this->txNested) {
            return true;
        }
        $DB->Clear();
        return $DB->ExecuteChecked('COMMIT');
    }

    /** A joined transaction is left for its owner, which must roll back when it is handed an error. */
    private function rollbackTx()
    {
        global $DB;
        if (!$this->txNested) {
            $DB->Clear();
            $DB->Execute('ROLLBACK');
        }
    }

    /** Roll back the open transaction and report a write that did not land. */
    private function failTx($msg = 'The change could not be saved. Please try again.')
    {
        $this->rollbackTx();
        return ProcessingError($msg);
    }

    /** Roll back the open transaction and report a state check that failed under the row lock. */
    private function abortTx($msg)
    {
        $this->rollbackTx();
        return InvalidParameter($msg);
    }

    /** Fresh DB snapshot of a row (all columns), or null. $lock (inside a transaction) = FOR UPDATE. */
    private function readRowFrom($table, $id, $lock = false)
    {
        $rs = $this->read("SELECT * FROM " . DB_PREFIX . "$table WHERE id=" . (int)$id . " LIMIT 1" . ($lock ? ' FOR UPDATE' : ''));
        return ($rs && $rs->Next()) ? $rs->CurrentFieldSet() : null;
    }

    /** True when every $expect field matches the re-read row (numeric compare for numbers, null-aware). */
    private function rowMatches($row, $expect)
    {
        if (!is_array($row)) {
            return false;
        }
        foreach ($expect as $k => $v) {
            $got = $row[$k] ?? null;
            if ($v === null || $got === null) {
                if ($v !== $got) {
                    return false;
                }
            } elseif (is_int($v) || is_float($v)) {
                if (!is_numeric($got) || abs((float)$got - (float)$v) > 0.001) {
                    return false;
                }
            } elseif ((string)$got !== (string)$v) {
                return false;
            }
        }
        return true;
    }

    /** UPDATE the given columns (null clears one, which yapo can't do) and return the verified row, or
     *  null. $table and the keys of $set are code constants, never input. */
    private function updateRow($table, $id, $set)
    {
        global $DB;
        $assign = [];
        $DB->Clear();
        foreach ($set as $k => $v) {
            if ($v === null) {
                $assign[] = "`$k` = NULL";
            } else {
                $assign[] = "`$k` = :$k";
                $DB->$k = $v;
            }
        }
        $DB->Execute("UPDATE " . DB_PREFIX . "$table SET " . implode(', ', $assign) . " WHERE id = " . (int)$id);
        $row = $this->readRowFrom($table, $id);
        return $this->rowMatches($row, $set) ? $row : null;
    }

    /** INSERT through a yapo object and return the verified row, or null. */
    private function insertRow($yapo, $table, $fields)
    {
        $yapo->clear();
        foreach ($fields as $k => $v) {
            $yapo->$k = $v;
        }
        $yapo->save();
        $id  = (int)$yapo->id;
        $row = $id > 0 ? $this->readRowFrom($table, $id) : null;
        return $this->rowMatches($row, $fields) ? $row : null;
    }

    /** Hash of the $cols a user can edit. Sent out with a record and compared under the row lock on save, so
     *  one officer can't undo another's change. updated_at has 1-second resolution and would miss two
     *  changes within the same second; the content can't. */
    private function rowVersion($row, $cols)
    {
        $vals = [];
        foreach ($cols as $c) {
            $vals[] = (string)($row[$c] ?? '');
        }
        return sha1(json_encode($vals, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** Insert an audit row; returns its id, or 0 when it did not land. $fk names the audited row's column. */
    private function insertAudit($table, $fk, $row_id, $action, $mundane_id, $before, $after)
    {
        // yapo drops null fields from INSERT; '' clears the column instead of leaving it stale.
        $fields = [
            $fk => (int)$row_id, 'action' => $action, 'changed_by' => (int)$mundane_id,
            'changed_at' => date('Y-m-d H:i:s'),
            'before_json' => $before === null ? '' : (string)json_encode($before),
            'after_json'  => $after  === null ? '' : (string)json_encode($after),
        ];
        $row = $this->insertRow($this->audit, $table, $fields);
        return $row ? (int)$row['id'] : 0;
    }
}
