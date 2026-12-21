<?php

require_once __DIR__ . '/WaiverProvider.php';
require_once __DIR__ . '/SignedWaiver.php';

/**
 * Digital waivers: "online form or PDF link" mode (Google Forms, JotForm, a
 * hosted PDF). ORK cannot ask the provider what was signed, so confirmation is
 * an officer or the player's own attestation. Spec §5.
 */
final class LinkProvider implements WaiverProvider
{
    public const PLACEHOLDERS = ['mundane_id', 'persona', 'given_name', 'surname', 'email', 'kingdom_id', 'kingdom_name', 'park_id', 'park_name', 'ork_ref', 'return_url'];

    public function id(): string
    {
        return 'link';
    }

    public function label(): string
    {
        return 'Online form or PDF link';
    }

    public function settingsSchema(): array
    {
        return [
            ['Key' => 'url_template', 'Label' => 'Waiver link', 'Type' => 'url', 'Required' => true, 'Default' => '',
                'Help' => 'Link to your online form or PDF. Optional placeholders, filled in per player: {' . implode('}, {', self::PLACEHOLDERS) . '}.'],
            ['Key' => 'confirm', 'Label' => 'Who confirms a signed waiver', 'Type' => 'select', 'Required' => false, 'Default' => 'officer',
                'Help' => 'Officer: an officer records it. Player: the player confirms they submitted it.',
                'Options' => [['Value' => 'officer', 'Label' => 'An officer records it'], ['Value' => 'self_attest', 'Label' => 'The player confirms it']]],
        ];
    }

    public function validateSettings(array $settings, array $secrets): array
    {
        $errors = [];
        $tpl = trim((string) ($settings['url_template'] ?? ''));
        if ($tpl === '') {
            $errors[] = 'A waiver link is required.';
        } else {
            if (strlen($tpl) > 1000) {
                $errors[] = 'The waiver link is too long (1000 characters at most).';
            }
            if (!preg_match('#^https?://[^\s/?\#]+#i', $tpl) || preg_match('/[\x00-\x20\x7f]/', $tpl)) {
                $errors[] = 'The waiver link must be a web address starting with http:// or https://.';
            }
            if (preg_match_all('/\{([^{}]*)\}/', $tpl, $m)) {
                $unknown = [];
                foreach ($m[1] as $name) {
                    if (!in_array($name, self::PLACEHOLDERS, true)) {
                        $unknown[$name] = '{' . $name . '}';
                    }
                }
                if ($unknown) {
                    $errors[] = 'Unknown placeholder ' . implode(', ', $unknown) . '. Allowed: ' . implode(', ', array_map(static fn ($p) => '{' . $p . '}', self::PLACEHOLDERS)) . '.';
                }
            }
        }
        $confirm = (string) ($settings['confirm'] ?? 'officer');
        if ($confirm !== '' && !in_array($confirm, ['officer', 'self_attest'], true)) {
            $errors[] = 'Choose who confirms a signed waiver.';
        }
        return $errors;
    }

    public function testConnection(array $settings, array $secrets, array $kingdomConfig): array
    {
        $errors = $this->validateSettings($settings, $secrets);
        return [
            'Ok' => !$errors,
            'Message' => $errors ? implode(' ', $errors) : 'The link looks valid. ORK does not contact it.',
            'Templates' => [],
            'Warnings' => [],
        ];
    }

    public function beginSigning(array $settings, array $secrets, array $signer, array $intent): array
    {
        $url = $this->render((string) ($settings['url_template'] ?? ''), $signer, $intent);
        if (!preg_match('#^https?://#i', $url)) {
            throw new RuntimeException('The waiver link is not a valid web address.');
        }
        return ['Url' => $url, 'ExpiresAt' => null, 'ConfirmKind' => 'attest'];
    }

    /** Replaces each known {placeholder} with its URL-encoded value; unknown tokens are left alone. */
    public function render(string $template, array $signer, array $intent): string
    {
        $values = [
            'mundane_id' => (string) (int) ($signer['MundaneId'] ?? 0),
            'persona' => (string) ($signer['Persona'] ?? ''),
            'given_name' => (string) ($signer['GivenName'] ?? ''),
            'surname' => (string) ($signer['Surname'] ?? ''),
            'email' => (string) ($signer['Email'] ?? ''),
            'kingdom_id' => (string) (int) ($signer['KingdomId'] ?? 0),
            'kingdom_name' => (string) ($signer['KingdomName'] ?? ''),
            'park_id' => (string) (int) ($signer['ParkId'] ?? 0),
            'park_name' => (string) ($signer['ParkName'] ?? ''),
            'ork_ref' => (string) ($intent['Reference'] ?? ''),
            'return_url' => (string) ($intent['ReturnUrl'] ?? ''),
        ];
        return (string) preg_replace_callback('/\{([a-z_]+)\}/', static function (array $m) use ($values): string {
            return array_key_exists($m[1], $values) ? rawurlencode($values[$m[1]]) : $m[0];
        }, $template);
    }

    public function supportsPull(): bool
    {
        return false;
    }

    public function fetchWaiver(array $settings, array $secrets, string $providerWaiverId): ?SignedWaiver
    {
        return null;
    }

    public function findByReference(array $settings, array $secrets, string $reference): ?SignedWaiver
    {
        return null;
    }

    public function listSince(array $settings, array $secrets, string $fromDtsIso, int $page): array
    {
        return ['Waivers' => [], 'More' => false];
    }

    public function parseWebhook(string $rawBody, array $post): ?string
    {
        return null;
    }

    public function consoleUrl(string $providerWaiverId): ?string
    {
        return null;
    }
}
