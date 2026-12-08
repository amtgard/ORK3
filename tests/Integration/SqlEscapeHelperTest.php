<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * mysql_real_escape_string() (startup.php) was a stand-in that returned its
 * argument unchanged from the 2023 PHP 8 move until 2026-12, which left every
 * caller that looked escaped open to SQL injection. These tests pin the
 * property the callers rely on: a value placed between single quotes comes back
 * from the database byte-for-byte, whatever it contains, and never changes the
 * shape of the statement.
 */
final class SqlEscapeHelperTest extends TestCase
{
    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
    }

    /** Sends the value through the helper and reads it back as a literal. */
    private function roundTrip(string $value): array
    {
        global $DB;
        $DB->Clear();
        $r = $DB->DataSet("select '" . mysql_real_escape_string($value) . "' as v, 1 as marker");
        $rows = [];
        while ($r->Next()) {
            $rows[] = ['v' => $r->v, 'marker' => (int)$r->marker];
        }
        return $rows;
    }

    public static function hostileValues(): array
    {
        return [
            'plain'              => ['Saracens'],
            'apostrophe'         => ["Hell's Belles"],
            'double quote'       => ['say "hi"'],
            'backslash'          => ['a\\b'],
            'trailing backslash' => ['ends with \\'],
            'backslash quote'    => ["\\'"],
            'two backslashes'    => ['\\\\'],
            'newline and return' => ["line1\nline2\rline3"],
            'tab'                => ["a\tb"],
            'ctrl-z'             => ["a\x1ab"],
            'like wildcards'     => ['100%_done'],
            'accents'            => ["Renée O'Ñeill"],
            'emoji'              => ["dragon \u{1F409} 's"],
            'classic tautology'  => ["' or '1'='1"],
            'union select'       => ["x' union select 1,2 -- "],
            'stacked statement'  => ["x'; drop table ork_nothing; -- "],
            'comment'            => ["a'/**/or/**/1=1#"],
            'sleep'              => ["1' and sleep(5)=0 and '1'='1"],
            'named placeholder'  => ["what:about 'this"],
            'question mark'      => ["really? 'yes'"],
            'empty'              => [''],
        ];
    }

    #[DataProvider('hostileValues')]
    public function testValueComesBackUnchangedAndStaysOneLiteral(string $value): void
    {
        $started = microtime(true);
        $rows = $this->roundTrip($value);

        $this->assertCount(1, $rows, 'the statement must still return exactly one row');
        $this->assertSame($value, $rows[0]['v']);
        $this->assertSame(1, $rows[0]['marker'], 'the column after the literal must be untouched');
        $this->assertLessThan(2.0, microtime(true) - $started, 'nothing in the value may run as SQL');
    }

    public function testRandomPrintableStringsRoundTrip(): void
    {
        // Fixed seed so a failure is reproducible.
        mt_srand(20261207);
        $alphabet = ["'", '"', '\\', '%', '_', "\n", "\r", "\x1a", ';', '-', '#', '/', '*', ' ', 'a', 'Z', '0', 'é', '(', ')', '=', ':', '?'];
        for ($i = 0; $i < 300; $i++) {
            $s = '';
            $len = mt_rand(1, 24);
            for ($j = 0; $j < $len; $j++) {
                $s .= $alphabet[mt_rand(0, count($alphabet) - 1)];
            }
            $rows = $this->roundTrip($s);
            $this->assertCount(1, $rows, 'failed for: ' . json_encode($s));
            $this->assertSame($s, $rows[0]['v'], 'failed for: ' . json_encode($s));
        }
    }

    public function testValuesWithNothingToEscapeAreReturnedAsTheyWere(): void
    {
        // Ids, dates and ordinary names must be byte-identical to what the old
        // no-op returned, so existing queries do not change.
        foreach (['12', '2026-12-07', '2026-12-07 13:45:00', 'Golden Plains', 'KNIGHT', '3.5', '-1', 'a%b_c'] as $v) {
            $this->assertSame($v, mysql_real_escape_string($v));
        }
        $this->assertSame('42', mysql_real_escape_string(42));
        $this->assertSame('', mysql_real_escape_string(null));
    }

    public function testArraysAndObjectsBecomeEmptyStrings(): void
    {
        // request[Id][]=1 arrives as an array; it must not become the word "Array"
        // in the SQL or raise a conversion error.
        $this->assertSame('', mysql_real_escape_string(['1']));
        $this->assertSame('', mysql_real_escape_string(new stdClass()));
    }

    public function testConnectionEscapeAndFallbackAgree(): void
    {
        global $DB;
        if (!function_exists('ork3_sql_escape_fallback') || !method_exists($DB, 'EscapeString')) {
            $this->markTestSkipped('Helper is not the connection-backed version.');
        }
        foreach (self::hostileValues() as $name => [$value]) {
            $this->assertSame(
                ork3_sql_escape_fallback($value),
                $DB->EscapeString($value),
                "connection escape and fallback differ for: $name"
            );
        }
    }

    public function testPasswordWithQuoteAndBackslashStoresAndVerifiesAsBefore(): void
    {
        global $DB;
        $salt = 'esc' . bin2hex(random_bytes(6));
        $secret = 'TESTUSER' . 'it\'s "a" back\\slash';

        // The key the code produced while the helper was a no-op: the raw password.
        $legacyKey = Authorization::CryptStrip512(trim($salt) . trim($secret), $salt);

        Authorization::SaltPassword($salt, $secret, time() + 60 * 60 * 24 * 365);
        try {
            $this->assertTrue(Authorization::KeyExists($salt, $secret), 'a password with a quote and a backslash must verify');
            $this->assertFalse(Authorization::KeyExists($salt, $secret . 'x'));

            $DB->Clear();
            $r = $DB->DataSet('select count(*) as n from ' . DB_PREFIX . "credential where `key` = '" . mysql_real_escape_string($legacyKey) . "'");
            $r->Next();
            $this->assertSame(1, (int)$r->n, 'the stored key must be the same one the old code stored');
        } finally {
            $DB->Clear();
            $DB->Execute('delete from ' . DB_PREFIX . "credential where `key` = '" . mysql_real_escape_string($legacyKey) . "'");
        }
    }

    public function testPasswordHashInputIsNotEscaped(): void
    {
        // Hashing used to pass the password through the helper while it was a
        // no-op. Now that the helper escapes, the hash input must stay the raw
        // password or anyone with a quote or backslash in theirs is locked out.
        $src = file_get_contents(ORK3_ROOT . '/system/lib/ork3/class.Authorization.php');
        $this->assertStringNotContainsString('mysql_real_escape_string(trim($password))', $src);
    }
}
