<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Support/FakeSmtp.php';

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
        $this->fixture->turnOnEmail();
    }

    protected function tearDown(): void
    {
        if (isset($this->designs)) {
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'email_design');
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'email_switch');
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

    public function test_a_test_goes_to_each_address_on_its_own(): void
    {
        $design = self::design([['type' => 'text', 'text' => 'Hello']]);
        $send = fn (string $to): array => $this->designs->Test('welcome', $design, 'self', $to, self::ADMIN);
        $smtp = new FakeSmtp();
        $log = ini_set('error_log', '/dev/null');
        try {
            foreach (['' => 'at least one', 'a@example.test, nonsense' => '"nonsense"', implode(',', array_map(static fn (int $i): string => "t$i@example.test", range(1, 11))) => '10 addresses'] as $to => $error) {
                $this->assertStringContainsString($error, $send((string) $to)['error']);
            }
            $this->assertSame('', $smtp->received(), 'one mistake and nothing goes');

            $this->fixture->pdo()->exec('INSERT INTO ' . DB_PREFIX . "email_suppression (address_hash, reason, reported_at) VALUES (SHA2('held@example.test', 256), 'bounce', NOW())");
            $r = $send(" a@example.test,b@example.test;\nA@example.test, held@example.test, reject@example.test,");
            $this->assertSame(['', ['a@example.test', 'b@example.test'], ['held@example.test', 'reject@example.test']], [$r['error'], array_map(strtolower(...), $r['sent']), array_keys($r['failed'])]);
            $this->assertSame(2, substr_count($smtp->received(), 'Subject: [Test] Hi '));
            $this->assertSame(1, preg_match_all('/^To: .*b@example/m', $smtp->received()));
            $this->assertStringNotContainsString('held@', $smtp->received());

            $r = $send('quota@example.test, c@example.test');
            $this->assertCount(2, $r['failed'], 'it stops when the server takes nothing');
            $this->assertStringNotContainsString('c@example.test', $smtp->received());
        } finally {
            $smtp->stop();
            ini_set('error_log', (string) $log);
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "email_suppression WHERE address_hash = SHA2('held@example.test', 256)");
        }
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
            ['type' => 'text', 'text' => 'SELF', 'when' => [['if' => 'self_registered']]],
            ['type' => 'text', 'text' => 'OFFICER', 'when' => [['if' => 'officer_registered']]],
            ['type' => 'text', 'text' => 'DATE', 'when' => [['if' => 'has_date']]],
            ['type' => 'text', 'text' => 'NODATE', 'when' => [['if' => 'no_date']]],
            ['type' => 'steps', 'items' => [['title' => 'WAIVER', 'when' => [['if' => 'no_waiver']]], ['title' => 'LAST']]],
            ['type' => 'steps', 'heading' => 'EMPTY', 'items' => [['title' => 'SIGNED', 'when' => [['if' => 'has_waiver']]]]],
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
        $this->assertSame(['{{persna}} is not a tag you can use here.'], $problems([['type' => 'text', 'text' => 'Hi {{persna}}']]));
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
            'x', ['type' => 'html', 'text' => 'y'], ['type' => 'signoff', 'text' => "Bye\0", 'when' => ['x', ['if' => '<b>']], 'onclick' => 'z'],
        ]]);
        $this->assertSame(['name' => '', 'trigger' => 'lapsed', 'days' => EmailDesign::MIN_DAYS, 'subject' => 'a b', 'preview' => '',
            'style' => EmailRender::STYLE, 'blocks' => [['type' => 'signoff', 'text' => 'Bye', 'back' => '', 'align' => '']]], $design);
        $style = EmailDesign::Clean(['style' => ['banner' => '#FFF000', 'accent' => 'red;x:url(y)', 'font' => 'plain']])['style'];
        $this->assertSame(['#fff000', EmailRender::STYLE['accent'], 'plain'], [$style['banner'], $style['accent'], $style['font']]);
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
        $this->fixture->pdo()->exec('INSERT INTO ' . DB_PREFIX . "email_design (type, draft, published, updated_by, updated_at)"
            . " VALUES ('welcome', '{', '{', 1, NOW()), ('custom_aaaaaaaaaaaa', '{', '{', 1, NOW())");
        $this->assertSame($this->designs->Load('welcome')['original'], $this->designs->Live('registered')['welcome']);
        $this->assertNull($this->designs->Load('custom_aaaaaaaaaaaa'));
    }

    public function test_custom_emails_are_optional_and_only_unsent_ones_can_be_deleted(): void
    {
        $this->assertNull($this->designs->Create('  ', 'simple', self::ADMIN));
        $type = (string) $this->designs->Create('Copy', 'welcome', self::ADMIN);
        $this->assertFalse($this->designs->Load($type)['essential']);
        $this->assertFalse(EmailPreference::Known($type));
        $this->designs->Publish($type, 1, self::ADMIN);
        $this->assertFalse(EmailPreference::Essential($type));
        $this->assertSame('Copy', EmailPreference::Listed(false)[$type]['label']);
        $this->assertFalse($this->designs->Delete($type));
        $this->assertFalse($this->designs->Delete('welcome'));

        $draft = (string) $this->designs->Create('Draft', 'simple', self::ADMIN);
        $this->assertTrue($this->designs->Delete($draft));
        $this->assertNull($this->designs->Load($draft));
    }

    public function test_a_stopped_welcome_is_neither_sent_nor_listed(): void
    {
        $this->assertArrayHasKey('welcome', EmailPreference::Listed(true));
        $this->assertTrue(Ork3::$Lib->emailswitch->Set(0, 'welcome', false, self::ADMIN));
        $this->assertSame([], $this->designs->Live('registered'));
        $this->assertArrayNotHasKey('welcome', EmailPreference::Listed(true));
        $this->assertArrayHasKey('password_reset', EmailPreference::Listed(true));
    }

    public function test_a_block_can_depend_on_any_tag_and_on_several_things(): void
    {
        $shown = static fn (array ...$when): bool => str_contains(
            EmailRender::Compose(self::design([['type' => 'text', 'text' => 'THIS', 'when' => $when]]), self::player())['text'],
            'THIS'
        );
        $this->assertTrue($shown(['if' => 'park', 'op' => 'is', 'value' => 'RAVENMOOR']));
        $this->assertFalse($shown(['if' => 'park', 'op' => 'not', 'value' => 'Ravenmoor']));
        $this->assertTrue($shown(['if' => 'monarch', 'op' => 'set'], ['if' => 'self_registered']));
        $this->assertFalse($shown(['if' => 'monarch', 'op' => 'set'], ['if' => 'officer_registered']));
        $this->assertFalse($shown(['if' => 'monarch', 'op' => 'empty']));
    }

    public function test_text_formatting(): void
    {
        $out = EmailRender::Compose(self::design([['type' => 'text',
            'text' => "Before\n- one *two*\n- 3 * 4 * 5\n\n## Then\n1. a\n2. b\n\n{{username|traveler}} {{park|x}}"]]), self::player(['username' => '']));
        $this->assertMatchesRegularExpression('#Before</p>\s*<ul[^>]*><li[^>]*>one <em>two</em></li><li[^>]*>3 \* 4 \* 5</li></ul>\s*<h3[^>]*>Then</h3>\s*<ol#', $out['html']);
        $this->assertStringContainsString("Before\n\n* one two\n* 3 * 4 * 5\n\nTHEN\n\n1. a\n2. b\n\ntraveler Ravenmoor", $out['text']);
    }

    /** Otherwise the park is not read for it, and it is blank in the real email but not in the preview. */
    public function test_every_tag_and_list_filled_in_from_the_park_makes_a_design_read_it(): void
    {
        $with = ParkEmail::Sample();
        foreach (['Champion', 'GMR'] as $role) {
            $with['officers'][] = ['role' => $role, 'persona' => 'Someone', 'does' => ''];
        }
        // So map_link comes from a park day.
        $with['park']['map'] = '';
        $values = EmailRender::values($with);
        $without = EmailRender::values(['days' => [], 'officers' => [], 'events' => []] + $with);
        $fromPark = array_keys(array_diff_assoc($values, $without));
        $this->assertContains('gmr', $fromPark);
        $this->assertContains('map_link', $fromPark);
        foreach ($fromPark as $tag) {
            $this->assertTrue(EmailRender::UsesPark(self::design([['type' => 'text', 'text' => '{{' . $tag . '}}']])), $tag);
        }
        foreach (array_keys(EmailMoment::Get('newsletter')['lists']) as $list) {
            $this->assertTrue(EmailRender::UsesPark(self::design([['type' => 'list', 'source' => $list, 'text' => 'x']])), $list);
        }
        $this->assertFalse(EmailRender::UsesPark(self::design([['type' => 'text', 'text' => '{{persona}}']])));
    }

    /** A kind of email the ORK does not have yet needs only an entry and its data. */
    public function test_a_new_kind_of_email_needs_no_change_to_the_designer(): void
    {
        $dues = EmailMoment::Complete([
            'label' => 'Dues running out', 'who' => 'x',
            'tags'  => ['paid_until' => ['Paid until', 'March 1']],
            'links' => ['dues_link' => ['Their dues', 'https://ork.test/dues']],
            'lists' => ['tasks' => ['Tasks', ['what' => 'What', 'by' => 'By', 'link' => 'Page (link)'], [['what' => 'Pay', 'by' => 'May 1', 'link' => 'https://ork.test/1']]]],
            'requires' => [['paid_until']],
        ]);
        $design = self::design([
            ['type' => 'text', 'text' => 'Paid until {{paid_until}}', 'when' => [['if' => 'paid_until', 'op' => 'set']]],
            ['type' => 'list', 'source' => 'tasks', 'text' => "**[{{item.what}}]({{item.link}})**\nBy {{item.by}}", 'max' => 2, 'empty' => 'All done!'],
            ['type' => 'button', 'label' => 'Pay', 'url' => '{{dues_link}}'],
        ]);
        $this->assertSame([], EmailDesign::Problems($design, $dues));
        $this->assertNotSame([], EmailDesign::Problems($design), 'its tags belong to that email');

        $tasks = [['what' => '<b>A</b> {{persona}}', 'by' => '', 'link' => 'javascript:x'], ['what' => 'B', 'by' => 'June', 'link' => 'https://ork.test/b'], ['what' => 'C']];
        $out = EmailRender::Compose($design, self::player(['tags' => ['paid_until' => 'June 1', 'dues_link' => 'https://ork.test/me'], 'lists' => ['tasks' => $tasks]]));
        $this->assertStringContainsString('&lt;b&gt;A&lt;/b&gt; {{persona}}', $out['html']);
        $this->assertStringNotContainsString('javascript:', $out['html']);
        $this->assertStringContainsString('href="https://ork.test/b"', $out['html']);
        $this->assertStringContainsString("* <b>A</b> {{persona}}\n* B (https://ork.test/b)\n  By June\n", $out['text'], 'no "By" without a date, and at most two');
        $this->assertStringContainsString('Pay: https://ork.test/me', $out['text']);
        $this->assertStringContainsString('All done!', EmailRender::Compose($design, self::player())['text']);
        $this->assertTrue(EmailDesign::Carries($out, $dues, ['paid_until' => 'June 1']));
    }

    public function test_every_layout_can_be_made_but_a_mailing_cannot_be_published(): void
    {
        foreach (array_keys(EmailDesignDefaults::Starters()) as $key) {
            $type = (string) $this->designs->Create('From ' . $key, $key, self::ADMIN);
            $this->assertNotNull($this->designs->Preview($type, $this->designs->Load($type)['draft'], 'self', self::ADMIN), $key);
            if ($key !== 'simple') {
                $result = $this->designs->Publish($type, 1, self::ADMIN);
                $this->assertSame([null, 1], [$result['revision'], count($result['problems'])]);
            }
        }
        $copy = (string) $this->designs->Create('Copy', 'password_reset', self::ADMIN);
        $this->assertSame('announcement', $this->designs->Load($copy)['draft']['trigger'], 'only the ORK sends password resets');
        $this->designs->Save($copy, 1, ['trigger' => 'password_reset'] + $this->designs->Load($copy)['draft'], self::ADMIN);
        $this->assertSame('announcement', $this->designs->Load($copy)['draft']['trigger']);
    }

    public function test_text_can_be_read_on_any_color(): void
    {
        for ($i = 0; $i < 4096; $i++) {
            $color = sprintf('#%x%x%x%x%x%x', $i >> 8, $i >> 8, ($i >> 4) & 15, ($i >> 4) & 15, $i & 15, $i & 15);
            $this->assertGreaterThan(4.0, EmailRender::contrast(EmailRender::on($color), $color), $color);
        }
    }

    public function test_password_resets_cannot_lose_the_password(): void
    {
        $design = $this->designs->Load('password_reset')['draft'];
        $design['blocks'] = [['type' => 'text', 'text' => 'Hello']];
        $this->designs->Save('password_reset', 0, $design, self::ADMIN);
        $this->assertCount(1, $this->designs->Publish('password_reset', 1, self::ADMIN)['problems']);

        // Even one that got there some other way.
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "email_design SET published = draft WHERE type = 'password_reset'");
        $tags = ['temporary_password' => 'abc&123', 'sign_in_link' => 'https://ork.test/?u=a&p=abc'];
        $out = Ork3::$Lib->playeremails->Account('password_reset', 0, $tags);
        $this->assertStringContainsString('abc&amp;123', $out['html']);
        $this->assertStringContainsString('abc&123', $out['text']);
        $this->assertStringContainsString('essential message', $out['text']);
        $this->assertStringNotContainsString(MailQueue::FOOTER, $out['html']);
    }

    public function test_images(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ed');
        $image = imagecreatetruecolor(2400, 10);
        imagepng($image, $path);
        $kept = EmailDesign::Image($path);
        $file = DIR_ASSETS . 'email/' . basename($kept['url']);
        $this->assertSame([1200, ''], [getimagesize($file)[0], $kept['error']]);
        unlink($file);
        file_put_contents($path, '<?php echo 1;');
        $this->assertSame('', EmailDesign::Image($path)['url']);
        $this->assertSame('', EmailDesign::Image('')['url']);
        unlink($path);
    }
}
