<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * F-31 / G-24: no raw token-shaped placeholder may be written to the
 * ork_mundane.token mirror, and a fresh install must have token columns wide
 * enough for a SHA-256 digest (64 hex characters).
 */
final class SessionTokenPlaceholderTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    public function testPlayerCreationWritesNoRawPlaceholderToken(): void
    {
        $src = file_get_contents(self::root() . '/system/lib/ork3/class.Player.php');
        $this->assertDoesNotMatchRegularExpression('/->(x?token)\s*=\s*md5\(uniqid/', $src);
        $this->assertSame(
            2,
            preg_match_all('/mundane->token\s*=\s*\'\';/', $src),
            'both player-creation paths write an empty mirror token'
        );
    }

    public function testDevDumpFakePlayersCarryNoRawToken(): void
    {
        $src = file_get_contents(self::root() . '/tools/ork-db/Render.php');
        $this->assertDoesNotMatchRegularExpression("/'token'\s*=>\s*md5\(/", $src);
    }

    public function testOrkSqlTokenColumnsHoldADigest(): void
    {
        $sql = file_get_contents(self::root() . '/ork.sql');
        foreach (['ork_mundane', 'ork_session'] as $table) {
            $this->assertSame(
                1,
                preg_match('/CREATE TABLE[^`]*`' . $table . '`\s*\((.*?)\n\)\s*ENGINE/s', $sql, $m),
                "$table definition found"
            );
            $this->assertMatchesRegularExpression('/`token`\s+varchar\(64\)\s+NOT NULL/i', $m[1], "$table.token is varchar(64)");
        }
    }
}
