<?php

/**
 * Read side of the Artisan Portfolio: the items an artisan is tagged on, for the
 * Player/portfolio page and the profile's summary card. Public, login-free.
 * startup.php instantiates every class here, so it is reachable as
 * Ork3::$Lib->artisanportfolio. NOT in the orkservice/Json whitelist; the viewer
 * comes in explicitly from the UI session.
 *
 * What is visible is ArtisanTagStore's one predicate. What a viewer may do with
 * an item is AwardPhoto::withViewerFlags. A photo that came from a recommendation
 * is published WITHOUT any trace of it: empty Context, and the same keys as any
 * other item. Tags waiting for approval, and items the artisan hid, are listed
 * apart, only to the player (or a Legend's manager); nothing else says that
 * anything is hidden.
 *
 * Persona only, never given or surname; never an uploader or a rec's author.
 */
class ArtisanPortfolio extends Ork3
{
    public const PAGE_SIZE      = 24;
    public const SUMMARY_LATEST = 4;
    public const PENDING_MAX    = 50;
    public const HIDDEN_MAX     = 50;

    /**
     * One page of $mundaneId's portfolio, newest first. Null when there is no
     * such player.
     *
     * @return array{MundaneId:int,Persona:string,IsOwn:bool,Items:list<array>,Total:int,HasMore:bool,NextOffset:int,CanApprove:bool,Pending:list<array>,Hidden:list<array>,HiddenCount:int}|null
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
        $items  = $this->items($mundaneId, $viewer, $tags->portfolioRows($mundaneId, self::PAGE_SIZE, $offset));
        $next   = $offset + count($items);
        $canApprove = Ork3::$Lib->awardphoto->mayActFor($viewer, $mundaneId);

        return [
            'MundaneId'  => $mundaneId,
            'Persona'    => $personas[$mundaneId],
            'IsOwn'      => $viewer === $mundaneId,
            'Items'      => $items,
            'Total'      => $total,
            'HasMore'    => $next < $total,
            'NextOffset' => $next,
            'CanApprove' => $canApprove,
            'Pending'    => $canApprove ? $this->pending($mundaneId, $viewer) : [],
            'Hidden'     => $canApprove ? $this->items($mundaneId, $viewer, $tags->hiddenRows($mundaneId, self::HIDDEN_MAX)) : [],
            'HiddenCount' => $canApprove ? $tags->hiddenCount($mundaneId) : 0,
        ];
    }

    /**
     * The profile card: how many items, the latest few as photo payloads, and how
     * many wait for approval (0 for anyone who cannot approve them).
     *
     * @return array{Total:int,Latest:list<array>,PendingCount:int}
     */
    public function summary(int $mundaneId, int $viewer): array
    {
        $svc    = Ork3::$Lib->awardphoto;
        $tags   = Ork3::$Lib->artisantagstore;
        $total  = $tags->portfolioCount($mundaneId);
        $latest = $total > 0
            ? $svc->withArtisans(array_map([AwardPhoto::class, 'payload'], $tags->portfolioRows($mundaneId, self::SUMMARY_LATEST, 0)))
            : [];

        return [
            'Total'        => $total,
            'Latest'       => $latest,
            'PendingCount' => $svc->mayActFor($viewer, $mundaneId) ? $tags->pendingCount($mundaneId) : 0,
        ];
    }

    /** Items waiting for approval, each with the player's own note and the portfolio owner who tagged. @return list<array> */
    private function pending(int $mundaneId, int $viewer): array
    {
        $rows  = Ork3::$Lib->artisantagstore->pendingRows($mundaneId, self::PENDING_MAX);
        $items = $this->items($mundaneId, $viewer, $rows);
        foreach ($items as $i => &$item) {
            $ownerId   = (int) $rows[$i]['portfolio_mundane_id'];
            $ownerNote = (string) (array_column($item['Artisans'], 'Note', 'MundaneId')[$ownerId] ?? '');
            $item['Note']     = (string) $rows[$i]['own_note'];
            // Sent back with Approve, so only the words shown here are approved.
            $item['Seen']     = AwardPhoto::wordsKey($rows[$i], $item['Note'], $ownerNote);
            $item['TaggedBy'] = [
                'MundaneId' => $ownerId,
                'Persona'   => (string) ($rows[$i]['owner_persona'] ?? ''),
            ];
        }
        unset($item);

        return $items;
    }

    /** @return list<array> photo payload + viewer flags + CreatedAt, Context, MadeFor, OwnerId, ViewerCanUntagLegend, ViewerCanHide */
    private function items(int $mundaneId, int $viewer, array $rows): array
    {
        if (!$rows) {
            return [];
        }
        $svc    = Ork3::$Lib->awardphoto;
        $photos = $svc->withPending($svc->withArtisans(array_map([AwardPhoto::class, 'payload'], $rows)));
        $svc->primeUploads($viewer, array_column($photos, 'PhotoId'));
        // A Legend's manager may take their tag off anything but their own upload.
        $actsFor       = $svc->mayActFor($viewer, $mundaneId);
        $actsForLegend = $viewer !== $mundaneId && $actsFor;

        $items = [];
        foreach ($rows as $i => $row) {
            $items[] = $this->item($mundaneId, $viewer, $row, $photos[$i])
                + [
                    'ViewerCanUntagLegend' => $actsForLegend && (int) $row['portfolio_mundane_id'] !== $mundaneId,
                    'ViewerCanHide'        => $actsFor,
                ];
        }

        return $items;
    }

    private function item(int $mundaneId, int $viewer, array $row, array $photo): array
    {
        $svc     = Ork3::$Lib->awardphoto;
        $context = ['AwardName' => '', 'AwardsId' => 0, 'ForId' => 0, 'ForPersona' => '', 'Date' => ''];
        $forId   = 0;
        $forName = '';
        $madeFor = null;
        $isUpload = false;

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
            $photo = $svc->withViewerFlags($viewer, AwardPhotoStore::KIND_REC, (int) $row['rec_recipient_id'], (int) $row['rec_park_id'], [$photo])[0];
            $photo['ViewerCanDelete']      = $may && $photo['ViewerCanDelete'];
            $photo['ViewerCanEditCaption'] = $may && $photo['ViewerCanEditCaption'];
        } elseif ((int) $row['awards_id'] > 0) {
            $photo = $svc->withViewerFlags($viewer, AwardPhotoStore::KIND_AWARD, (int) $row['award_recipient_id'], (int) $row['award_park_id'], [$photo])[0];
            $context['AwardName'] = (string) ($row['award_name'] ?? '');
            $context['AwardsId']  = (int) $row['awards_id'];
            $context['Date']      = (string) ($row['award_date'] ?? '');
            $forId   = (int) $row['award_recipient_id'];
            $forName = (string) ($row['award_recipient_persona'] ?? '');
        } else {
            $isUpload = true;
            $photo = $svc->withViewerFlags($viewer, AwardPhotoStore::KIND_PORTFOLIO, (int) $row['portfolio_mundane_id'], (int) $row['owner_park_id'], [$photo])[0];
            // made_for_id may name a player who is gone; then there is no "For".
            if ($row['made_for_persona'] !== null) {
                $forId   = (int) $row['made_for_id'];
                $forName = (string) $row['made_for_persona'];
                if ($forId > 0 && $photo['ViewerCanDelete']) {
                    $madeFor = ['MundaneId' => $forId, 'Persona' => $forName];
                }
            }
        }
        // "For X" says nothing on X's own page.
        if ($forId > 0 && $forId !== $mundaneId) {
            $context['ForId']      = $forId;
            $context['ForPersona'] = $forName;
        }

        return $photo + [
            'CreatedAt'     => (string) ($row['created_at'] ?? ''),
            'Context'       => $context,
            'MadeFor'       => $madeFor,
            // Whose portfolio a direct upload is, for its managers' edit dialog; else 0.
            'OwnerId'       => $isUpload && $photo['ViewerCanDelete'] ? (int) $row['portfolio_mundane_id'] : 0,
        ];
    }
}
