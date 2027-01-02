<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** A self-registration code works once, so each request gets its own. */
final class SelfRegLinkTest extends TestCase
{
    private PlayerProfileFixture $people;
    private int $officer = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->people = PlayerProfileFixture::create();
        unset($_SESSION['is_authorized_mundane_id']);
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        if (!isset($this->people)) {
            return;
        }
        if ($this->officer > 0) {
            global $DB;
            $DB->Clear();
            $DB->Execute('DELETE FROM ' . DB_PREFIX . 'selfreg_link WHERE created_by = ' . $this->officer);
        }
        $this->people->cleanup();
    }

    public function testTwoNewcomersGetTwoWorkingCodes(): void
    {
        $park    = $this->people->firstParkId();
        $officer = $this->people->createPlayer($park, 'selfreg');
        $this->officer = $officer['mundane_id'];
        $this->people->insertScopedAuth($this->officer, $park, 0, AUTH_CREATE);

        $codes = [];
        foreach ([1, 2] as $newcomer) {
            $made = (new Player())->CreateSelfRegLink(['Token' => $officer['token'], 'ParkId' => $park]);
            $this->assertSame(0, $made['Status'], json_encode($made));
            $this->assertSame(900, $made['Detail']['seconds_remaining']);
            $codes[] = $made['Detail']['token'];
        }

        $this->assertNotSame($codes[0], $codes[1]);
        foreach ($codes as $code) {
            $valid = (new Player())->ValidateSelfRegLink(['SelfRegToken' => $code]);
            $this->assertSame([0, $park], [$valid['Status'], $valid['Detail']['park_id'] ?? null]);
        }
    }
}
