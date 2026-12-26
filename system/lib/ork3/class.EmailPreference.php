<?php

/**
 * What email exists, and which of it a player still wants.
 *
 * Essential mail (password resets, sign-in codes, the welcome) ignores preferences and cannot
 * be unsubscribed from. Everything else is optional: it starts on, and each type
 * can be turned off on its own. Emails written in the Email Designer are added to
 * TYPES from there. MailQueue refuses a type that is in neither.
 */
class EmailPreference
{
    /** The opt-out that covers every optional type, including ones added later. */
    public const ALL = '*';

    public const ESSENTIAL_NOTICE = 'This is an essential message about your ORK account. '
        . 'It is sent whatever your email preferences are, and can\'t be unsubscribed from.';

    /**
     * label and detail are shown in Email Preferences and on the unsubscribe page;
     * reason completes "You received this because ..." at the foot of the message.
     * notice replaces ESSENTIAL_NOTICE there.
     */
    private const TYPES = [
        'password_reset' => [
            'essential' => true,
            'label'     => 'Password resets',
            'detail'    => 'Sent when someone asks to reset your password.',
        ],
        'sign_in_code' => [
            'essential' => true,
            'label'     => 'Verification codes',
            'detail'    => 'Sent when you link your ORK record to Amtgard Sign-In.',
        ],
        'welcome' => [
            'essential' => true,
            'label'     => 'Welcome email',
            'detail'    => 'Sent once, when your account is created.',
            'notice'    => 'This is a one-time essential message confirming your new ORK account, so there is '
                . 'nothing to unsubscribe from. If you didn\'t register, you can ignore it.',
        ],
        'rec_granted' => [
            'essential' => false,
            'label'     => 'Your recommendation was granted',
            'detail'    => 'When someone receives an award you recommended them for.',
            'reason'    => 'you recommended this award on the ORK',
        ],
        'second_granted' => [
            'essential' => false,
            'label'     => 'A recommendation you seconded was granted',
            'detail'    => 'When someone receives an award you supported.',
            'reason'    => 'you seconded this recommendation on the ORK',
        ],
        // One for every newsletter, and one for every announcement, or turning one off would not stop the next.
        'newsletter' => [
            'essential' => false,
            'label'     => 'Newsletters',
            'detail'    => 'News from around Amtgard.',
            'reason'    => 'you have an account on the ORK',
        ],
        'announcement' => [
            'essential' => false,
            'label'     => 'Announcements and promotions',
            'detail'    => 'Events, offers and other announcements from Amtgard.',
            'reason'    => 'you have an account on the ORK',
        ],
    ];

    private $db;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    public static function Known(string $type): bool
    {
        return self::type($type) !== null;
    }

    public static function Essential(string $type): bool
    {
        return (self::BuiltIn($type) ?? self::type($type))['essential'] ?? false;
    }

    /** @return array<string, mixed>|null one entry of TYPES */
    public static function BuiltIn(string $type): ?array
    {
        return self::TYPES[$type] ?? null;
    }

    /** @return array<string, mixed>|null one entry of TYPES, or an email from the designer */
    private static function type(string $type): ?array
    {
        return self::BuiltIn($type) ?? Ork3::$Lib->emaildesign->Types()[$type] ?? null;
    }

    /**
     * Every kind of email there is, turned on or not.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function Every(): array
    {
        return self::TYPES + Ork3::$Lib->emaildesign->Types();
    }

    /**
     * The kinds of email players are told about. One that is turned off is left out.
     *
     * @param int $kingdomId also leave out what this kingdom has turned off
     *
     * @return array<string, array{label: string, detail: string}>
     */
    public static function Listed(bool $essential, int $kingdomId = 0): array
    {
        return array_filter(
            self::Every(),
            static fn (array $t, string $type): bool => $t['essential'] === $essential && Ork3::$Lib->emailswitch->On($type, $kingdomId),
            ARRAY_FILTER_USE_BOTH
        );
    }

    /** Listed(), for one player. */
    public function ListedFor(int $mundaneId, bool $essential): array
    {
        return self::Listed($essential, $this->kingdomOf($mundaneId));
    }

    /**
     * The optional email a player would get if their kingdom had not turned it off.
     *
     * @return list<string> labels
     */
    public function KingdomOff(int $mundaneId): array
    {
        return array_column(array_diff_key(self::Listed(false), $this->ListedFor($mundaneId, false)), 'label');
    }

    private function kingdomOf(int $mundaneId): int
    {
        $this->db->Clear();
        $row = $this->db->DataSet('SELECT kingdom_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $mundaneId);
        $kingdomId = $row && $row->Next() ? (int) $row->kingdom_id : 0;
        $this->db->Clear();

        return $kingdomId;
    }

    /** Whether a player may be sent this type. */
    public function Allows(int $mundaneId, string $type): bool
    {
        return $this->WhyNot($mundaneId, $type) === '';
    }

    /**
     * Why a player may not be sent this type, or ''. When their choices cannot be
     * read, optional mail is not sent.
     */
    public function WhyNot(int $mundaneId, string $type): string
    {
        $known = self::type($type);
        if ($known === null) {
            return 'there is no such email';
        }
        $kingdomId = $this->kingdomOf($mundaneId);
        if (!Ork3::$Lib->emailswitch->On($type, $kingdomId)) {
            return Ork3::$Lib->emailswitch->On($type) ? 'their kingdom has turned this email off' : 'this email is turned off';
        }
        if ($known['essential']) {
            return '';
        }
        $off = $this->optOuts($mundaneId);

        return match (true) {
            $off === null => 'the player\'s choices could not be read',
            in_array($type, $off, true) || in_array(self::ALL, $off, true) => 'the player has turned this email off',
            default => '',
        };
    }

    /**
     * A player's choices, for the Email Preferences window. A type's own choice is
     * kept while everything is off, so turning email back on restores it.
     *
     * @return array{All: bool, Types: array<string, bool>}|null null when they cannot be read
     */
    public function Get(int $mundaneId): ?array
    {
        $off = $this->optOuts($mundaneId);
        if ($off === null) {
            return null;
        }
        $types = [];
        foreach (array_keys($this->ListedFor($mundaneId, false)) as $type) {
            $types[$type] = !in_array($type, $off, true);
        }

        return ['All' => !in_array(self::ALL, $off, true), 'Types' => $types];
    }

    /**
     * Store a player's own choices.
     *
     * @param bool         $all false turns off every optional type, present and future
     * @param list<string> $on  the optional types left on
     * @param list<string>|null $shown the types they were choosing between; others keep their setting. null = every listed one
     */
    public function Save(int $mundaneId, bool $all, array $on, ?array $shown = null): bool
    {
        if ($mundaneId <= 0) {
            return false;
        }
        $ok = $this->set($mundaneId, self::ALL, $all, 'profile');
        foreach ($shown ?? array_keys(self::Listed(false)) as $type) {
            if (!self::Known($type) || self::Essential($type)) {
                continue;
            }
            $ok = $this->set($mundaneId, $type, in_array($type, $on, true), 'profile') && $ok;
        }

        return $ok;
    }

    /**
     * Turn off one type, or everything optional, from an unsubscribe link.
     *
     * @param string $type an optional type, or EmailPreference::ALL
     */
    public function Unsubscribe(string $token, string $type): bool
    {
        $mundaneId = $this->playerFor($token);
        if ($mundaneId === 0 || ($type !== self::ALL && (!self::Known($type) || self::Essential($type)))) {
            return false;
        }

        return $this->set($mundaneId, $type, false, 'unsubscribe');
    }

    /**
     * What an unsubscribe link is for, or null when it is not valid.
     *
     * @return array{MundaneId: int, Persona: string, Type: string, Label: string, All: bool, On: bool}|null
     */
    public function Describe(string $token, string $type): ?array
    {
        $mundaneId = $this->playerFor($token);
        if ($mundaneId === 0) {
            return null;
        }
        $off = $this->optOuts($mundaneId);
        $this->db->Clear();
        $row = $this->db->DataSet('SELECT persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $mundaneId);
        if ($off === null || !$row || !$row->Next()) {
            return null;
        }
        // A type that has since been retired leaves only "all optional email" to offer. One that is
        // turned off for now is still offered, since it may be turned back on.
        $type = self::Known($type) && !self::Essential($type) ? $type : '';

        return [
            'MundaneId' => $mundaneId,
            'Persona'   => (string) $row->persona,
            'Type'      => $type,
            'Label'     => $type === '' ? '' : (string) (self::type($type)['label'] ?? ''),
            'All'       => !in_array(self::ALL, $off, true),
            'On'        => $type !== '' && !in_array($type, $off, true),
        ];
    }

    /**
     * The foot of a queued message, and the address for its List-Unsubscribe header.
     *
     * @return array{html: string, text: string, url: string}|null null when an optional message
     *         would go out with no way to unsubscribe
     */
    public function Footer(int $mundaneId, string $type): ?array
    {
        $known = self::type($type);
        if ($known === null) {
            return null;
        }
        if ($known['essential']) {
            $notice = $known['notice'] ?? self::ESSENTIAL_NOTICE;

            return ['html' => self::EssentialHtml($notice), 'text' => self::EssentialText($notice), 'url' => ''];
        }
        $token = $this->tokenFor($mundaneId);
        if ($token === '' || !defined('UIR')) {
            return null;
        }

        return self::OptionalFooter(
            $known['reason'],
            UIR . 'Unsubscribe/index/' . $token . '/' . $type,
            UIR . 'Player/profile/' . $mundaneId . '&email_preferences=1',
            EmailMoment::ALL[$type]['mailing'] ?? false ? EmailMailing::POSTAL_ADDRESS : ''
        );
    }

    /**
     * @param string $postal the sender's postal address, for a mailing
     *
     * @return array{html: string, text: string, url: string}
     */
    public static function OptionalFooter(string $reason, string $url, string $prefs, string $postal = ''): array
    {
        $reason = 'You received this because ' . $reason . '.';

        return [
            'html' => self::wrap(
                htmlspecialchars($reason) . '<br><a href="' . htmlspecialchars($url) . '">Unsubscribe</a> | '
                . '<a href="' . htmlspecialchars($prefs) . '">Email preferences</a>'
                . ($postal === '' ? '' : '<br>' . htmlspecialchars($postal))
            ),
            'text' => "\n\n--\n" . $reason . "\nUnsubscribe: " . $url . "\nEmail preferences: " . $prefs . "\n" . ($postal === '' ? '' : $postal . "\n"),
            'url'  => $url,
        ];
    }

    public static function EssentialHtml(string $notice = self::ESSENTIAL_NOTICE): string
    {
        return self::wrap(htmlspecialchars($notice));
    }

    public static function EssentialText(string $notice = self::ESSENTIAL_NOTICE): string
    {
        return "\n\n--\n" . $notice . "\n";
    }

    /**
     * Follow a player merge. Off wins: anything either record turned off stays off,
     * and links in mail already sent to the old record keep working.
     */
    public function Merge(int $fromId, int $toId): void
    {
        foreach ([
            'UPDATE IGNORE ' . DB_PREFIX . 'email_optout SET mundane_id = ' . $toId . ' WHERE mundane_id = ' . $fromId,
            'DELETE FROM ' . DB_PREFIX . 'email_optout WHERE mundane_id = ' . $fromId,
            'UPDATE ' . DB_PREFIX . 'email_unsubscribe SET mundane_id = ' . $toId . ' WHERE mundane_id = ' . $fromId,
        ] as $sql) {
            $this->db->Clear();
            $this->db->Execute($sql);
        }
    }

    private static function wrap(string $html): string
    {
        return '<hr style="border:0;border-top:1px solid #ddd;margin:24px 0 12px">'
            . '<p style="font-family:Helvetica,Arial,sans-serif;font-size:12px;line-height:18px;color:#666">' . $html . '</p>';
    }

    /** @return list<string>|null null when they cannot be read */
    private function optOuts(int $mundaneId): ?array
    {
        $this->db->Clear();
        // The aggregate always returns a row, so no row means the query failed.
        $row = $this->db->DataSet(
            'SELECT COUNT(*) AS n, GROUP_CONCAT(type) AS types FROM ' . DB_PREFIX . 'email_optout WHERE mundane_id = ' . $mundaneId
        );
        if (!$row || !$row->Next() || $row->n === null) {
            return null;
        }

        return (int) $row->n === 0 ? [] : explode(',', (string) $row->types);
    }

    private function set(int $mundaneId, string $type, bool $on, string $source): bool
    {
        $this->db->Clear();
        $this->db->mundane_id = $mundaneId;
        $this->db->type = $type;
        if ($on) {
            $sql = 'DELETE FROM ' . DB_PREFIX . 'email_optout WHERE mundane_id = :mundane_id AND type = :type';
        } else {
            $this->db->source = $source;
            // An existing row keeps its date: that is when they turned it off.
            $sql = 'INSERT INTO ' . DB_PREFIX . 'email_optout (mundane_id, type, source, created_at)'
                . ' VALUES (:mundane_id, :type, :source, NOW()) ON DUPLICATE KEY UPDATE type = VALUES(type)';
        }
        $ok = $this->db->ExecuteChecked($sql);
        $this->db->Clear();

        return $ok;
    }

    private function playerFor(string $token): int
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            return 0;
        }
        $this->db->Clear();
        $row = $this->db->DataSet('SELECT mundane_id FROM ' . DB_PREFIX . "email_unsubscribe WHERE token = '" . $token . "'");

        return $row && $row->Next() ? (int) $row->mundane_id : 0;
    }

    private function tokenFor(int $mundaneId): string
    {
        $this->db->Clear();
        $row = $this->db->DataSet(
            'SELECT token FROM ' . DB_PREFIX . 'email_unsubscribe WHERE mundane_id = ' . $mundaneId . ' ORDER BY created_at LIMIT 1'
        );
        if ($row && $row->Next()) {
            return (string) $row->token;
        }
        $token = bin2hex(random_bytes(16));
        $this->db->Clear();

        return $this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . "email_unsubscribe (token, mundane_id, created_at) VALUES ('" . $token . "', " . $mundaneId . ', NOW())'
        ) ? $token : '';
    }
}
