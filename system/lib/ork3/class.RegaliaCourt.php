<?php

/**
 * RegaliaCourt: the pieces of regalia (items) on Court Planner award lines, and
 * sending an item to its maker. This class holds all SQL on
 * ork_court_regalia_item.
 *
 * court_award.regalia_status and regalia_maker_id are a mirror of a line's
 * items, written here (mirror()) in the transaction that writes an item, so the
 * readers of those columns need not know about items.
 *
 * Naming a maker is a credit and a plan. Only send() gives access to sizes, and
 * it asks for authority over the recipient. The item writes do not check court
 * authority: the caller (CourtAjax) does, for the item's own court.
 *
 * Writes answer ['Status' => 0], or 1 for a bad request, 3 for not authorized
 * and 9 when somebody else changed the line first, with the reason in 'Error'.
 * An item write also answers Message, RowVersion and Regalia, the line's whole
 * regalia state: {Status, Items}, items as in itemsFor().
 *
 * Never add this class to orkservice/Json/index.php; see Regalia.
 */
class RegaliaCourt extends Regalia
{
    /** The most pieces one line can hold. */
    public const MAX_ITEMS = 12;

    private const STATUSES = [
        Court::REGALIA_PENDING, Court::REGALIA_ASSIGNED, Court::REGALIA_IN_PROGRESS, Court::REGALIA_COMPLETE, Court::REGALIA_NOT_NEEDED,
    ];

    /**
     * The items on these lines, as $viewer may see them, in one set of queries.
     * Sent, SentUntil, SendBlock, Mine, WillSee and Readiness are present only on lines
     * whose recipient $viewer may send for, so never on the viewer's own.
     *
     * Sent: 'open', 'self' (on the maker's own list; grants nothing),
     * 'expired', 'ended' or 'none', for the item's present maker and piece.
     * SendBlock: why send() would refuse the piece, or null. A skipped line is
     * left out of it: the pages read the line's status, which they change themselves.
     *
     * @param list<int> $courtAwardIds
     * @return array<int, list<array<string, mixed>>> every id asked for, in order
     */
    public static function itemsFor(int $viewer, array $courtAwardIds): array
    {
        $ids = self::ids($courtAwardIds);
        if (!$ids) {
            return [];
        }
        $lines = array_fill_keys($ids, []);
        $rows = self::asUtf8mb4(static fn (): array => self::rows(
            'SELECT i.item_id, i.court_award_id, i.piece, i.label, i.maker_id, i.status, i.notes, m.persona, m.is_legend, m.penalty_box, m.suspended, ca.mundane_id
             FROM ' . DB_PREFIX . 'court_regalia_item i
             JOIN ' . DB_PREFIX . 'court_award ca ON ca.court_award_id = i.court_award_id
             LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = i.maker_id
             WHERE i.court_award_id IN (' . implode(',', $ids) . ')
             ORDER BY i.sort_order, i.item_id'
        ));
        if (!$rows) {
            return $lines;
        }
        $may = self::assignable($viewer, array_column($rows, 'mundane_id'));
        $sent = self::sentStates(array_column(array_filter($rows, static fn (array $r): bool => isset($may[(int) $r['mundane_id']])), 'item_id'));
        $sizes = self::sizesOnFile(array_keys($may));

        foreach ($rows as $row) {
            $piece = (string) $row['piece'];
            $maker = (int) $row['maker_id'];
            $recipient = (int) $row['mundane_id'];
            $item = [
                'ItemId' => (int) $row['item_id'],
                'Piece' => $piece,
                'Label' => (string) $row['label'],
                'Name' => RegaliaCatalog::pieceName($piece, (string) $row['label']),
                'MakerId' => $maker,
                'MakerPersona' => (string) $row['persona'],
                'Status' => (int) $row['status'],
                'Notes' => (string) $row['notes'],
            ];
            if (isset($may[$recipient])) {
                [$state, $until] = $sent[$item['ItemId']][$maker][$piece] ?? ['none', null];
                $item += [
                    'Sent' => $state,
                    'SentUntil' => $until,
                    // assignable() leaves Legend recipients out.
                    'SendBlock' => self::sendBlock($recipient, false, '', $row, $row['is_legend'] === null ? null : $row),
                    'Mine' => $maker === $viewer,
                    'WillSee' => self::shortNames(RegaliaCatalog::measuresFor([$piece])),
                ];
                $readiness = self::readinessNames($piece, array_keys($sizes[$recipient] ?? []));
                if ($readiness !== null) {
                    $item['Readiness'] = $readiness;
                }
            }
            $lines[(int) $row['court_award_id']][] = $item;
        }

        return $lines;
    }

    /**
     * Each item's sent state by maker and piece: a changed maker starts over at
     * 'none'. A self job counts only while it is open.
     *
     * @param list<int|string> $itemIds
     * @return array<int, array<int, array<string, array{string, ?string}>>>
     */
    private static function sentStates(array $itemIds): array
    {
        $ids = self::ids($itemIds);
        if (!$ids) {
            return [];
        }
        $states = [];
        $rank = ['ended' => 1, 'expired' => 2, 'self' => 3, 'open' => 4];
        foreach (self::rows(
            'SELECT item_id, maker_id, piece, created_by = maker_id AS own, ended_at IS NOT NULL AS ended,
                    expires_at > NOW() AS live, DATE(expires_at) AS until
             FROM ' . DB_PREFIX . 'regalia_assignment WHERE item_id IN (' . implode(',', $ids) . ') ORDER BY expires_at'
        ) as $row) {
            $open = (int) $row['ended'] === 0 && (int) $row['live'] === 1;
            if ((int) $row['own'] === 1) {
                if (!$open) {
                    continue;
                }
                $state = 'self';
            } else {
                $state = $open ? 'open' : ((int) $row['ended'] === 1 ? 'ended' : 'expired');
            }
            $best = &$states[(int) $row['item_id']][(int) $row['maker_id']][(string) $row['piece']];
            if ($best === null || $rank[$state] >= $rank[$best[0]]) {
                $best = [$state, $state === 'ended' ? null : (string) $row['until']];
            }
            unset($best);
        }

        return $states;
    }

    /**
     * One line's regalia state, as every item write answers it.
     *
     * @return array{Status: int, Items: list<array<string, mixed>>}
     */
    private static function lineState(int $viewer, int $courtAwardId): array
    {
        return [
            'Status' => (int) (self::rows('SELECT regalia_status FROM ' . DB_PREFIX . 'court_award WHERE court_award_id = ' . $courtAwardId)[0]['regalia_status'] ?? 0),
            'Items' => self::itemsFor($viewer, [$courtAwardId])[$courtAwardId] ?? [],
        ];
    }

    /**
     * Add a piece to a line. With a maker it starts Assigned, else Pending.
     *
     * @param array{Piece?: mixed, Label?: mixed, MakerId?: mixed, Notes?: mixed} $item
     * @return array<string, mixed>
     */
    public static function addItem(int $uid, int $courtAwardId, array $item, int $rowVersion): array
    {
        $new = self::cleanItem($item + ['Piece' => '']);
        if (isset($new['Error'])) {
            return self::refuse(1, $new['Error']);
        }

        return self::answer($uid, $courtAwardId, self::writeLine($uid, $courtAwardId, $rowVersion, static fn (array $line): ?array => self::insertItem($uid, $line, $new)));
    }

    /**
     * Change a piece; only the keys present. Naming a maker on a Pending item
     * makes it Assigned and clearing the maker from an Assigned one makes it
     * Pending, unless Status is sent too. A job the item no longer matches ends.
     *
     * A null $rowVersion is a page sending typed text (Notes, Label) as it
     * closes: several go at once in no set order, so they check and move no
     * version.
     *
     * @param array{Piece?: mixed, Label?: mixed, MakerId?: mixed, Status?: mixed, Notes?: mixed} $changes
     * @return array<string, mixed>
     */
    public static function updateItem(int $uid, int $itemId, array $changes, ?int $rowVersion): array
    {
        $new = self::cleanItem($changes);
        if (isset($new['Error']) || !$new) {
            return self::refuse(1, $new['Error'] ?? 'Nothing to change.');
        }
        if ($rowVersion === null && array_diff(array_keys($new), ['notes', 'label'])) {
            return self::changed();
        }
        $courtAwardId = self::lineOfItem($itemId);
        $cutOff = null;
        $result = self::writeLine($uid, $courtAwardId, $rowVersion, static function (array $line) use ($itemId, $new, &$cutOff): ?array {
            $item = self::lineItems((int) $line['court_award_id'])[$itemId] ?? null;
            if ($item === null) {
                return self::changed();
            }
            $maker = (int) $item['maker_id'];
            if (isset($new['maker_id']) && $new['maker_id'] !== $maker) {
                $why = self::creditRefusal($line, $new['maker_id']);
                if ($why !== null) {
                    return self::refuse(1, $why);
                }
                $status = (int) $item['status'];
                if ($new['maker_id'] > 0 && $status === Court::REGALIA_PENDING) {
                    $new += ['status' => Court::REGALIA_ASSIGNED];
                } elseif ($new['maker_id'] === 0 && $status === Court::REGALIA_ASSIGNED) {
                    $new += ['status' => Court::REGALIA_PENDING];
                }
            }
            $next = $new + $item;
            // Only "Something else" has a name of its own.
            if ($next['piece'] !== 'other') {
                $next['label'] = '';
            }
            if (((int) $next['maker_id'] !== $maker || $next['piece'] !== $item['piece']) && self::rows(
                'SELECT 1 FROM ' . DB_PREFIX . "regalia_assignment
                 WHERE item_id = {$itemId} AND maker_id = {$maker} AND created_by <> maker_id AND " . self::OPEN . ' LIMIT 1'
            )) {
                $cutOff = [$maker, (int) $next['maker_id']];
            }
            self::write(
                'UPDATE ' . DB_PREFIX . 'court_regalia_item
                 SET piece = ' . self::quote((string) $next['piece']) . ', label = ' . self::quote((string) $next['label']) . ',
                     maker_id = ' . (int) $next['maker_id'] . ', status = ' . (int) $next['status'] . ', notes = ' . self::quote((string) $next['notes']) . "
                 WHERE item_id = {$itemId}"
            );

            return null;
        });
        $message = '';
        if ($result['Status'] === 0 && $cutOff !== null && self::maySend($uid, (int) $result['RecipientId'])) {
            $message = self::personaOf($cutOff[0]) . ' can no longer see these sizes.'
                . ($cutOff[1] > 0 ? ' Send it to ' . self::personaOf($cutOff[1]) . ' when ready.' : '');
        }

        return self::answer($uid, $courtAwardId, $result, $message);
    }

    /**
     * Take a piece off its line and end its jobs. Without its last piece a line
     * is "Not chosen" (status 0).
     *
     * @return array<string, mixed>
     */
    public static function removeItem(int $uid, int $itemId, int $rowVersion): array
    {
        $courtAwardId = self::lineOfItem($itemId);

        return self::answer($uid, $courtAwardId, self::writeLine($uid, $courtAwardId, $rowVersion, static function (array $line) use ($itemId): ?array {
            if (!isset(self::lineItems((int) $line['court_award_id'])[$itemId])) {
                return self::changed();
            }
            self::write('DELETE FROM ' . DB_PREFIX . "court_regalia_item WHERE item_id = {$itemId}");

            return null;
        }));
    }

    /**
     * Set every piece on a line to $status. A line with no pieces takes only
     * "Not chosen" (0) and Not Needed (5).
     *
     * @return array<string, mixed>
     */
    public static function setLineStatus(int $uid, int $courtAwardId, int $status, int $rowVersion): array
    {
        if (!in_array($status, self::STATUSES, true)) {
            return self::refuse(1, 'Please choose a status.');
        }

        return self::answer($uid, $courtAwardId, self::writeLineStatus($uid, $courtAwardId, $status, $rowVersion));
    }

    /** setLineStatus() without its check or its reply. */
    private static function writeLineStatus(int $uid, int $courtAwardId, int $status, int $rowVersion): array
    {
        return self::writeLine($uid, $courtAwardId, $rowVersion, static function (array $line) use ($status): ?array {
            $id = (int) $line['court_award_id'];
            if (self::lineItems($id)) {
                self::write('UPDATE ' . DB_PREFIX . "court_regalia_item SET status = {$status} WHERE court_award_id = {$id}");
            } elseif (!in_array($status, [Court::REGALIA_PENDING, Court::REGALIA_NOT_NEEDED], true)) {
                return self::refuse(1, 'Choose which piece first.');
            }

            return null;
        }, $status);
    }

    /**
     * Settle a court's "Not chosen" lines that are neither skipped nor given:
     * 'add_suggested' adds what the award suggests; 'rest_not_needed' marks the
     * lines whose award suggests nothing. Each line is its own write, and one
     * that somebody changes meanwhile is left alone.
     *
     * @return array{Status: int, Error?: string, Changed?: int}
     */
    public static function bulk(int $uid, int $courtId, string $action): array
    {
        if (!in_array($action, ['add_suggested', 'rest_not_needed'], true)) {
            return self::refuse(1, 'Please choose what to do.');
        }
        $versions = array_column(self::rows(
            'SELECT ca.court_award_id, ca.row_version FROM ' . DB_PREFIX . 'court_award ca
             LEFT JOIN ' . DB_PREFIX . "court_regalia_item i ON i.court_award_id = ca.court_award_id
             WHERE ca.court_id = {$courtId} AND i.item_id IS NULL AND ca.regalia_status = 0 AND IFNULL(ca.regalia_maker_id, 0) = 0
               AND ca.status NOT IN ('cancelled', 'given')
             ORDER BY ca.sort_order, ca.court_award_id"
        ), 'row_version', 'court_award_id');
        $changed = 0;
        $failed = null;
        foreach (self::suggestionsFor(array_keys($versions)) as $id => $suggested) {
            if (($action === 'add_suggested') !== (bool) $suggested['Pieces']) {
                continue;
            }
            $result = $action === 'rest_not_needed'
                ? self::writeLineStatus($uid, $id, Court::REGALIA_NOT_NEEDED, (int) $versions[$id])
                : self::writeLine($uid, $id, (int) $versions[$id], static function (array $line) use ($uid, $suggested): ?array {
                    foreach ($suggested['Pieces'] as $piece) {
                        $refused = self::insertItem($uid, $line, ['piece' => $piece]);
                        if ($refused !== null) {
                            return $refused;
                        }
                    }

                    return null;
                });
            if ($result['Status'] === 0) {
                $changed++;
            } elseif ($result['Status'] !== 9) {
                $failed = $result;
            }
        }

        return $changed === 0 && $failed !== null ? $failed : ['Status' => 0, 'Changed' => $changed];
    }

    /**
     * Send an item to its maker: a job for six months that shows them the sizes
     * that piece uses, and a notice. $makerId and $piece are what the officer
     * was looking at; if either has changed, nothing is granted (9).
     *
     * An open or expired job for the same item, maker and piece is extended,
     * with no notice, and the latest sender becomes the one the maker writes to.
     *
     * Sent to oneself it is a self job (created_by = maker_id): on the sender's
     * work list, with no notice and no access. A later send by another officer
     * turns it into a real one. Sending to oneself never changes a job somebody
     * else gave.
     *
     * row_version is left alone, so a peer's unsaved notes do not go stale; the
     * heartbeat sees the job through courtStamp().
     *
     * @return array<string, mixed>
     */
    public static function send(int $uid, int $itemId, int $makerId, string $piece): array
    {
        $courtAwardId = self::lineOfItem($itemId);
        $recipient = self::recipientOf($courtAwardId);
        // One answer for "not yours to send" and "no such item".
        if ($recipient <= 0 || $uid === $recipient || !(self::isOfficerFor($uid, $recipient) || self::isCoordinatorFor($uid, $recipient))) {
            return self::refuse(3, 'An officer or regalia coordinator over this player can send this to the maker.');
        }
        $notify = false;
        $message = '';
        $result = self::lockedLine($courtAwardId, static function (array $line) use ($uid, $itemId, $makerId, $piece, $recipient, &$notify, &$message): array {
            $item = self::lineItems((int) $line['court_award_id'])[$itemId] ?? null;
            if ($item === null || (int) $item['maker_id'] !== $makerId || $item['piece'] !== $piece) {
                return self::refuse(9, 'This piece or its maker has changed. Look again before you send it.');
            }
            // Read under the recipient's lock: a conversion ends every open job, and
            // one slipped in after it would open again if the status were removed.
            $why = self::sendBlock(
                $recipient,
                (int) (self::mundaneRow($recipient)['is_legend'] ?? 1) !== 0,
                (string) $line['status'],
                $item,
                $makerId > 0 ? self::mundaneRow($makerId) : null
            );
            if ($why !== null) {
                return self::refuse(1, $why);
            }
            [$notify, $message] = self::storeJob($uid, $line, $item);

            return ['Status' => 0];
        });
        if ($result['Status'] !== 0) {
            return $result;
        }
        if ($notify) {
            self::notifyAssigned($recipient, $makerId, $piece, self::itemLabel($itemId), $courtAwardId);
        }

        return ['Status' => 0, 'Message' => $message, 'Regalia' => self::lineState($uid, $courtAwardId)];
    }

    /**
     * Why this piece cannot be sent to its maker, or null.
     *
     * @param array<string, mixed> $item maker_id, status, piece, label
     * @param array<string, mixed>|null $maker the maker's is_legend and standing
     */
    private static function sendBlock(int $recipient, bool $isLegend, string $lineStatus, array $item, ?array $maker): ?string
    {
        $makerId = (int) $item['maker_id'];

        return match (true) {
            $isLegend => 'This player is a Legend, so their sizes can no longer be shared.',
            $lineStatus === 'cancelled' => 'This award was skipped, so its regalia cannot be sent.',
            $makerId <= 0 => 'Choose a maker first.',
            $makerId === $recipient => 'The maker is the recipient, so there is nothing to send.',
            (int) $item['status'] === Court::REGALIA_COMPLETE => 'This piece is already complete.',
            (int) $item['status'] === Court::REGALIA_NOT_NEEDED => 'This piece is marked Not Needed.',
            $item['piece'] === 'other' && trim((string) $item['label']) === '' => 'Say what this piece is first.',
            default => self::makerRowRefusal($maker),
        };
    }

    /**
     * The write of send(), once everything is checked and the line is locked.
     *
     * @param array<string, mixed> $line
     * @param array<string, mixed> $item
     * @return array{bool, string} whether the maker should be told, and what to tell the sender
     */
    private static function storeJob(int $uid, array $line, array $item): array
    {
        $itemId = (int) $item['item_id'];
        $maker = (int) $item['maker_id'];
        $given = $own = null;
        foreach (self::rows(
            'SELECT assignment_id, created_by = maker_id AS own, expires_at > NOW() AS live FROM ' . DB_PREFIX . "regalia_assignment
             WHERE item_id = {$itemId} AND maker_id = {$maker} AND piece = " . self::quote((string) $item['piece']) . ' AND ended_at IS NULL
             ORDER BY expires_at'
        ) as $row) {
            if ((int) $row['own'] === 1) {
                $own = $row;
            } else {
                $given = $row;
            }
        }
        $self = $uid === $maker;
        if ($self && $given !== null && (int) $given['live'] === 1) {
            return [false, 'This is already on your work list.'];
        }
        if (!$self && $given !== null && $own !== null) {
            // The maker listed it themselves while the given job had run out.
            self::write('UPDATE ' . DB_PREFIX . "regalia_assignment SET ended_at = NOW(), ended_by = {$uid}, end_reason = 'removed' WHERE assignment_id = " . (int) $own['assignment_id']);
        }
        $row = $self ? $own : ($given ?? $own);
        if ($row !== null) {
            self::write(
                'UPDATE ' . DB_PREFIX . "regalia_assignment SET created_by = {$uid}, expires_at = NOW() + INTERVAL 6 MONTH
                 WHERE assignment_id = " . (int) $row['assignment_id']
            );
        } else {
            self::write(
                'INSERT INTO ' . DB_PREFIX . 'regalia_assignment
                 (mundane_id, maker_id, piece, court_award_id, item_id, created_by, created_at, expires_at)
                 VALUES (' . (int) $line['mundane_id'] . ", {$maker}, " . self::quote((string) $item['piece']) . ', ' . (int) $line['court_award_id']
                . ", {$itemId}, {$uid}, NOW(), NOW() + INTERVAL 6 MONTH)"
            );
        }
        if ($self) {
            return [false, 'On your work list.'];
        }
        $until = date('M j, Y', strtotime((string) self::rows('SELECT NOW() + INTERVAL 6 MONTH AS until')[0]['until']));

        return [
            $given === null,
            RegaliaCatalog::measuresFor([(string) $item['piece']])
                ? 'Sent. ' . self::personaOf($maker) . " can see these sizes until {$until}."
                : 'Sent. No sizes needed.',
        ];
    }

    /**
     * End every job on an item, expired ones included, as 'removed'. Needs the
     * same authority as send(). An item with none is left as it is.
     *
     * @return array<string, mixed>
     */
    public static function stopSharing(int $uid, int $itemId): array
    {
        $courtAwardId = self::lineOfItem($itemId);
        if (!self::maySend($uid, self::recipientOf($courtAwardId))) {
            return self::refuse(3, 'Only an officer or regalia coordinator over this player can stop sharing.');
        }
        self::write(
            'UPDATE ' . DB_PREFIX . "regalia_assignment SET ended_at = NOW(), ended_by = {$uid}, end_reason = 'removed'
             WHERE item_id = {$itemId} AND ended_at IS NULL"
        );

        return ['Status' => 0, 'Regalia' => self::lineState($uid, $courtAwardId)];
    }

    /**
     * Every piece the drop-down offers for this line: what the award suggests
     * first, then the common pieces, then the rest in catalog order. Readiness
     * only for a viewer who may send for the recipient.
     *
     * @return list<array{Piece: string, Label: string, Group: string, Suggested: bool, Common: bool, Readiness?: array<string, mixed>}>
     */
    public static function pieceOptions(int $viewer, int $courtAwardId): array
    {
        $suggested = self::suggestionsFor([$courtAwardId])[$courtAwardId] ?? ['Pieces' => [], 'Also' => []];
        $suggested = array_merge($suggested['Pieces'], $suggested['Also']);
        $recipient = self::recipientOf($courtAwardId);
        $sizes = self::maySend($viewer, $recipient) ? array_keys(self::sizesOnFile([$recipient])[$recipient] ?? []) : null;

        $common = array_keys(array_filter(RegaliaCatalog::PIECES, static fn (array $piece): bool => isset($piece['common'])));
        $options = [];
        foreach (array_unique(array_merge($suggested, $common, array_keys(RegaliaCatalog::PIECES))) as $key) {
            $piece = RegaliaCatalog::PIECES[$key];
            $options[] = [
                'Piece' => $key,
                'Label' => $piece['label'],
                'Group' => RegaliaCatalog::PIECE_GROUPS[$piece['group']],
                'Suggested' => in_array($key, $suggested, true),
                'Common' => isset($piece['common']),
            ] + ($sizes === null ? [] : ['Readiness' => self::readinessNames($key, $sizes)]);
        }

        return $options;
    }

    /**
     * What each line's award suggests, by the kind every award drop-down files
     * it under (RegaliaCatalog::defaultsFor()).
     *
     * @param list<int> $courtAwardIds
     * @return array<int, array{Pieces: list<string>, Also: list<string>}>
     */
    private static function suggestionsFor(array $courtAwardIds): array
    {
        $ids = self::ids($courtAwardIds);
        if (!$ids) {
            return [];
        }
        $suggested = [];
        foreach (self::rows(
            'SELECT ca.court_award_id, ca.kingdomaward_id, ka.award_id, a.name AS catalog_award_name, a.peerage,
                    COALESCE(ka.title_class, a.title_class, 0) AS title_class,
                    ' . Award::sqlEffectiveIsLadder('ka', 'a') . ' AS is_ladder, ' . Court::SQL_EFFECTIVE_IS_TITLE . ' AS is_title
             FROM ' . DB_PREFIX . 'court_award ca
             LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ca.kingdomaward_id
             LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id
             WHERE ca.court_award_id IN (' . implode(',', $ids) . ')
             ORDER BY ca.sort_order, ca.court_award_id'
        ) as $row) {
            $suggested[(int) $row['court_award_id']] = RegaliaCatalog::defaultsFor(Court::awardGroupFor((object) $row), (int) $row['award_id']);
        }

        return $suggested;
    }

    /**
     * The court hook, after lines were removed, skipped, cancelled or changed:
     * end the jobs they no longer justify, delete the items of lines that are
     * gone, and renew the mirror. Never reopens a job.
     *
     * @param list<int> $courtAwardIds
     */
    public static function syncLines(array $courtAwardIds): void
    {
        $ids = self::ids($courtAwardIds);
        if (!$ids) {
            return;
        }
        $in = implode(',', $ids);
        self::adoptColumns($ids);
        self::endStaleCourtAssignments("a.court_award_id IN ({$in})");
        self::write(
            'DELETE i FROM ' . DB_PREFIX . 'court_regalia_item i
             LEFT JOIN ' . DB_PREFIX . "court_award ca ON ca.court_award_id = i.court_award_id
             WHERE i.court_award_id IN ({$in}) AND ca.court_award_id IS NULL"
        );
        self::mirror($ids);
    }

    /**
     * Is $maker named on unfinished regalia for $recipient, on a court still to
     * come (dated today or later and not finished)?
     */
    public static function makesForUpcoming(int $maker, int $recipient): bool
    {
        if ($maker <= 0 || $recipient <= 0) {
            return false;
        }

        return (bool) self::rows(
            'SELECT 1 FROM ' . DB_PREFIX . 'court_regalia_item i
             JOIN ' . DB_PREFIX . 'court_award ca ON ca.court_award_id = i.court_award_id
             JOIN ' . DB_PREFIX . "court c ON c.court_id = ca.court_id
             WHERE i.maker_id = {$maker} AND ca.mundane_id = {$recipient}
               AND i.status NOT IN (" . Court::REGALIA_COMPLETE . ', ' . Court::REGALIA_NOT_NEEDED . ")
               AND ca.status <> 'cancelled' AND c.status <> 'complete' AND c.court_date >= CURDATE()
             LIMIT 1"
        );
    }

    /** Drop a line's items and end their jobs: a skipped line added again starts clean. */
    public static function forgetItems(int $courtAwardId): void
    {
        self::write('DELETE FROM ' . DB_PREFIX . "court_regalia_item WHERE court_award_id = {$courtAwardId}");
        self::endStaleCourtAssignments("a.court_award_id = {$courtAwardId}");
    }

    /**
     * Carry a line's regalia to the same award on a later court. A skipped line
     * keeps its pieces and the new line gets copies, without jobs. From any other
     * line the pieces and their jobs move, so none is listed or sent twice. A
     * line with no pieces passes on "Not Needed". Does nothing unless both lines
     * are for the same player and the target says nothing about regalia yet. A
     * maker who is now a Legend is left off.
     */
    public static function copyItems(int $fromCourtAwardId, int $toCourtAwardId): void
    {
        $recipient = self::recipientOf($fromCourtAwardId);
        if ($recipient <= 0 || $fromCourtAwardId === $toCourtAwardId) {
            return;
        }
        $result = self::lockedLine($toCourtAwardId, static function (array $line) use ($recipient, $fromCourtAwardId, $toCourtAwardId): array {
            if ((int) $line['mundane_id'] !== $recipient || (int) $line['regalia_status'] !== 0 || (int) $line['regalia_maker_id'] > 0
                || self::lineItems($toCourtAwardId)) {
                return ['Status' => 0];
            }
            $from = self::lockLine($fromCourtAwardId);
            if ($from === null) {
                return ['Status' => 0];
            }
            if (!self::lineItems($fromCourtAwardId)) {
                if ((int) $from['regalia_status'] === Court::REGALIA_NOT_NEEDED) {
                    self::write('UPDATE ' . DB_PREFIX . 'court_award SET regalia_status = ' . Court::REGALIA_NOT_NEEDED
                        . ", row_version = row_version + 1 WHERE court_award_id = {$toCourtAwardId}");
                }

                return ['Status' => 0];
            }
            $legendMaker = DB_PREFIX . 'court_regalia_item i JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = i.maker_id AND m.is_legend = 1';
            if ($from['status'] === 'cancelled') {
                self::write(
                    'INSERT INTO ' . DB_PREFIX . 'court_regalia_item (court_award_id, piece, label, maker_id, status, notes, sort_order, created_by)
                     SELECT ' . $toCourtAwardId . ', piece, label, maker_id, status, notes, sort_order, created_by
                     FROM ' . DB_PREFIX . "court_regalia_item WHERE court_award_id = {$fromCourtAwardId} ORDER BY sort_order, item_id"
                );
            } else {
                foreach (['court_regalia_item', 'regalia_assignment'] as $table) {
                    self::write('UPDATE ' . DB_PREFIX . "{$table} SET court_award_id = {$toCourtAwardId} WHERE court_award_id = {$fromCourtAwardId}");
                }
                self::mirror([$fromCourtAwardId], 0);
            }
            self::write(
                "UPDATE {$legendMaker}
                 SET i.maker_id = 0, i.status = IF(i.status = " . Court::REGALIA_ASSIGNED . ', ' . Court::REGALIA_PENDING . ", i.status)
                 WHERE i.court_award_id = {$toCourtAwardId}"
            );
            self::endStaleCourtAssignments("a.court_award_id = {$toCourtAwardId}");
            self::mirror([$toCourtAwardId], 0);

            return ['Status' => 0];
        });
        if ($result['Status'] !== 0) {
            throw new RuntimeException('regalia not copied');
        }
    }

    /**
     * Who made what, for lines already held: items with a maker. No notes and no
     * status, so it is fit for a public page.
     *
     * @param list<int> $courtAwardIds
     * @return array<int, list<array{Name: string, MakerId: int, Maker: string}>> lines with a credit only
     */
    public static function credits(array $courtAwardIds): array
    {
        $ids = self::ids($courtAwardIds);
        if (!$ids) {
            return [];
        }
        $credits = [];
        foreach (self::asUtf8mb4(static fn (): array => self::rows(
            'SELECT i.court_award_id, i.piece, i.label, i.maker_id, m.persona
             FROM ' . DB_PREFIX . 'court_regalia_item i
             JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = i.maker_id
             WHERE i.court_award_id IN (' . implode(',', $ids) . ') AND i.maker_id > 0 AND i.status <> ' . Court::REGALIA_NOT_NEEDED . '
             ORDER BY i.sort_order, i.item_id'
        )) as $row) {
            $credits[(int) $row['court_award_id']][] = [
                'Name' => RegaliaCatalog::pieceName((string) $row['piece'], (string) $row['label']),
                'MakerId' => (int) $row['maker_id'],
                'Maker' => (string) $row['persona'],
            ];
        }

        return $credits;
    }

    /**
     * A stamp that moves when a job on this court is sent, extended, ended or
     * expires. Item edits show through row_version instead.
     */
    public static function courtStamp(int $courtId): string
    {
        $row = self::rows(
            'SELECT COUNT(*) AS n, COALESCE(SUM(a.assignment_id), 0) AS ids, COALESCE(SUM(a.created_by), 0) AS senders,
                    COALESCE(SUM(a.ended_at IS NULL AND a.expires_at > NOW()), 0) AS live, COALESCE(SUM(UNIX_TIMESTAMP(a.expires_at)), 0) AS expires
             FROM ' . DB_PREFIX . 'regalia_assignment a
             JOIN ' . DB_PREFIX . "court_award ca ON ca.court_award_id = a.court_award_id
             WHERE ca.court_id = {$courtId}"
        )[0];

        return implode(':', array_map('strval', $row));
    }

    /** The court an item is on, or 0 when there is no such item. */
    public static function courtIdOfItem(int $itemId): int
    {
        return (int) (self::rows(
            'SELECT ca.court_id FROM ' . DB_PREFIX . 'court_regalia_item i
             JOIN ' . DB_PREFIX . 'court_award ca ON ca.court_award_id = i.court_award_id WHERE i.item_id = ' . $itemId
        )[0]['court_id'] ?? 0);
    }

    /**
     * Take the maker off these items for a player who became a Legend, inside
     * Legend::convert()'s transaction. An Assigned piece needs a maker again. The
     * caller ends the jobs. An item given to another maker meanwhile keeps them.
     *
     * @param list<int> $itemIds
     */
    public static function clearMakers(array $itemIds, int $makerId): void
    {
        $ids = self::ids($itemIds);
        if ($ids) {
            self::dropMakers("maker_id = {$makerId} AND item_id IN (" . implode(',', $ids) . ')');
        }
    }

    /**
     * The item half of Regalia::moveRows(). Credits and authorship move to the
     * survivor. Where that makes them their own maker the credit goes, except on
     * a given line, which records who made it.
     */
    protected static function moveItems(int $from, int $to): void
    {
        $items = DB_PREFIX . 'court_regalia_item';
        $lines = array_column(self::rows("SELECT DISTINCT court_award_id FROM {$items} WHERE maker_id = {$from}"), 'court_award_id');
        self::write("UPDATE {$items} SET maker_id = {$to} WHERE maker_id = {$from}");
        self::write("UPDATE {$items} SET created_by = {$to} WHERE created_by = {$from}");
        self::mirror($lines, 0);
        self::dropMakers(
            "maker_id = {$to} AND court_award_id IN (SELECT court_award_id FROM " . DB_PREFIX . "court_award
              WHERE mundane_id IN ({$from}, {$to}) AND status <> 'given')"
        );
    }

    /** Clear the maker of the items matching a trusted condition, and renew their lines. */
    private static function dropMakers(string $where): void
    {
        $items = DB_PREFIX . 'court_regalia_item';
        $lines = array_column(self::rows("SELECT DISTINCT court_award_id FROM {$items} WHERE {$where}"), 'court_award_id');
        if ($lines) {
            self::write(
                "UPDATE {$items} SET status = IF(status = " . Court::REGALIA_ASSIGNED . ', ' . Court::REGALIA_PENDING . ", status), maker_id = 0 WHERE {$where}"
            );
            self::mirror($lines, 0);
        }
    }

    /**
     * What a maker's own action does to their job's item. Inside the action's
     * transaction, with the line locked.
     *
     * @param array<string, mixed> $job
     * @param string $sets a trusted SET list
     */
    protected static function changeJobItem(int $uid, array $job, string $sets): void
    {
        $courtAwardId = (int) $job['court_award_id'];
        self::write('UPDATE ' . DB_PREFIX . "court_regalia_item SET {$sets} WHERE item_id = " . (int) $job['item_id']);
        self::endStaleCourtAssignments("a.court_award_id = {$courtAwardId}", $uid);
        self::mirror([$courtAwardId], 0);
    }

    /**
     * Lock a line. The caller already holds its recipient's row, always first.
     *
     * @return array<string, mixed>|null
     */
    protected static function lockLine(int $courtAwardId): ?array
    {
        return self::rows(
            'SELECT court_award_id, court_id, mundane_id, status, row_version, regalia_status, IFNULL(regalia_maker_id, 0) AS regalia_maker_id
             FROM ' . DB_PREFIX . "court_award WHERE court_award_id = {$courtAwardId} FOR UPDATE"
        )[0] ?? null;
    }

    /**
     * Run $work in a transaction holding the recipient's row, then the line's.
     * No plain read may come before the locks: it would pin an older snapshot.
     *
     * @param callable(array<string, mixed>): array $work
     * @return array<string, mixed>
     */
    private static function lockedLine(int $courtAwardId, callable $work): array
    {
        $recipient = self::recipientOf($courtAwardId);
        if ($recipient <= 0) {
            return self::changed();
        }

        return self::transaction($recipient, static fn (): array => self::asUtf8mb4(static function () use ($courtAwardId, $recipient, $work): array {
            $line = self::lockLine($courtAwardId);
            if ($line === null) {
                return self::changed();
            }
            if ((int) $line['mundane_id'] !== $recipient) {
                throw new RuntimeException('court line recipient changed');
            }

            return $work($line);
        }));
    }

    /**
     * Every item write: lock the line, refuse a stale $rowVersion (9), take in
     * regalia that old code left in the columns, make the change, end the jobs
     * it no longer justifies, renew the mirror and add 1 to row_version.
     *
     * @param callable(array<string, mixed>): ?array $change null, or a refusal
     * @param int $emptyStatus the line's status if it is left with no items
     * @return array{Status: int, Error?: string, RowVersion?: int, RecipientId?: int}
     */
    private static function writeLine(int $uid, int $courtAwardId, ?int $rowVersion, callable $change, int $emptyStatus = 0): array
    {
        return self::lockedLine($courtAwardId, static function (array $line) use ($uid, $courtAwardId, $rowVersion, $change, $emptyStatus): array {
            if ($rowVersion !== null && (int) $line['row_version'] !== $rowVersion) {
                return self::changed();
            }
            self::adoptLegacy($line);
            $refused = $change($line);
            if ($refused !== null) {
                return $refused;
            }
            self::endStaleCourtAssignments("a.court_award_id = {$courtAwardId}", $uid);
            if ($rowVersion === null) {
                // Text changes nothing the mirror holds; `modified` tells open pages.
                self::write('UPDATE ' . DB_PREFIX . "court_award SET modified = NOW() WHERE court_award_id = {$courtAwardId}");
            } else {
                self::mirror([$courtAwardId], $emptyStatus);
            }

            return ['Status' => 0, 'RowVersion' => ($rowVersion ?? (int) $line['row_version']) + ($rowVersion === null ? 0 : 1), 'RecipientId' => (int) $line['mundane_id']];
        });
    }

    /**
     * A write's result as the reply every item write gives.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function answer(int $uid, int $courtAwardId, array $result, string $message = ''): array
    {
        return $result['Status'] !== 0 ? $result : [
            'Status' => 0,
            'RowVersion' => $result['RowVersion'],
            'Message' => $message,
            'Regalia' => self::lineState($uid, $courtAwardId),
        ];
    }

    /**
     * Take in what old code wrote to the columns while a deploy was under way, as
     * the backfill does, or the mirror would erase it. A line with one item: its
     * maker and status follow the columns, which new code keeps equal. A line with
     * no items whose columns name a maker or progress: that becomes an unnamed item.
     */
    private static function adoptLegacy(array $line): void
    {
        self::adoptColumns([(int) $line['court_award_id']]);
        $status = (int) $line['regalia_status'];
        $maker = (int) $line['regalia_maker_id'];
        if (($maker > 0 || !in_array($status, [Court::REGALIA_PENDING, Court::REGALIA_NOT_NEEDED], true))
            && !self::lineItems((int) $line['court_award_id'])) {
            self::write(
                'INSERT INTO ' . DB_PREFIX . 'court_regalia_item (court_award_id, piece, maker_id, status, sort_order)
                 VALUES (' . (int) $line['court_award_id'] . ", 'other', {$maker}, {$status}, 1)"
            );
        }
    }

    /**
     * The single-item half of adoptLegacy(), and step 1 of the backfill.
     *
     * @param list<int> $courtAwardIds
     */
    private static function adoptColumns(array $courtAwardIds): void
    {
        $items = DB_PREFIX . 'court_regalia_item';
        $stale = self::ids(array_column(self::rows(
            "SELECT MAX(i.item_id) AS item_id FROM {$items} i
             JOIN " . DB_PREFIX . 'court_award ca ON ca.court_award_id = i.court_award_id
             WHERE i.court_award_id IN (' . implode(',', self::ids($courtAwardIds)) . ')
             GROUP BY i.court_award_id, ca.regalia_maker_id, ca.regalia_status
             HAVING COUNT(*) = 1 AND (MAX(i.maker_id) <> IFNULL(ca.regalia_maker_id, 0) OR MAX(i.status) <> ca.regalia_status)'
        ), 'item_id'));
        if ($stale) {
            self::write(
                "UPDATE {$items} i JOIN " . DB_PREFIX . 'court_award ca ON ca.court_award_id = i.court_award_id
                 SET i.maker_id = IFNULL(ca.regalia_maker_id, 0), i.status = ca.regalia_status
                 WHERE i.item_id IN (' . implode(',', $stale) . ')'
            );
        }
    }

    /**
     * Put one item at the end of a locked line, or say why not.
     *
     * @param array<string, mixed> $line
     * @param array<string, mixed> $new from cleanItem()
     */
    private static function insertItem(int $uid, array $line, array $new): ?array
    {
        $items = self::lineItems((int) $line['court_award_id']);
        if (count($items) >= self::MAX_ITEMS) {
            return self::refuse(1, 'An award can have at most ' . self::MAX_ITEMS . ' pieces of regalia.');
        }
        $maker = (int) ($new['maker_id'] ?? 0);
        $why = self::creditRefusal($line, $maker);
        if ($why !== null) {
            return self::refuse(1, $why);
        }
        $label = $new['piece'] === 'other' ? (string) ($new['label'] ?? '') : '';
        self::write(
            'INSERT INTO ' . DB_PREFIX . 'court_regalia_item (court_award_id, piece, label, maker_id, status, notes, sort_order, created_by)
             VALUES (' . (int) $line['court_award_id'] . ', ' . self::quote((string) $new['piece']) . ', ' . self::quote($label) . ", {$maker}, "
            . ($maker > 0 ? Court::REGALIA_ASSIGNED : Court::REGALIA_PENDING) . ', ' . self::quote((string) ($new['notes'] ?? '')) . ', '
            . (max([0, ...array_map('intval', array_column($items, 'sort_order'))]) + 1) . ", {$uid})"
        );

        return null;
    }

    /**
     * Why $makerId cannot be credited on this line, or null. A Legend may be the
     * maker only on a court dated before today, as with who gave the award.
     *
     * @param array<string, mixed> $line
     */
    private static function creditRefusal(array $line, int $makerId): ?string
    {
        if ($makerId === 0) {
            return null;
        }
        $maker = self::mundaneRow($makerId);
        if ($maker === null) {
            return 'That player could not be found.';
        }
        if ((int) $maker['is_legend'] === 0) {
            return null;
        }
        $date = (string) (self::rows('SELECT court_date FROM ' . DB_PREFIX . 'court WHERE court_id = ' . (int) $line['court_id'])[0]['court_date'] ?? '');

        return $date > '0000-00-00' && $date < date('Y-m-d') ? null : 'That player is a Legend, so they can be named only on a court already held.';
    }

    /**
     * The posted keys of an item as columns, or 'Error'.
     *
     * @param array<string, mixed> $input
     * @return array{Error?: string, piece?: string, label?: string, notes?: string, maker_id?: int, status?: int}
     */
    private static function cleanItem(array $input): array
    {
        $new = [];
        foreach ($input as $key => $value) {
            switch ($key) {
                case 'Piece':
                    if (!is_string($value) || !isset(RegaliaCatalog::PIECES[$value])) {
                        return ['Error' => 'Please choose a piece.'];
                    }
                    $new['piece'] = $value;
                    break;
                case 'Label':
                case 'Notes':
                    $text = self::cleanText($value, $key === 'Label' ? self::MAX_LABEL_CHARS : self::MAX_TEXT_CHARS);
                    if ($text === null) {
                        return ['Error' => 'The name or note is too long.'];
                    }
                    $new[strtolower($key)] = $text;
                    break;
                case 'MakerId':
                    if (!is_int($value) && (!is_string($value) || !preg_match('/^\d*$/', $value))) {
                        return ['Error' => 'That player could not be found.'];
                    }
                    $new['maker_id'] = max(0, (int) $value);
                    break;
                case 'Status':
                    if (!is_numeric($value) || !in_array((int) $value, self::STATUSES, true)) {
                        return ['Error' => 'Please choose a status.'];
                    }
                    $new['status'] = (int) $value;
                    break;
                default:
                    return ['Error' => 'That cannot be changed here.'];
            }
        }

        return $new;
    }

    /**
     * Renew regalia_status and regalia_maker_id from the items, and bump
     * row_version. The status is the least advanced item's, Not Needed ones
     * aside; the maker is the first one named.
     *
     * $emptyStatus is the status of a line with no items. Null is the court
     * hook's way: lines with no items keep their columns, which old code may
     * have written, and a mirror already right is not touched.
     *
     * @param list<int|string> $courtAwardIds
     */
    private static function mirror(array $courtAwardIds, ?int $emptyStatus = null): void
    {
        $ids = self::ids($courtAwardIds);
        if (!$ids) {
            return;
        }
        $in = implode(',', $ids);
        [$pending, $assigned, $inProgress, $complete, $notNeeded] = self::STATUSES;
        self::write(
            'UPDATE ' . DB_PREFIX . "court_award ca
             LEFT JOIN (
                 SELECT court_award_id,
                        CASE WHEN SUM(status <> {$notNeeded}) = 0 THEN {$notNeeded}
                             WHEN SUM(status = {$pending}) > 0 THEN {$pending}
                             WHEN SUM(status = {$assigned}) > 0 THEN {$assigned}
                             WHEN SUM(status = {$inProgress}) > 0 THEN {$inProgress}
                             ELSE {$complete} END AS status,
                        CAST(SUBSTRING_INDEX(GROUP_CONCAT(NULLIF(maker_id, 0) ORDER BY sort_order, item_id), ',', 1) AS UNSIGNED) AS maker_id
                 FROM " . DB_PREFIX . "court_regalia_item WHERE court_award_id IN ({$in}) GROUP BY court_award_id
             ) i ON i.court_award_id = ca.court_award_id
             SET ca.regalia_status = IFNULL(i.status, " . (int) $emptyStatus . "), ca.regalia_maker_id = i.maker_id, ca.row_version = ca.row_version + 1
             WHERE ca.court_award_id IN ({$in})"
            . ($emptyStatus !== null ? '' : ' AND i.court_award_id IS NOT NULL AND NOT (ca.regalia_status = i.status AND ca.regalia_maker_id <=> i.maker_id)')
        );
    }

    /**
     * A locked line's items by id, in order, as they are now and not as the
     * transaction's snapshot has them.
     *
     * Locked by primary key. FOR UPDATE on court_award_id would lock the gap where
     * a new item goes, so two officers each adding a first piece to different
     * lines would deadlock.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function lineItems(int $courtAwardId): array
    {
        $ids = self::ids(array_column(self::rows(
            'SELECT item_id FROM ' . DB_PREFIX . "court_regalia_item WHERE court_award_id = {$courtAwardId}"
        ), 'item_id'));

        return !$ids ? [] : array_column(self::rows(
            'SELECT item_id, piece, label, maker_id, status, notes, sort_order FROM ' . DB_PREFIX . 'court_regalia_item FORCE INDEX (PRIMARY)
             WHERE item_id IN (' . implode(',', $ids) . ') ORDER BY sort_order, item_id FOR UPDATE'
        ), null, 'item_id');
    }

    /** The line an item is on, or 0. */
    private static function lineOfItem(int $itemId): int
    {
        return (int) (self::rows('SELECT court_award_id FROM ' . DB_PREFIX . 'court_regalia_item WHERE item_id = ' . $itemId)[0]['court_award_id'] ?? 0);
    }

    private static function itemLabel(int $itemId): string
    {
        return self::asUtf8mb4(static fn (): string => (string) (self::rows('SELECT label FROM ' . DB_PREFIX . 'court_regalia_item WHERE item_id = ' . $itemId)[0]['label'] ?? ''));
    }

    /** Whose award a line is, or 0. */
    private static function recipientOf(int $courtAwardId): int
    {
        return (int) (self::rows('SELECT mundane_id FROM ' . DB_PREFIX . 'court_award WHERE court_award_id = ' . $courtAwardId)[0]['mundane_id'] ?? 0);
    }

    /** @return array{Status: int, Error: string} */
    private static function changed(): array
    {
        return self::refuse(9, 'This row changed. Reload and try again.');
    }
}
