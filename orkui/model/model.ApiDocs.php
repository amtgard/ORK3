<?php

/**
 * Model for the API v1 reference and v1 to v2 migration pages (V-08, V-09). The only place
 * those pages reach the frozen method list, the generated v1 map and route table, the usage
 * tables and GuideDoc; no SQL here (the recorded-traffic read is ApiUsage::v1_traffic_endpoints).
 *
 * What a page may list is deliberately narrow: a v1 method appears only when it is a v1 endpoint
 * (frozen bridge method or JSONService action) and has a v2 successor in the generated map or
 * recorded traffic, and the pages never carry parameter or
 * field detail for a method without a successor. Methods whose every successor is an admin
 * route are left out, so the pages describe nothing an ordinary developer has no use for.
 */
class Model_ApiDocs extends Model
{
    /** Markdown sources (constant names only; never influenced by the request). */
    public const GUIDES = [
        'legacy' => 'v1-reference.md',
        'migration' => 'v2-migration.md',
    ];
    /** v1 endpoints that are JSONService actions, not bridge classes (not in the frozen list). */
    private const SERVICE_CLASSES = ['search', 'live', 'weather', 'eraphoenice'];
    private const TRAFFIC_DAYS = 90;

    /** @var array<string,list<string>>|null */
    private $mapCache = null;
    /** @var array<string,array{0:string,1:string}>|null operationId => [METHOD, /v2 path] */
    private $opsCache = null;

    /**
     * A rendered guide: html, toc, the file's mtime and an error text when it is missing.
     *
     * @return array{html:string,toc:list<array>,updated:?int,error:string}
     */
    public function guide(string $page): array
    {
        $file = self::GUIDES[$page] ?? null;
        $path = $file === null ? '' : DIR_BASENAME . 'docs/api/' . $file;
        if ($file === null || !is_readable($path)) {
            return ['html' => '', 'toc' => [], 'updated' => null, 'error' => 'This page is missing from this install (docs/api/' . (string)$file . ').'];
        }
        require_once DIR_SYSTEM . 'lib/ork3/class.GuideDoc.php';
        $doc = GuideDoc::render((string)file_get_contents($path));
        return ['html' => $doc['html'], 'toc' => $doc['toc'], 'updated' => (int)filemtime($path), 'error' => ''];
    }

    /**
     * Ids of the migration guide's method sections (its "### Class/Method" headings), computed
     * from the file without rendering it.
     *
     * @return list<string>
     */
    public function migration_anchors(): array
    {
        $path = DIR_BASENAME . 'docs/api/' . self::GUIDES['migration'];
        $out = [];
        foreach (is_readable($path) ? (file($path, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            if (strncmp($line, '### ', 4) === 0) {
                $out[] = self::anchor(substr($line, 4));
            }
        }
        return $out;
    }

    /**
     * Deprecation status for the banner. The date is shown only when the deployment configures
     * one; there is never a retirement date (decision U2).
     *
     * @return array{configured:bool,at:?int}
     */
    public function deprecation(): array
    {
        $value = defined('ORK_API_V1_DEPRECATION_DATE') ? trim((string)ORK_API_V1_DEPRECATION_DATE) : '';
        $at = null;
        if ($value !== '') {
            if (class_exists('V1Deprecation')) {
                $at = V1Deprecation::timestamp($value);
            } else {
                $t = ctype_digit($value) ? (int)$value : strtotime($value);
                $at = $t === false ? null : $t;
            }
        }
        return ['configured' => $at !== null, 'at' => $at];
    }

    /**
     * Rows of the v1 reference list: one per method that has a v2 successor or recorded traffic.
     *
     * @param list<string>|null $traffic endpoint names seen in recent traffic; null reads them
     * @param list<string> $anchors ids of the migration guide's sections (so a row can link to its section)
     * @return list<array{method:string,successors:list<array{label:string,operation:string}>,traffic:bool,section:string}>
     */
    public function legacy_rows(?array $traffic = null, array $anchors = []): array
    {
        $map = $this->v1_map();
        $traffic = $traffic ?? $this->traffic();
        $frozen = $this->frozen();
        $seen = [];
        foreach (array_keys($map) as $name) {
            if ($this->callable_in_v1((string)$name, $frozen)) {
                $seen[strtolower($name)] = $name;
            }
        }
        $trafficKeys = [];
        foreach ($traffic as $name) {
            $trafficKeys[strtolower($name)] = true;
            if (!isset($seen[strtolower($name)]) && $this->callable_in_v1((string)$name, $frozen)) {
                $seen[strtolower($name)] = (string)$name;
            }
        }
        $rows = [];
        foreach ($seen as $lc => $name) {
            $ops = $map[$name] ?? [];
            $hasTraffic = isset($trafficKeys[$lc]);
            $succ = $this->successors($ops);
            if ($ops !== [] && $succ === [] && !$hasTraffic) {
                continue; // admin-only successors: not described here
            }
            $anchor = self::anchor($name);
            $rows[] = [
                'method' => $name,
                'successors' => $succ,
                'traffic' => $hasTraffic,
                'section' => in_array($anchor, $anchors, true) ? $anchor : '',
            ];
        }
        usort($rows, static fn ($a, $b) => strcasecmp($a['method'], $b['method']));
        return $rows;
    }

    /**
     * Every v1 endpoint with a successor, for the migration guide's full mapping table. One row
     * per method; the successors list one entry per v2 operation.
     *
     * @param list<string> $anchors ids of the guide's own sections
     * @return list<array{method:string,successors:list<array{label:string,operation:string}>,section:string}>
     */
    public function mapping_rows(array $anchors = []): array
    {
        $rows = [];
        $frozen = $this->frozen();
        foreach ($this->v1_map() as $name => $ops) {
            if (!$this->callable_in_v1((string)$name, $frozen)) {
                continue;
            }
            $succ = $this->successors($ops);
            if ($succ === []) {
                continue;
            }
            $anchor = self::anchor($name);
            $rows[] = ['method' => $name, 'successors' => $succ, 'section' => in_array($anchor, $anchors, true) ? $anchor : ''];
        }
        usort($rows, static fn ($a, $b) => strcasecmp($a['method'], $b['method']));
        return $rows;
    }

    /** Same anchor format the deprecation Link header emits (V-05): lower case, non-alphanumerics to "-". */
    public static function anchor(string $method): string
    {
        return strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $method));
    }

    /**
     * @param list<string> $ops operationIds
     * @return list<array{label:string,operation:string}> non-admin successors with "METHOD /path" labels
     */
    private function successors(array $ops): array
    {
        $paths = $this->operations();
        $out = [];
        foreach ($ops as $id) {
            $o = $paths[$id] ?? null;
            if ($o === null || strpos($o[1], '/v2/admin') === 0) {
                continue;
            }
            $out[] = ['label' => $o[0] . ' ' . substr($o[1], 3), 'operation' => $id];
        }
        return $out;
    }

    /** @return array<string,list<string>> */
    private function v1_map(): array
    {
        if ($this->mapCache === null) {
            $file = DIR_SERVICE . 'Api/generated/v1-map.json';
            $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
            $this->mapCache = is_array($data) ? $data : [];
        }
        return $this->mapCache;
    }

    /** @return array<string,true> lower-cased "class/method" of every callable bridge method */
    private function frozen(): array
    {
        $file = DIR_SERVICE . 'Json/v1-methods.frozen.php';
        $data = is_file($file) ? include $file : null;
        $out = [];
        foreach (is_array($data) ? ($data['methods'] ?? []) : [] as $m) {
            $out[(string)$m] = true;
        }
        return $out;
    }

    /** True for a JSONService action or a method in the frozen bridge list. */
    /**
     * Whether a name is a v1 endpoint: a JSONService action or a frozen bridge method. The map
     * also names domain, model and AJAX methods (x-ork-replaces) that never were. With no frozen
     * list to check against, every name passes.
     */
    private function callable_in_v1(string $name, array $frozen): bool
    {
        if ($frozen === []) {
            return true;
        }
        $lc = strtolower($name);
        $class = explode('/', $lc)[0];
        return in_array($class, self::SERVICE_CLASSES, true) || isset($frozen[$lc]);
    }

    /** @return list<string> */
    private function traffic(): array
    {
        try {
            return (new ApiUsage())->v1_traffic_endpoints(self::TRAFFIC_DAYS);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * operationId => [HTTP METHOD, path template], rebuilt from the generated route table the way
     * the deprecation header does: static keys are literal; dynamic entries are regexes whose
     * capture groups become {param}.
     *
     * @return array<string,array{0:string,1:string}>
     */
    private function operations(): array
    {
        if ($this->opsCache !== null) {
            return $this->opsCache;
        }
        $ops = [];
        $file = DIR_SERVICE . 'Api/generated/routes.v2.php';
        $table = is_file($file) ? include $file : null;
        if (is_array($table)) {
            $defs = $table['ops'] ?? [];
            foreach ($table['static'] ?? [] as $key => $idx) {
                $id = $defs[$idx]['id'] ?? null;
                if ($id !== null && !isset($ops[$id])) {
                    $sp = (int)strpos($key, ' ');
                    $ops[$id] = [substr($key, 0, $sp), substr($key, $sp + 1)];
                }
            }
            foreach ($table['dynamic'] ?? [] as $httpMethod => $entries) {
                foreach ($entries as [$regex, $names, $idx]) {
                    $id = $defs[$idx]['id'] ?? null;
                    if ($id === null || isset($ops[$id])) {
                        continue;
                    }
                    $re = substr((string)$regex, 2, -3);
                    $n = 0;
                    $re = preg_replace_callback(
                        '/\((?:[^()]|\([^()]*\))*\)/',
                        static function () use (&$n, $names): string {
                            return '{' . ($names[$n++] ?? 'id') . '}';
                        },
                        $re
                    );
                    $ops[$id] = [(string)$httpMethod, stripslashes((string)$re)];
                }
            }
        }
        return $this->opsCache = $ops;
    }
}
