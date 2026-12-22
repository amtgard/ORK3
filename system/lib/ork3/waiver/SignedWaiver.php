<?php

/**
 * Digital waivers: one signed waiver as a provider reports it, normalised.
 * Built with named arguments; read-only. One waiver per player: no minor/guardian fields.
 */
final class SignedWaiver
{
    public const ACCEPTED = 'accepted';
    public const PENDING  = 'pending';
    public const REVOKED  = 'revoked';

    public function __construct(
        public readonly string  $providerWaiverId,
        public readonly string  $templateId,
        public readonly ?string $reference,                 // 'ork_123_0123456789abcdef' or a provider tracking id
        public readonly string  $signedAt,                  // 'Y-m-d H:i:s' America/Chicago, or '' when unknown
        public readonly ?string $providerExpiresOn = null,  // 'Y-m-d'
        public readonly bool    $providerExpired = false,
        public readonly bool    $verified = true,
        public readonly string  $signerName = '',
        public readonly string  $state = self::ACCEPTED,    // accepted | pending | revoked
        public readonly ?string $templateVersion = null,
    ) {
    }
}
