<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'class.EventMode.php';

/** The base controller's candidate lookup with the model and session replaced. */
class EventModePromptProbe extends Controller
{
    public function __construct()
    {
        $this->session = new class () extends stdClass {
            public function __get(string $name): mixed
            {
                return null;
            }
        };
        $this->EventMode = new class () {
            public int $calls = 0;
            public bool $fail = true;

            public function prompt_candidates(int $uid): array
            {
                $this->calls++;
                if ($this->fail) {
                    throw new RuntimeException('lock wait timeout');
                }
                return [['DetailId' => 5]];
            }

            public function bust_personal(int $uid): void
            {
            }
        };
    }

    public function load_model($name)
    {
    }

    public function candidates(int $uid): ?array
    {
        return $this->event_mode_prompt_candidates($uid);
    }

    public function bust(): void
    {
        $this->bust_event_mode_prompt_cache();
    }
}

/** A failed prompt lookup is not retried on every page load. */
final class EventModePromptBackoffTest extends TestCase
{
    private string|false $log;

    protected function setUp(): void
    {
        $this->log = ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->log);
    }

    public function testFailureBacksOffThenRetries(): void
    {
        $c = new EventModePromptProbe();
        $this->assertNull($c->candidates(7));
        $this->assertNull($c->candidates(7));
        $this->assertSame(1, $c->EventMode->calls, 'the second page load does not query');

        $this->assertNull($c->candidates(8));
        $this->assertSame(2, $c->EventMode->calls, 'the back-off is the account\'s own');

        $c->EventMode->fail = false;
        $c->session->{EventMode::PROMPT_FAILED_KEY} = ['uid' => 7, 'at' => time() - EventMode::PROMPT_BACKOFF];
        $this->assertSame([['DetailId' => 5]], $c->candidates(7));
        $this->assertNull($c->session->{EventMode::PROMPT_FAILED_KEY}, 'success ends the back-off');
        $c->candidates(7);
        $this->assertSame(3, $c->EventMode->calls, 'then the memo serves');
    }

    public function testAnRsvpEndsTheBackOff(): void
    {
        $c = new EventModePromptProbe();
        $c->candidates(7);
        $c->EventMode->fail = false;
        $c->bust();
        $this->assertSame([['DetailId' => 5]], $c->candidates(7));
    }
}
