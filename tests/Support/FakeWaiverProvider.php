<?php

declare(strict_types=1);

require_once DIR_ORK3 . 'waiver/WaiverProvider.php';
require_once DIR_ORK3 . 'waiver/SignedWaiver.php';

/**
 * A canned WaiverProvider for the waiver tests: public properties hold the
 * returns, $calls records every call as [method, args].
 */
final class FakeWaiverProvider implements WaiverProvider
{
    /** @var list<array> */
    public array $schema = [];
    /** @var list<string> */
    public array $errors = [];
    public array $testResult = ['Ok' => true, 'Message' => 'Connected.', 'Templates' => [], 'Warnings' => []];
    public array $beginResult = ['Url' => 'https://example.test/sign', 'ExpiresAt' => null, 'ConfirmKind' => 'provider'];
    public ?SignedWaiver $fetchResult = null;
    public ?SignedWaiver $findResult = null;
    public array $listResult = ['Waivers' => [], 'More' => false];
    public ?string $webhookId = null;
    public ?Throwable $throwOnBegin = null;
    public ?Throwable $throwOnFind = null;
    public ?Throwable $throwOnList = null;
    public bool $pull = true;
    /** @var list<array{0:string,1:array}> */
    public array $calls = [];

    public function __construct(public string $id = 'smartwaiver', public string $label = 'Fake Provider')
    {
        $this->schema = [
            ['Key' => 'api_key', 'Label' => 'API key', 'Type' => 'secret', 'Required' => true, 'Default' => '', 'Help' => ''],
            ['Key' => 'template_id', 'Label' => 'Template', 'Type' => 'text', 'Required' => true, 'Default' => '', 'Help' => ''],
            ['Key' => 'accept_unverified_email', 'Label' => 'Accept unverified', 'Type' => 'bool', 'Required' => false, 'Default' => true, 'Help' => ''],
        ];
    }

    public function id(): string
    {
        return $this->id;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function settingsSchema(): array
    {
        return $this->schema;
    }

    public function validateSettings(array $settings, array $secrets): array
    {
        $this->calls[] = ['validateSettings', [$settings, $secrets]];

        return $this->errors;
    }

    public function testConnection(array $settings, array $secrets, array $kingdomConfig): array
    {
        $this->calls[] = ['testConnection', [$settings, $secrets, $kingdomConfig]];

        return $this->testResult;
    }

    public function beginSigning(array $settings, array $secrets, array $signer, array $intent): array
    {
        $this->calls[] = ['beginSigning', [$settings, $secrets, $signer, $intent]];
        if ($this->throwOnBegin !== null) {
            throw $this->throwOnBegin;
        }

        return $this->beginResult;
    }

    public function supportsPull(): bool
    {
        return $this->pull;
    }

    public function fetchWaiver(array $settings, array $secrets, string $providerWaiverId): ?SignedWaiver
    {
        $this->calls[] = ['fetchWaiver', [$providerWaiverId]];

        return $this->fetchResult;
    }

    public function findByReference(array $settings, array $secrets, string $reference): ?SignedWaiver
    {
        $this->calls[] = ['findByReference', [$reference]];
        if ($this->throwOnFind !== null) {
            throw $this->throwOnFind;
        }

        return $this->findResult;
    }

    public function listSince(array $settings, array $secrets, string $fromDtsIso, int $page): array
    {
        $this->calls[] = ['listSince', [$fromDtsIso, $page]];
        if ($this->throwOnList !== null) {
            throw $this->throwOnList;
        }

        return $this->listResult;
    }

    public function parseWebhook(string $rawBody, array $post): ?string
    {
        $this->calls[] = ['parseWebhook', [$rawBody, $post]];

        return $this->webhookId;
    }

    public function consoleUrl(string $providerWaiverId): ?string
    {
        return 'https://example.test/console?id=' . $providerWaiverId;
    }
}
