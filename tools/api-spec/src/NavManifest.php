<?php

declare(strict_types=1);

namespace Ork\ApiSpec;

/**
 * The docs navigation manifest (DOC-IA): which tag each operation belongs to, the order of tags and operations, and
 * the tag groups (sections) the explorer shows. It is the only source of tags: handlers declare none (OP-17).
 *
 *   nav/index.php       return [['section' => 'Getting started', 'tags' => ['api-and-sessions', ...]], ...];
 *   nav/<slug>.php      return ['name' => 'API and sessions', 'description' => '...', 'operations' => ['ping', ...]];
 *
 * A tag file's name is the tag's RapiDoc slug (`tag--<slug>` is its anchor). A description may link an operation
 * as `[text](op:operationId)`; the build turns that into the operation's RapiDoc anchor.
 *
 * Gates (docs/api-v2/plan/04-standards.md section 3):
 *   NAV-01 every operation is placed exactly once
 *   NAV-02 the manifest names no unknown operation (in a list or a link)
 *   NAV-03 every tag is listed once, has a file, a name, a description and at least one operation; names unique;
 *          a section has a name, at least one tag, and no tag's name
 *   NAV-04 the order in the manifest is the order the explorer shows (paths, then methods in RapiDoc's fixed order)
 */
final class NavManifest
{
    public const INDEX = 'index.php';

    /** RapiDoc 12.3 lists the methods of one path in this order (`Rh` in the vendored bundle). */
    public const METHOD_ORDER = ['get', 'put', 'post', 'delete', 'patch', 'head', 'options', 'trace'];

    private const MIN_DESCRIPTION = 40;
    private const LINK = '/\]\(op:([^)\s]*)\)/';

    /** @var list<array{name: string, tags: list<string>}> sections in order; tags are slugs */
    private array $sections = [];
    /** @var array<string, array{name: string, description: string, operations: list<string>, file: string}> slug => tag */
    private array $tags = [];
    /** @var list<array{rule: string, where: string, message: string}> problems found while loading */
    private array $loadProblems = [];

    private function __construct(private string $dir)
    {
    }

    /** Reads the manifest. A missing index or a file that does not return an array is a build error. */
    public static function load(string $dir): self
    {
        $dir = rtrim($dir, '/');
        $nav = new self($dir);
        $index = $dir . '/' . self::INDEX;
        if (!is_file($index)) {
            throw new BuildError("navigation manifest not found: $index");
        }
        $sections = self::read($index);
        $listed = [];
        foreach ($sections as $i => $section) {
            $where = 'nav/' . self::INDEX . " section #$i";
            $name = is_array($section) && is_string($section['section'] ?? null) ? trim($section['section']) : '';
            $slugs = is_array($section) && is_array($section['tags'] ?? null) ? array_values($section['tags']) : [];
            if ($name === '') {
                $nav->problem('NAV-03', $where, 'a section needs a non-empty `section` name');
            }
            if ($slugs === []) {
                $nav->problem('NAV-03', $where . ($name === '' ? '' : " ($name)"), 'a section needs at least one tag');
            }
            $kept = [];
            foreach ($slugs as $slug) {
                if (!is_string($slug) || $slug === '') {
                    $nav->problem('NAV-03', $where, 'tag entries are tag file slugs (strings)');
                    continue;
                }
                if (isset($listed[$slug])) {
                    $nav->problem('NAV-03', "nav/$slug.php", "listed twice in nav/index.php (sections '{$listed[$slug]}' and '$name')");
                    continue;
                }
                $listed[$slug] = $name;
                $kept[] = $slug;
            }
            $nav->sections[] = ['name' => $name, 'tags' => $kept];
        }

        foreach (array_keys($listed) as $slug) {
            $file = "$dir/$slug.php";
            if (!is_file($file)) {
                $nav->problem('NAV-03', "nav/$slug.php", 'listed in nav/index.php but the file does not exist');
                continue;
            }
            $tag = self::read($file);
            $name = is_string($tag['name'] ?? null) ? trim($tag['name']) : '';
            $description = is_string($tag['description'] ?? null) ? trim($tag['description']) : '';
            $ops = is_array($tag['operations'] ?? null) ? array_values($tag['operations']) : [];
            $where = "nav/$slug.php" . ($name === '' ? '' : " ($name)");
            if ($name === '') {
                $nav->problem('NAV-03', $where, 'a tag needs a non-empty `name`');
            } elseif (self::slug($name) !== $slug) {
                $nav->problem('NAV-03', $where, "the file name must be the tag's slug: rename it to nav/" . self::slug($name) . '.php');
            }
            if (strlen($description) < self::MIN_DESCRIPTION) {
                $nav->problem('NAV-03', $where, 'a tag needs a `description` of at least ' . self::MIN_DESCRIPTION . ' characters: a short workflow guide');
            }
            if ($ops === []) {
                $nav->problem('NAV-03', $where, 'a tag needs at least one operation (an empty tag cannot ship; list planned tags in the plan instead)');
            }
            foreach ($ops as $op) {
                if (!is_string($op) || $op === '') {
                    $nav->problem('NAV-03', $where, '`operations` holds operation ids (strings)');
                }
            }
            $nav->tags[$slug] = [
                'name' => $name,
                'description' => $description,
                'operations' => array_values(array_filter($ops, 'is_string')),
                'file' => "nav/$slug.php",
            ];
        }

        foreach (glob($dir . '/*.php') ?: [] as $file) {
            $slug = basename($file, '.php');
            if ($slug !== basename(self::INDEX, '.php') && !isset($listed[$slug])) {
                $nav->problem('NAV-03', "nav/$slug.php", 'the tag file is not listed in nav/index.php');
            }
        }

        $names = [];
        foreach ($nav->tags as $slug => $tag) {
            if ($tag['name'] !== '' && isset($names[$tag['name']])) {
                $nav->problem('NAV-03', $tag['file'], "tag name '{$tag['name']}' is also used by {$names[$tag['name']]}");
            }
            $names[$tag['name']] = $tag['file'];
        }
        $sectionNames = [];
        foreach ($nav->sections as $section) {
            if ($section['name'] === '') {
                continue;
            }
            if (isset($names[$section['name']])) {
                $nav->problem('NAV-03', 'nav/' . self::INDEX, "section '{$section['name']}' has the name of a tag; RapiDoc needs them distinct");
            }
            if (isset($sectionNames[$section['name']])) {
                $nav->problem('NAV-03', 'nav/' . self::INDEX, "section name '{$section['name']}' is used twice");
            }
            $sectionNames[$section['name']] = true;
        }
        return $nav;
    }

    /** @return array<mixed> */
    private static function read(string $file): array
    {
        $value = (static fn (string $f): mixed => include $f)($file);
        if (!is_array($value)) {
            throw new BuildError("$file must return an array");
        }
        return $value;
    }

    private function problem(string $rule, string $where, string $message): void
    {
        $this->loadProblems[] = ['rule' => $rule, 'where' => $where, 'message' => $message];
    }

    /**
     * The manifest gates over the operations of a document (decoded with assoc = true; tags are not read).
     *
     * @return list<array{rule: string, where: string, message: string}>
     */
    public function violations(array $doc): array
    {
        $out = $this->loadProblems;
        $known = self::operations($doc);

        $placed = [];
        foreach ($this->tags as $slug => $tag) {
            foreach ($tag['operations'] as $id) {
                if (!isset($known[$id])) {
                    $out[] = ['rule' => 'NAV-02', 'where' => $tag['file'], 'message' => "unknown operation id '$id' (no operation in the document has it)"];
                    continue;
                }
                if (isset($placed[$id])) {
                    $out[] = ['rule' => 'NAV-01', 'where' => $tag['file'], 'message' => "operation '$id' is placed twice (also in {$placed[$id]})"];
                    continue;
                }
                $placed[$id] = $tag['file'];
            }
            preg_match_all(self::LINK, $tag['description'], $m);
            foreach ($m[1] as $id) {
                if (!isset($known[$id])) {
                    $out[] = ['rule' => 'NAV-02', 'where' => $tag['file'], 'message' => "the description links unknown operation id '$id'"];
                }
            }
        }
        foreach ($known as $id => [$path, $method]) {
            if (!isset($placed[$id])) {
                $out[] = ['rule' => 'NAV-01', 'where' => strtoupper($method) . " $path ($id)", 'message' => 'the operation is not placed in the navigation manifest: add its id to a tools/api-spec/nav/<tag>.php at its place in the workflow'];
            }
        }

        // NAV-04: the explorer orders a tag's operations by the path's position in `paths`, then by method.
        $rank = $this->pathRank($known);
        $firstTag = [];
        foreach ($this->orderedTags() as $slug) {
            foreach ($this->tags[$slug]['operations'] as $id) {
                if (isset($known[$id])) {
                    $firstTag[$known[$id][0]] ??= [$this->tags[$slug]['name'], $id];
                }
            }
        }
        foreach ($this->orderedTags() as $slug) {
            $tag = $this->tags[$slug];
            $listed = [];
            foreach ($tag['operations'] as $id) {
                if (isset($known[$id]) && !in_array($id, $listed, true)) {
                    $listed[] = $id;
                }
            }
            $shown = $listed;
            usort($shown, function (string $a, string $b) use ($known, $rank, $listed): int {
                return [$rank[$known[$a][0]], self::methodIndex($known[$a][1]), array_search($a, $listed, true)]
                    <=> [$rank[$known[$b][0]], self::methodIndex($known[$b][1]), array_search($b, $listed, true)];
            });
            foreach ($listed as $i => $id) {
                if ($shown[$i] === $id) {
                    continue;
                }
                $first = $shown[$i];
                [$pathA, $methodA] = $known[$id];
                [$pathB] = $known[$first];
                if ($pathA === $pathB) {
                    $why = "both are on $pathA, and the explorer shows one path's methods in the order GET, PUT, POST, DELETE, PATCH";
                } else {
                    [$ownerTag, $ownerOp] = $firstTag[$pathB];
                    $why = $ownerTag === $tag['name']
                        ? "operations on one path show together, at the path's first place in the tag ($pathB, first placed by '$ownerOp')"
                        : "$pathB is positioned by its first operation '$ownerOp' in the earlier tag '$ownerTag'";
                }
                $out[] = ['rule' => 'NAV-04', 'where' => $tag['file'], 'message' => "lists '$id' (" . strtoupper($methodA) . " $pathA) before '$first', but the explorer shows '$first' first: $why. Expected order: " . implode(', ', $shown)];
                break;
            }
        }
        return $out;
    }

    /**
     * Applies the manifest to a composed document: each placed operation gets its one tag, `tags` and `x-tagGroups`
     * follow the manifest, description links become RapiDoc anchors, and `paths` follow the manifest (unplaced
     * paths last, by name). `$suffix` is appended to every tag description.
     */
    public function apply(\stdClass $doc, string $suffix = ''): void
    {
        $known = self::operations(SpecWriter::toArray($doc));
        $tagOf = [];
        foreach ($this->orderedTags() as $slug) {
            foreach ($this->tags[$slug]['operations'] as $id) {
                $tagOf[$id] ??= $this->tags[$slug]['name'];
            }
        }
        $anchors = [];
        foreach ($known as $id => [$path, $method, $summary]) {
            if (isset($tagOf[$id])) {
                $anchors[$id] = self::operationAnchor($tagOf[$id], $id, $summary, $method, $path);
            }
        }

        foreach ((array) ($doc->paths ?? []) as $item) {
            foreach (Scanner::METHODS as $m) {
                $op = $item->{$m} ?? null;
                if (!$op instanceof \stdClass || !is_string($op->operationId ?? null)) {
                    continue;
                }
                unset($op->tags);
                if (isset($tagOf[$op->operationId])) {
                    $op->tags = [$tagOf[$op->operationId]];
                }
            }
        }

        $tags = [];
        foreach ($this->orderedTags() as $slug) {
            $t = $this->tags[$slug];
            $description = preg_replace_callback(self::LINK, static fn (array $m): string => '](#' . ($anchors[$m[1]] ?? 'unknown-operation') . ')', $t['description']);
            $tags[] = (object) ['name' => $t['name'], 'description' => trim($description . ($suffix === '' ? '' : "\n\n" . trim($suffix)))];
        }
        $doc->tags = $tags;
        $groups = [];
        foreach ($this->sections as $section) {
            $groups[] = (object) ['name' => $section['name'], 'tags' => array_map(fn (string $s): string => $this->tags[$s]['name'] ?? $s, $section['tags'])];
        }
        $doc->{'x-tagGroups'} = $groups;
    }

    /**
     * Paths in display order: a path sits where its first operation is placed; unplaced paths follow, by name.
     *
     * @param array<string, array{0: string, 1: string, 2: string}> $known operationId => [path, method, summary]
     * @return array<string, int> path => rank
     */
    public function pathRank(array $known): array
    {
        $rank = [];
        $n = 0;
        foreach ($this->orderedTags() as $slug) {
            foreach ($this->tags[$slug]['operations'] as $id) {
                if (isset($known[$id]) && !isset($rank[$known[$id][0]])) {
                    $rank[$known[$id][0]] = $n++;
                }
            }
        }
        $rest = [];
        foreach ($known as [$path]) {
            if (!isset($rank[$path])) {
                $rest[$path] = true;
            }
        }
        $rest = array_map('strval', array_keys($rest));
        sort($rest, SORT_STRING);
        foreach ($rest as $path) {
            $rank[$path] = $n++;
        }
        return $rank;
    }

    /** @return list<string> tag slugs in manifest order (listed and loaded) */
    public function orderedTags(): array
    {
        $out = [];
        foreach ($this->sections as $section) {
            foreach ($section['tags'] as $slug) {
                if (isset($this->tags[$slug])) {
                    $out[] = $slug;
                }
            }
        }
        return $out;
    }

    /** @return list<array{name: string, tags: list<string>}> sections with their tag names, for reports and tests */
    public function sections(): array
    {
        return array_map(fn (array $s): array => ['name' => $s['name'], 'tags' => array_map(fn (string $t): string => $this->tags[$t]['name'] ?? $t, $s['tags'])], $this->sections);
    }

    /** @return array<string, list<string>> tag name => operation ids, in manifest order */
    public function operationsByTag(): array
    {
        $out = [];
        foreach ($this->orderedTags() as $slug) {
            $out[$this->tags[$slug]['name']] = $this->tags[$slug]['operations'];
        }
        return $out;
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}> operationId => [path, method, summary]
     */
    public static function operations(array $doc): array
    {
        $out = [];
        foreach ((array) ($doc['paths'] ?? []) as $path => $item) {
            foreach (Scanner::METHODS as $m) {
                $id = $item[$m]['operationId'] ?? null;
                if (is_string($id) && $id !== '') {
                    $out[$id] = [(string) $path, $m, (string) ($item[$m]['summary'] ?? '')];
                }
            }
        }
        return $out;
    }

    private static function methodIndex(string $method): int
    {
        $i = array_search($method, self::METHOD_ORDER, true);
        return $i === false ? count(self::METHOD_ORDER) : (int) $i;
    }

    /** RapiDoc 12.3's slug (`dt` in the vendored bundle): camelCase split, separators to `-`, lower case. */
    public static function slug(string $s): string
    {
        $s = trim($s);
        $s = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1-$2', $s);
        $s = (string) preg_replace('/([A-Z])([A-Z][a-z])/', '$1-$2', $s);
        $s = (string) preg_replace('#[_\s/\\\\.]+#', '-', $s);
        $s = (string) preg_replace('/[^a-zA-Z0-9-]/', '', $s);
        $s = (string) preg_replace('/-+/', '-', $s);
        return strtolower(trim($s, '-'));
    }

    /**
     * The element id RapiDoc 12.3 gives an operation when the document has `x-tagGroups` (`ll.slug`/`slugOp`):
     * `<tag slug>--<operation slug>`, the operation slug from the operationId (1 to 45 characters), else from the
     * summary, else from method and path.
     */
    public static function operationAnchor(string $tag, string $operationId, string $summary, string $method, string $path): string
    {
        $id = trim($operationId);
        if ($id !== '' && strlen($id) <= 45 && preg_match('/^(endpoint|operation|method|api)[-_]?\d+$/i', $id) !== 1 && self::slug($id) !== '') {
            $op = self::slug($id);
        } elseif (trim($summary) !== '' && self::slug(substr(trim($summary), 0, 100)) !== '') {
            $op = self::slug(substr(trim($summary), 0, 100));
            if (strlen($op) > 40) {
                $cut = substr($op, 0, 40);
                $dash = strrpos($cut, '-');
                $op = $dash !== false && $dash > 8 ? substr($cut, 0, $dash) : $cut;
            }
        } else {
            $p = trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', str_replace(['{', '}'], '', $path)), '-');
            $op = strtolower($method) . ($p === '' ? '' : '-' . $p);
        }
        $prefix = self::slug($tag);
        return ($prefix !== '' && $prefix !== 'general' ? $prefix . '--' : '') . $op;
    }
}
