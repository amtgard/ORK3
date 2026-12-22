<?php

require_once __DIR__ . '/WaiverProvider.php';
require_once __DIR__ . '/SignedWaiver.php';
require_once __DIR__ . '/WaiverHttpTransport.php';
require_once __DIR__ . '/CurlWaiverTransport.php';
require_once __DIR__ . '/SmartWaiverClient.php';

/**
 * Digital waivers: SmartWaiver (v4 API) adapter. Spec §4.
 * Secrets arrive per call (never stored here); exception messages never carry the key.
 */
final class SmartWaiverProvider implements WaiverProvider
{
    private const PREFILL_SECONDS = 86400;
    private const PAGE_SIZE = 300;

    private WaiverHttpTransport $transport;

    public function __construct(?WaiverHttpTransport $transport = null)
    {
        $this->transport = $transport ?? new CurlWaiverTransport();
    }

    public function id(): string
    {
        return 'smartwaiver';
    }

    public function label(): string
    {
        return 'SmartWaiver';
    }

    public function settingsSchema(): array
    {
        return [
            ['Key' => 'api_key', 'Label' => 'API key', 'Type' => 'secret', 'Required' => true, 'Default' => '',
                'Help' => 'Create it in your SmartWaiver dashboard (Generate API token). It is stored encrypted and never shown again.'],
            ['Key' => 'template_id', 'Label' => 'Waiver template ID', 'Type' => 'text', 'Required' => true, 'Default' => '',
                'Help' => 'Use Test connection to list the templates in your account.'],
            ['Key' => 'api_base_url', 'Label' => 'API base URL', 'Type' => 'url', 'Required' => false, 'Default' => SmartWaiverClient::DEFAULT_BASE_URL,
                'Help' => 'Leave as is unless SmartWaiver gave you another address. Must be https on smartwaiver.com.'],
            ['Key' => 'lock_prefill', 'Label' => 'Lock the prefilled name', 'Type' => 'bool', 'Required' => false, 'Default' => true,
                'Help' => 'Players cannot change the name ORK fills in.'],
            ['Key' => 'accept_unverified_email', 'Label' => 'Accept waivers with an unverified email', 'Type' => 'bool', 'Required' => false, 'Default' => true,
                'Help' => 'When off, a waiver counts only after the signer verifies their email with SmartWaiver.'],
            ['Key' => 'prefill_email', 'Label' => 'Send the player\'s email to SmartWaiver', 'Type' => 'bool', 'Required' => false, 'Default' => false,
                'Help' => 'Prefills the email question. Off by default for privacy.'],
        ];
    }

    public function validateSettings(array $settings, array $secrets): array
    {
        $errors = [];
        if (trim((string) ($secrets['api_key'] ?? '')) === '') {
            $errors[] = 'A SmartWaiver API key is required.';
        }
        $tpl = trim((string) ($settings['template_id'] ?? ''));
        if ($tpl === '') {
            $errors[] = 'A waiver template ID is required.';
        } elseif (!preg_match(SmartWaiverClient::ID_PATTERN, $tpl)) {
            $errors[] = 'The waiver template ID may contain only letters and digits.';
        }
        $base = trim((string) ($settings['api_base_url'] ?? ''));
        if ($base !== '' && !SmartWaiverClient::isAllowedBaseUrl($base)) {
            $errors[] = 'The API base URL must be https on smartwaiver.com.';
        }
        return $errors;
    }

    public function testConnection(array $settings, array $secrets, array $kingdomConfig): array
    {
        $warnings = [];
        try {
            $client = $this->client($settings, $secrets);
            $templates = [];
            foreach ($client->templates(true) as $t) {
                if (is_array($t) && isset($t['templateId'])) {
                    $templates[] = ['Id' => (string) $t['templateId'], 'Title' => (string) ($t['title'] ?? $t['templateId'])];
                }
            }
        } catch (SmartWaiverException $e) {
            $msg = ($e->httpStatus === 401 || $e->httpStatus === 403 || $e->type === 'auth_error')
                ? 'SmartWaiver rejected the API key.'
                : $e->getMessage();
            return ['Ok' => false, 'Message' => $msg, 'Templates' => [], 'Warnings' => []];
        } catch (InvalidArgumentException | RuntimeException $e) {
            return ['Ok' => false, 'Message' => $e->getMessage(), 'Templates' => [], 'Warnings' => []];
        }

        $tpl = trim((string) ($settings['template_id'] ?? ''));
        if ($tpl !== '') {
            $found = false;
            foreach ($templates as $t) {
                if ($t['Id'] === $tpl) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return ['Ok' => false, 'Message' => 'Template not found in this SmartWaiver account.', 'Templates' => $templates, 'Warnings' => []];
            }
        }

        try {
            $s = $client->settings();
            $rolling = $s['console']['rollingExpiration'] ?? $s['rollingExpiration'] ?? null;
            $w = $this->expiryWarning(is_string($rolling) ? $rolling : null, $kingdomConfig['ExpireDays'] ?? null);
            if ($w !== null) {
                $warnings[] = $w;
            }
        } catch (Throwable $e) {
            $warnings[] = 'Could not read your SmartWaiver expiration setting, so it was not compared with ORK\'s.';
        }

        return ['Ok' => true, 'Message' => 'Connected to SmartWaiver.', 'Templates' => $templates, 'Warnings' => $warnings];
    }

    public function disclosure(array $settings, array $signer): array
    {
        $hasName = trim((string) ($signer['GivenName'] ?? '')) !== '' && trim((string) ($signer['Surname'] ?? '')) !== '';
        return [
            'SendsName' => $hasName,
            'SendsEmail' => $this->flag($settings, 'prefill_email', false) && trim((string) ($signer['Email'] ?? '')) !== '',
        ];
    }

    public function beginSigning(array $settings, array $secrets, array $signer, array $intent): array
    {
        $client = $this->client($settings, $secrets);
        $tpl = trim((string) ($settings['template_id'] ?? ''));
        $ref = (string) ($intent['Reference'] ?? '');
        if (!preg_match(SmartWaiverClient::EXTERNAL_ID_PATTERN, $ref)) {
            throw new RuntimeException('Invalid waiver reference.');
        }
        $given = trim((string) ($signer['GivenName'] ?? ''));
        $surname = trim((string) ($signer['Surname'] ?? ''));
        $hasName = $given !== '' && $surname !== '';
        $body = [
            'expiration' => self::PREFILL_SECONDS,
            'lockdownPrefill' => $this->flag($settings, 'lock_prefill', true) && $hasName,
            'anyoneElseHidden' => false,  // a parent may add children to the same waiver; it still links to the initiating player
        ];
        if ($hasName) {
            $body['participants'] = [['firstName' => $given, 'lastName' => $surname]];
        }
        $email = trim((string) ($signer['Email'] ?? ''));
        if ($this->flag($settings, 'prefill_email', false) && $email !== '') {
            $body['email'] = $email;
        }
        $body['externalId'] = $ref;

        $prefill = $client->prefill($tpl, $body);
        $url = (string) ($prefill['url'] ?? '');
        if (!SmartWaiverClient::isSmartWaiverUrl($url)) {
            throw new RuntimeException('SmartWaiver returned an unexpected signing link.');
        }
        return ['Url' => $url, 'ExpiresAt' => date('c', time() + self::PREFILL_SECONDS), 'ConfirmKind' => 'provider', 'ProviderReference' => null];
    }

    public function supportsPull(): bool
    {
        return true;
    }

    public function fetchWaiver(array $settings, array $secrets, string $providerWaiverId): ?SignedWaiver
    {
        try {
            $w = $this->client($settings, $secrets)->waiver($providerWaiverId);
        } catch (SmartWaiverException $e) {
            if ($e->httpStatus === 404) {
                return null;
            }
            throw $e;
        }
        return $this->map($w);
    }

    public function findByReference(array $settings, array $secrets, string $reference): ?SignedWaiver
    {
        $items = $this->client($settings, $secrets)->waivers(['externalId' => $reference, 'limit' => 5]);
        $best = null;
        $bestTs = null;
        foreach ($items as $it) {
            if (!is_array($it) || empty($it['waiverId'])) {
                continue;
            }
            $ts = $this->toChicago((string) ($it['createdOn'] ?? ''));
            if ($best === null || strcmp($ts, (string) $bestTs) > 0) {
                $best = $it;
                $bestTs = $ts;
            }
        }
        if ($best === null) {
            return null;
        }
        return $this->fetchWaiver($settings, $secrets, (string) $best['waiverId']);
    }

    public function listSince(array $settings, array $secrets, string $fromDtsIso, int $page): array
    {
        // SmartWaiver docs (GET /v4/waivers): limit 1-300; "offset: How many pages to paginate
        // through. Based on the limit. So if limit is 300, offsets to Waivers 301 - 600" -- i.e.
        // `offset` is a zero-based PAGE index (offset=1 is records 301-600), not a record offset.
        $query = ['fromDts' => $fromDtsIso, 'limit' => self::PAGE_SIZE, 'offset' => max(0, $page)];
        $tpl = trim((string) ($settings['template_id'] ?? ''));
        if ($tpl !== '') {
            $query = ['templateId' => $tpl] + $query;
        }
        $items = $this->client($settings, $secrets)->waivers($query);
        $out = [];
        foreach ($items as $it) {
            if (is_array($it) && !empty($it['waiverId'])) {
                $out[] = $this->map($it);
            }
        }
        return ['Waivers' => $out, 'More' => count($items) >= self::PAGE_SIZE];
    }

    public function parseWebhook(string $rawBody, array $post, array $headers, array $secrets): ?array
    {
        $data = $post;
        if (!$data && trim($rawBody) !== '') {
            $json = json_decode($rawBody, true);
            if (is_array($json)) {
                $data = isset($json['payload']) && is_array($json['payload']) ? $json['payload'] + $json : $json;
            } else {
                parse_str($rawBody, $data);
            }
        }
        if (!is_array($data) || !isset($data['unique_id']) || !is_string($data['unique_id'])) {
            return null;
        }
        if (isset($data['event']) && $data['event'] !== 'new-waiver') {
            return null;
        }
        $id = trim($data['unique_id']);
        return preg_match(SmartWaiverClient::ID_PATTERN, $id) ? ['Id' => $id, 'Verified' => null, 'Waiver' => null] : null;
    }

    public function consoleUrl(string $providerWaiverId): ?string
    {
        if (!preg_match(SmartWaiverClient::ID_PATTERN, $providerWaiverId)) {
            return null;
        }
        return 'https://app.smartwaiver.com/console?id=' . rawurlencode($providerWaiverId);
    }

    // ------------------------------------------------------------------

    private function client(array $settings, array $secrets): SmartWaiverClient
    {
        $key = trim((string) ($secrets['api_key'] ?? ''));
        if ($key === '') {
            throw new RuntimeException('The SmartWaiver API key is not set.');
        }
        $base = trim((string) ($settings['api_base_url'] ?? ''));
        try {
            return new SmartWaiverClient($key, $this->transport, $base !== '' ? $base : SmartWaiverClient::DEFAULT_BASE_URL);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException($e->getMessage());
        }
    }

    private function flag(array $settings, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $settings) || $settings[$key] === null || $settings[$key] === '') {
            return $default;
        }
        $v = $settings[$key];
        if (is_string($v)) {
            return !in_array(strtolower($v), ['0', 'false', 'off', 'no'], true);
        }
        return (bool) $v;
    }

    /** createdOn has no zone in the docs; treated as UTC (a string carrying its own offset keeps it). */
    private function toChicago(string $s): string
    {
        if (trim($s) === '') {
            return '';
        }
        try {
            $d = new DateTime($s, new DateTimeZone('UTC'));
        } catch (Exception $e) {
            return '';
        }
        return $d->setTimezone(new DateTimeZone('America/Chicago'))->format('Y-m-d H:i:s');
    }

    /** One waiver per player: minor/guardian details in the payload are ignored (spec decisions table). */
    private function map(array $w): SignedWaiver
    {
        $exp = trim((string) ($w['expirationDate'] ?? ''));
        $expDate = preg_match('/^\d{4}-\d{2}-\d{2}/', $exp) ? substr($exp, 0, 10) : null;
        $ref = isset($w['externalId']) ? trim((string) $w['externalId']) : '';
        return new SignedWaiver(
            providerWaiverId: (string) ($w['waiverId'] ?? ''),
            templateId: (string) ($w['templateId'] ?? ''),
            reference: $ref === '' ? null : $ref,
            signedAt: $this->toChicago((string) ($w['createdOn'] ?? '')),
            providerExpiresOn: $expDate,
            providerExpired: (bool) ($w['expired'] ?? false),
            verified: (bool) ($w['verified'] ?? true),
            signerName: trim((string) ($w['firstName'] ?? '') . ' ' . (string) ($w['lastName'] ?? '')),
            state: SignedWaiver::ACCEPTED,
            templateVersion: null,
        );
    }

    /** Warn when SmartWaiver's own rolling expiration differs from the kingdom's ORK setting. */
    private function expiryWarning(?string $rolling, mixed $orkDays): ?string
    {
        if ($rolling === null || $rolling === '' || strtolower($rolling) === 'never') {
            return null;
        }
        if (!preg_match('/^(\d+)([DM])$/i', trim($rolling), $m)) {
            return null;
        }
        $days = (int) $m[1] * (strtoupper($m[2]) === 'M' ? 30 : 1);
        $ork = ($orkDays === null || $orkDays === '') ? null : (int) $orkDays;
        if ($ork !== null && $ork === $days) {
            return null;
        }
        return 'SmartWaiver is set to expire waivers after ' . $rolling . ', which differs from ORK\'s '
            . ($ork !== null ? $ork . ' days' : 'no expiration') . '. Waivers may show as expired in SmartWaiver before or after ORK expires them.';
    }
}
