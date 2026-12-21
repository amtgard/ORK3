<?php

require_once __DIR__ . '/WaiverProvider.php';
require_once __DIR__ . '/SignedWaiver.php';
require_once __DIR__ . '/WaiverProviderExtras.php';

/**
 * Digital waivers: the provider registry. Adding a provider means one class
 * and one line in get().
 */
final class WaiverProviders
{
    /** Modes whose provider ORK can query (webhook, poll, reconcile). */
    public const PULL_MODES = ['smartwaiver', 'waiverforever'];
    /** Modes that send a player to a provider to sign. */
    public const PROVIDER_MODES = ['link', 'smartwaiver', 'waiverforever'];

    /** @var array<string,WaiverProvider> test overrides keyed by mode */
    private static array $overrides = [];

    /** The provider for a mode, or null for none/manual, an unknown mode, or a provider not installed yet. */
    public static function get(string $mode): ?WaiverProvider
    {
        if (isset(self::$overrides[$mode])) {
            return self::$overrides[$mode];
        }
        try {
            if ($mode === 'link') {
                if (!is_file(__DIR__ . '/LinkProvider.php')) {
                    return null;
                }
                require_once __DIR__ . '/LinkProvider.php';
                return class_exists('LinkProvider', false) ? new LinkProvider() : null;
            }
            if ($mode === 'smartwaiver') {
                foreach (['WaiverHttpTransport', 'CurlWaiverTransport', 'SmartWaiverClient', 'SmartWaiverProvider'] as $f) {
                    if (!is_file(__DIR__ . '/' . $f . '.php')) {
                        return null;
                    }
                    require_once __DIR__ . '/' . $f . '.php';
                }
                return class_exists('SmartWaiverProvider', false) ? new SmartWaiverProvider() : null;
            }
            if ($mode === 'waiverforever') {
                foreach (['WaiverHttpTransport', 'CurlWaiverTransport', 'WaiverProviderExtras', 'WaiverForeverSignature', 'WaiverForeverClient', 'WaiverForeverProvider'] as $f) {
                    if (!is_file(__DIR__ . '/' . $f . '.php')) {
                        return null;
                    }
                    require_once __DIR__ . '/' . $f . '.php';
                }
                return class_exists('WaiverForeverProvider', false) ? new WaiverForeverProvider() : null;
            }
        } catch (Throwable $e) {
            return null;
        }
        return null;
    }

    /** Tests only: pin a provider for a mode; null removes the override. */
    public static function override(string $mode, ?WaiverProvider $provider): void
    {
        if ($provider === null) {
            unset(self::$overrides[$mode]);
        } else {
            self::$overrides[$mode] = $provider;
        }
    }

    public static function reset(): void
    {
        self::$overrides = [];
    }

    /** @return list<array{Id:string,Label:string,HasProvider:bool}> in order: none, manual, link, smartwaiver, waiverforever */
    public static function modes(): array
    {
        return [
            ['Id' => 'none',        'Label' => 'None (waiver flag only)',      'HasProvider' => false],
            ['Id' => 'manual',      'Label' => 'Manual (officers record it)',  'HasProvider' => false],
            ['Id' => 'link',        'Label' => 'Online form or PDF link',      'HasProvider' => self::get('link') !== null],
            ['Id' => 'smartwaiver', 'Label' => 'SmartWaiver',                  'HasProvider' => self::get('smartwaiver') !== null],
            ['Id' => 'waiverforever', 'Label' => 'WaiverForever',                'HasProvider' => self::get('waiverforever') !== null],
        ];
    }
}
