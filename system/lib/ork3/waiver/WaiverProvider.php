<?php

/**
 * Digital waivers: what one signing provider (a SmartWaiver account, a plain
 * link to an online form) must do. Implementations live in this directory,
 * which startup.php does not scan, and are reached through WaiverProviders.
 *
 * The network methods (testConnection, beginSigning, fetchWaiver,
 * findByReference, listSince) may throw RuntimeException; Waiver catches it and
 * turns it into a friendly message.
 */
interface WaiverProvider
{
    /** 'link' | 'smartwaiver' | 'waiverforever' */
    public function id(): string;

    /** 'Online form or PDF link' | 'SmartWaiver' */
    public function label(): string;

    /**
     * @return list<array{Key:string,Label:string,Type:'text'|'url'|'secret'|'bool'|'select'|'textarea',
     *                     Required:bool,Default:mixed,Help:string,Options?:list<array{Value:string,Label:string}>}>
     */
    public function settingsSchema(): array;

    /** @return list<string> human-readable errors, empty when valid */
    public function validateSettings(array $settings, array $secrets): array;

    /**
     * @param array{KingdomId:int,Mode:string,ExpireDays:?int,WebhookUrl:?string} $kingdomConfig
     * @return array{Ok:bool,Message:string,Templates:list<array{Id:string,Title:string}>,Warnings:list<string>}
     */
    public function testConnection(array $settings, array $secrets, array $kingdomConfig): array;

    /**
     * What beginSigning sends to the provider for this signer (shown on the sign page).
     * @param array{MundaneId:int,KingdomId:int,ParkId:int,Persona:string,GivenName:string,Surname:string,
     *              Email:string,KingdomName:string,ParkName:string} $signer
     * @return array{SendsName:bool,SendsEmail:bool}
     */
    public function disclosure(array $settings, array $signer): array;

    /**
     * @param array{MundaneId:int,KingdomId:int,ParkId:int,Persona:string,GivenName:string,Surname:string,
     *              Email:string,KingdomName:string,ParkName:string} $signer
     * @param array{IntentId:int,Nonce:string,Reference:string,ReturnUrl:string} $intent
     * @return array{Url:string,ExpiresAt:?string,ConfirmKind:'provider'|'link',ProviderReference:?string}
     */
    public function beginSigning(array $settings, array $secrets, array $signer, array $intent): array;

    /** False for link: ORK cannot ask the provider what was signed. */
    public function supportsPull(): bool;

    public function fetchWaiver(array $settings, array $secrets, string $providerWaiverId): ?SignedWaiver;

    public function findByReference(array $settings, array $secrets, string $reference): ?SignedWaiver;

    /** @return array{Waivers:list<SignedWaiver>,More:bool} */
    public function listSince(array $settings, array $secrets, string $fromDtsIso, int $page): array;

    /**
     * @param array<string,string> $headers request headers, names lowercased
     * @param array<string,string> $secrets decrypted secrets (e.g. webhook_secret)
     * @return array{Id:string,Verified:?bool,Waiver:?SignedWaiver}|null null = not for us / ignore.
     *   Verified: null = provider has no signature or no secret stored; true/false = checked.
     *   Waiver: the body's own waiver, only when Verified === true.
     */
    public function parseWebhook(string $rawBody, array $post, array $headers, array $secrets): ?array;

    /** Officer deep link to the signed document, or null. */
    public function consoleUrl(string $providerWaiverId): ?string;
}
