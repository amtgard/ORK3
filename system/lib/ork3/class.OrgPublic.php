<?php

/*************************************************************************
 * OrgPublic — the ANONYMOUS-SAFE read projection of org structure.
 *
 * Feeds the OGRE org_roster / org_chart blocks and the profile pill. Every
 * public method returns only what an anonymous visitor may see; nothing it
 * returns can reveal what the disclosure rules withhold:
 *
 *   - Restricted players are omitted entirely (manual holders, derived
 *     Monarchs, and SeatsForPlayer). A restricted Monarch leaves the seat
 *     vacant.
 *   - Names go through OrgDisclosure::ResolveName with the player's consent
 *     and the seat's public_office flag; a holder with no publishable name
 *     (empty primary) is dropped.
 *   - Contact goes through OrgDisclosure::ResolveContact and is always
 *     returned ENCODED (OrgDisclosure::EncodeEmail), never as a raw address.
 *     A personal address is only ever read for an opted-in holder's
 *     contact_mode 'personal'. Derived (Monarch) holders publish no personal
 *     contact; the seat's role address may still show.
 *   - Output never carries mundane_id, raw email, given/surname (other than
 *     through ResolveName), restricted flags, consent values or tokens.
 *
 * TEMPLATE CONTRACT (escaping):
 *   - `contact` (seat and holder) is ALREADY entity-encoded
 *     (OrgDisclosure::EncodeEmail): emit it as-is; re-escaping it would print
 *     the literal "&#64;" sequences.
 *   - `bio`, `primary`, `secondary`, `title`, body `name`/`slug`, `photo`
 *     and `profile_url` are RAW text: templates must escape them.
 *   - `show_contact`: Roster always returns contact, and when show_contact
 *     is off the template must not emit it anywhere (no HTML, no data-*
 *     attribute, no inline JSON). Chart gates it HERE as well: without
 *     show_contact every node and holder `contact` is '' (the template still
 *     applies the same gate).
 *
 * "Current" holders follow OrgStore: started (start_date <= today) and not
 * ended; a holder scheduled for the future is not public yet.
 *
 * profile_url is the APP-RELATIVE route 'Player/profile/{id}' (no UIR
 * prefix): the template prefixes UIR, as the front-door blocks do for every
 * other ORK link. Keeping it relative keeps cached payloads host-agnostic.
 * The route necessarily embeds the player id — the same id every public
 * ORK profile link carries — and is built only for non-restricted players.
 *
 * Queries are batched: Roster/Chart make at most five statements (bodies,
 * seats, current holders, kingdom monarchs when a derived seat is shown,
 * consent), whatever the number of holders. SeatsForPlayer makes one.
 *
 * Caching is the caller's job (the block partials): read
 * CmsRenderCache::OrgVersion() BEFORE calling Roster/Chart and key the
 * payload with OrgRosterKey/OrgChartKey, per the reader contract there.
 * OrgManage busts the version on every write.
 *
 * Not JSON-whitelisted (orkservice/Json/index.php), and need not be: every
 * public method is already the public projection. No SQL here.
 *************************************************************************/

class OrgPublic
{
    private const PROFILE_ROUTE = 'Player/profile/';

    /**
     * Bodies whose profile pills show the seat title alone: their titles
     * already name the office ("Executive Director", "Assistant Director -
     * Outreach"), so the body name only makes the pill too long.
     */
    private const PILL_TITLE_ONLY_BODY_SLUGS = array('executive-director-staff');

    /** @var OrgStore|null */
    private $_store;

    /**
     * startup.php instantiates every lib with no arguments; tests may inject
     * a store.
     */
    public function __construct(?OrgStore $store = null)
    {
        $this->_store = $store;
    }

    /**
     * Staff listing grouped by body.
     *
     * @param array $opts body_slugs (string[], empty = all), show_vacant (bool,
     *                    default false); anything else is ignored
     * @return array list of ['body' => ['name','slug'], 'seats' => list of
     *               ['seat_id','title','contact','vacant','has_children',
     *               'holders' => list of
     *               ['primary','secondary','photo','bio','contact','profile_url']]]
     *               has_children: the seat heads other seats in the scope (any
     *               body) — a grouping seat, which the roster never draws as a
     *               person when it is vacant. Seats come in chart order (each
     *               seat before its sub-seats, siblings by sort then title).
     */
    public function Roster(string $scopeType = 'global', int $scopeId = 0, array $opts = array()): array
    {
        $showVacant = !empty($opts['show_vacant']);
        $data = $this->_load($scopeType, $scopeId, $opts, true);

        $bySeat = array();
        foreach ($this->_treeOrder($data['seats']) as $s) {
            $holders = $data['holders'][$s['seat_id']] ?? array();
            if (empty($holders) && !$showVacant) {
                continue;
            }
            $bySeat[$s['body_id']][] = array(
                'seat_id' => $s['seat_id'],
                'title'   => $s['title'],
                'contact' => $this->_encode((string)$s['contact_email']),
                'vacant'  => empty($holders),
                'has_children' => isset($data['parents'][$s['seat_id']]),
                'holders' => $holders,
            );
        }

        $out = array();
        foreach ($data['bodies'] as $b) {
            if (empty($bySeat[$b['body_id']])) {
                continue;
            }
            $out[] = array(
                'body'  => array('name' => $b['name'], 'slug' => $b['slug']),
                'seats' => $bySeat[$b['body_id']],
            );
        }
        return $out;
    }

    /**
     * Seats in chart order: a pre-order walk of the reporting tree, so a seat
     * comes before its sub-seats and siblings keep the incoming (sort, title)
     * order. A seat whose parent is absent is a root. Cycle-safe.
     */
    private function _treeOrder(array $seats): array
    {
        $ids = array();
        foreach ($seats as $s) {
            $ids[$s['seat_id']] = true;
        }
        $kids = array();
        $roots = array();
        foreach ($seats as $s) {
            $p = $s['parent_seat_id'];
            if ($p !== null && isset($ids[(int)$p]) && (int)$p !== $s['seat_id']) {
                $kids[(int)$p][] = $s;
            } else {
                $roots[] = $s;
            }
        }
        $out = array();
        $seen = array();
        $walk = function (array $s) use (&$walk, &$out, &$seen, $kids) {
            if (isset($seen[$s['seat_id']])) {
                return;
            }
            $seen[$s['seat_id']] = true;
            $out[] = $s;
            foreach ($kids[$s['seat_id']] ?? array() as $k) {
                $walk($k);
            }
        };
        foreach ($roots as $r) {
            $walk($r);
        }
        foreach ($seats as $s) {      // anything only reachable through a cycle
            $walk($s);
        }
        return $out;
    }

    /**
     * Org chart forest (OrgTree::Build), ordered by seat sort then title.
     * Without show_vacant, vacant seats are pruned bottom-up: a vacant seat
     * stays only while it has a shown descendant, so the reporting line is
     * never broken. A seat whose parent is filtered out becomes a root.
     *
     * Holders carry the roster's public detail (photo, bio, profile_url) so a
     * node can open the shared contact card. Contact — the seat's role
     * mailbox on the node and each holder's resolved contact — is filled only
     * with show_contact; otherwise it is '' everywhere.
     *
     * @param array $opts as Roster(), plus show_contact (bool, default false)
     * @return array list of ['seat_id','title','body','contact','holders' =>
     *               list of ['primary','secondary','photo','bio','contact',
     *               'profile_url'],'children' => [...]]
     */
    public function Chart(string $scopeType = 'global', int $scopeId = 0, array $opts = array()): array
    {
        $showContact = !empty($opts['show_contact']);
        $data = $this->_load($scopeType, $scopeId, $opts, true);
        $bodyName = array();
        foreach ($data['bodies'] as $b) {
            $bodyName[$b['body_id']] = $b['name'];
        }

        $rows = array();
        foreach ($data['seats'] as $s) {
            $holders = array();
            foreach ($data['holders'][$s['seat_id']] ?? array() as $h) {
                if (!$showContact) {
                    $h['contact'] = '';
                }
                $holders[] = $h;
            }
            $rows[] = array(
                'id'        => $s['seat_id'],
                'parent_id' => $s['parent_seat_id'] === null ? 0 : $s['parent_seat_id'],
                'sort'      => $s['sort'],
                'title'     => $s['title'],
                'seat_id'   => $s['seat_id'],
                'body'      => $bodyName[$s['body_id']] ?? '',
                'contact'   => $showContact ? $this->_encode((string)$s['contact_email']) : '',
                'holders'   => $holders,
            );
        }
        return $this->_chartNodes(OrgTree::Build($rows), !empty($opts['show_vacant']));
    }

    /**
     * Every body of a scope as [name, slug], in display order — the option
     * list for the org blocks' body filter in the CMS editor. Names and slugs
     * are already public (the roster prints the name as a sub-heading), so this
     * carries nothing else: no ids, no seat or holder data.
     *
     * @return array list of ['name','slug']
     */
    public function Bodies(string $scopeType = 'global', int $scopeId = 0): array
    {
        $out = array();
        foreach ($this->_store()->_ListBodies(array('type' => $scopeType, 'id' => $scopeId)) as $b) {
            $out[] = array('name' => (string)$b['name'], 'slug' => (string)$b['slug']);
        }
        return $out;
    }

    /**
     * The player's current MANUAL seats, for the profile pill. Derived
     * (Monarch) seats and ended terms are excluded; a restricted player gets
     * nothing. `body` is '' for the PILL_TITLE_ONLY_BODY_SLUGS bodies; the
     * pill then shows the title alone.
     *
     * @return array list of ['body','title']
     */
    public function SeatsForPlayer(int $mundaneId): array
    {
        if ($mundaneId <= 0) {
            return array();
        }
        $out = array();
        foreach ($this->_store()->_CurrentManualSeatsForPlayer($mundaneId) as $r) {
            if ($r['restricted'] !== 0) {
                return array();
            }
            $titleOnly = in_array($r['body_slug'], self::PILL_TITLE_ONLY_BODY_SLUGS, true);
            $out[] = array('body' => $titleOnly ? '' : $r['body_name'], 'title' => $r['title']);
        }
        return $out;
    }

    /* ------------------------------------------------------------------
     * Internals
     * ------------------------------------------------------------------ */

    private function _store(): OrgStore
    {
        if ($this->_store instanceof OrgStore) {
            return $this->_store;
        }
        if (isset(Ork3::$Lib->orgstore) && Ork3::$Lib->orgstore instanceof OrgStore) {
            return $this->_store = Ork3::$Lib->orgstore;
        }
        return $this->_store = new OrgStore();
    }

    /**
     * Bodies (filtered), their seats (sorted, orphaned derived seats dropped)
     * and each seat's PUBLIC holder entries. Batched: one statement per
     * concern, never per holder.
     *
     * parents: seat_id => true for every seat of the scope (any body, before
     * the body filter) that some other seat names as its parent.
     *
     * @return array{bodies:array, seats:array, holders:array<int,array>, parents:array<int,bool>}
     */
    private function _load(string $scopeType, int $scopeId, array $opts, bool $withDetail): array
    {
        $store = $this->_store();
        $scope = array('type' => $scopeType, 'id' => $scopeId);

        $filter = CmsRenderCache::OrgBodySlugs($opts);
        $bodies = array();
        foreach ($store->_ListBodies($scope) as $b) {
            if (empty($filter) || in_array(CmsRenderCache::OrgSlug($b['slug']), $filter, true)) {
                $bodies[$b['body_id']] = $b;
            }
        }
        if (empty($bodies)) {
            return array('bodies' => array(), 'seats' => array(), 'holders' => array(), 'parents' => array());
        }

        $seats = array();
        $manualIds = array();
        $hasOfficer = false;
        $parents = array();
        foreach ($store->_ListSeats($scope) as $s) {
            if ($s['parent_seat_id'] !== null) {
                $parents[(int)$s['parent_seat_id']] = true;
            }
            if (!isset($bodies[$s['body_id']])) {
                continue;
            }
            $seats[] = $s;
            if ($s['holder_mode'] === 'manual') {
                $manualIds[] = $s['seat_id'];
            } else {
                $hasOfficer = true;
            }
        }
        usort($seats, function ($a, $b) {
            return array($a['sort'], $a['title'], $a['seat_id']) <=> array($b['sort'], $b['title'], $b['seat_id']);
        });

        // Raw candidate people per seat: manual holders and derived monarchs.
        $raw = array();
        foreach ($store->_ListHolders($manualIds, true) as $h) {
            if ($h['restricted'] !== 0) {
                continue;
            }
            $raw[$h['seat_id']][] = $h;
        }
        $monarchs = $hasOfficer ? $store->_ActiveKingdomMonarchs() : array();
        $kept = array();
        foreach ($seats as $s) {
            if ($s['holder_mode'] === 'officer') {
                $kid = $s['officer_kingdom_id'];
                // Not an active top-level kingdom (a principality, a retired
                // kingdom, a bad id): an orphaned seat, not a vacancy. Omit it.
                if ($kid === null || $s['officer_role'] !== 'Monarch' || !array_key_exists($kid, $monarchs)) {
                    continue;
                }
                $m = $monarchs[$kid];
                if ($m !== null && $m['restricted'] === 0) {
                    $raw[$s['seat_id']] = array(array(
                        'mundane_id'   => $m['mundane_id'],
                        'start_date'   => '',
                        'contact_mode' => 'none',
                        'photo_url'    => '',
                        'bio'          => null,
                        'persona'      => $m['persona'],
                        'given_name'   => $m['given_name'],
                        'surname'      => $m['surname'],
                        'email'        => '',
                    ));
                }
            }
            $kept[] = $s;
        }

        $ids = array();
        foreach ($raw as $list) {
            foreach ($list as $h) {
                $ids[] = $h['mundane_id'];
            }
        }
        $consent = empty($ids) ? array() : $store->_GetConsent($ids);

        $holders = array();
        foreach ($kept as $s) {
            $list = $raw[$s['seat_id']] ?? array();
            usort($list, function ($a, $b) {
                return array($a['start_date'], $a['persona'], $a['mundane_id'])
                    <=> array($b['start_date'], $b['persona'], $b['mundane_id']);
            });
            foreach ($list as $h) {
                $entry = $this->_holderEntry($s, $h, $consent[$h['mundane_id']] ?? array('name' => null, 'email' => null), $withDetail);
                if ($entry !== null) {
                    $holders[$s['seat_id']][] = $entry;
                }
            }
        }

        return array('bodies' => array_values($bodies), 'seats' => $kept, 'holders' => $holders, 'parents' => $parents);
    }

    /**
     * One holder's public entry, or null when they have no publishable name.
     * Raw email / real-name fields never leave this method except through
     * OrgDisclosure.
     */
    private function _holderEntry(array $seat, array $h, array $consent, bool $withDetail)
    {
        $name = OrgDisclosure::ResolveName(
            (string)$h['persona'],
            (string)$h['given_name'],
            (string)$h['surname'],
            $consent['name'],
            $seat['public_office'] === 1
        );
        if ($name['primary'] === '') {
            return null;
        }
        if (!$withDetail) {
            return array('primary' => $name['primary'], 'secondary' => $name['secondary']);
        }
        $mode = $seat['holder_mode'] === 'officer' ? 'none' : (string)$h['contact_mode'];
        $contact = OrgDisclosure::ResolveContact(
            $mode,
            (string)$seat['contact_email'],
            $mode === 'personal' && $consent['email'] === 1 ? (string)$h['email'] : '',
            $consent['email']
        );
        return array(
            'primary'     => $name['primary'],
            'secondary'   => $name['secondary'],
            'photo'       => $this->_safeUrl((string)$h['photo_url']),
            'bio'         => $h['bio'] === null ? '' : (string)$h['bio'],
            'contact'     => $this->_encode($contact),
            'profile_url' => self::PROFILE_ROUTE . (int)$h['mundane_id'],
        );
    }

    /** Chart nodes in the public shape, pruning vacant leaves unless asked. */
    private function _chartNodes(array $nodes, bool $showVacant): array
    {
        $out = array();
        foreach ($nodes as $n) {
            $children = $this->_chartNodes($n['children'], $showVacant);
            if (!$showVacant && empty($n['holders']) && empty($children)) {
                continue;
            }
            $out[] = array(
                'seat_id'  => $n['seat_id'],
                'title'    => $n['title'],
                'body'     => $n['body'],
                'contact'  => $n['contact'],
                'holders'  => $n['holders'],
                'children' => $children,
            );
        }
        return $out;
    }

    private function _encode(string $email): string
    {
        $email = trim($email);
        return $email === '' ? '' : OrgDisclosure::EncodeEmail($email);
    }

    /** Photo URLs: site-relative or http(s) only; anything else is dropped. */
    private function _safeUrl(string $url): string
    {
        $url = trim($url);
        // Backslashes ("/\evil.example" is protocol-relative to browsers) and
        // control characters ("java\tscript:" survives naive scheme checks) are
        // never legitimate in a media URL: refuse the whole value.
        if ($url === '' || strpos($url, '//') === 0 || strpos($url, '\\') !== false
            || preg_match('/[\x00-\x1F\x7F]/', $url)) {
            return '';
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
            return preg_match('#^https?://#i', $url) ? $url : '';
        }
        return $url;
    }
}
