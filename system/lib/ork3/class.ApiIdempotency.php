<?php

/**
 * Idempotency records for API v2 writes (plan 3.5 / 3.11). Returns arrays, never objects.
 * Every public method has an underscore in its name (the JSON bridge exposes public methods).
 */
class ApiIdempotency extends Ork3
{
    public const MAX_STORED_BODY = 65536;

    /** Seconds an in_progress record is trusted; an older one belongs to a dead process and can be reclaimed. */
    public const LEASE_SECONDS = 120;

    /**
     * Opens (or finds) the record for this key.
     *
     * @return array ['state' => new|replay|in_progress|mismatch, 'id', 'status', 'body', 'headers']
     */
    public function begin_request(int $key_id, int $actor_id, string $operation, string $idem_key, string $request_hash): array
    {
        $key_hash = hash('sha256', $idem_key);

        // A record past its retention is dead even when the purge job has not run yet.
        $this->db->Clear();
        $this->db->key_id = $key_id;
        $this->db->actor_id = $actor_id;
        $this->db->operation = $operation;
        $this->db->key_hash = $key_hash;
        $this->db->cutoff = date('Y-m-d H:i:s', time() - 24 * 3600);
        $this->db->Execute('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE api_key_id = :key_id AND actor_mundane_id = :actor_id'
            . ' AND operation = :operation AND idem_key_hash = :key_hash AND created_at < :cutoff');

        $this->db->Clear();
        $this->db->key_id = $key_id;
        $this->db->actor_id = $actor_id;
        $this->db->operation = $operation;
        $this->db->key_hash = $key_hash;
        $this->db->request_hash = $request_hash;
        $this->db->created = date('Y-m-d H:i:s');
        // The unique key makes the claim atomic; a lost race fails here and is read back below.
        $inserted = @$this->db->ExecuteChecked('INSERT INTO ' . DB_PREFIX . 'api_idempotency'
            . ' (api_key_id, actor_mundane_id, operation, idem_key_hash, request_hash, state, response_status, response_body, response_headers, created_at)'
            . " VALUES (:key_id, :actor_id, :operation, :key_hash, :request_hash, 'in_progress', 0, '', '{}', :created)");

        $row = $this->read_row_($key_id, $actor_id, $operation, $key_hash);
        if ($row === null) {
            throw new RuntimeException('Idempotency record could not be created or read back.');
        }
        $result = [
            'state' => 'new',
            'id' => (int) $row['api_idempotency_id'],
            'status' => 0,
            'body' => '',
            'headers' => [],
        ];
        if ($inserted) {
            return $result;
        }
        if (!hash_equals((string) $row['request_hash'], $request_hash)) {
            $result['state'] = 'mismatch';
            return $result;
        }
        if ($row['state'] !== 'done') {
            // Same request, still in progress: reclaim it once the lease has run out. The conditional UPDATE is
            // the atomic claim; only the caller that changes the row (rowCount 1) proceeds as 'new'.
            $this->db->Clear();
            $this->db->id = $result['id'];
            $this->db->now = date('Y-m-d H:i:s');
            $this->db->lease = date('Y-m-d H:i:s', time() - self::LEASE_SECONDS);
            $claim = $this->db->DataSet('UPDATE ' . DB_PREFIX . 'api_idempotency SET created_at = :now WHERE api_idempotency_id = :id'
                . " AND state = 'in_progress' AND created_at < :lease");
            if ($claim->Size() === 1) {
                return $result;
            }
            $result['state'] = 'in_progress';
            return $result;
        }
        $headers = json_decode((string) $row['response_headers'], true);
        $result['state'] = 'replay';
        $result['status'] = (int) $row['response_status'];
        $result['body'] = (string) $row['response_body'];
        $result['headers'] = is_array($headers) ? $headers : [];
        return $result;
    }

    /**
     * The stored answer of a COMPLETED, unexpired record for this key whose request hash matches, or null. Read-only: it never
     * claims, reclaims or deletes a record (the kernel calls it before the policy; `begin_request` runs after it).
     *
     * @return array{status:int,body:string,headers:array<string,string>}|null
     */
    public function completed_request(int $key_id, int $actor_id, string $operation, string $idem_key, string $request_hash): ?array
    {
        $row = $this->read_row_($key_id, $actor_id, $operation, hash('sha256', $idem_key));
        if ($row === null || $row['state'] !== 'done' || !hash_equals((string) $row['request_hash'], $request_hash)) {
            return null;
        }
        if ((string) $row['created_at'] < date('Y-m-d H:i:s', time() - 24 * 3600)) {
            return null; // past its retention: begin_request deletes it and the request runs as new
        }
        $headers = json_decode((string) $row['response_headers'], true);
        return ['status' => (int) $row['response_status'], 'body' => (string) $row['response_body'], 'headers' => is_array($headers) ? $headers : []];
    }

    /** $headers: only Location and ETag are kept. A body over 64 KiB is dropped (status and headers only). */
    public function complete_request(int $id, int $status, string $body, array $headers): void
    {
        $keep = [];
        foreach ($headers as $name => $value) {
            foreach (['Location', 'ETag'] as $allowed) {
                if (strcasecmp((string) $name, $allowed) === 0) {
                    $keep[$allowed] = (string) $value;
                }
            }
        }
        if (strlen($body) > self::MAX_STORED_BODY) {
            $body = '';
        }
        $this->db->Clear();
        $this->db->id = $id;
        $this->db->status = $status;
        $this->db->body = $body;
        $this->db->headers = $keep === [] ? '{}' : json_encode($keep, JSON_UNESCAPED_SLASHES);
        $this->db->Execute('UPDATE ' . DB_PREFIX . "api_idempotency SET state = 'done', response_status = :status,"
            . ' response_body = :body, response_headers = :headers WHERE api_idempotency_id = :id');
    }

    public function abandon_request(int $id): void
    {
        $this->db->Clear();
        $this->db->id = $id;
        $this->db->Execute('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE api_idempotency_id = :id');
    }

    /**
     * Deletes the records of one operation older than $seconds (W-19 fix round 1, C-1: survey respondent writes keep their
     * records only about ten minutes, so no record dates a player's answering for long). Served by ix_created; the
     * operation filter runs on the rows the cutoff leaves. Called by the kernel on each keyed request of such an operation
     * and by `bin/api-maintenance.php` (hourly, CL-P3C); returns the number of records removed.
     */
    public function purge_operation(string $operation, int $seconds): int
    {
        $cutoff = date('Y-m-d H:i:s', time() - max(60, $seconds));
        $this->db->Clear();
        $this->db->operation = $operation;
        $this->db->cutoff = $cutoff;
        $count = $this->db->DataSet('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'api_idempotency WHERE operation = :operation AND created_at < :cutoff');
        $n = $count && $count->Next() ? (int) $count->n : 0;
        $this->db->Clear();
        $this->db->operation = $operation;
        $this->db->cutoff = $cutoff;
        $this->db->Execute('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE operation = :operation AND created_at < :cutoff');
        return $n;
    }

    /** Deletes records older than $hours; returns the number removed. */
    public function purge_expired(int $hours = 24): int
    {
        $hours = max(1, $hours);
        $cutoff = date('Y-m-d H:i:s', time() - $hours * 3600);
        $this->db->Clear();
        $this->db->cutoff = $cutoff;
        $count = $this->db->DataSet('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'api_idempotency WHERE created_at < :cutoff');
        $n = 0;
        if ($count->Next()) {
            $n = (int) $count->n;
        }
        $this->db->Clear();
        $this->db->cutoff = $cutoff;
        $this->db->Execute('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE created_at < :cutoff');
        return $n;
    }

    private function read_row_(int $key_id, int $actor_id, string $operation, string $key_hash): ?array
    {
        $this->db->Clear();
        $this->db->key_id = $key_id;
        $this->db->actor_id = $actor_id;
        $this->db->operation = $operation;
        $this->db->key_hash = $key_hash;
        $rs = $this->db->DataSet('SELECT api_idempotency_id, request_hash, state, response_status, response_body, response_headers, created_at'
            . ' FROM ' . DB_PREFIX . 'api_idempotency WHERE api_key_id = :key_id AND actor_mundane_id = :actor_id'
            . ' AND operation = :operation AND idem_key_hash = :key_hash LIMIT 1');
        if (!$rs->Next()) {
            return null;
        }
        return [
            'api_idempotency_id' => $rs->api_idempotency_id,
            'request_hash' => $rs->request_hash,
            'state' => $rs->state,
            'response_status' => $rs->response_status,
            'response_body' => $rs->response_body,
            'response_headers' => $rs->response_headers,
            'created_at' => $rs->created_at,
        ];
    }
}
