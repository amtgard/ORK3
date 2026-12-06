<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.ApiDocs.php';

/**
 * Controller_ApiDocs (F-26): logged-in rendering data, the third-party-script flag, and the
 * template's pinned RapiDoc integrity. The constructor is skipped (it boots every model), and
 * require_login() sees a session with a user id. Logged-out redirects exit(), so they are not
 * driven here: the source-level guard in tests/Unit/ApiDocsLoginGateTest.php proves every action
 * calls require_login first, and the live logged-out check is deferred to F-30.
 */
final class ApiDocsControllerTest extends TestCase
{
    private const TPL = DIR_UI . 'template/revised-frontend/ApiDocs_index.tpl';

    private function controller(): Controller_ApiDocs
    {
        $ref = new ReflectionClass(Controller_ApiDocs::class);
        $c = $ref->newInstanceWithoutConstructor();
        $s = new stdClass();
        $s->user_id = 12;
        (function () use ($s) {
            $this->session = $s;
            $this->data = [];
        })->call($c);
        return $c;
    }

    private function data(Controller_ApiDocs $c): array
    {
        return (fn () => $this->data)->call($c);
    }

    public function testIndexSetsTemplateAndThirdPartyFlag(): void
    {
        $c = $this->controller();
        $c->index();
        $d = $this->data($c);
        $this->assertTrue($d['suppress_third_party_scripts']);
        $this->assertStringEndsWith('Route=ApiDocs/spec', $d['SpecUrl']);
        $this->assertSame('', $d['DocsKey']);
        $this->assertSame('../revised-frontend/ApiDocs_index.tpl', (fn () => $this->template)->call($c));
    }

    public function testDocsKeyAcceptsOnlyAPublishableKey(): void
    {
        $pk = 'ork_pk_live_' . str_repeat('a', 12) . '_' . str_repeat('B', 32);
        $sk = 'ork_sk_live_' . str_repeat('a', 12) . '_' . str_repeat('B', 32);
        $prev = getenv('ORK_API_DOCS_KEY');
        try {
            foreach ([$pk => $pk, $sk => '', $pk . "\n" => '', 'ork_pk_x' => ''] as $in => $want) {
                putenv('ORK_API_DOCS_KEY=' . $in);
                $c = $this->controller();
                $c->index();
                $this->assertSame($want, $this->data($c)['DocsKey'], 'key ' . json_encode($in));
            }
        } finally {
            putenv($prev === false ? 'ORK_API_DOCS_KEY' : 'ORK_API_DOCS_KEY=' . $prev);
        }
    }

    public function testLegacyAndMigrationSetTemplatesAndPageData(): void
    {
        foreach (['legacy' => 'ApiDocs_legacy.tpl', 'migration' => 'ApiDocs_migration.tpl'] as $action => $tpl) {
            $c = $this->controller();
            $c->$action();
            $d = $this->data($c);
            $this->assertSame('../revised-frontend/' . $tpl, (fn () => $this->template)->call($c));
            $this->assertTrue($d['suppress_third_party_scripts']);
            $this->assertTrue($d['no_index'] ?? true);
            $this->assertSame('', $d['Error'], $action . ' guide file is readable');
            $this->assertNotSame('', $d['GuideHtml']);
            $this->assertArrayHasKey('configured', $d['Deprecation']);
        }
        $c = $this->controller();
        $c->legacy();
        $this->assertIsArray($this->data($c)['Methods']);
        $c = $this->controller();
        $c->migration();
        $this->assertIsArray($this->data($c)['Mapping']);
    }

    public function testTemplatePinsRapidocAndLoadsNoThirdPartyScript(): void
    {
        $tpl = (string)file_get_contents(self::TPL);
        $this->assertSame(1, preg_match('/<!-- rapidoc-sha384: (sha384-[A-Za-z0-9+\/=]+) -->/', $tpl, $m));
        $file = DIR_UI . 'template/revised-frontend/script/vendor/rapidoc-12.3.0-min.js';
        $this->assertSame($m[1], 'sha384-' . base64_encode(hash_file('sha384', $file, true)));
        $this->assertStringContainsString('integrity="' . $m[1] . '"', $tpl);
        $this->assertSame(0, preg_match('#<script[^>]+src="https?://#i', $tpl));
        $this->assertStringNotContainsString('session->token', $tpl);
        $this->assertStringNotContainsString('__session', $tpl);
    }

    /** RapiDoc 12 honours server-url only when default-api-server names the same URL (H-11 found Try-it calling production). */
    public function testTemplatePointsTryItAtTheServingOrigin(): void
    {
        $tpl = (string)file_get_contents(self::TPL);
        $this->assertStringContainsString("el.setAttribute('server-url', location.origin + '/api')", $tpl);
        $this->assertStringContainsString("el.setAttribute('default-api-server', location.origin + '/api')", $tpl);
    }

    public function testV1TrafficEndpointsReturnsNamesOfRecordedV1CallsOnly(): void
    {
        global $DB;
        $usage = new ApiUsage();
        $v1 = 'ZzDocsProbe/V1Only';
        $v2 = 'ZzDocsProbe/V2Only';
        try {
            $usage->record_call(1, 0, 'ApiDocsControllerTest', $v1, 200, 5);
            $usage->record_call(2, 0, 'ApiDocsControllerTest', $v2, 200, 5);
            $names = $usage->v1_traffic_endpoints(30);
            $this->assertContains($v1, $names);
            $this->assertNotContains($v2, $names, 'v2 traffic is not v1 traffic');
        } finally {
            $DB->Clear();
            $DB->e1 = $v1;
            $DB->e2 = $v2;
            $DB->Execute('DELETE FROM ' . DB_PREFIX . 'api_usage WHERE endpoint IN (:e1, :e2)');
        }
    }
}
