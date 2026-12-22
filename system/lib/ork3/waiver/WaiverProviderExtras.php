<?php

/**
 * Digital waivers: optional provider capabilities. A provider implements one of
 * these only when its API supports it; Waiver checks with instanceof.
 */
interface WaiverWebhookInstaller
{
    /** @return list<string> the provider event names ORK subscribes to */
    public function webhookEvents(): array;

    /** @return list<array{Id:string,Event:string,TemplateId:string,TargetUrl:string}> */
    public function listWebhooks(array $settings, array $secrets): array;

    /** @return array{Id:string,Event:string,TemplateId:string,SecretKey:?string} */
    public function subscribeWebhook(array $settings, array $secrets, string $event, string $targetUrl): array;

    public function unsubscribeWebhook(array $settings, array $secrets, string $subscriptionId): void;
}
