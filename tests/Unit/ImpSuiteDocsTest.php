<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * IMP suite docs: the suite guide ("How Marketing works") and the Image
 * Studio guide resolve as help topics, the suite guide has one section per
 * module and keeps the no-minors rule, and the deploy runbook names every
 * suite migration, the two config constants and the legal hard gate.
 */
final class ImpSuiteDocsTest extends TestCase
{
    public function testSuiteAndImageGuidesResolve(): void
    {
        foreach (['imp' => 'How Marketing works', 'image' => 'How Image Studio works'] as $key => $title) {
            $d = ImpSuite::helpDoc($key);
            $this->assertNotNull($d, $key);
            $this->assertSame($title, $d['title']);
        }
    }

    public function testSuiteGuideHasASectionPerModuleAndKeepsTheRule(): void
    {
        $md = (string) file_get_contents(DIR_BASENAME . 'docs/imp-guide.md');
        foreach (['Home', 'Planner', 'Photo Library', 'Image Studio', 'Print Studio', 'Press Kit', 'Brand', 'Team & approvals'] as $m) {
            $this->assertMatchesRegularExpression('/^#{2,3} ' . preg_quote($m, '/') . '\b/m', $md, $m);
        }
        $this->assertStringContainsString('Photos may never show anyone under 18.', $md);
    }

    public function testDeployRunbookNamesEveryMigrationAndTheLegalGate(): void
    {
        $md = (string) file_get_contents(DIR_BASENAME . 'docs/imp-deploy.md');
        foreach ([
            '2026-12-08a-imp-suite-shell.sql', '2026-12-08b-imp-brand.sql', '2026-12-08c-imp-print.sql',
            '2026-12-08d-imp-press.sql', '2026-12-08e-imp-planner.sql', 'IMP_PUBLIC_URL', 'IMP_TAKEDOWN_CONTACT',
            'required before any press page or public brand page is switched on', 'amtgard-press-use-v1.md',
        ] as $s) {
            $this->assertStringContainsString($s, $md);
        }
    }

    public function testConfigDistShowsTheTwoConstantsCommentedOutAfterDirImp(): void
    {
        $cfg = (string) file_get_contents(DIR_BASENAME . 'config.dist.php');
        $dirImp = strpos($cfg, "define('DIR_IMP'");
        $this->assertNotFalse($dirImp);
        foreach (["// define('IMP_PUBLIC_URL', 'https://ork.amtgard.com/orkui/');", "// define('IMP_TAKEDOWN_CONTACT', '');"] as $line) {
            $at = strpos($cfg, $line);
            $this->assertNotFalse($at, $line);
            $this->assertGreaterThan($dirImp, $at, $line);
        }
    }

    public function testImageGuideCarriesTheSuiteAdditions(): void
    {
        $md = (string) file_get_contents(DIR_BASENAME . 'docs/imp-image-studio-guide.md');
        foreach (['Attach to plan', 'Make a flyer from this', 'Back to brand color', 'Which mark', 'Photo: '] as $s) {
            $this->assertStringContainsString($s, $md, $s);
        }
        $this->assertStringNotContainsString('<script', $md);
    }
}
