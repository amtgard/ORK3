<?php

declare(strict_types=1);

require_once DIR_ORK3 . 'waiver/WaiverProvider.php';
require_once DIR_ORK3 . 'waiver/SignedWaiver.php';
require_once DIR_ORK3 . 'waiver/WaiverProviderExtras.php';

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
    public array $beginResult = ['Url' => 'https://example.test/sign', 'ExpiresAt' => null, 'ConfirmKind' => 'provider', 'ProviderReference' => null];
    public array $disclosureResult = ['SendsName' => false, 'SendsEmail' => false];
    public ?SignedWaiver $fetchResult = null;
    /** @var array<string,?SignedWaiver> per provider waiver id; wins over $fetchResult (null value = 404) */
    public array $fetchById = [];
    /** @var array<string,Throwable> per provider waiver id */
    public array $throwOnFetchId = [];
    public ?Throwable $throwOnFetch = null;
    public ?SignedWaiver $findResult = null;
    public array $listResult = ['Waivers' => [], 'More' => false];
    /** @var ?Closure(int):array when set, serves listSince per page (overrides $listResult) */
    public ?Closure $listFn = null;
    /** @var ?array{Id:string,Verified:?bool,Waiver:?SignedWaiver} */
    public ?array $webhookResult = null;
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

    public function disclosure(array $settings, array $signer): array
    {
        $this->calls[] = ['disclosure', [$settings, $signer]];

        return $this->disclosureResult;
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
        if (isset($this->throwOnFetchId[$providerWaiverId])) {
            throw $this->throwOnFetchId[$providerWaiverId];
        }
        if ($this->throwOnFetch !== null) {
            throw $this->throwOnFetch;
        }
        if (array_key_exists($providerWaiverId, $this->fetchById)) {
            return $this->fetchById[$providerWaiverId];
        }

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

        return $this->listFn !== null ? ($this->listFn)($page) : $this->listResult;
    }

    public function parseWebhook(string $rawBody, array $post, array $headers, array $secrets): ?array
    {
        $this->calls[] = ['parseWebhook', [$rawBody, $post, $headers, $secrets]];

        return $this->webhookResult;
    }

    public function consoleUrl(string $providerWaiverId): ?string
    {
        return 'https://example.test/console?id=' . $providerWaiverId;
    }
}


/**
 * A canned WaiverForever-shaped provider: pull mode, in-memory webhook
 * subscriptions and a note log, for Waiver tests that need the installer and
 * annotator interfaces.
 */
final class FakeWaiverForeverProvider implements WaiverProvider, WaiverWebhookInstaller
{
    public array $schema = [];
    /** @var list<string> */
    public array $errors = [];
    public array $testResult = ['Ok' => true, 'Message' => 'Connected.', 'Templates' => [], 'Warnings' => []];
    public array $beginResult = ['Url' => 'https://app.waiverforever.com/pending/abc', 'ExpiresAt' => null, 'ConfirmKind' => 'provider', 'ProviderReference' => 'trk0001'];
    public array $disclosureResult = ['SendsName' => false, 'SendsEmail' => false];
    public ?SignedWaiver $fetchResult = null;
    /** @var array<string,?SignedWaiver> */
    public array $fetchById = [];
    /** @var array<string,Throwable> */
    public array $throwOnFetchId = [];
    public ?Throwable $throwOnFetch = null;
    public ?SignedWaiver $findResult = null;
    /** @var array<string,?SignedWaiver> per reference; wins over $findResult */
    public array $findByRef = [];
    public array $listResult = ['Waivers' => [], 'More' => false];
    /** @var ?Closure(int):array when set, serves listSince per page (overrides $listResult) */
    public ?Closure $listFn = null;
    /** @var ?array{Id:string,Verified:?bool,Waiver:?SignedWaiver} */
    public ?array $webhookResult = null;
    public ?Throwable $throwOnBegin = null;
    public ?Throwable $throwOnFind = null;
    public ?Throwable $throwOnList = null;
    public ?Throwable $throwOnSubscribe = null;
    public ?Throwable $throwOnUnsubscribe = null;
    /** @var list<string> */
    public array $events = ['new_waiver_submitted', 'new_waiver_accepted'];
    /** @var list<array{Id:string,Event:string,TemplateId:string,TargetUrl:string}> */
    public array $subscriptions = [];
    public ?string $secretKey = null;
    private int $seq = 0;
    /** @var list<array{0:string,1:array}> */
    public array $calls = [];

    public function __construct()
    {
        $this->schema = [
            ['Key' => 'api_key', 'Label' => 'API key', 'Type' => 'secret', 'Required' => true, 'Default' => '', 'Help' => ''],
            ['Key' => 'template_id', 'Label' => 'Template', 'Type' => 'text', 'Required' => true, 'Default' => '', 'Help' => ''],
            ['Key' => 'webhook_secret', 'Label' => 'Webhook secret', 'Type' => 'secret', 'Required' => false, 'Default' => '', 'Help' => ''],
        ];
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

    public function disclosure(array $settings, array $signer): array
    {
        $this->calls[] = ['disclosure', [$settings, $signer]];

        return $this->disclosureResult;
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
        return true;
    }

    public function fetchWaiver(array $settings, array $secrets, string $providerWaiverId): ?SignedWaiver
    {
        $this->calls[] = ['fetchWaiver', [$providerWaiverId]];
        if (isset($this->throwOnFetchId[$providerWaiverId])) {
            throw $this->throwOnFetchId[$providerWaiverId];
        }
        if ($this->throwOnFetch !== null) {
            throw $this->throwOnFetch;
        }
        if (array_key_exists($providerWaiverId, $this->fetchById)) {
            return $this->fetchById[$providerWaiverId];
        }

        return $this->fetchResult;
    }

    public function findByReference(array $settings, array $secrets, string $reference): ?SignedWaiver
    {
        $this->calls[] = ['findByReference', [$reference]];
        if ($this->throwOnFind !== null) {
            throw $this->throwOnFind;
        }
        if (array_key_exists($reference, $this->findByRef)) {
            return $this->findByRef[$reference];
        }

        return $this->findResult;
    }

    public function listSince(array $settings, array $secrets, string $fromDtsIso, int $page): array
    {
        $this->calls[] = ['listSince', [$fromDtsIso, $page]];
        if ($this->throwOnList !== null) {
            throw $this->throwOnList;
        }

        return $this->listFn !== null ? ($this->listFn)($page) : $this->listResult;
    }

    public function parseWebhook(string $rawBody, array $post, array $headers, array $secrets): ?array
    {
        $this->calls[] = ['parseWebhook', [$rawBody, $post, $headers, $secrets]];

        return $this->webhookResult;
    }

    public function consoleUrl(string $providerWaiverId): ?string
    {
        return null;
    }

    public function webhookEvents(): array
    {
        return $this->events;
    }

    public function listWebhooks(array $settings, array $secrets): array
    {
        $this->calls[] = ['listWebhooks', []];

        return $this->subscriptions;
    }

    public function subscribeWebhook(array $settings, array $secrets, string $event, string $targetUrl): array
    {
        $this->calls[] = ['subscribeWebhook', [$event, $targetUrl]];
        if ($this->throwOnSubscribe !== null) {
            throw $this->throwOnSubscribe;
        }
        $id = 'sub' . (++$this->seq);
        $tpl = (string) ($settings['template_id'] ?? '');
        $this->subscriptions[] = ['Id' => $id, 'Event' => $event, 'TemplateId' => $tpl, 'TargetUrl' => $targetUrl];

        return ['Id' => $id, 'Event' => $event, 'TemplateId' => $tpl, 'SecretKey' => $this->secretKey];
    }

    public function unsubscribeWebhook(array $settings, array $secrets, string $subscriptionId): void
    {
        $this->calls[] = ['unsubscribeWebhook', [$subscriptionId]];
        if ($this->throwOnUnsubscribe !== null) {
            throw $this->throwOnUnsubscribe;
        }
        $this->subscriptions = array_values(array_filter($this->subscriptions, static fn ($s) => $s['Id'] !== $subscriptionId));
    }
}
