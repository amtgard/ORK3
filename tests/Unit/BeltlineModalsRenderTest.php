<?php

declare(strict_types=1);
use PHPUnit\Framework\TestCase;

final class BeltlineModalsRenderTest extends TestCase
{
    private function render(): string
    {
        $isOwnProfile = true;
        $BeltlineGuidance = Beltline::KINGDOM_GUIDANCE;
        $BeltlineLabels = Award::ProtegePeerageLabels();
        $ProtegePeerages = Award::ProtegePeerages();
        $BeltlineMyRanks = ['Squire', 'Man-At-Arms', 'Page'];
        $Player = ['MundaneId' => 5, 'ParkId' => 1, 'Persona' => 'Tester'];
        ob_start();
        include ORK3_ROOT . '/orkui/template/revised-frontend/_beltline_modals.tpl';
        return (string) ob_get_clean();
    }

    public function testGuidanceIsVerbatimVisibleAndBeforeSubmit(): void
    {
        $html = $this->render();
        $needle = htmlspecialchars(Beltline::KINGDOM_GUIDANCE);   // apostrophe renders as &#039;
        $this->assertSame(1, substr_count($html, $needle), 'guidance rendered exactly once');
        $add = strpos($html, 'id="pn-bl-add-overlay"');
        $note = strpos($html, $needle);
        $submit = strpos($html, 'id="pn-bl-add-submit"');
        $this->assertNotFalse($add);
        $this->assertNotFalse($submit);
        $this->assertTrue($add < $note && $note < $submit, 'inside the Add modal, above the submit button');
        $this->assertMatchesRegularExpression('/<div class="pn-bl-guidance" id="pn-bl-guidance" role="note">\s*<i class="fas fa-circle-info" aria-hidden="true"><\/i>/', $html);
        // Not hidden, not a tooltip, not tied to one direction:
        // (the opening tag only: the icon child legitimately carries aria-hidden)
        $start = strrpos(substr($html, 0, $note), '<div class="pn-bl-guidance"');
        $tag = substr($html, $start, strpos($html, '>', $start) - $start + 1);
        $this->assertStringNotContainsString('hidden', $tag);
        $this->assertStringNotContainsString('data-direction', $tag);
        $this->assertStringNotContainsString('data-tip', $tag);
    }

    public function testNotOwnProfileRendersNothing(): void
    {
        $isOwnProfile = false;
        ob_start();
        include ORK3_ROOT . '/orkui/template/revised-frontend/_beltline_modals.tpl';
        $this->assertSame('', trim((string) ob_get_clean()));
    }
}
