<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PHPUnit\Framework\TestCase;

/**
 * Review m-5: production runs PHP 8.1 (Dockerfile.prod) while the tests run on 8.3, and no 8.1 interpreter was available to lint
 * with. This walks every battle game PHP and template file with nikic/php-parser and fails on a construct or function that needs
 * PHP 8.2 or later (readonly classes, typed class constants, true/false/null standalone types, DNF types, constants in traits,
 * dynamic class constant fetch, #[\Override], Random\, json_validate, mb_str_pad and friends).
 */
final class BattleGamePhp81CompatTest extends TestCase
{
    private const FUNCTIONS = ['json_validate', 'mb_str_pad', 'mb_trim', 'mb_ltrim', 'mb_rtrim', 'mb_ucfirst', 'mb_lcfirst', 'ini_parse_quantity',
        'memory_reset_peak_usage', 'str_increment', 'str_decrement', 'curl_upkeep', 'mysqli_execute_query', 'array_find', 'array_find_key', 'array_any', 'array_all'];

    /** @return list<string> */
    private static function files(): array
    {
        $root = dirname(__DIR__, 2);
        $out = [];
        foreach (['system/lib/ork3', 'orkui/controller', 'orkui/model', 'orkui/template/default', 'orkui/template/revised-frontend', 'tools/battlegame'] as $dir) {
            if (!is_dir("$root/$dir")) {
                continue;
            }
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
                if ($f->isFile() && preg_match('/\.(php|tpl)$/', $f->getFilename()) && preg_match('/battlegame|bgl/i', $f->getFilename())) {
                    $out[] = $f->getPathname();
                }
            }
        }
        sort($out);
        return $out;
    }

    /** @return list<string> */
    public static function problemsIn(string $code): array
    {
        $parser = (new ParserFactory())->createForVersion(PhpVersion::fromComponents(8, 1));
        $v = new class (self::FUNCTIONS) extends NodeVisitorAbstract {
            /** @var list<string> */
            public array $bad = [];

            public function __construct(private array $fns)
            {
            }

            public function enterNode(Node $n)
            {
                $l = $n->getStartLine();
                if ($n instanceof Node\Stmt\Class_ && $n->isReadonly()) {
                    $this->bad[] = "line $l: readonly class";
                }
                if ($n instanceof Node\Stmt\ClassConst && $n->type !== null) {
                    $this->bad[] = "line $l: typed class constant";
                }
                if ($n instanceof Node\Stmt\Trait_) {
                    foreach ($n->stmts as $s) {
                        if ($s instanceof Node\Stmt\ClassConst) {
                            $this->bad[] = "line $l: constant in a trait";
                        }
                    }
                }
                if ($n instanceof Node\Expr\ClassConstFetch && !($n->name instanceof Node\Identifier)) {
                    $this->bad[] = "line $l: dynamic class constant fetch";
                }
                if ($n instanceof Node\UnionType) {
                    foreach ($n->types as $t) {
                        if ($t instanceof Node\IntersectionType) {
                            $this->bad[] = "line $l: DNF type";
                        }
                    }
                }
                $type = null;
                if ($n instanceof Node\Param || $n instanceof Node\Stmt\Property) {
                    $type = $n->type;
                } elseif ($n instanceof Node\FunctionLike) {
                    $type = $n->getReturnType();
                }
                if ($type instanceof Node\Identifier && in_array(strtolower($type->name), ['true', 'false', 'null'], true)) {
                    $this->bad[] = "line $l: standalone {$type->name} type";
                }
                if ($n instanceof Node\Attribute && strtolower($n->name->toString()) === 'override') {
                    $this->bad[] = "line $l: #[Override]";
                }
                if ($n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && in_array(strtolower($n->name->toString()), $this->fns, true)) {
                    $this->bad[] = "line $l: function {$n->name}()";
                }
                if ($n instanceof Node\Name && str_starts_with(ltrim($n->toString(), '\\'), 'Random\\')) {
                    $this->bad[] = "line $l: Random\\ class";
                }
                return null;
            }
        };
        $t = new NodeTraverser();
        $t->addVisitor($v);
        $t->traverse($parser->parse($code) ?? []);
        return $v->bad;
    }

    public function testTheScannerSeesEachKindOfPhp82Construct(): void
    {
        $code = "<?php\nreadonly class A {}\nclass B { const int X = 1; function f(): null {} }\ntrait T { const X = 1; }\nfunction g() { return json_validate('1'); }\n";
        $this->assertSame(
            ['line 2: readonly class', 'line 3: typed class constant', 'line 3: standalone null type', 'line 4: constant in a trait', 'line 5: function json_validate()'],
            self::problemsIn($code)
        );
    }

    public function testNoBattleGameFileNeedsPhp82OrLater(): void
    {
        $files = self::files();
        $this->assertGreaterThan(50, count($files));
        $bad = [];
        foreach ($files as $f) {
            foreach (self::problemsIn((string) file_get_contents($f)) as $p) {
                $bad[] = basename($f) . ' ' . $p;
            }
        }
        $this->assertSame([], $bad);
    }
}
