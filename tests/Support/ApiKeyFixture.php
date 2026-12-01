<?php

declare(strict_types=1);

/**
 * Keys for API tests. Builds them only through ApiKey::generate_key and
 * ApiKey::hash_key (one copy of the format and the HMAC) and writes the row
 * through its own PDO. cleanup() removes every key it made and their audit rows.
 *
 * seedApiKey(overrides) returns ['key' => <full key>, 'row' => <typed record incl. secret_hash>].
 * Overrides are column names (scopes, allowed_origins and allowed_ips as arrays), plus
 * 'hash_version' (the row is hashed under that version's pepper), 'secret_hash' => ''
 * (a pending request: no usable secret) and 'prefix' (a fixed prefix, for collision tests).
 */
final class ApiKeyFixture
{
    /** @var list<int> */
    private array $ids = [];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function create(): self
    {
        return new self(new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        ));
    }

    /** @return array{key:string,row:array} */
    public function seedApiKey(array $overrides = []): array
    {
        $type = (string)($overrides['key_type'] ?? 'secret');
        $env = (string)($overrides['environment'] ?? 'live');
        $gen = ApiKey::generate_key($type, $env);
        $key = $gen['key'];
        $prefix = (string)($overrides['prefix'] ?? $gen['prefix']);
        if ($prefix !== $gen['prefix']) {
            $key = str_replace('_' . $gen['prefix'] . '_', '_' . $prefix . '_', $key);
        }
        $version = (int)($overrides['hash_version'] ?? ORK_API_KEY_PEPPER_VERSION);
        $hash = array_key_exists('secret_hash', $overrides) ? (string)$overrides['secret_hash'] : ApiKey::hash_key($key, $version);

        $owner = $overrides['owner_mundane_id'] ?? (int)$this->pdo->query('SELECT mundane_id FROM ' . DB_PREFIX . 'mundane ORDER BY mundane_id ASC LIMIT 1')->fetchColumn();
        $row = [
            'key_prefix' => $prefix,
            'key_type' => $type,
            'environment' => $env,
            'secret_hash' => $hash,
            'hash_version' => $version,
            'name' => 'fixture-' . bin2hex(random_bytes(3)),
            'description' => '',
            'owner_mundane_id' => (int)$owner,
            'contact_email' => '',
            'scopes' => ['players:read'],
            'acts_as_owner' => 0,
            'allowed_origins' => [],
            'allowed_ips' => [],
            'rate_per_minute' => 0,
            'quota_per_day' => 0,
            'status' => 'active',
            'owner_confirmed_at' => null,
            'expires_at' => null,
            'rotated_from_id' => 0,
            'rotation_grace_days' => 0,
            'created_by' => (int)$owner,
            'created_at' => gmdate('Y-m-d H:i:s'),
            'revoked_by' => 0,
            'revoked_at' => null,
            'status_reason' => '',
            'last_used_at' => null,
            'last_client' => '',
        ];
        if (!empty($overrides['acts_as_owner'])) {
            // A well-formed acting key (overview 5.2): KeyAuthenticator refuses one without these (F-30 G-09).
            $row['allowed_ips'] = ['0.0.0.0/0', '::/0'];
            $row['expires_at'] = gmdate('Y-m-d H:i:s', time() + 30 * 86400);
        }
        foreach ($overrides as $k => $v) {
            if ($k !== 'prefix' && array_key_exists($k, $row)) {
                $row[$k] = $v;
            }
        }
        $row['key_prefix'] = $prefix;
        $row['secret_hash'] = $hash;
        $row['hash_version'] = $version;
        foreach (['scopes', 'allowed_origins', 'allowed_ips'] as $j) {
            if (is_array($row[$j])) {
                $row[$j] = json_encode(array_values($row[$j]));
            }
        }
        $cols = array_keys($row);
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'api_key (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')'
        )->execute(array_values($row));
        $id = (int)$this->pdo->lastInsertId();
        $this->ids[] = $id;

        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = ?');
        $st->execute([$id]);
        $db = $st->fetch(PDO::FETCH_ASSOC);
        foreach (['api_key_id', 'hash_version', 'owner_mundane_id', 'acts_as_owner', 'rate_per_minute', 'quota_per_day', 'rotated_from_id', 'rotation_grace_days', 'created_by', 'revoked_by'] as $i) {
            $db[$i] = (int)$db[$i];
        }
        foreach (['scopes', 'allowed_origins', 'allowed_ips'] as $j) {
            $db[$j] = json_decode((string)$db[$j], true) ?: [];
        }
        return ['key' => $key, 'row' => $db];
    }

    /** Also tracks keys created through ApiKey so a test's cleanup removes them. */
    public function track(int $id): void
    {
        $this->ids[] = $id;
    }

    public function cleanup(): void
    {
        foreach (array_reverse($this->ids) as $id) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_audit WHERE api_key_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = ?')->execute([$id]);
        }
        $this->ids = [];
    }
}
