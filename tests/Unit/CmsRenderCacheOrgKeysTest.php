<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The org_roster / org_chart render-cache keys. Their option space
 * (body_slugs is a free list) is not finitely enumerable, so payload keys
 * carry a per-scope version stamp, and the stamp key is the ONE org key the
 * flush enumeration needs: busting it orphans every payload written under it.
 */
final class CmsRenderCacheOrgKeysTest extends TestCase
{
    private mixed $savedCache = null;

    private bool $hadCache = false;

    protected function setUp(): void
    {
        $this->hadCache = isset(Ork3::$Lib->ghettocache);
        $this->savedCache = $this->hadCache ? Ork3::$Lib->ghettocache : null;
    }

    protected function tearDown(): void
    {
        if ($this->hadCache) {
            Ork3::$Lib->ghettocache = $this->savedCache;
        } else {
            unset(Ork3::$Lib->ghettocache);
        }
    }

    private function fakeCache(): object
    {
        return new class () {
            /** @var array<string, mixed> */
            public array $store = [];

            /** @var list<string> */
            public array $busted = [];

            public function get($call, $key, $lifetime)
            {
                return $this->store["$call.$key"] ?? false;
            }

            public function cache($call, $key, $content)
            {
                $this->store["$call.$key"] = $content;

                return $content;
            }

            public function bust($call, $key)
            {
                $this->busted[] = "$call.$key";
                unset($this->store["$call.$key"]);
            }
        };
    }

    public function testNamespacesAreDeclared(): void
    {
        $this->assertSame('frontdoor.org_roster', CmsRenderCache::NS_ORG_ROSTER);
        $this->assertSame('frontdoor.org_chart', CmsRenderCache::NS_ORG_CHART);
        $this->assertNotSame(CmsRenderCache::NS_ORG_ROSTER, CmsRenderCache::NS_ORG_VERSION);
    }

    public function testOptionSignatureIsNormalizedAndBounded(): void
    {
        $a = CmsRenderCache::OrgOptionsSig(['body_slugs' => ['Board', 'aicom', 'board'], 'show_vacant' => 1]);
        $b = CmsRenderCache::OrgOptionsSig(['show_vacant' => true, 'body_slugs' => [' aicom ', 'BOARD']]);
        $this->assertSame($a, $b, 'order, case, whitespace and duplicates do not split the key');
        $this->assertNotSame($a, CmsRenderCache::OrgOptionsSig(['body_slugs' => ['aicom', 'board'], 'show_vacant' => 0]));
        $this->assertNotSame($a, CmsRenderCache::OrgOptionsSig(['body_slugs' => ['aicom']]));
        $this->assertSame(
            CmsRenderCache::OrgOptionsSig([]),
            CmsRenderCache::OrgOptionsSig(['body_slugs' => [], 'show_vacant' => 0, 'show_contact' => 0, 'junk' => 'x'])
        );
        $long = CmsRenderCache::OrgOptionsSig(['body_slugs' => array_map(fn ($i) => "slug$i", range(1, 500))]);
        $this->assertLessThanOrEqual(64, strlen($long), 'key length is bounded whatever the slug list');
        $this->assertMatchesRegularExpression('/^[a-z0-9.]+$/', $long);
    }

    public function testPayloadKeysCarryScopeAndVersion(): void
    {
        $k1 = CmsRenderCache::OrgRosterKey('global', 0, '100-1', ['show_vacant' => 1]);
        $k2 = CmsRenderCache::OrgRosterKey('global', 0, '100-2', ['show_vacant' => 1]);
        $this->assertNotSame($k1, $k2, 'a new version is a new key');
        $this->assertStringStartsWith('g0.', $k1);
        $this->assertStringStartsWith('k17.', CmsRenderCache::OrgChartKey('kingdom', 17, '1-1', []));
        $this->assertNotSame(
            CmsRenderCache::OrgChartKey('global', 0, '1-1', ['show_contact' => true]),
            CmsRenderCache::OrgChartKey('global', 0, '1-1', ['show_contact' => false]),
            'the chart payload carries contact only with show_contact, so the key must split on it'
        );
    }

    public function testOrgVersionKeyIsInTheFlushEnumeration(): void
    {
        $global = CmsRenderCache::GlobalKeys();
        foreach (CmsRenderCache::OrgKeys('global', 0) as $entry) {
            $this->assertContains($entry, $global);
        }
        $this->assertContains(
            ['ns' => CmsRenderCache::NS_ORG_VERSION, 'key' => CmsRenderCache::OrgVersionKey('global', 0)],
            CmsRenderCache::OrgKeys('global', 0)
        );
        foreach (CmsRenderCache::OrgKeys('kingdom', 17) as $entry) {
            $this->assertContains($entry, CmsRenderCache::KingdomKeys(17));
        }
        foreach (CmsRenderCache::OrgKeys('park', 42) as $entry) {
            $this->assertContains($entry, CmsRenderCache::ParkKeys(42));
        }
    }

    public function testBustOrgAndTheFlushLoopRotateTheVersion(): void
    {
        $fake = $this->fakeCache();
        Ork3::$Lib->ghettocache = $fake;

        $v1 = CmsRenderCache::OrgVersion('global', 0);
        $this->assertNotNull($v1);
        $this->assertSame($v1, CmsRenderCache::OrgVersion('global', 0), 'stable until busted');

        $roster = CmsRenderCache::OrgRosterKey('global', 0, $v1, []);
        $fake->cache(CmsRenderCache::NS_ORG_ROSTER, $roster, ['payload']);

        CmsRenderCache::BustOrg();
        $v2 = CmsRenderCache::OrgVersion('global', 0);
        $this->assertNotSame($v1, $v2, 'BustOrg orphans every payload key');
        $this->assertNotSame($roster, CmsRenderCache::OrgRosterKey('global', 0, $v2, []));

        // The admin "clear render cache" path (BustScope over GlobalKeys) does the same.
        CmsRenderCache::BustScope('global', 0);
        $this->assertNotSame($v2, CmsRenderCache::OrgVersion('global', 0));
        $this->assertContains(CmsRenderCache::NS_ORG_VERSION . '.' . CmsRenderCache::OrgVersionKey('global', 0), $fake->busted);
    }

    public function testNoCacheMeansNoVersion(): void
    {
        unset(Ork3::$Lib->ghettocache);
        $this->assertNull(CmsRenderCache::OrgVersion('global', 0));
        $this->assertSame(0, CmsRenderCache::BustOrg());
    }
}
