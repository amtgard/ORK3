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
        require_once DIR_UI . 'model/model.Beltline.php';
        $BeltlineRules = (new ReflectionClass(Model_Beltline::class))->newInstanceWithoutConstructor()->rules();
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

    public function testWriteInOptionMarkupPresentBelowTitlesAndInSameRadioGroup(): void
    {
        $html = $this->render();
        $this->assertMatchesRegularExpression('/<input type="radio" name="pn-bl-title" id="pn-bl-writein-radio" value="__custom">/', $html);
        $this->assertStringContainsString('Write in your own title', $html);
        $this->assertMatchesRegularExpression('/<input type="text" id="pn-bl-custom-name"[^>]*maxlength="60"[^>]*aria-describedby="pn-bl-custom-help pn-bl-custom-count"/', $html);
        $this->assertStringContainsString('<label for="pn-bl-custom-name"', $html);
        $this->assertMatchesRegularExpression('/<select id="pn-bl-custom-rank"[^>]*aria-describedby="pn-bl-custom-help"/', $html);
        $this->assertStringContainsString('id="pn-bl-custom-help"', $html);
        $this->assertStringContainsString('0 / 60', $html);
        $titles = strpos($html, 'id="pn-bl-titles"');
        $writein = strpos($html, 'id="pn-bl-writein"');
        $submit = strpos($html, 'id="pn-bl-add-submit"');
        $this->assertTrue($titles < $writein && $writein < $submit, 'write-in sits after the kingdom titles, before submit');
        $this->assertMatchesRegularExpression('/id="pn-bl-writein" hidden/', $html, 'hidden until options say available');
    }

    public function testNotOwnProfileRendersNothing(): void
    {
        $isOwnProfile = false;
        ob_start();
        include ORK3_ROOT . '/orkui/template/revised-frontend/_beltline_modals.tpl';
        $this->assertSame('', trim((string) ob_get_clean()));
    }
}
