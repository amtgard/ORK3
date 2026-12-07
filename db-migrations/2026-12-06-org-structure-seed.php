<?php

/**
 * Seed the organisation-structure skeleton (bodies + seats, NO people):
 *
 *   AICOM body            "Circle of Monarchs" (root)
 *                           +- Executive Committee body: "Executive Committee Member"
 *                           +- (per-kingdom Monarch seats, via SyncKingdomSeats)
 *   Board of Directors    "Board of Directors" (root, public)
 *     body                  +- Executive Director's Staff body: "Executive Director"
 *                                (can_edit_subtree, public)
 *                                +- "Associate Director - {role}" (public), one per Team Leads role
 *                                     +- "Volunteer - {role}"
 *
 * Idempotent and additive: bodies are matched by (scope, slug); seats by
 * (body, title, parent). A matching AICOM-body root seat is reused whatever
 * its title. Nothing is deleted; existing rows are only topped up (a missing
 * public_office / can_edit_subtree flag is switched on, an empty contact_email
 * is filled), never overwritten. Everything goes through OrgManage as the
 * actor given on the command line (an ORK super-admin's mundane_id; default 1).
 * Run:
 *   docker exec ork3-php8-app php /var/www/ork.amtgard.com/db-migrations/2026-12-06-org-structure-seed.php [actor_mundane_id]
 *
 * RUN-ONCE SEED: seats are matched by title + parent, so once an admin
 * retitles (or moves) a seeded seat, a re-run no longer recognises it and
 * creates a fresh duplicate of the original. Re-run only before anyone has
 * edited the seeded tree; afterwards maintain it in Admin > Org Structure.
 *
 * contact_email is set only for role-style mailboxes already listed on the
 * Team Leads page (see 2026-06-27-cms-seed-staff-roster.php).
 */

/**
 * @param int   $actorId super-admin id
 * @param array $scope   ['type' => ..., 'id' => ...]; global for real data
 * @return array{lines:string[],created:int,updated:int,sync:array}
 */
function org_seed_run($actorId, array $scope = array('type' => 'global', 'id' => 0))
{
    $store  = new OrgStore();
    $manage = new OrgManage();
    $lines  = array();
    $stat   = array('created' => 0, 'updated' => 0);
    $fail   = function ($what, $r) {
        throw new RuntimeException($what . ' failed: ' . (isset($r['error']) ? $r['error'] : json_encode($r)));
    };

    // ---- bodies --------------------------------------------------------
    $bodyDefs = array(
        array('aicom', 'Amtgard International Circle of Monarchs', 0),
        array('executive-committee', 'Executive Committee', 1),
        array('board-of-directors', 'Board of Directors', 2),
        array('executive-director-staff', "Executive Director's Staff", 3),
    );
    $existingBodies = array();
    foreach ($store->_ListBodies($scope) as $b) {
        $existingBodies[$b['slug']] = $b;
    }
    $body = array();
    foreach ($bodyDefs as $def) {
        list($slug, $name, $sort) = $def;
        if (isset($existingBodies[$slug])) {
            $body[$slug] = $existingBodies[$slug]['body_id'];
            $lines[] = "body $slug: exists (id {$body[$slug]}, name \"{$existingBodies[$slug]['name']}\")";
            continue;
        }
        $r = $manage->SaveBody($actorId, array(
            'scope_type' => $scope['type'], 'scope_id' => $scope['id'],
            'name' => $name, 'slug' => $slug, 'sort' => $sort,
        ));
        if (empty($r['ok'])) {
            $fail("body $slug", $r);
        }
        $body[$slug] = (int)$r['id'];
        $stat['created']++;
        $lines[] = "body $slug: created (id {$body[$slug]})";
    }

    // ---- seats ---------------------------------------------------------
    $ensure = function ($isAicomRoot, $bodySlug, $title, $parentId, array $want) use (
        &$stat, &$lines, $store, $manage, $actorId, $body, $scope, $fail
    ) {
        $bodyId = $body[$bodySlug];
        $seat = null;
        foreach ($store->_ListSeats($scope) as $s) {
            if ($s['body_id'] !== $bodyId) {
                continue;
            }
            if ($isAicomRoot) {   // reuse the AICOM body's lowest-id root whatever its title
                if ($s['parent_seat_id'] === null && ($seat === null || $s['seat_id'] < $seat['seat_id'])) {
                    $seat = $s;
                }
            } elseif ($s['title'] === $title && (int)$s['parent_seat_id'] === (int)$parentId) {
                $seat = $s;
                break;
            }
        }
        if ($seat === null) {
            $d = array_merge(array(
                'body_id' => $bodyId, 'parent_seat_id' => $parentId, 'title' => $title,
                'holder_mode' => 'manual',
            ), $want);
            $r = $manage->SaveSeat($actorId, $d);
            if (empty($r['ok'])) {
                $fail("seat \"$title\"", $r);
            }
            $stat['created']++;
            $lines[] = "seat \"$title\": created (id {$r['id']})";
            return (int)$r['id'];
        }
        $patch = array();
        foreach (array('can_edit_subtree', 'public_office') as $f) {
            if (!empty($want[$f]) && empty($seat[$f])) {
                $patch[$f] = 1;
            }
        }
        if (!empty($want['contact_email']) && (string)$seat['contact_email'] === '') {
            $patch['contact_email'] = $want['contact_email'];
        }
        if ($patch) {
            $keys = implode(',', array_keys($patch));
            $patch['seat_id'] = $seat['seat_id'];
            $r = $manage->SaveSeat($actorId, $patch);
            if (empty($r['ok'])) {
                $fail("seat \"$title\" update", $r);
            }
            $stat['updated']++;
            $lines[] = "seat \"$title\": exists (id {$seat['seat_id']}), topped up $keys";
        } else {
            $lines[] = "seat \"$title\": exists (id {$seat['seat_id']})";
        }
        return (int)$seat['seat_id'];
    };

    $aicomRoot = $ensure(true, 'aicom', 'Circle of Monarchs', null, array());
    $ensure(false, 'executive-committee', 'Executive Committee Member', $aicomRoot, array());
    $boardRoot = $ensure(false, 'board-of-directors', 'Board of Directors', null, array('public_office' => 1));
    $ed = $ensure(false, 'executive-director-staff', 'Executive Director', $boardRoot, array(
        'can_edit_subtree' => 1, 'public_office' => 1, 'contact_email' => 'generalmanager@amtgard.com',
    ));

    // Team Leads roles (2026-06-27-cms-seed-staff-roster.php); role-style mailboxes only.
    $roles = array(
        'Volunteer Engagement' => 'peopleops@amtgard.com',
        'Process Strategy'     => '',
        'Data Science'         => '',
        'Member Services'      => 'memberservicesad@amtgard.com',
        'Technical Resources'  => 'technicalad@amtgard.com',
        'Engagement'           => 'engagementad@amtgard.com',
    );
    foreach ($roles as $role => $email) {
        $want = array('public_office' => 1);
        if ($email !== '') {
            $want['contact_email'] = $email;
        }
        $ad = $ensure(false, 'executive-director-staff', "Associate Director \u{2014} $role", $ed, $want);
        $ensure(false, 'executive-director-staff', "Volunteer \u{2014} $role", $ad, array());
    }

    // ---- kingdom Monarch seats ----------------------------------------
    $sync = $manage->SyncKingdomSeats($actorId, $scope);
    if (empty($sync['ok'])) {
        $fail('SyncKingdomSeats', $sync);
    }
    $lines[] = 'SyncKingdomSeats: created ' . count($sync['created']) . ', existing ' . $sync['existing']
        . ', orphaned ' . count($sync['orphaned']);

    return array('lines' => $lines, 'created' => $stat['created'], 'updated' => $stat['updated'], 'sync' => $sync);
}

/**
 * The seed's actor: argv[1] when given (a positive integer mundane_id),
 * else 1. Anything else is refused rather than guessed.
 */
function org_seed_actor_from_argv(array $argv)
{
    if (!array_key_exists(1, $argv)) {
        return 1;
    }
    $raw = trim((string)$argv[1]);
    if (!preg_match('/^[1-9]\d*$/', $raw)) {
        throw new InvalidArgumentException('The actor id must be a positive integer mundane_id (an ORK super-admin).');
    }
    return (int)$raw;
}

// Run only when executed directly (the test includes this file for org_seed_run()).
if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    require_once __DIR__ . '/_cms_cli_bootstrap.php';
    $res = org_seed_run(org_seed_actor_from_argv($argv));
    echo implode("\n", $res['lines']) . "\n";
    echo "Seed total: created {$res['created']}, updated {$res['updated']}, kingdom seats created " . count($res['sync']['created']) . "\n";
}
