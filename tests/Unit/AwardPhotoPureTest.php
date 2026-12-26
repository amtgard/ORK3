<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The pure parts of AwardPhoto: file names, the UI payload, EXIF orientation,
 * thumbnail sizing, caption cleaning and the session CSRF token. No database,
 * no disk.
 */
final class AwardPhotoPureTest extends TestCase
{
    private const TOKEN = '0123456789abcdef';

    /** A stand-in for the framework session: magic get/set, null for unset keys. */
    private function session(): object
    {
        return new class {
            /** @var array<string, mixed> */
            public array $data = [];

            public function __get($k)
            {
                return $this->data[$k] ?? null;
            }

            public function __set($k, $v)
            {
                $this->data[$k] = $v;
            }
        };
    }

    public function testFileNamesAreZeroPaddedIdTokenAndExtension(): void
    {
        $row = ['award_photo_id' => 123, 'token' => self::TOKEN, 'ext' => 'jpg'];
        $this->assertSame('000123-0123456789abcdef.jpg', AwardPhoto::fileName($row));
        $this->assertSame('000123-0123456789abcdef-s.jpg', AwardPhoto::smallFileName($row));

        $png = ['award_photo_id' => 7, 'token' => self::TOKEN, 'ext' => 'PNG'];
        $this->assertSame('000007-0123456789abcdef.png', AwardPhoto::fileName($png));
        $this->assertSame('000007-0123456789abcdef-s.png', AwardPhoto::smallFileName($png));
    }

    public function testHostileTokenAndExtensionCannotEscapeTheFolder(): void
    {
        $row = ['award_photo_id' => 5, 'token' => '../../etc/passwd', 'ext' => 'php'];
        $name = AwardPhoto::fileName($row);
        $this->assertSame('000005-0000000000000000.jpg', $name);
        $this->assertStringNotContainsString('/', $name);
        $this->assertStringNotContainsString('..', $name);
    }

    public function testPayloadShape(): void
    {
        $row = [
            'award_photo_id' => 42, 'token' => self::TOKEN, 'ext' => 'jpg',
            'width' => 1200, 'height' => 800, 'caption' => 'The scroll', 'created_by' => '9',
        ];
        $p = AwardPhoto::payload($row);

        $this->assertSame(
            ['PhotoId', 'Url', 'SmallUrl', 'Width', 'Height', 'Caption', 'Artisans'],
            array_keys($p)
        );
        $this->assertSame(42, $p['PhotoId']);
        $this->assertSame(1200, $p['Width']);
        $this->assertSame(800, $p['Height']);
        $this->assertSame('The scroll', $p['Caption']);
        $this->assertArrayNotHasKey('CreatedBy', $p);
        $this->assertStringNotContainsString('created_by', strtolower(json_encode($p)));
        $this->assertSame(HTTP_AWARD_PHOTO . '000042-' . self::TOKEN . '.jpg', $p['Url']);
        $this->assertSame(HTTP_AWARD_PHOTO . '000042-' . self::TOKEN . '-s.jpg', $p['SmallUrl']);
    }

    public function testPayloadSmallUrlFallsBackToMasterWhenMasterIsAlreadySmall(): void
    {
        $row = [
            'award_photo_id' => 1, 'token' => self::TOKEN, 'ext' => 'png',
            'width' => 300, 'height' => 200, 'caption' => '', 'created_by' => 1,
        ];
        $p = AwardPhoto::payload($row);
        $this->assertSame($p['Url'], $p['SmallUrl']);
    }

    /** @return array<string, array{0:int,1:array{0:int,1:string}}> */
    public static function orientations(): array
    {
        return [
            '1 normal'     => [1, [0, '']],
            '2 mirror'     => [2, [0, 'h']],
            '3 upside'     => [3, [180, '']],
            '4 flip v'     => [4, [0, 'v']],
            '5 transpose'  => [5, [90, 'v']],
            '6 rotate cw'  => [6, [90, '']],
            '7 transverse' => [7, [90, 'h']],
            '8 rotate ccw' => [8, [270, '']],
        ];
    }

    /**
     * @dataProvider orientations
     * @param array{0:int,1:string} $expected
     */
    public function testOrientationTransform(int $exif, array $expected): void
    {
        $this->assertSame($expected, AwardPhoto::orientationTransform($exif));
    }

    public function testUnknownOrientationLeavesTheImageAlone(): void
    {
        foreach ([0, 9, -1, 255] as $o) {
            $this->assertSame([0, ''], AwardPhoto::orientationTransform($o));
        }
    }

    public function testSmallSize(): void
    {
        $this->assertNull(AwardPhoto::smallSize(320, 200));
        $this->assertNull(AwardPhoto::smallSize(100, 100));
        $this->assertNull(AwardPhoto::smallSize(0, 500));
        $this->assertSame(['width' => 320, 'height' => 240], AwardPhoto::smallSize(1600, 1200));
        $this->assertSame(['width' => 180, 'height' => 320], AwardPhoto::smallSize(900, 1600));
        // A very thin strip never rounds to zero.
        $this->assertSame(['width' => 320, 'height' => 1], AwardPhoto::smallSize(1600, 2));
    }

    public function testCleanCaptionTrimsAndStripsControlCharacters(): void
    {
        $this->assertSame('Hello world', AwardPhoto::cleanCaption("  Hello world \t"));
        $this->assertSame('a b', AwardPhoto::cleanCaption("a\x00\x07\n\r b"));
        $this->assertSame('', AwardPhoto::cleanCaption("\x00\x01  \n"));
    }

    public function testCleanCaptionIsCappedInCharactersNotBytes(): void
    {
        $long = str_repeat('x', 500);
        $this->assertSame(140, mb_strlen(AwardPhoto::cleanCaption($long)));

        $multi = str_repeat("\u{00E9}", 200); // 2 bytes each
        $out = AwardPhoto::cleanCaption($multi);
        $this->assertSame(140, mb_strlen($out, 'UTF-8'));
        $this->assertTrue(mb_check_encoding($out, 'UTF-8'));
    }

    public function testCleanCaptionScrubsInvalidUtf8(): void
    {
        $out = AwardPhoto::cleanCaption("ok \xC3\x28 bad");
        $this->assertTrue(mb_check_encoding($out, 'UTF-8'));
        $this->assertStringStartsWith('ok', $out);
    }

    public function testCleanCaptionKeepsMarkupAsPlainText(): void
    {
        // Escaping is the renderer's job; the service must not mangle or "fix" it.
        $this->assertSame('<script>alert(1)</script>', AwardPhoto::cleanCaption('<script>alert(1)</script>'));
    }

    public function testCsrfTokenIsMintedOnceAndStable(): void
    {
        $s = $this->session();
        $t = AwardPhoto::csrfToken($s);
        $this->assertSame(64, strlen($t));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $t);
        $this->assertSame($t, AwardPhoto::csrfToken($s));
        $this->assertSame($t, $s->data['award_photo_csrf']);
    }

    public function testCsrfTokensDifferBetweenSessions(): void
    {
        $this->assertNotSame(AwardPhoto::csrfToken($this->session()), AwardPhoto::csrfToken($this->session()));
    }

    public function testCsrfValidAcceptsOnlyTheSessionToken(): void
    {
        $s = $this->session();
        $t = AwardPhoto::csrfToken($s);
        $this->assertTrue(AwardPhoto::csrfValid($s, $t));
        $this->assertFalse(AwardPhoto::csrfValid($s, strrev($t) === $t ? $t . 'x' : strrev($t)));
        $this->assertFalse(AwardPhoto::csrfValid($s, ''));
        $this->assertFalse(AwardPhoto::csrfValid($s, null));
        $this->assertFalse(AwardPhoto::csrfValid($s, [$t]));
        $this->assertFalse(AwardPhoto::csrfValid($s, 12345));
    }

    public function testCsrfValidNeverMintsAndRejectsWhenNoTokenExists(): void
    {
        $s = $this->session();
        $this->assertFalse(AwardPhoto::csrfValid($s, ''));
        $this->assertFalse(AwardPhoto::csrfValid($s, null));
        $this->assertArrayNotHasKey('award_photo_csrf', $s->data);
    }

    public function testCsrfTokenIsNotTheSurveyToken(): void
    {
        $s = $this->session();
        $s->survey_csrf = str_repeat('a', 64);
        $this->assertFalse(AwardPhoto::csrfValid($s, str_repeat('a', 64)));
    }

    public function testLimitsMatchTheDocumentedContract(): void
    {
        $this->assertSame(2097152, AwardPhoto::MAX_BYTES);
        $this->assertSame(40000000, AwardPhoto::MAX_PIXELS);
        $this->assertSame(1600, AwardPhoto::MAX_EDGE);
        $this->assertSame(320, AwardPhoto::SMALL_EDGE);
        $this->assertSame(4, AwardPhoto::MAX_PER_TARGET);
        $this->assertSame(140, AwardPhoto::CAPTION_MAX);
        $this->assertSame(200, AwardPhoto::MAX_PER_PORTFOLIO);
        $this->assertSame(6, AwardPhoto::MAX_ARTISANS);
    }

    public function testStoreAddressesOnlyTheThreeTargetKinds(): void
    {
        $this->assertSame('recommendations_id', AwardPhotoStore::column('rec'));
        $this->assertSame('awards_id', AwardPhotoStore::column('award'));
        $this->assertSame('portfolio_mundane_id', AwardPhotoStore::column('portfolio'));
        $this->assertNull(AwardPhotoStore::column('mundane_id'));
        $this->assertTrue(AwardPhotoStore::hasKind('rec'));
        $this->assertFalse(AwardPhotoStore::hasKind(''));
    }

    public function testParseIds(): void
    {
        $this->assertSame([], AwardPhoto::parseIds(''));
        $this->assertSame([3, 9], AwardPhoto::parseIds(' 3, 9,3,,'));
        foreach (['0', '-1', 'a', '1;2', '1.5', '3 4'] as $bad) {
            $this->assertNull(AwardPhoto::parseIds($bad), $bad);
        }
    }

    public function testCourtMakersListsScrollRegaliaThenArtisansOnce(): void
    {
        $this->assertSame([], AwardProvenance::courtMakers(null));
        $made = AwardProvenance::courtMakers([
            'Scroll'   => null,
            'Regalia'  => ['MakerId' => 7, 'Maker' => 'Reg'],
            'Artisans' => [
                ['MundaneId' => 7, 'Persona' => 'Reg', 'Contribution' => 'x'],
                ['MundaneId' => 0, 'Persona' => '', 'Contribution' => 'nobody'],
                ['MundaneId' => 9, 'Persona' => 'Helper', 'Contribution' => 'y'],
            ],
        ]);
        $this->assertSame([
            ['MundaneId' => 7, 'Persona' => 'Reg', 'Note' => 'Regalia, x'],
            ['MundaneId' => 9, 'Persona' => 'Helper', 'Note' => 'y'],
        ], $made);
    }

    public function testParseNotesTakesOnlyAnObjectOfStrings(): void
    {
        $this->assertSame([], AwardPhoto::parseNotes('{}'));
        $this->assertSame([3 => 'a b', 9 => ''], AwardPhoto::parseNotes('{"3":" a\\n b ","9":""}'));
        $this->assertSame(AwardPhoto::NOTE_MAX, mb_strlen(AwardPhoto::parseNotes(json_encode([5 => str_repeat('é', 99)], JSON_FORCE_OBJECT))[5]));
        foreach (['', '[]', '"x"', '5', 'null', '{', '{"0":"x"}', '{"-1":"x"}', '{"a":"x"}', '{"3":1}', '{"3":null}', '{"3":["x"]}', '{"3":{}}'] as $bad) {
            $this->assertNull(AwardPhoto::parseNotes($bad), $bad);
        }
    }

    public function testSqlLivesOnlyInTheStore(): void
    {
        foreach (['class.AwardPhoto.php', 'class.ArtisanPortfolio.php'] as $file) {
            $service = file_get_contents(ORK3_ROOT . '/system/lib/ork3/' . $file);
            $this->assertNotFalse($service);
            $this->assertDoesNotMatchRegularExpression('/\b(SELECT|INSERT\s+INTO|DELETE\s+FROM|UPDATE\s+\w+\s+SET|GET_LOCK|START\s+TRANSACTION)\b/', $service, $file);
            $this->assertStringNotContainsString('DB_PREFIX', $service, $file);
            $this->assertStringNotContainsString('DataSet(', $service, $file);
            $this->assertStringNotContainsString('yapo', $service, $file);
            $this->assertStringNotContainsString('$this->db', $service, $file);
        }

        // Nothing else in the diff reaches the tables directly.
        foreach (['class.AwardProvenance.php', 'class.Report.php', 'class.Player.php', 'class.AwardPhoto.php', 'class.ArtisanPortfolio.php'] as $file) {
            $src = file_get_contents(ORK3_ROOT . '/system/lib/ork3/' . $file);
            $this->assertStringNotContainsString(DB_PREFIX . 'award_photo', $src, $file);
            $this->assertStringNotContainsString("'award_photo ", $src, $file);
            $this->assertStringNotContainsString("'award_photo'", $src, $file);
        }
    }
}
