<?php

/**
 * Digital waivers: one signed waiver as a provider reports it, normalised.
 * Built with named arguments; read-only. One waiver per player: no minor/guardian fields.
 */
final class SignedWaiver
{
    public function __construct(
        public readonly string  $providerWaiverId,
        public readonly string  $templateId,
        public readonly ?string $reference,                 // 'ork_123_0123456789abcdef'
        public readonly string  $signedAt,                  // 'Y-m-d H:i:s' America/Chicago
        public readonly ?string $providerExpiresOn = null,  // 'Y-m-d'
        public readonly bool    $providerExpired = false,
        public readonly bool    $verified = true,
        public readonly string  $signerName = '',
    ) {
    }
}
