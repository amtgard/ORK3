<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The Email Designer: what a design may hold, how it is filled in, and drafts against what is sent. */
final class EmailDesignTest extends TestCase
{
    private const ADMIN = 1;

    private EmailDesign $designs;
    private LegendFixture $fixture;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = LegendFixture::create();
        if ($this->fixture->pdo()->query("SHOW TABLES LIKE '" . DB_PREFIX . "email_design'")->fetchColumn() === false) {
            $this->markTestSkipped('Apply db-migrations/2026-12-24-email-design.sql to the test database.');
        }
        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'email_design');
        $this->designs = new EmailDesign();
    }

    protected function tearDown(): void
    {
        if (isset($this->designs)) {
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'email_design');
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'EmailDesign'");
        }
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    /** @param list<array<string, mixed>> $blocks */
    private static function design(array $blocks): array
    {
        return EmailDesign::Clean(['name' => 'Test', 'subject' => 'Hi {{persona}}', 'blocks' => $blocks]);
    }

    /** @return array<string, mixed> */
    private static function player(array $with = []): array
    {
        return $with + ParkEmail::Sample() + ['self' => true];
    }

    public function test_the_emails_that_come_with_the_ork_can_be_published(): void
    {
        foreach ($this->designs->All() as $type => $email) {
            $this->assertSame([], EmailDesign::Problems($email['draft']), $type);
            foreach (['self', 'officer', 'bare'] as $as) {
                $p = $this->designs->Preview($type, $email['draft'], $as, self::ADMIN);
                $this->assertStringNotContainsString('{{', $p['subject'] . $p['preview'] . $p['html'] . $p['text']);
                $this->assertStringNotContainsString(MailQueue::FOOTER, $p['html']);
                $this->assertStringNotContainsString('**', $p['html'] . $p['text']);
            }
        }
    }

    public function test_nothing_typed_by_an_admin_or_a_player_becomes_html(): void
    {
        $design = self::design([['type' => 'text', 'heading' => '<i>{{persona}}</i>',
            'text' => "<script>x</script> **{{persona}}** [a \"b\"](https://x.test/?a=1&b=\"c) [no](javascript:alert(1))\nnext"]]);
        $out = EmailRender::Compose($design, self::player(['persona' => "Sir <b>Bold</b> **{{park}}** [x](https://evil.test)\r\nBcc: a"]));

        $this->assertSame('Hi Sir <b>Bold</b> **{{park}}** [x](https://evil.test) Bcc: a', $out['subject'], 'one line, and not read again as markup');
        $this->assertStringContainsString('<strong>Sir &lt;b&gt;Bold&lt;/b&gt; **{{park}}** [x](https://evil.test) Bcc: a</strong>', $out['html']);
        $this->assertStringContainsString('&lt;i&gt;Sir', $out['html']);
        $this->assertStringContainsString('&lt;script&gt;', $out['html']);
        $this->assertStringContainsString('href="https://x.test/?a=1&amp;b=&quot;c"', $out['html']);
        $this->assertStringNotContainsString('href="javascript', $out['html']);
        $this->assertStringNotContainsString('href="https://evil.test', $out['html']);
        $this->assertStringContainsString("<br />\nnext", $out['html']);
    }

    public function test_blocks_and_steps_are_shown_only_when_they_apply(): void
    {
        $design = self::design([
            ['type' => 'text', 'text' => 'SELF', 'when' => 'self_registered'],
            ['type' => 'text', 'text' => 'OFFICER', 'when' => 'officer_registered'],
            ['type' => 'text', 'text' => 'DATE', 'when' => 'has_date'],
            ['type' => 'text', 'text' => 'NODATE', 'when' => 'no_date'],
            ['type' => 'steps', 'items' => [['title' => 'WAIVER', 'when' => 'no_waiver'], ['title' => 'LAST']]],
            ['type' => 'steps', 'heading' => 'EMPTY', 'items' => [['title' => 'SIGNED', 'when' => 'has_waiver']]],
            ['type' => 'officers', 'text' => 'OFFICERS'],
        ]);
        $words = static fn (array $w): string => (string) preg_replace('/\s+/', ' ', EmailRender::Compose($design, $w)['text']);

        $this->assertStringStartsWith('SELF DATE 1. WAIVER 2. LAST OFFICERS *', $words(self::player()));
        $this->assertSame('OFFICER NODATE 1. LAST EMPTY 1. SIGNED', $words(self::player(['self' => false, 'waivered' => true, 'days' => [], 'officers' => []])));
    }

    public function test_a_tag_the_ork_has_nothing_for_still_reads_as_a_sentence(): void
    {
        $out = EmailRender::Compose(
            self::design([['type' => 'text', 'text' => '{{persona}}: ask {{monarch}} when {{park}} meets, {{park_schedule}}. [Map]({{map_link}})']]),
            self::player(['persona' => ' ', 'days' => [], 'officers' => [], 'park' => ['map' => ''] + ParkEmail::Sample()['park']])
        );
        $this->assertStringContainsString('friend: ask your Monarch when Ravenmoor meets, soon. Map (http', $out['text']);
    }

    public function test_what_stops_a_design_being_published(): void
    {
        $problems = static fn (array $blocks): array => array_column(EmailDesign::Problems(self::design($blocks)), 'text');

        $this->assertSame([], $problems([['type' => 'button', 'label' => 'Go', 'url' => '{{park_link}}']]));
        $this->assertSame(['{{persna}} is not a tag.'], $problems([['type' => 'text', 'text' => 'Hi {{persna}}']]));
        $this->assertSame(['A tag is missing a {{ or }}.'], $problems([['type' => 'text', 'text' => 'Hi {{persona}']]));
        $this->assertCount(1, $problems([['type' => 'text', 'text' => '[x](www.amtgard.com)']]));
        $this->assertCount(1, $problems([['type' => 'button', 'label' => 'Go', 'url' => '{{persona}}']]), 'not a link tag');
        $this->assertCount(1, $problems([['type' => 'button', 'label' => 'Go', 'url' => 'javascript:alert(1)']]));
        $this->assertCount(1, $problems([['type' => 'image', 'alt' => 'x', 'url' => 'http://x.test/a.png']]));
        $this->assertCount(1, $problems([['type' => 'banner', 'heading' => 'Only a banner']]));
        $this->assertSame(['This is too long: Gmail would cut it off.'], $problems(array_fill(0, 30, ['type' => 'text', 'text' => str_repeat('word ', 900)])));
    }

    public function test_only_what_a_design_may_hold_is_kept(): void
    {
        $design = EmailDesign::Clean(['name' => ['x'], 'trigger' => 'everyone', 'days' => 1, 'subject' => "a\r\nb", 'extra' => 1, 'blocks' => [
            'x', ['type' => 'html', 'text' => 'y'], ['type' => 'signoff', 'text' => "Bye\0", 'when' => 'never', 'onclick' => 'z'],
        ]]);
        $this->assertSame(['name' => '', 'trigger' => 'lapsed', 'days' => EmailDesign::MIN_DAYS, 'subject' => 'a b', 'preview' => '',
            'blocks' => [['type' => 'signoff', 'text' => 'Bye']]], $design);
    }

    public function test_a_draft_does_not_change_what_is_sent_until_it_is_published(): void
    {
        $original = $this->designs->Live('registered')['welcome'];
        $draft = ['subject' => 'New subject', 'name' => 'Renamed', 'trigger' => 'lapsed'] + $original;
        $this->assertSame(1, $this->designs->Save('welcome', 0, $draft, self::ADMIN));
        $this->assertSame($original, $this->designs->Live('registered')['welcome']);

        $this->assertSame(2, $this->designs->Publish('welcome', 1, self::ADMIN)['revision']);
        $live = $this->designs->Live('registered')['welcome'];
        $this->assertSame(['New subject', 'Welcome email'], [$live['subject'], $live['name']], 'what a built-in email is for is fixed');

        $this->assertNull($this->designs->Save('welcome', 1, $original, self::ADMIN), 'someone else saved since');
        $this->assertSame('New subject', $this->designs->Load('welcome')['draft']['subject']);

        $this->assertSame(3, $this->designs->Save('welcome', 2, ['subject' => ''] + $original, self::ADMIN));
        $this->assertNotSame([], $this->designs->Publish('welcome', 3, self::ADMIN)['problems']);
        $this->assertSame('New subject', $this->designs->Live('registered')['welcome']['subject']);

        $this->assertSame(4, $this->designs->Save('welcome', 3, $original, self::ADMIN));
        $this->assertSame(5, $this->designs->Publish('welcome', 4, self::ADMIN)['revision']);
        $this->assertSame(1, $this->fixture->count('email_design', "type = 'welcome' AND published IS NULL"), 'the original follows later releases');
        $this->assertSame(2, $this->fixture->count('danger_audit', "entity = 'EmailDesign'"));
    }

    public function test_a_design_that_cannot_be_read_falls_back_to_the_original(): void
    {
        $this->fixture->pdo()->exec('INSERT INTO ' . DB_PREFIX . "email_design (type, live, draft, published, updated_by, updated_at)"
            . " VALUES ('welcome', 1, '{', '{', 1, NOW()), ('custom_aaaaaaaaaaaa', 1, '{', '{', 1, NOW())");
        $this->assertSame($this->designs->Load('welcome')['original'], $this->designs->Live('registered')['welcome']);
        $this->assertNull($this->designs->Load('custom_aaaaaaaaaaaa'));
    }

    public function test_custom_emails_are_optional_and_only_unsent_ones_can_be_deleted(): void
    {
        $this->assertNull($this->designs->Create('  ', '', self::ADMIN));
        $type = (string) $this->designs->Create('Copy', 'welcome', self::ADMIN);
        $this->assertFalse($this->designs->Load($type)['essential']);
        $this->assertFalse(EmailPreference::Known($type));
        $this->designs->Publish($type, 1, self::ADMIN);
        $this->assertFalse(EmailPreference::Essential($type));
        $this->assertSame('Copy', EmailPreference::Listed(false)[$type]['label']);
        $this->assertFalse($this->designs->Delete($type));
        $this->assertFalse($this->designs->Delete('welcome'));

        $draft = (string) $this->designs->Create('Draft', '', self::ADMIN);
        $this->assertTrue($this->designs->Delete($draft));
        $this->assertNull($this->designs->Load($draft));
    }

    public function test_a_stopped_welcome_is_neither_sent_nor_listed(): void
    {
        $this->assertArrayHasKey('welcome', EmailPreference::Listed(true));
        $this->assertSame(1, $this->designs->Stop('welcome', 0, self::ADMIN));
        $this->assertSame([], $this->designs->Live('registered'));
        $this->assertArrayNotHasKey('welcome', EmailPreference::Listed(true));
        $this->assertArrayHasKey('password_reset', EmailPreference::Listed(true));
    }
}
