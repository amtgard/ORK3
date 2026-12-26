<?php

include_once('class.YapoDb.php');

class YapoMysql extends YapoDb
{
    private $DBH;

    private $Data;

    private static $schema_cache = [];

    // Transaction nesting state (see BeginTrans below).
    private $__trans_depth = 0;

    private $__trans_failed = false;

    public function __construct($host, $dbname, $user, $password)
    {
        $fallback = defined('DB_PORT') ? (int) DB_PORT : 3306;
        list($host, $port) = self::splitHostPort($host, $fallback);
        $this->DBH = new PDO("mysql:host=$host;port=$port;dbname=$dbname", $user, $password);
        $this->DBH->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_WARNING);
    }

    /**
     * Legacy configs smuggle the port inside DB_HOSTNAME PDO-DSN style
     * ('db.example.com;port=24306'). Before explicit port support, that
     * fragment rode into the DSN and worked; appending our own port key
     * produced a duplicate ('...;port=24306;port=3306') and PDO used the
     * later one — the 2026-08-18 prod outage. An embedded port therefore
     * wins over the fallback; the fragment is stripped from the host so
     * the DSN only ever carries a single port key.
     *
     * @return array{0: string, 1: int} [host, port]
     */
    public static function splitHostPort($host, $fallbackPort)
    {
        $port = (int) $fallbackPort;
        if (is_string($host) && preg_match('/;\s*port\s*=\s*(\d+)/i', $host, $m)) {
            $port = (int) $m[1];
            $host = preg_replace('/;\s*port\s*=\s*\d+/i', '', $host);
        }
        return array(trim((string) $host, " \t;"), $port);
    }

    // Transaction helpers. These MUST live here (not only on YapoDb): YapoMysql declares
    // its own private $DBH, so the inherited YapoDb::Begin/Commit/Rollback would operate on
    // YapoDb's (never-initialised) $DBH and fatal with "inTransaction() on null". Same
    // contract as YapoDb: Begin() returns false (without starting one) if a txn is already
    // open or cannot start, so callers can fall back / abort; the normal WARNING error mode
    // is restored on Commit/Rollback.
    public function Begin()
    {
        if ($this->DBH->inTransaction()) {
            return false; // do not nest; caller proceeds non-transactionally
        }
        $this->DBH->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        try {
            return $this->DBH->beginTransaction();
        } catch (\Throwable $e) {
            error_log('YapoMysql::Begin() transaction start failed: ' . $e->getMessage());
            $this->DBH->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_WARNING);
            return false;
        }
    }

    public function Commit()
    {
        try {
            if ($this->DBH->inTransaction()) {
                return $this->DBH->commit();
            }
            return false;
        } catch (\Throwable $e) {
            // Log the commit failure so a production failure leaves a trace,
            // then preserve the original propagation contract by re-throwing.
            error_log('YapoMysql::Commit() failed: ' . $e->getMessage());
            throw $e;
        } finally {
            $this->DBH->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_WARNING);
        }
    }

    public function Rollback()
    {
        try {
            if ($this->DBH->inTransaction()) {
                return $this->DBH->rollBack();
            }
            return false;
        } catch (\Throwable $e) {
            error_log('YapoMysql::Rollback() failed: ' . $e->getMessage());
            return false;
        } finally {
            $this->DBH->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_WARNING);
        }
    }

    /**
     * Escapes a value for use between single quotes in hand-built SQL, using the
     * connection's own rules (character set, sql_mode). PDO::quote() returns the
     * value WITH its surrounding quotes; callers here already write their own,
     * so those are stripped. Returns null if the driver cannot quote, and the
     * caller falls back. Prefer bound parameters in new code.
     */
    public function EscapeString($value)
    {
        $quoted = $this->DBH->quote((string) $value);
        if (!is_string($quoted) || strlen($quoted) < 2 || $quoted[0] !== "'" || substr($quoted, -1) !== "'") {
            return null;
        }
        return substr($quoted, 1, -1);
    }

    public function TableDescription($table)
    {
        if (isset(self::$schema_cache[$table])) {
            return self::$schema_cache[$table];
        }
        if (function_exists('apcu_fetch')) {
            $cached = apcu_fetch('yapo_schema_' . $table, $found);
            // Treat empty Fields as a poisoned entry (DESCRIBE failed when it was cached) —
            // drop it and re-fetch.
            if ($found && !empty($cached['Fields'])) {
                self::$schema_cache[$table] = $cached;
                return $cached;
            }
            if ($found) {
                apcu_delete('yapo_schema_' . $table);
            }
        }
        // Clear any leftover bound parameters before DESCRIBE/SHOW KEYS so PDO doesn't
        // try to bind them to these placeholder-free queries (which causes them to fail
        // silently and return 0 rows — at which point we'd cache an empty schema and
        // poison every subsequent INSERT/UPDATE/find on this table for 24 hours).
        $this->Clear();
        $Keys = $this->DataSet("SHOW KEYS IN $table");
        $this->Clear();
        $Fields = $this->DataSet("describe $table");
        $this->Clear();

        $keys = array();

        while ($Keys->Next()) {
            if (!isset($keys[$Keys->Key_name]) || !is_array($keys[$Keys->Key_name])) {
                $keys[$Keys->Key_name] = array('Unique' => !$Keys->Non_unique,'Columns' => array());
            }
            $keys[$Keys->Key_name]['Columns'][] = $Keys->Column_name;
        }


        $fields = array();
        $primary_key = false;
        while ($Fields->Next()) {
            preg_match("/(.+)\((.+)\)/", $Fields->Type, $matches);
            $fields[$Fields->Field] = array(
                    'MajorType' => count($matches) < 3 ? $Fields->Type : $matches[1],
                    'MinorType' => count($matches) < 3 ? $Fields->Type : $matches[2],
                    'Type' => $Fields->Type,
                    'Null' => $Fields->Null == "NO" ? false : true,
                    'Key' => $Fields->Key,
                    'Extra' => $Fields->Extra
                );
            if (strtoupper($Fields->Key) == 'PRI') {
                $primary_key = $Fields->Field;
            }
        }

        $result = array("Keys" => $keys, "Fields" => $fields, "PrimaryKey" => $primary_key);
        // Never cache an empty Fields array — in either tier. An empty schema means
        // DESCRIBE failed (table missing mid-migration, leftover bound params, etc.).
        // Caching it would poison every subsequent save/find on this table for the
        // life of the process, with PDO ERRMODE_WARNING swallowing the error.
        if (!empty($fields)) {
            self::$schema_cache[$table] = $result;
            if (function_exists('apcu_store')) {
                apcu_store('yapo_schema_' . $table, $result, 86400);
            }
        }
        return $result;
    }

    public function GetLastInsertId()
    {
        return $this->DBH->lastInsertId();
    }

    public function GetCore($table)
    {
        return new YapoCoreMysql($this, $table);
    }

    public function Execute($sql)
    {
        if ($this->Debug) {
            echo $sql;
            print_r($this->Data);
        }
        $cnt = 3;
        do {
            $Query = $this->DBH->prepare($sql);
            if (count($this->Data) > 0) {
                $Query->execute($this->Data);
            } else {
                $Query->execute();
            }
            $failed = $this->handle_errors($cnt--, $Query);
        } while (!$failed);
    }

    public function DataSet($sql)
    {
        if ($this->Debug) {
            echo $sql;
            print_r($this->Data);
        }
        $cnt = 3;
        do {
            $Query = $this->DBH->prepare($sql);
            if (is_countable($this->Data) && count($this->Data) > 0) {
                $Query->execute($this->Data);
            } else {
                $Query->execute();
            }
            $failed = $this->handle_errors($cnt--, $Query);
        } while (!$failed);
        return new YapoResultSet($Query, $sql);
    }

    // Execute() reports nothing: PDO runs in ERRMODE_WARNING and handle_errors()
    // only loops on a dropped connection, so a failed statement is indistinguishable
    // from a successful one. Query() is no better -- it always returns a
    // YapoResultSet object, so the "if (!$this->db->query($sql)) { throw ... }"
    // idiom in the merge routines could never fire. ExecuteChecked returns false
    // when the statement really failed, so destructive multi-statement work can
    // abort and roll back instead of half-completing.
    public function ExecuteChecked($sql)
    {
        if ($this->Debug) {
            echo $sql;
            print_r($this->Data);
        }
        $cnt = 3;
        do {
            $Query = $this->DBH->prepare($sql);
            if ($Query === false) {
                return false;
            }
            if (is_countable($this->Data) && count($this->Data) > 0) {
                $ok = $Query->execute($this->Data);
            } else {
                $ok = $Query->execute();
            }
            $failed = $this->handle_errors($cnt--, $Query);
        } while (!$failed);
        return $ok && in_array($Query->errorCode(), array('00000', null), true);
    }

    // Transaction control. These have to live HERE, not on YapoDb: $DBH is
    // declared private in both classes, so a YapoDb method operating on
    // $this->DBH sees YapoDb's own (null) handle when $this is a YapoMysql.
    // Callers were already using BeginTrans()/CommitTrans()/RollbackTrans()
    // (Unit::MergeUnits), which fataled with "Call to undefined method
    // YapoMysql::BeginTrans()" on the first statement -- so that whole code path
    // had never run.
    //
    // Nested calls are tolerated: an inner Begin/Commit pair is a no-op so a
    // helper that opens its own transaction does not commit its caller's work
    // early, and a rollback anywhere unwinds the whole outermost transaction.
    public function BeginTrans()
    {
        if ($this->__trans_depth === 0) {
            $this->__trans_failed = false;
            if (!$this->DBH->inTransaction()) {
                $this->DBH->beginTransaction();
            }
        }
        $this->__trans_depth++;
        return true;
    }

    public function CommitTrans()
    {
        if ($this->__trans_depth === 0) {
            return false;
        }
        $this->__trans_depth--;
        if ($this->__trans_depth > 0) {
            return true;
        }
        if ($this->__trans_failed) {
            $this->__trans_failed = false;
            if ($this->DBH->inTransaction()) {
                $this->DBH->rollBack();
            }
            return false;
        }
        return $this->DBH->inTransaction() ? $this->DBH->commit() : true;
    }

    public function RollbackTrans()
    {
        if ($this->__trans_depth === 0) {
            return false;
        }
        $this->__trans_depth--;
        if ($this->__trans_depth > 0) {
            // An inner scope failed; remember it so the outermost commit rolls back.
            $this->__trans_failed = true;
            return true;
        }
        $this->__trans_failed = false;
        return $this->DBH->inTransaction() ? $this->DBH->rollBack() : true;
    }

    public function InTrans()
    {
        return $this->DBH->inTransaction();
    }

    // Read-only consistent snapshot (InnoDB): every SELECT on this connection until
    // EndReadSnapshot() reads the database as it was at this call, so several
    // statements that make up one answer agree with each other. Writes are refused
    // (error 1792) until it ends. Per-statement limits such as
    // SET STATEMENT max_statement_time still apply inside it.
    // Returns false and starts nothing when a transaction is already open here:
    // START TRANSACTION would silently commit it. The caller then simply reads
    // without the snapshot.
    public function BeginReadSnapshot()
    {
        if ($this->__trans_depth > 0 || $this->DBH->inTransaction()) {
            return false;
        }
        // The snapshot only holds across statements under REPEATABLE READ; this
        // SET applies to the next transaction only, so the session default is kept.
        if ($this->DBH->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false) {
            return false;
        }
        return $this->DBH->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY') !== false;
    }

    // Ends a snapshot from BeginReadSnapshot(). Nothing was written, so COMMIT and
    // ROLLBACK are equivalent; a no-op when no transaction is open.
    public function EndReadSnapshot()
    {
        if (!$this->DBH->inTransaction()) {
            return true;
        }
        return $this->DBH->exec('COMMIT') !== false;
    }

    public function Clear()
    {
        $this->Data = array();
    }

    public function __set($field, $value)
    {
        if (is_object($value)) {
            die("you cannot insert an object.");
        }
        $this->Data[":$field"] = $value;
    }

    public function SetData($Data)
    {
        $this->Data = $Data;
    }

    public function ValidateField($field_def, $value)
    {
        if (stristr($field_def['MajorType'], 'int') ||
            stristr($field_def['MajorType'], 'float') ||
            stristr($field_def['MajorType'], 'double') ||
            stristr($field_def['MajorType'], 'real') ||
            stristr($field_def['MajorType'], 'decimal') ||
            stristr($field_def['MajorType'], 'numeric')) {
            return $value;
        } elseif (strtoupper($field_def['MajorType']) == 'TIME' ||
                    stristr($field_def['MajorType'], 'timestamp')) {
            if (is_numeric($value)) {
                return date("Y-m-d H:i:s", $value);
            } else {
                return date("Y-m-d H:i:s", strtotime($value));
            }
        } elseif (stristr($field_def['MajorType'], 'date')) {
            if (is_numeric($value)) {
                return date("Y-m-d", $value);
            } else {
                return date("Y-m-d", strtotime($value));
            }
        } elseif (strtoupper($field_def['MajorType']) == 'YEAR') {
            return date("Y", strtotime($value));
        } elseif (stristr($field_def['MajorType'], 'text')) {
            // incomplete
        }
    }

}
