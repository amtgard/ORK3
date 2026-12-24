<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Admin_orgstructure.tpl renders the hooks its JS needs, never prints a
 * player email, and leaves admin-only controls out of a delegate's page.
 * The template is plain PHP: it is rendered here with a sample Forest (no
 * DB). Also checks the controller strips holder emails before rendering.
 */
final class OrgAdminTemplateTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once DIR_UI . 'controller/controller.Admin.php';
    }

    /** A sample forest shaped like OrgManage::Forest() output. */
    private function forest(bool $withEmail): array
    {
        $holder = [
            'holder_id' => 7, 'seat_id' => 2, 'mundane_id' => 501, 'start_date' => '2025-01-01', 'end_date' => null,
            'contact_mode' => 'seat', 'photo_url' => '', 'bio' => 'Bio <b>text</b>', 'persona' => 'Sir "Quote" <Tag>',
            'restricted' => 0, 'scheduled' => false,
        ];
        if ($withEmail) {
            $holder['email'] = 'secret.person@example.com';
            $holder['given_name'] = 'Secretgiven';
            $holder['surname'] = 'Secretsur';
        }
        $child = [
            'seat_id' => 2, 'id' => 2, 'parent_id' => 1, 'parent_seat_id' => 1, 'body_id' => 3, 'title' => 'Treasurer',
            'sort' => 0, 'holder_mode' => 'manual', 'officer_role' => null, 'officer_kingdom_id' => null,
            'can_edit_subtree' => 0, 'public_office' => 0, 'contact_email' => 'treasurer@example.org',
            'editable' => true, 'can_add_children' => true, 'holders' => [$holder], 'history' => [], 'monarch' => null,
            'children' => [],
        ];
        $root = array_merge($child, [
            'seat_id' => 1, 'id' => 1, 'parent_id' => 0, 'parent_seat_id' => null, 'title' => 'Board </script><script>x',
            'can_edit_subtree' => 1, 'editable' => false, 'holders' => [], 'contact_email' => null, 'children' => [$child],
        ]);

        return [$root];
    }

    private function render(bool $admin, array $forest): string
    {
        $OrgIsAdmin = $admin;
        $OrgScope = ['type' => 'global', 'id' => 0];
        $OrgForest = $forest;
        $OrgBodies = [['body_id' => 3, 'scope_type' => 'global', 'scope_id' => 0, 'name' => 'Board', 'slug' => 'board', 'sort' => 0]];
        $OrgKingdoms = $admin ? [['kingdom_id' => 9, 'name' => 'Test Kingdom']] : [];
        $OrgCsrf = 'tok"en<';
        $OrgToday = '2031-02-03';
        ob_start();
        include DIR_TEMPLATE . 'revised-frontend/Admin_orgstructure.tpl';

        return (string) ob_get_clean();
    }

    public function testConfigCarriesTheServerTodayForTheJs(): void
    {
        $html = $this->render(true, $this->forest(false));
        $this->assertStringContainsString('"today":"2031-02-03"', $html, 'JS gets the server date, not the browser one');

        $js = (string) file_get_contents(DIR_TEMPLATE . 'default/script/org-structure.js');
        $this->assertStringContainsString('C.today', $js);
        $this->assertStringNotContainsString('new Date()', $js, 'no browser clock for org dates');
        $this->assertStringContainsString('history_truncated', $js, 'the history cap is shown');
    }

    public function testControllerStripsHolderEmails(): void
    {
        $m = new ReflectionMethod(Controller_Admin::class, 'org_strip_emails');
        $m->setAccessible(true);
        $out = $m->invoke(null, $this->forest(true));
        $this->assertStringNotContainsString('secret.person@example.com', json_encode($out));
        $this->assertStringNotContainsString('Secretgiven', json_encode($out), 'defense in depth: real names stripped too');
        $this->assertStringNotContainsString('Secretsur', json_encode($out));
        $this->assertSame('Sir "Quote" <Tag>', $out[0]['children'][0]['holders'][0]['persona'], 'other fields kept');
    }

    public function testAdminPageHasHooksAndAdminControls(): void
    {
        $html = $this->render(true, $this->forest(false));
        foreach (['id="os-tree"', 'id="os-holders-table"', 'id="os-seat-overlay"', 'id="os-holder-overlay"',
            'id="os-confirm-overlay"', 'id="os-holder-player-results"', 'class="kn-ac-results"', 'window.OsConfig',
            'org-structure.js', 'org-structure.css', 'reports.css', 'class="rp-root os-root"'] as $hook) {
            $this->assertStringContainsString($hook, $html, $hook);
        }
        foreach (['id="os-sync"', 'id="os-bodies-card"', 'id="os-seat-admin"', 'name="holder_mode"',
            'name="can_edit_subtree"', 'name="public_office"', 'id="os-body-overlay"'] as $adminOnly) {
            $this->assertStringContainsString($adminOnly, $html, $adminOnly);
        }
        $this->assertStringNotContainsString(' title="', $html, 'tooltips use data-tip, never title');
    }

    public function testDelegatePageOmitsAdminOnlyControls(): void
    {
        $html = $this->render(false, $this->forest(false));
        $this->assertStringContainsString('id="os-tree"', $html);
        foreach (['id="os-sync"', 'id="os-bodies-card"', 'id="os-seat-admin"', 'name="holder_mode"', 'name="officer_kingdom_id"',
            'name="can_edit_subtree"', 'name="public_office"', 'id="os-body-overlay"', 'id="os-add-root"', 'Test Kingdom'] as $adminOnly) {
            $this->assertStringNotContainsString($adminOnly, $html, $adminOnly);
        }
        $this->assertStringContainsString('"isAdmin":false', $html);
    }

    public function testConfigJsonIsEscapedAndHasNoEmails(): void
    {
        $html = $this->render(true, $this->forest(false));
        $this->assertStringNotContainsString('</script><script>x', $html, 'JSON is hex-escaped');
        $this->assertStringNotContainsString('<Tag>', $html);
        $this->assertStringNotContainsString('tok"en<', $html);
        $this->assertDoesNotMatchRegularExpression('/[A-Za-z0-9._%+-]+@example\.com/', $html, 'no player email in the page');
    }
}
