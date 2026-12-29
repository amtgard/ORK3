<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Spec;

use Ork\ApiSpec\BuildError;
use Ork\ApiSpec\Linter;
use Ork\ApiSpec\NavManifest;
use PHPUnit\Framework\TestCase;

foreach (['BuildError', 'Scanner', 'SchemaCompiler', 'RouteCompiler', 'NavManifest', 'SpecWriter', 'Linter'] as $class) {
    require_once dirname(__DIR__, 4) . '/tools/api-spec/src/' . $class . '.php';
}

/**
 * DOC-IA: the navigation manifest (tools/api-spec/nav) is the only source of tags and order. Its gates fail the build:
 * an unplaced operation, a duplicate, an unknown id and an empty tag (NAV-01 to NAV-03), and an order the explorer
 * cannot show (NAV-04). Attribute-level tags are lint OP-17.
 *
 * The build tests run the real script over tests/fixtures/api-spec-nav (two lint-clean operations), with a manifest
 * written to a temp dir, so the only failures are the manifest's. They need swagger-php (ORK_API_TOOLS_ROOT).
 */
final class NavManifestTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../..';

    /** @var list<string> */
    private array $dirs = [];

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($dir);
        }
    }

    private function tmp(): string
    {
        $dir = sys_get_temp_dir() . '/doc-ia-' . bin2hex(random_bytes(5));
        mkdir($dir);
        $this->dirs[] = $dir;
        return $dir;
    }

    /**
     * Writes a manifest: $sections is section name => [tag name => [operation ids]] (or => [ids, description]).
     *
     * @param array<string, array<string, list<string>|array{0: list<string>, 1: string}>> $sections
     */
    private function nav(array $sections): string
    {
        $dir = $this->tmp();
        $index = [];
        foreach ($sections as $section => $tags) {
            $slugs = [];
            foreach ($tags as $name => $spec) {
                [$ops, $description] = isset($spec[0]) && is_array($spec[0]) ? $spec : [$spec, 'A tag of the navigation fixture, described at length.'];
                $slug = NavManifest::slug($name);
                $slugs[] = $slug;
                file_put_contents("$dir/$slug.php", '<?php return ' . var_export(['name' => $name, 'description' => $description, 'operations' => $ops], true) . ';');
            }
            $index[] = ['section' => $section, 'tags' => $slugs];
        }
        file_put_contents("$dir/index.php", '<?php return ' . var_export($index, true) . ';');
        return $dir;
    }

    /** @return array{0: int, 1: string, 2: string} exit code, stderr, output dir */
    private function build(string $nav): array
    {
        $out = $this->tmp();
        $cmd = [PHP_BINARY, self::ROOT . '/tools/api-spec/build.php', '--src=orkservice/Api/src/V2/OpenApi.php', '--src=tests/fixtures/api-spec-nav', '--nav=' . $nav, '--out=' . $out];
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        $code = proc_close($p);
        if ($code === 2 && str_contains($stderr, 'swagger-php not found')) {
            $this->markTestSkipped('swagger-php is not installed (set ORK_API_TOOLS_ROOT)');
        }
        return [$code, $stderr, $out];
    }

    private function assertBuildFails(string $nav, string $rule, string $text): void
    {
        [$code, $err, $out] = $this->build($nav);
        $this->assertSame(1, $code, $err);
        $this->assertMatchesRegularExpression('/^' . $rule . ' .*' . preg_quote($text, '/') . '/m', $err);
        $this->assertStringContainsString('nothing was written', $err);
        $this->assertSame([], glob($out . '/*'), 'a manifest failure writes nothing');
    }

    // ------------------------------------------------------------------------------------------ the build

    public function testACompleteManifestBuildsAndDrivesTagsGroupsAndOrder(): void
    {
        [$code, $err, $out] = $this->build($this->nav(['Things' => ['Nav things' => [['listNavThings', 'getNavThing'], 'The fixture things: [list them](op:listNavThings), then get one.']]]));
        $this->assertSame(0, $code, $err);
        $spec = json_decode((string) file_get_contents($out . '/spec/openapi.v2.json'), true);
        $this->assertSame([['name' => 'Things', 'tags' => ['Nav things']]], $spec['x-tagGroups']);
        $this->assertSame('Nav things', $spec['tags'][0]['name']);
        $this->assertStringStartsWith('The fixture things: [list them](#nav-things--list-nav-things), then get one.', $spec['tags'][0]['description']);
        $this->assertSame(['Nav things'], $spec['paths']['/v2/nav-things']['get']['tags']);
        $this->assertSame(['/v2/nav-things', '/v2/nav-things/{player_id}'], array_keys($spec['paths']));
        $this->assertSame(['tags', 'x-tagGroups', 'paths'], array_values(array_intersect(array_keys($spec), ['tags', 'x-tagGroups', 'paths'])));
    }

    public function testManifestOrderDrivesPathOrder(): void
    {
        [$code, $err, $out] = $this->build($this->nav(['Things' => ['Nav things' => ['getNavThing', 'listNavThings']]]));
        $this->assertSame(0, $code, $err);
        $spec = json_decode((string) file_get_contents($out . '/spec/openapi.v2.json'), true);
        $this->assertSame(['/v2/nav-things/{player_id}', '/v2/nav-things'], array_keys($spec['paths']), 'not name order');
    }

    public function testAnUnplacedOperationFailsTheBuild(): void
    {
        $this->assertBuildFails($this->nav(['Things' => ['Nav things' => ['listNavThings']]]), 'NAV-01', 'GET /v2/nav-things/{player_id} (getNavThing): the operation is not placed');
    }

    public function testADuplicateFailsTheBuild(): void
    {
        $this->assertBuildFails(
            $this->nav(['Things' => ['Nav things' => ['listNavThings', 'getNavThing'], 'More things' => ['getNavThing']]]),
            'NAV-01',
            "operation 'getNavThing' is placed twice (also in nav/nav-things.php)"
        );
    }

    public function testAnUnknownOperationIdFailsTheBuild(): void
    {
        $this->assertBuildFails($this->nav(['Things' => ['Nav things' => ['listNavThings', 'getNavThing', 'getNavThingTypo']]]), 'NAV-02', "unknown operation id 'getNavThingTypo'");
    }

    public function testAnUnknownLinkFailsTheBuild(): void
    {
        $this->assertBuildFails(
            $this->nav(['Things' => ['Nav things' => [['listNavThings', 'getNavThing'], 'The fixture things: [get one](op:getNavThingTypo) by its id, please.']]]),
            'NAV-02',
            "the description links unknown operation id 'getNavThingTypo'"
        );
    }

    public function testAnEmptyTagFailsTheBuild(): void
    {
        $this->assertBuildFails($this->nav(['Things' => ['Nav things' => ['listNavThings', 'getNavThing'], 'Planned things' => []]]), 'NAV-03', 'a tag needs at least one operation');
    }

    public function testAttributeTagsFailTheBuild(): void
    {
        // the lint fixture's twin of the gate, at the scanned-document level (OP-17)
        $v = Linter::sourceTags([
            'tags' => [['name' => 'Players', 'description' => 'x']],
            'paths' => ['/v2/x' => ['get' => ['operationId' => 'getX', 'tags' => ['Players']], 'post' => ['operationId' => 'createX']]],
        ]);
        $this->assertSame(['OP-17', 'OP-17'], array_column($v, 'rule'));
        $this->assertSame("tag 'Players'", $v[0]['where']);
        $this->assertSame('GET /v2/x (getX)', $v[1]['where']);
        $this->assertSame([], Linter::sourceTags(['paths' => ['/v2/x' => ['get' => ['operationId' => 'getX']]]]));
    }

    // ------------------------------------------------------------------------------------- unit-level gates

    /** A document of operations only: id => [path, method]. */
    private static function doc(array $ops): array
    {
        $paths = [];
        foreach ($ops as $id => [$path, $method]) {
            $paths[$path][$method] = ['operationId' => $id, 'summary' => 'Do ' . $id];
        }
        return ['paths' => $paths];
    }

    /** @return list<string> "RULE message" rows */
    private function violations(array $sections, array $ops): array
    {
        return array_map(static fn (array $v): string => $v['rule'] . ' ' . $v['message'], NavManifest::load($this->nav($sections))->violations(self::doc($ops)));
    }

    public function testOnePathsMethodsMustBeListedInTheExplorersMethodOrder(): void
    {
        $ops = ['listAs' => ['/v2/as', 'get'], 'createA' => ['/v2/as', 'post'], 'deleteA' => ['/v2/as/{id}', 'delete'], 'updateA' => ['/v2/as/{id}', 'patch']];
        $this->assertSame([], $this->violations(['S' => ['As' => ['listAs', 'createA', 'deleteA', 'updateA']]], $ops));
        $v = $this->violations(['S' => ['As' => ['listAs', 'createA', 'updateA', 'deleteA']]], $ops);
        $this->assertCount(1, $v);
        $this->assertStringStartsWith("NAV-04 lists 'updateA' (PATCH /v2/as/{id}) before 'deleteA'", $v[0]);
        $this->assertStringContainsString('GET, PUT, POST, DELETE, PATCH', $v[0]);
        $this->assertStringContainsString('Expected order: listAs, createA, deleteA, updateA', $v[0]);
    }

    public function testOperationsOnOnePathMustBeListedTogether(): void
    {
        $ops = ['listAs' => ['/v2/as', 'get'], 'listBs' => ['/v2/bs', 'get'], 'createA' => ['/v2/as', 'post']];
        $v = $this->violations(['S' => ['As' => ['listAs', 'listBs', 'createA']]], $ops);
        $this->assertCount(1, $v);
        $this->assertStringContainsString("lists 'listBs' (GET /v2/bs) before 'createA'", $v[0]);
    }

    public function testAPathSplitAcrossTagsIsPositionedByItsFirstTag(): void
    {
        $ops = ['listAs' => ['/v2/as', 'get'], 'getB' => ['/v2/bs', 'get'], 'createA' => ['/v2/as', 'post']];
        $v = $this->violations(['S' => ['As' => ['listAs'], 'Bs' => ['getB', 'createA']]], $ops);
        $this->assertCount(1, $v);
        $this->assertStringContainsString("/v2/as is positioned by its first operation 'listAs' in the earlier tag 'As'", $v[0]);
        $this->assertSame([], $this->violations(['S' => ['As' => ['listAs'], 'Bs' => ['createA', 'getB']]], $ops));
    }

    public function testTagFilesAndSectionsAreChecked(): void
    {
        $dir = $this->nav(['Things' => ['Nav things' => ['listAs']]]);
        file_put_contents("$dir/stray.php", "<?php return ['name' => 'Stray', 'description' => 'x', 'operations' => []];");
        file_put_contents("$dir/index.php", "<?php return [['section' => 'Nav things', 'tags' => ['nav-things', 'missing']], ['section' => '', 'tags' => []]];");
        $msgs = array_map(static fn (array $v): string => $v['rule'] . ' ' . $v['where'] . ': ' . $v['message'], NavManifest::load($dir)->violations(self::doc(['listAs' => ['/v2/as', 'get']])));
        $this->assertContains('NAV-03 nav/missing.php: listed in nav/index.php but the file does not exist', $msgs);
        $this->assertContains('NAV-03 nav/stray.php: the tag file is not listed in nav/index.php', $msgs);
        $this->assertContains('NAV-03 nav/index.php: section \'Nav things\' has the name of a tag; RapiDoc needs them distinct', $msgs);
        $this->assertContains('NAV-03 nav/index.php section #1: a section needs a non-empty `section` name', $msgs);

        $dir = $this->nav(['Things' => ['Nav things' => [['listAs'], 'Too short.']]]);
        rename("$dir/nav-things.php", "$dir/things.php");
        file_put_contents("$dir/index.php", "<?php return [['section' => 'Things', 'tags' => ['things']]];");
        $msgs = array_column(NavManifest::load($dir)->violations(self::doc(['listAs' => ['/v2/as', 'get']])), 'message');
        $this->assertContains("the file name must be the tag's slug: rename it to nav/nav-things.php", $msgs);
        $this->assertContains('a tag needs a `description` of at least 40 characters: a short workflow guide', $msgs);
    }

    public function testAMissingIndexIsABuildError(): void
    {
        $this->expectException(BuildError::class);
        NavManifest::load($this->tmp());
    }

    // ----------------------------------------------------------------------------------- RapiDoc anchors

    public function testAnchorsFollowRapidocsSlugs(): void
    {
        $this->assertSame('player-profiles--get-player', NavManifest::operationAnchor('Player profiles', 'getPlayer', 'Get a player', 'get', '/v2/players/{player_id}'));
        $this->assertSame('api-and-sessions--rotate-current-session', NavManifest::operationAnchor('API and sessions', 'rotateCurrentSession', 'x', 'post', '/v2/x'));
        $this->assertSame('reports--list-admin-report-new-player-attendance-by-kingdom', NavManifest::operationAnchor('Reports', 'listAdminReportNewPlayerAttendanceByKingdom', 'x', 'get', '/v2/x'));
        // an operation id over 45 characters falls back to the summary, cut at a dash within 40 characters
        $this->assertSame('t--list-the-quite-long-summary-that-keeps', NavManifest::operationAnchor('T', str_repeat('a', 46), 'List the quite long summary that keeps going on', 'get', '/v2/x'));
        $this->assertSame('rsv-ps-and-more', NavManifest::slug('RSVPs and more'), 'RapiDoc splits an acronym before a capitalised word');
        $this->assertSame('qualification-test-setup', NavManifest::slug('Qualification test setup'));
    }

    // --------------------------------------------------------------------------------- the real manifest

    public function testTheRealManifestIsWellFormed(): void
    {
        $nav = NavManifest::load(self::ROOT . '/tools/api-spec/nav');
        $sections = $nav->sections();
        $this->assertSame('Getting started', $sections[0]['name']);
        $this->assertSame(['API and sessions', 'Your account', 'Search and discovery', 'Reference data'], $sections[0]['tags']);
        foreach ($nav->operationsByTag() as $tag => $ops) {
            $this->assertNotEmpty($ops, $tag);
            $this->assertLessThanOrEqual(25, count($ops), "$tag: aim for at most 25 operations a tag (DOC-IA); split it");
        }
        foreach (glob(self::ROOT . '/tools/api-spec/nav/*.php') as $file) {
            if (basename($file) !== 'index.php') {
                $this->assertMatchesRegularExpression('/\]\(op:[A-Za-z0-9]+\)/', (string) file_get_contents($file), basename($file) . ': the description is a workflow guide that links its operations');
            }
        }
    }
}
