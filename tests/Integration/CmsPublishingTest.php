<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * What protects a live website from the people editing it: changes wait until
 * they are published, access ends when it should, old addresses keep working,
 * and the contact form cannot be used to flood anyone.
 */
final class CmsPublishingTest extends TestCase
{
    /** A kingdom id no fixture uses. */
    private const SCOPE = 987654;
    private const USER  = 987655;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        foreach (['cms_draft', 'cms_contact_log', 'cms_notice'] as $table) {
            if (!$this->rows("SHOW TABLES LIKE '" . DB_PREFIX . $table . "'")) {
                $this->markTestSkipped('Apply the 2026-12-24-cms-*.sql migrations to the test database.');
            }
        }
        $this->clean();
    }

    protected function tearDown(): void
    {
        if (ork3_test_db_available()) {
            $this->clean();
        }
    }

    public function testChangesToALivePageWaitUntilTheyArePublished(): void
    {
        $pages = new CmsPage();
        $draft = new CmsDraft();
        $id    = $this->livePage('First words');

        $before = $draft->Token('page', $id);
        self::assertTrue($draft->Save('page', $id, ['title' => 'New title'], $this->text('Second words'), self::USER));
        self::assertStringContainsString('First words', json_encode($pages->GetPageBlocks($id)));
        self::assertNotSame($before, $draft->Token('page', $id), 'Another open editor must notice the save.');
        self::assertSame([$id => $id], $draft->PendingIds('page', 'kingdom', self::SCOPE));

        self::assertSame('', $draft->Apply('page', $id, self::USER));
        self::assertStringContainsString('Second words', json_encode($pages->GetPageBlocks($id)));
        self::assertSame('New title', $pages->GetPage($id)['title']);
        self::assertNull($draft->Get('page', $id));
        self::assertGreaterThanOrEqual(2, count($pages->ListRevisions('page', $id, 10)), 'The earlier version can be brought back.');
    }

    public function testAccessEndsAfterItsLastDay(): void
    {
        $auth  = new CmsAuth();
        $scope = ['type' => 'kingdom', 'id' => self::SCOPE];
        $give  = function (string $ends) use ($auth, $scope): bool {
            $this->clean();
            $this->exec('INSERT INTO ' . DB_PREFIX . "cms_grant (mundane_id, role, scope_type, scope_id, granted_by, ends_on)
                VALUES (" . self::USER . ", 'editor', 'kingdom', " . self::SCOPE . ', 1, ' . $ends . ')');
            // Answers are remembered for the length of a request.
            (new ReflectionProperty(CmsAuth::class, '_grantCache'))->setValue(null, []);
            return (bool)$auth->CmsCan(self::USER, 'page.edit', $scope);
        };
        self::assertFalse((bool)$auth->CmsCan(self::USER, 'page.edit', $scope));
        self::assertTrue($give('NULL'));
        self::assertTrue($give("'" . date('Y-m-d', strtotime('+2 days')) . "'"));
        self::assertFalse($give("'" . date('Y-m-d', strtotime('-2 days')) . "'"));
    }

    public function testAnOldAddressLeadsToThePage(): void
    {
        $id = $this->livePage('x');
        self::assertSame('', (string)(new CmsPage())->SaveRedirect('kingdom', self::SCOPE, '/old/address', $id, '', self::USER));
        self::assertNotEmpty((new CmsPage())->LookupRedirect('kingdom', self::SCOPE, 'old/address'));
        self::assertEmpty((new CmsPage())->LookupRedirect('kingdom', self::SCOPE + 1, 'old/address'), 'One site’s addresses are not another’s.');
    }

    public function testNoticeEndsByItself(): void
    {
        $notice = new CmsNotice();
        self::assertTrue($notice->Save('kingdom', self::SCOPE, "No park day <b>Sunday</b>\n", 1, self::USER));
        self::assertSame('No park day Sunday', $notice->Current('kingdom', self::SCOPE));
        $this->exec('UPDATE ' . DB_PREFIX . 'cms_notice SET ends_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE scope_id = ' . self::SCOPE);
        self::assertSame('', $notice->Current('kingdom', self::SCOPE));
        self::assertTrue($notice->Save('kingdom', self::SCOPE, 'Back on', 0, self::USER));
        self::assertTrue($notice->Save('kingdom', self::SCOPE, '', 0, self::USER));
        self::assertSame('', $notice->Current('kingdom', self::SCOPE));
    }

    public function testContactFormStopsAFlood(): void
    {
        $allowed = new ReflectionMethod(CmsContact::class, '_allowed');
        $allowed->setAccessible(true);
        $try = static fn (string $who): bool => $allowed->invoke(new CmsContact(), 'kingdom', self::SCOPE, str_repeat($who, 64));
        self::assertSame([true, true, true, false], [$try('a'), $try('a'), $try('a'), $try('a')]);
        self::assertTrue($try('b'), 'One sender’s limit is not everybody’s.');
    }

    public function testContactFormRefusesASiteThatDoesNotShowIt(): void
    {
        self::assertNotSame('', (new CmsContact())->Send('no-such-site', ['name' => 'A', 'email' => 'a@example.com', 'message' => 'Hi'], '127.0.0.1'));
    }

    private function text(string $words): array
    {
        return [['type' => 'rich_text', 'enabled' => 1, 'source' => 'authored', 'fields' => ['body' => '<p>' . $words . '</p>']]];
    }

    private function livePage(string $words): int
    {
        $pages = new CmsPage();
        $id = (int)$pages->CreatePage([
            'title' => 'Test', 'slug' => 'test-publishing', 'type' => 'composed', 'status' => 'draft',
            'scope_type' => 'kingdom', 'scope_id' => self::SCOPE, 'created_by' => self::USER, 'updated_by' => self::USER,
        ]);
        self::assertGreaterThan(0, $id);
        $pages->ReplaceBlocks('page', $id, $this->text($words), self::USER);
        $pages->SetStatus($id, 'published', self::USER);
        return $id;
    }

    private function clean(): void
    {
        $page = 'SELECT page_id FROM ' . DB_PREFIX . 'cms_page WHERE scope_id = ' . self::SCOPE;
        foreach (['block', 'revision', 'draft'] as $table) {
            $this->exec('DELETE FROM ' . DB_PREFIX . "cms_$table WHERE owner_type = 'page' AND owner_id IN ($page)");
        }
        foreach (['redirect', 'contact_log', 'notice', 'grant', 'page'] as $table) {
            $this->exec('DELETE FROM ' . DB_PREFIX . "cms_$table WHERE scope_id = " . self::SCOPE);
        }
    }

    private function exec(string $sql): void
    {
        $this->pdo()->exec($sql);
    }

    private function rows(string $sql): array
    {
        return $this->pdo()->query($sql)->fetchAll();
    }

    private function pdo(): PDO
    {
        static $pdo = null;
        return $pdo ??= new PDO(
            'mysql:host=' . (getenv('ORK3_TEST_DB_HOST') ?: '127.0.0.1') . ';port=' . (getenv('ORK3_TEST_DB_PORT') ?: '19307') . ';dbname=ork_test',
            'ork',
            'secret'
        );
    }
}
