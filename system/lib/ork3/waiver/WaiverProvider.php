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
    /** 'link' | 'smartwaiver' */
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

    /** @return array{Ok:bool,Message:string,Templates:list<array{Id:string,Title:string}>,Warnings:list<string>} */
    public function testConnection(array $settings, array $secrets, array $kingdomConfig): array;

    /**
     * @param array{MundaneId:int,KingdomId:int,ParkId:int,Persona:string,GivenName:string,Surname:string,
     *              Email:string,KingdomName:string,ParkName:string} $signer
     * @param array{IntentId:int,Nonce:string,Reference:string,ReturnUrl:string} $intent
     * @return array{Url:string,ExpiresAt:?string,ConfirmKind:'provider'|'attest'}
     */
    public function beginSigning(array $settings, array $secrets, array $signer, array $intent): array;

    /** False for link: ORK cannot ask the provider what was signed. */
    public function supportsPull(): bool;

    public function fetchWaiver(array $settings, array $secrets, string $providerWaiverId): ?SignedWaiver;

    public function findByReference(array $settings, array $secrets, string $reference): ?SignedWaiver;

    /** @return array{Waivers:list<SignedWaiver>,More:bool} */
    public function listSince(array $settings, array $secrets, string $fromDtsIso, int $page): array;

    /** @return string|null the provider waiver id the webhook names, or null to ignore it */
    public function parseWebhook(string $rawBody, array $post): ?string;

    /** Officer deep link to the signed document, or null. */
    public function consoleUrl(string $providerWaiverId): ?string;
}
