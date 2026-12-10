<?php

/**
 * In-app notices to the owner of an acting API key (overview 5.2; F-30 G-03). Called by ApiKey
 * after the change has committed, so the CLI and the web pages share one set of notices.
 * Only acting keys notify: the owner is told on request, activation, rotation, suspend, resume,
 * revoke and request expiry. A notice is never allowed to fail the change it reports, and never
 * carries key material (only the key's name and prefix).
 */
class ApiKeyNotices
{
    private const TYPES = [
        'requested' => 'api_key_request',
        'activated' => 'api_key_activated',
        'rotated' => 'api_key_rotated',
        'suspended' => 'api_key_suspended',
        'resumed' => 'api_key_resumed',
        'revoked' => 'api_key_revoked',
        'expired' => 'api_key_request_expired',
    ];

    /**
     * @param string $event requested|activated|rotated|suspended|resumed|revoked|expired
     * @param array $record the key record (as ApiKey::to_record returns it)
     * @param array $ctx optional: actor_id (skip a revoke the owner did themself), grace_days
     */
    public function notify_owner_(string $event, array $record, array $ctx = []): void
    {
        try {
            if (empty($record['acts_as_owner']) || !isset(self::TYPES[$event])) {
                return;
            }
            $owner = (int)($record['owner_mundane_id'] ?? 0);
            if ($owner <= 0) {
                return;
            }
            if ($event === 'revoked' && (int)($ctx['actor_id'] ?? 0) === $owner) {
                return;   // the owner revoked it themself and already knows
            }
            $label = '"' . (string)($record['name'] ?? '') . '" (' . (string)($record['key_prefix'] ?? '') . ')';
            $msg = [
                'requested' => 'An ORK admin has asked you to confirm an API key that acts as you: ' . $label . '. Review and confirm or decline it.',
                'activated' => 'Your acting API key ' . $label . ' is now active.',
                'rotated' => 'An ORK admin has asked you to confirm a replacement for your acting API key ' . $label . '.',
                'suspended' => 'An ORK admin suspended your acting API key ' . $label . '. It stays suspended until an admin resumes it, or you revoke it.',
                'resumed' => 'An ORK admin resumed your acting API key ' . $label . '.',
                'revoked' => 'Your acting API key ' . $label . ' was revoked.',
                'expired' => 'The request for the acting API key ' . $label . ' lapsed because it was not answered in time.',
            ][$event];
            (new Notification())->Add(
                $owner,
                self::TYPES[$event],
                mb_substr($msg, 0, 400),
                (defined('UIR') ? UIR : 'index.php?Route=') . 'ApiKeyOwner'
            );
        } catch (\Throwable $e) {
            // never let a notice fail the change it reports
        }
    }
}
