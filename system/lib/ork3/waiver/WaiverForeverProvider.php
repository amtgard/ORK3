<?php

require_once __DIR__ . '/WaiverProvider.php';
require_once __DIR__ . '/SignedWaiver.php';
require_once __DIR__ . '/WaiverProviderExtras.php';
require_once __DIR__ . '/WaiverHttpTransport.php';
require_once __DIR__ . '/CurlWaiverTransport.php';
require_once __DIR__ . '/WaiverForeverClient.php';
require_once __DIR__ . '/WaiverForeverSignature.php';

/**
 * Digital waivers: WaiverForever adapter. Spec §15-§16.
 *
 * ORK sends nothing about the player (D23): the signing link comes from
 * requestWaiver, and the returned tracking_id is the persona round-trip
 * (tracking_id -> intent -> mundane_id, §16.2). Secrets arrive per call (never
 * stored here); exception messages never carry the key.
 */
final class WaiverForeverProvider implements WaiverProvider, WaiverWebhookInstaller
{
    public const REQUEST_TTL = 86400;
    public const PAGE_SIZE = 100;

    private const EVENTS = ['new_waiver_submitted', 'new_waiver_accepted'];
    /** Webhook event types that carry a waiver ORK may ingest (new_waiver_signed is the deprecated alias of pdf_generated). */
    private const ACCEPTED_TYPES = ['new_waiver_submitted', 'new_waiver_accepted', 'pdf_generated', 'new_waiver_signed'];

    private WaiverHttpTransport $transport;

    public function __construct(?WaiverHttpTransport $transport = null)
    {
        $this->transport = $transport ?? new CurlWaiverTransport();
    }

    public function id(): string
    {
        return 'waiverforever';
    }

    public function label(): string
    {
        return 'WaiverForever';
    }

    public function settingsSchema(): array
    {
        return [
            ['Key' => 'api_key', 'Label' => 'API key', 'Type' => 'secret', 'Required' => true, 'Default' => '',
                'Help' => 'Create it in WaiverForever under Settings, then Integration. It is stored encrypted and never shown again.'],
            ['Key' => 'template_id', 'Label' => 'Waiver template ID', 'Type' => 'text', 'Required' => true, 'Default' => '',
                'Help' => 'Use Test connection to list the templates in your account. Letters and digits only.'],
            ['Key' => 'api_base_url', 'Label' => 'API base URL', 'Type' => 'url', 'Required' => false, 'Default' => WaiverForeverClient::DEFAULT_BASE_URL,
                'Help' => 'Leave as is unless WaiverForever gave you another address. Must be https on waiverforever.com.'],
            ['Key' => 'webhook_secret', 'Label' => 'Webhook secret', 'Type' => 'secret', 'Required' => false, 'Default' => '',
                'Help' => 'Optional. Copy the app secret from WaiverForever → Webhooks. When set, ORK ignores webhook calls whose signature does not match.'],
        ];
    }

    public function validateSettings(array $settings, array $secrets): array
    {
        $errors = [];
        if (trim((string) ($secrets['api_key'] ?? '')) === '') {
            $errors[] = 'A WaiverForever API key is required.';
        }
        $tpl = trim((string) ($settings['template_id'] ?? ''));
        if ($tpl === '') {
            $errors[] = 'A waiver template ID is required.';
        } elseif (!preg_match(WaiverForeverClient::ID_PATTERN, $tpl)) {
            $errors[] = 'The waiver template ID may contain only letters and digits.';
        }
        $base = trim((string) ($settings['api_base_url'] ?? ''));
        if ($base !== '' && !WaiverForeverClient::isAllowedBaseUrl($base)) {
            $errors[] = 'The API base URL must be https on waiverforever.com.';
        }
        return $errors;
    }

    public function testConnection(array $settings, array $secrets, array $kingdomConfig): array
    {
        $warnings = [];
        try {
            $client = $this->client($settings, $secrets);
            $info = $client->userInfo();
            $templates = [];
            $disabled = [];
            foreach ($client->templates() as $t) {
                if (is_array($t) && isset($t['id']) && is_string($t['id'])) {
                    $isOff = !empty($t['disabled']);
                    $title = (string) ($t['title'] ?? $t['id']);
                    $templates[] = ['Id' => $t['id'], 'Title' => $isOff ? $title . ' (disabled)' : $title];
                    $disabled[$t['id']] = $isOff;
                }
            }
        } catch (WaiverForeverException $e) {
            $msg = $e->httpStatus === 403 ? 'WaiverForever rejected the API key.' : $e->getMessage();
            return ['Ok' => false, 'Message' => $msg, 'Templates' => [], 'Warnings' => []];
        } catch (InvalidArgumentException | RuntimeException $e) {
            return ['Ok' => false, 'Message' => $e->getMessage(), 'Templates' => [], 'Warnings' => []];
        }

        $tpl = trim((string) ($settings['template_id'] ?? ''));
        if ($tpl !== '') {
            if (!array_key_exists($tpl, $disabled)) {
                return ['Ok' => false, 'Message' => 'Template not found in this WaiverForever account.', 'Templates' => $templates, 'Warnings' => []];
            }
            if ($disabled[$tpl]) {
                $warnings[] = 'This template is disabled in WaiverForever, so players may not be able to sign it.';
            }
        }

        $url = isset($kingdomConfig['WebhookUrl']) ? (string) $kingdomConfig['WebhookUrl'] : '';
        if ($url !== '') {
            try {
                $found = false;
                foreach ($client->webhooks() as $w) {
                    if (is_array($w) && ($w['target_url'] ?? null) === $url && ($tpl === '' || ($w['template_id'] ?? null) === $tpl)) {
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    $warnings[] = 'WaiverForever has no webhook for this template that points at ORK, so new waivers will be found only when a player returns to ORK or an officer syncs. Use Install webhook.';
                }
            } catch (Throwable $e) {
                $warnings[] = 'Could not read your WaiverForever webhooks, so they were not checked.';
            }
        }
        if (trim((string) ($secrets['webhook_secret'] ?? '')) === '') {
            $warnings[] = 'No webhook secret is saved, so ORK cannot check that webhook calls really come from WaiverForever (it will still re-check each waiver with WaiverForever).';
        }

        $who = isset($info['username']) && is_string($info['username']) && $info['username'] !== '' ? ' as ' . $info['username'] : '';
        return ['Ok' => true, 'Message' => 'Connected to WaiverForever' . $who . '.', 'Templates' => $templates, 'Warnings' => $warnings];
    }

    public function disclosure(array $settings, array $signer): array
    {
        return ['SendsName' => false, 'SendsEmail' => false];
    }

    public function beginSigning(array $settings, array $secrets, array $signer, array $intent): array
    {
        $client = $this->client($settings, $secrets);
        $tpl = trim((string) ($settings['template_id'] ?? ''));
        $r = $client->requestWaiver($tpl, self::REQUEST_TTL);
        $url = (string) ($r['request_waiver_url'] ?? '');
        if (!WaiverForeverClient::isWaiverForeverUrl($url)) {
            throw new RuntimeException('WaiverForever returned an unexpected signing link.');
        }
        $tracking = (string) ($r['tracking_id'] ?? '');
        if (!preg_match(WaiverForeverClient::TRACKING_PATTERN, $tracking)) {
            throw new RuntimeException('WaiverForever returned an unexpected tracking id.');
        }
        $ttl = isset($r['ttl']) && is_numeric($r['ttl']) && (int) $r['ttl'] > 0 ? (int) $r['ttl'] : self::REQUEST_TTL;
        return ['Url' => $url, 'ExpiresAt' => date('c', time() + $ttl), 'ConfirmKind' => 'provider', 'ProviderReference' => $tracking];
    }

    public function supportsPull(): bool
    {
        return true;
    }

    public function fetchWaiver(array $settings, array $secrets, string $providerWaiverId): ?SignedWaiver
    {
        try {
            $w = $this->client($settings, $secrets)->waiver($providerWaiverId);
        } catch (WaiverForeverException $e) {
            if ($e->httpStatus === 404) {
                return null;
            }
            throw $e;
        }
        return $this->map($w);
    }

    public function findByReference(array $settings, array $secrets, string $reference): ?SignedWaiver
    {
        // An ORK-minted reference (SmartWaiver style) is never a WaiverForever tracking id.
        if (!preg_match(WaiverForeverClient::TRACKING_PATTERN, $reference) || strpos($reference, 'ork_') === 0) {
            return null;
        }
        $w = $this->client($settings, $secrets)->waiverByTracking($reference);
        return $w === null ? null : $this->map($w);
    }

    public function listSince(array $settings, array $secrets, string $fromDtsIso, int $page): array
    {
        $from = strtotime($fromDtsIso);
        $body = ['start_timestamp' => $from === false ? 0 : max(0, $from), 'page' => max(0, $page) + 1, 'per_page' => self::PAGE_SIZE];
        $tpl = trim((string) ($settings['template_id'] ?? ''));
        if ($tpl !== '') {
            $body['template_ids'] = [$tpl];
        }
        $res = $this->client($settings, $secrets)->search($body);
        $out = [];
        foreach ($res['waivers'] as $w) {
            if (is_array($w) && isset($w['id']) && is_string($w['id']) && $w['id'] !== '') {
                $out[] = $this->map($w);
            }
        }
        $perPage = max(1, $res['per_page']);
        return ['Waivers' => $out, 'More' => $res['page'] * $perPage < $res['total'] && $res['waivers'] !== []];
    }

    public function parseWebhook(string $rawBody, array $post, array $headers, array $secrets): ?array
    {
        $json = json_decode($rawBody, true);
        if (!is_array($json) || ($json['content_type'] ?? null) !== 'waiver' || !in_array($json['type'] ?? null, self::ACCEPTED_TYPES, true)) {
            return null;
        }
        $content = $json['content'] ?? null;
        if (!is_array($content) || !isset($content['id']) || !is_string($content['id']) || !preg_match(WaiverForeverClient::ID_PATTERN, $content['id'])) {
            return null;
        }
        $secret = trim((string) ($secrets['webhook_secret'] ?? ''));
        if ($secret === '') {
            return ['Id' => $content['id'], 'Verified' => null, 'Waiver' => null];
        }
        $ok = WaiverForeverSignature::check($headers, $rawBody, $secret, time()) === 'verified';
        return ['Id' => $content['id'], 'Verified' => $ok, 'Waiver' => $ok ? $this->map($content) : null];
    }

    public function consoleUrl(string $providerWaiverId): ?string
    {
        return null;
    }

    // WaiverWebhookInstaller ------------------------------------------

    public function webhookEvents(): array
    {
        return self::EVENTS;
    }

    public function listWebhooks(array $settings, array $secrets): array
    {
        $out = [];
        foreach ($this->client($settings, $secrets)->webhooks() as $w) {
            if (is_array($w) && isset($w['id']) && is_string($w['id'])) {
                $out[] = [
                    'Id' => $w['id'],
                    'Event' => (string) ($w['event'] ?? ''),
                    'TemplateId' => (string) ($w['template_id'] ?? ''),
                    'TargetUrl' => (string) ($w['target_url'] ?? ''),
                ];
            }
        }
        return $out;
    }

    public function subscribeWebhook(array $settings, array $secrets, string $event, string $targetUrl): array
    {
        if (!in_array($event, self::EVENTS, true)) {
            throw new InvalidArgumentException('Unsupported WaiverForever event.');
        }
        if (strpos($targetUrl, 'https://') !== 0) {
            throw new RuntimeException('The webhook address must be https.');
        }
        $tpl = trim((string) ($settings['template_id'] ?? ''));
        $r = $this->client($settings, $secrets)->subscribe($event, $targetUrl, $tpl);
        $id = (string) ($r['id'] ?? '');
        if (!preg_match(WaiverForeverClient::SUBSCRIPTION_ID_PATTERN, $id)) {
            throw new RuntimeException('WaiverForever returned an unexpected subscription.');
        }
        $key = isset($r['secret_key']) && is_string($r['secret_key']) && $r['secret_key'] !== '' ? $r['secret_key'] : null;
        return ['Id' => $id, 'Event' => (string) ($r['event'] ?? $event), 'TemplateId' => (string) ($r['template_id'] ?? $tpl), 'SecretKey' => $key];
    }

    public function unsubscribeWebhook(array $settings, array $secrets, string $subscriptionId): void
    {
        $this->client($settings, $secrets)->unsubscribe($subscriptionId);
    }

    // ------------------------------------------------------------------

    private function client(array $settings, array $secrets): WaiverForeverClient
    {
        $key = trim((string) ($secrets['api_key'] ?? ''));
        if ($key === '') {
            throw new RuntimeException('The WaiverForever API key is not set.');
        }
        $base = trim((string) ($settings['api_base_url'] ?? ''));
        try {
            return new WaiverForeverClient($key, $this->transport, $base !== '' ? $base : WaiverForeverClient::DEFAULT_BASE_URL);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException($e->getMessage());
        }
    }

    private function chicago(int $ts): string
    {
        return (new DateTime('@' . $ts))->setTimezone(new DateTimeZone('America/Chicago'))->format('Y-m-d H:i:s');
    }

    /** One waiver per player: minor details inside the payload are ignored. */
    private function map(array $w): SignedWaiver
    {
        $signed = isset($w['signed_at']) && is_numeric($w['signed_at']) ? (int) $w['signed_at'] : 0;
        $received = isset($w['received_at']) && is_numeric($w['received_at']) ? (int) $w['received_at'] : 0;
        $ts = $signed > 0 ? $signed : $received;
        $tracking = isset($w['tracking_id']) && is_string($w['tracking_id']) ? trim($w['tracking_id']) : '';
        $version = isset($w['template_version']) && is_string($w['template_version']) ? trim($w['template_version']) : '';
        $state = match ((string) ($w['status'] ?? '')) {
            'approved' => SignedWaiver::ACCEPTED,
            'revoked' => SignedWaiver::REVOKED,
            default => SignedWaiver::PENDING,
        };
        return new SignedWaiver(
            providerWaiverId: (string) ($w['id'] ?? ''),
            templateId: (string) ($w['template_id'] ?? ''),
            reference: $tracking === '' ? null : $tracking,
            signedAt: $ts > 0 ? $this->chicago($ts) : '',
            providerExpiresOn: null,
            providerExpired: false,
            verified: true,
            signerName: $this->signerName($w),
            state: $state,
            templateVersion: $version === '' ? null : $version,
        );
    }

    private function signerName(array $w): string
    {
        foreach ((array) ($w['data'] ?? []) as $f) {
            if (is_array($f) && ($f['type'] ?? null) === 'name_field') {
                $name = trim((string) ($f['value'] ?? ''));
                if ($name === '') {
                    $name = trim((string) ($f['first_name'] ?? '') . ' ' . (string) ($f['last_name'] ?? ''));
                }
                return mb_substr($name, 0, 100);
            }
        }
        return '';
    }
}
