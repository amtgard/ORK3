<?php

/**
 * Model for the owner's page of acting ("acts as owner") API keys (F-32). The only place
 * that page reaches ApiKey and the notifications; no SQL here.
 *
 * Ownership is decided here, before ApiKey is called: ApiKey::set_status has no ownership
 * check of its own, and a key that is not the viewer's is answered as not_found so that
 * ids of other players' keys cannot be probed. Failures keep ApiKey's shape:
 * ['ok' => false, 'error' => code, 'detail' => text]. Key material (the 'key' entry of a
 * confirm) is returned once, and is never audited, logged or put in a notification.
 */
class Model_ApiKeyOwner extends Model
{
    public const LAPSE_DAYS = 7;

    /** Plain-words labels for the scopes (overview 5.4). */
    private const SCOPE_WORDS = [
        'account' => 'Read and manage your own account',
        'players:read' => 'Read player profiles',
        'players:write' => 'Edit player profiles',
        'players:sensitive' => 'Read sensitive player details',
        'attendance:read' => 'Read attendance',
        'attendance:write' => 'Record attendance',
        'awards:write' => 'Give awards',
        'recommendations:read' => 'Read award recommendations',
        'recommendations:write' => 'Write award recommendations',
        'courts:read' => 'Read courts',
        'courts:write' => 'Manage courts',
        'org:write' => 'Edit kingdoms, parks and units',
        'events:write' => 'Manage events',
        'rsvps:write' => 'Manage event RSVPs',
        'media:write' => 'Upload images',
        'reports:read' => 'Run reports',
        'explorers:run' => 'Run explorers',
        'surveys:read' => 'Read surveys and results',
        'surveys:write' => 'Create and edit surveys',
        'surveys:respond' => 'Answer surveys',
        'qualtests:manage' => 'Manage qualification tests',
        'qualtests:take' => 'Take qualification tests',
        'credits:read' => 'Read bonus credits',
        'credits:write' => 'Manage bonus credits',
        'dues:write' => 'Record dues',
        'admin:read' => 'Read administration data',
        'admin:write' => 'Change administration data',
        'idp:integration' => 'Sign-in integration',
    ];

    /**
     * The viewer's pending, active and suspended acting keys, ready for the page: no key material,
     * scopes in plain words, the lapse date of a pending request.
     *
     * @return array<int,array>
     */
    public function list_for_owner(int $owner_id): array
    {
        $out = [];
        foreach ($this->keys()->list_owner_keys($owner_id) as $r) {
            $created = strtotime((string)$r['created_at'] . ' UTC');
            $out[] = [
                'id' => (int)$r['api_key_id'],
                'name' => (string)$r['name'],
                'description' => (string)$r['description'],
                'prefix' => (string)$r['key_prefix'],
                'status' => (string)$r['status'],
                'state' => (string)($r['state'] ?? $r['status']),
                'requested_by' => (string)($r['created_by_persona'] ?? ''),
                'scopes' => array_map(fn ($s) => ['scope' => (string)$s, 'words' => self::SCOPE_WORDS[$s] ?? (string)$s], (array)$r['scopes']),
                'allowed_ips' => array_values((array)$r['allowed_ips']),
                'expires_at' => $r['expires_at'],
                'created_at' => (string)$r['created_at'],
                'lapses_at' => $r['status'] === 'pending' && $created ? gmdate('Y-m-d H:i:s', $created + self::LAPSE_DAYS * 86400) : null,
                'last_used_at' => $r['last_used_at'],
                'rotated_from_id' => (int)$r['rotated_from_id'],
            ];
        }
        return $out;
    }

    /** True when the key exists, acts as its owner and belongs to $owner_id. */
    public function owns(int $key_id, int $owner_id): bool
    {
        return $this->owned_row($key_id, $owner_id) !== null;
    }

    /** Creates the key secret. The caller has verified the owner's password. */
    public function confirm(int $key_id, int $owner_id): array
    {
        $row = $this->owned_row($key_id, $owner_id);
        if ($row === null) {
            return $this->not_found();
        }
        $r = $this->keys()->confirm_owner_key($key_id, $owner_id);
        // When the requesting admin is the owner, ApiKey's activation notice is the one they get.
        if (!empty($r['ok']) && (int)$row['created_by'] !== $owner_id) {
            $this->notify(
                (int)$row['created_by'],
                'api_key_confirmed',
                $this->owner_name($owner_id) . ' confirmed the acting API key "' . $row['name'] . '".'
            );
        }
        return $this->redact($r);
    }

    public function decline(int $key_id, int $owner_id, string $reason): array
    {
        $row = $this->owned_row($key_id, $owner_id);
        if ($row === null) {
            return $this->not_found();
        }
        $r = $this->keys()->decline_owner_key($key_id, $owner_id, $reason);
        if (!empty($r['ok'])) {
            $this->notify(
                (int)$row['created_by'],
                'api_key_declined',
                $this->owner_name($owner_id) . ' declined the acting API key request "' . $row['name'] . '".'
            );
        }
        return $this->redact($r);
    }

    /** Revokes an active or admin-suspended acting key the viewer owns (consent can always be withdrawn). */
    public function revoke(int $key_id, int $owner_id): array
    {
        $row = $this->owned_row($key_id, $owner_id);
        if ($row === null) {
            return $this->not_found();
        }
        if (!in_array($row['status'], ['active', 'suspended'], true)) {
            return ['ok' => false, 'error' => 'conflict', 'detail' => 'Only an active or suspended key can be revoked.'];
        }
        $r = $this->keys()->set_status($key_id, 'revoked', 'revoked by owner', $owner_id);
        if (!empty($r['ok'])) {
            $this->notify(
                (int)$row['created_by'],
                'api_key_owner_revoked',
                $this->owner_name($owner_id) . ' revoked the acting API key "' . $row['name'] . '".'
            );
        }
        return $this->redact($r);
    }

    // ---- internals --------------------------------------------------------

    private function owned_row(int $key_id, int $owner_id): ?array
    {
        if ($key_id <= 0 || $owner_id <= 0) {
            return null;
        }
        $row = $this->keys()->find_by_id($key_id);
        if ($row === null || empty($row['acts_as_owner']) || (int)$row['owner_mundane_id'] !== $owner_id) {
            return null;
        }
        return $row;
    }

    private function not_found(): array
    {
        return ['ok' => false, 'error' => 'not_found', 'detail' => 'No such key.'];
    }

    private function keys(): ApiKey
    {
        require_once DIR_SERVICE . 'Api/autoload.php';
        return new ApiKey();
    }

    private function owner_name(int $owner_id): string
    {
        $p = (string)(new Player())->GetPersona($owner_id);
        return $p !== '' ? $p : 'The key owner';
    }

    private function notify(int $admin_id, string $type, string $message): void
    {
        if ($admin_id > 0) {
            (new Notification())->Add($admin_id, $type, mb_substr($message, 0, 400), (defined('UIR') ? UIR : 'index.php?Route=') . 'AdminApi/keys');
        }
    }

    private function redact(array $r): array
    {
        foreach (['record', 'previous'] as $k) {
            if (isset($r[$k]) && is_array($r[$k])) {
                unset($r[$k]['secret_hash']);
            }
        }
        return $r;
    }
}
