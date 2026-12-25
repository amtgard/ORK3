<?php

/**
 * Read side of the Artisan Portfolio: the items an artisan is tagged on, for the
 * Player/portfolio page and the profile's summary card. Public, login-free.
 * startup.php instantiates every class here, so it is reachable as
 * Ork3::$Lib->artisanportfolio. NOT in the orkservice/Json whitelist; the viewer
 * comes in explicitly from the UI session.
 *
 * What is visible is ArtisanTagStore's one predicate. What a viewer may do with
 * an item is AwardPhoto::markDeletable. A photo that came from a recommendation
 * is published WITHOUT any trace of it: empty Context, and the Kind of a direct
 * upload ('other' only for a viewer who can manage it or is tagged in it).
 *
 * Persona only, never given or surname; never an uploader or a rec's author.
 */
class ArtisanPortfolio extends Ork3
{
    public const PAGE_SIZE      = 24;
    public const SUMMARY_LATEST = 4;

    /**
     * One page of $mundaneId's portfolio, newest first. Null when there is no
     * such player.
     *
     * @return array{MundaneId:int,Persona:string,IsOwn:bool,Items:list<array>,Total:int,HasMore:bool,NextOffset:int}|null
     */
    public function page(int $mundaneId, int $viewer, int $offset = 0): ?array
    {
        if ($mundaneId <= 0) {
            return null;
        }
        $tags     = Ork3::$Lib->artisantagstore;
        $personas = $tags->personas([$mundaneId]);
        if (!isset($personas[$mundaneId])) {
            return null;
        }
        $offset = max(0, $offset);
        $total  = $tags->portfolioCount($mundaneId);
        $items  = $this->items($mundaneId, $viewer, self::PAGE_SIZE, $offset);
        $next   = $offset + count($items);

        return [
            'MundaneId'  => $mundaneId,
            'Persona'    => $personas[$mundaneId],
            'IsOwn'      => $viewer === $mundaneId,
            'Items'      => $items,
            'Total'      => $total,
            'HasMore'    => $next < $total,
            'NextOffset' => $next,
        ];
    }

    /**
     * The profile card: how many items, and the latest few as photo payloads.
     *
     * @return array{Total:int,Latest:list<array>}
     */
    public function summary(int $mundaneId, int $viewer): array
    {
        $total  = Ork3::$Lib->artisantagstore->portfolioCount($mundaneId);
        $latest = [];
        if ($total > 0) {
            foreach ($this->items($mundaneId, $viewer, self::SUMMARY_LATEST, 0) as $item) {
                unset($item['Kind'], $item['CreatedAt'], $item['Context']);
                $latest[] = $item;
            }
        }

        return ['Total' => $total, 'Latest' => $latest];
    }

    /** @return list<array> photo payload + viewer flags + Kind, CreatedAt, Context */
    private function items(int $mundaneId, int $viewer, int $limit, int $offset): array
    {
        $rows = Ork3::$Lib->artisantagstore->portfolioRows($mundaneId, $limit, $offset);
        if (!$rows) {
            return [];
        }
        $svc    = Ork3::$Lib->awardphoto;
        $photos = $svc->withArtisans(array_map([AwardPhoto::class, 'payload'], $rows));
        $svc->primeUploads($viewer, array_column($photos, 'PhotoId'));

        $items = [];
        foreach ($rows as $i => $row) {
            $items[] = $this->item($mundaneId, $viewer, $row, $photos[$i]);
        }

        return $items;
    }

    private function item(int $mundaneId, int $viewer, array $row, array $photo): array
    {
        $svc     = Ork3::$Lib->awardphoto;
        $context = ['AwardName' => '', 'AwardsId' => 0, 'ForId' => 0, 'ForPersona' => '', 'Date' => ''];
        $forId   = 0;
        $forName = '';

        if ((int) $row['recommendations_id'] > 0) {
            // Managing a rec photo needs sight of the rec, as delete() does.
            $may   = $viewer > 0 && Ork3::$Lib->recommendationvisibility->canSee($viewer, [
                'MundaneId'       => (int) $row['rec_recipient_id'],
                'RecommendedById' => (int) $row['rec_author_id'],
                'KingdomId'       => (int) $row['rec_kingdom_id'],
                'ParkId'          => (int) $row['rec_park_id'],
                'MonarchyOnly'    => (int) $row['rec_monarchy_only'],
                'PassedToLocal'   => (int) $row['rec_passed_to_local'],
            ]);
            $photo = $svc->markDeletable($viewer, AwardPhotoStore::KIND_REC, (int) $row['rec_recipient_id'], (int) $row['rec_park_id'], [$photo])[0];
            $photo['ViewerCanDelete'] = $may && $photo['ViewerCanDelete'];
            // A kind of its own would give the recommendation away, so it reads as a
            // direct upload except to someone who has controls to draw on it.
            $kind = ($photo['ViewerCanDelete'] || $photo['ViewerIsArtisan']) ? 'other' : 'portfolio';
        } elseif ((int) $row['awards_id'] > 0) {
            $kind  = 'award';
            $photo = $svc->markDeletable($viewer, AwardPhotoStore::KIND_AWARD, (int) $row['award_recipient_id'], (int) $row['award_park_id'], [$photo])[0];
            $context['AwardName'] = (string) ($row['award_name'] ?? '');
            $context['AwardsId']  = (int) $row['awards_id'];
            $context['Date']      = (string) ($row['award_date'] ?? '');
            $forId   = (int) $row['award_recipient_id'];
            $forName = (string) ($row['award_recipient_persona'] ?? '');
        } else {
            $kind  = 'portfolio';
            $photo = $svc->markDeletable($viewer, AwardPhotoStore::KIND_PORTFOLIO, (int) $row['portfolio_mundane_id'], (int) $row['owner_park_id'], [$photo])[0];
            // made_for_id may name a player who is gone; then there is no "For".
            if ($row['made_for_persona'] !== null) {
                $forId   = (int) $row['made_for_id'];
                $forName = (string) $row['made_for_persona'];
            }
        }
        // "For X" says nothing on X's own page.
        if ($forId > 0 && $forId !== $mundaneId) {
            $context['ForId']      = $forId;
            $context['ForPersona'] = $forName;
        }

        return $photo + [
            'Kind'      => $kind,
            'CreatedAt' => (string) ($row['created_at'] ?? ''),
            'Context'   => $context,
        ];
    }
}
