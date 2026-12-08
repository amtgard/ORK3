<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class GbComposeConfigTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function testProdGreenblueExampleContainsRequiredGbHevKeys(): void
    {
        $path = $this->root . '/.greenblue.example.prod';
        $this->assertFileExists($path);
        $contents = file_get_contents($path);
        $this->assertIsString($contents);

        $this->assertStringContainsString('GB_MODE="prod"', $contents);
        $this->assertStringContainsString('GB_NGINX_STRATEGY="color-symlink"', $contents);
        $this->assertStringContainsString('GB_NGINX_SITES_AVAILABLE_DIR="/etc/nginx/sites-available"', $contents);
        $this->assertStringContainsString('GB_NGINX_SITES_ENABLED_DEFAULT="/etc/nginx/sites-enabled/default"', $contents);
        $this->assertStringContainsString('GB_BLUE_PORT="29080"', $contents);
        $this->assertStringContainsString('GB_GREEN_PORT="19080"', $contents);
        $this->assertStringContainsString('GB_BLUE_CONTAINER="ork3-php8-app-blue"', $contents);
        $this->assertStringContainsString('GB_GREEN_CONTAINER="ork3-php8-app-green"', $contents);
        $this->assertStringContainsString('GB_HEV_PROFILES="ork-web"', $contents);
        $this->assertStringContainsString('GB_HEV_MOUNT_MAP="ork-web:ORK_HEV_WEB_SECRETS"', $contents);
        $this->assertStringContainsString('GB_DEV_STACKS="web"', $contents);
        $this->assertStringContainsString('GB_DEPLOY_STACKS="web"', $contents);
        $this->assertStringContainsString('GB_HEV_SYNC_ON_DEPLOY="1"', $contents);
        $this->assertStringContainsString('GB_HEV_RENDER_ON_DEPLOY="1"', $contents);
        // ORK3 specifics gb's defaults get wrong: branch, checkout ownership,
        // and a health path that cannot fill the page cache.
        $this->assertStringContainsString('GB_GIT_BRANCH="master"', $contents);
        $this->assertStringContainsString('GB_INSTALL_SKIP_CHOWN="1"', $contents);
        $this->assertStringContainsString('GB_HEALTH_PATH="/healthz.php"', $contents);
        // load-secrets-mode must come after the GB_HEV_* defaults it overrides.
        $this->assertGreaterThan(
            strrpos($contents, 'GB_HEV_MOUNT_MAP="ork-web:ORK_HEV_WEB_SECRETS"'),
            strrpos($contents, 'host-env/load-secrets-mode.sh"')
        );
    }

    public function testDevGreenblueExampleSourcesSecretsModeAndHelpers(): void
    {
        $path = $this->root . '/.greenblue.example.dev';
        $this->assertFileExists($path);
        $contents = file_get_contents($path);
        $this->assertIsString($contents);

        $this->assertStringContainsString('GB_MODE="dev"', $contents);
        $this->assertStringContainsString('scripts/gb-greenblue-helpers.sh', $contents);
        $this->assertStringContainsString('host-env/load-secrets-mode.sh', $contents);
        $this->assertStringContainsString('scripts/gb-pre-hev-sync.sh', $contents);
        $this->assertStringContainsString('GB_HEV_PROFILES="ork-web"', $contents);
    }

    public function testGreenComposePublishesPort19080(): void
    {
        $path = $this->root . '/docker/compose.green.yml';
        $this->assertFileExists($path);
        $contents = file_get_contents($path);
        $this->assertIsString($contents);

        $this->assertStringContainsString('19080:80', $contents);
        $this->assertStringContainsString('ork3-php8-app-green', $contents);
        $this->assertStringNotContainsString('ENVIRONMENT=DEV', $contents);
    }

    public function testBlueComposePublishesPort29080WithoutDevEnvironment(): void
    {
        $path = $this->root . '/docker/compose.blue.yml';
        $this->assertFileExists($path);
        $contents = file_get_contents($path);
        $this->assertIsString($contents);

        $this->assertStringContainsString('29080:80', $contents);
        $this->assertStringContainsString('ork3-php8-app-blue', $contents);
        $this->assertStringNotContainsString('ENVIRONMENT=DEV', $contents);
    }

    public function testProdComposeMountsOrkHevWebSecrets(): void
    {
        $path = $this->root . '/docker/compose.prod.yml';
        $this->assertFileExists($path);
        $contents = file_get_contents($path);
        $this->assertIsString($contents);

        $this->assertStringContainsString('ORK_HEV_WEB_SECRETS', $contents);
        $this->assertStringContainsString(':/run/secrets:ro', $contents);
        $this->assertStringContainsString('HOST_ENV_SECRETS_DIR=/run/secrets', $contents);
        $this->assertStringNotContainsString('ENVIRONMENT=DEV', $contents);
        // The image carries no application code: the checkout must be mounted.
        $this->assertMatchesRegularExpression('#^\s*- \.:/var/www/ork\.amtgard\.com\s*$#m', $contents);
    }

    public function testVaultKeyListsAgree(): void
    {
        require_once $this->root . '/system/lib/system/class.Ork3SecretsMigrate.php';
        $expected = Ork3SecretsMigrate::INJECT_KEYS;

        $catalog = json_decode((string) file_get_contents($this->root . '/host-env/catalog.d/30-ork3.json'), true);
        $this->assertSame($expected, $catalog['profiles'][0]['inject']);

        preg_match_all('/^\s*"([A-Z0-9_]+)",?$/m', (string) file_get_contents($this->root . '/host-env/manifests/ork-web.env-host-vault'), $m);
        $this->assertSame($expected, $m[1]);

        preg_match_all('/^([A-Z0-9_]+)=/m', (string) file_get_contents($this->root . '/host-env/secrets.example/ork-web.env'), $m);
        $this->assertSame($expected, $m[1]);
    }

    public function testNginxRefusesFilesThatMustNotBeServed(): void
    {
        $contents = (string) file_get_contents($this->root . '/nginx.ork3.config');
        $dot = strpos($contents, 'location ~ /\\.(?!well-known/)');
        $php = strpos($contents, 'location ~ \\.php$');
        $this->assertNotFalse($dot, 'dotfile deny rule present');
        $this->assertLessThan($php, $dot, 'deny rules precede the PHP handler (first regex wins)');
    }
}
