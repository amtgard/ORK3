<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Characterization tests for What's New dismiss/read (T-WN-01).
 */
final class WhatsNewTest extends TestCase
{
    private InfrastructureFixture $fixture;

    private Player $playerDomain;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }

        $this->fixture = InfrastructureFixture::create();
        $this->playerDomain = new Player();
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    public function testDismissWhatsNewIdempotent(): void
    {
        $parkId = $this->fixture->firstParkId();
        $player = $this->fixture->createPlayer($parkId, 'wn');
        $version = 'T13_test_version';

        $this->assertSame(0, $this->playerDomain->DismissWhatsNew($player['mundane_id'], $version)['Status']);
        $this->assertSame(0, $this->playerDomain->DismissWhatsNew($player['mundane_id'], $version)['Status']);

        $this->assertTrue($this->fixture->hasSeenWhatsNew($player['mundane_id'], $version));
    }

    public function testHasSeenWhatsNew(): void
    {
        $parkId = $this->fixture->firstParkId();
        $player = $this->fixture->createPlayer($parkId, 'wn-seen');
        $version = 'T13_seen_version';

        $this->assertFalse($this->playerDomain->GetWhatsNewSeen($player['mundane_id'], $version));
        $this->playerDomain->DismissWhatsNew($player['mundane_id'], $version);
        $this->assertTrue($this->playerDomain->GetWhatsNewSeen($player['mundane_id'], $version));
    }

    /**
     * The dialog must not cover the sign-in card at the gate; it waits for the next ordinary page.
     * Own process: the release list is loaded with require_once, so only the first controller
     * built in a process sees it (one per request on the site).
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSignInPageDoesNotShowTheDialog(): void
    {
        require_once DIR_UI . 'controller/controller.SignIn.php';
        $player = $this->fixture->createPlayer($this->fixture->firstParkId(), 'wn-signin');
        $saved = [];
        foreach (['Session', 'Request', 'Settings'] as $g) {
            $saved[$g] = $GLOBALS[$g] ?? null;
        }
        $session = new class () extends stdClass {
            public function __get(string $name): mixed
            {
                return null;
            }
        };
        $session->user_id = $player['mundane_id'];
        $GLOBALS['Session'] = $session;
        $GLOBALS['Request'] ??= new class () {
            public function exists($n): bool
            {
                return false;
            }
        };
        $GLOBALS['Settings'] ??= new stdClass();
        try {
            $page = new Controller_SignIn('index', '');
            $this->assertNotNull($page->data['WhatsNewRelease'], 'there is a release to show');
            $this->assertFalse($page->data['ShowWhatsNew']);
        } finally {
            foreach ($saved as $g => $v) {
                $GLOBALS[$g] = $v;
            }
        }
    }
}
