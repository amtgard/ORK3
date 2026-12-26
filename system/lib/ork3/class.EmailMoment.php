<?php

/**
 * What an email can be about: when it goes out, and what it can say that is
 * particular to it. The Email Designer builds its menus, checks and samples
 * from this, so a new kind of email needs:
 *
 *  1. an entry in ALL, and
 *  2. a call to PlayerEmails::Notify() where it happens, with the entry's tags and lists.
 *
 * Plus, for one that comes with the ORK, a design in EmailDesignDefaults and its
 * wording for players in EmailPreference::TYPES.
 */
class EmailMoment
{
    /**
     * label    when it is sent, in the editor
     * who      who gets it, asked for confirmation before publishing
     * custom   admins may write their own emails for it, not only edit the one that comes with the ORK
     * days     the label of its number of days, when it has one
     * mailing  sent to a group an admin chooses (EmailMailing), as the type of the same name in EmailPreference::TYPES
     * account  sent to an address, not a player, so nothing about the player is known
     * tags     name => [label, sample]
     * links    name => [label, sample]
     * lists    name => [label, [field => label], [sample item, ...]]
     * requires sets of tags. The email must always show at least one from each set
     */
    public const ALL = [
        'registered' => [
            'label'  => 'When a player registers',
            'who'    => 'Every player who registers from now on will get this, once.',
            'custom' => true,
        ],
        'after' => [
            'label'  => 'Some days after a player registers',
            'who'    => 'New players will get this, once each, when they have been registered that many days.',
            'custom' => true,
            'days'   => 'Days after registering',
        ],
        'lapsed' => [
            'label'  => 'When a new player stops signing in',
            'who'    => 'New players who have gone that many days without a park sign-in will get this, once each.',
            'custom' => true,
            'days'   => 'Days without a park sign-in',
        ],
        'newsletter' => [
            'label'   => 'Newsletter',
            'who'     => 'You choose who gets it when you send it. Players can turn off newsletters, all of them at once.',
            'custom'  => true,
            'mailing' => true,
        ],
        'announcement' => [
            'label'   => 'Announcement or promotion',
            'who'     => 'You choose who gets it when you send it. Players can turn off announcements and promotions, all of them at once.',
            'custom'  => true,
            'mailing' => true,
        ],
        'rec_granted' => [
            'label' => 'When a player\'s recommendation is granted',
            'who'   => 'Players will get this each time an award they recommended is given.',
        ] + self::AWARD,
        'second_granted' => [
            'label' => 'When a recommendation a player seconded is granted',
            'who'   => 'Players will get this each time an award they seconded is given.',
        ] + self::AWARD,
        'password_reset' => [
            'label'    => 'When someone asks to reset their password',
            'who'      => 'Everyone who asks to reset their password will get this.',
            'tags'     => ['temporary_password' => ['Temporary password', '4f1c09ab7e2']],
            'links'    => ['sign_in_link' => ['Sign in with the temporary password', 'https://ork.amtgard.com/sample-sign-in']],
            'requires' => [['temporary_password', 'sign_in_link']],
        ],
        'sign_in_code' => [
            'label'    => 'When a player links their record to Amtgard Sign-In',
            'who'      => 'Everyone who links their record will get this.',
            'account'  => true,
            'tags'     => ['code' => ['Verification code', 'K7QX2M']],
            'links'    => ['sign_in_profile_link' => ['Their Amtgard Sign-In profile', 'https://idp.amtgard.com/resources/profile']],
            'requires' => [['code']],
        ],
    ];

    private const AWARD = [
        'tags'  => [
            'recipient' => ['Who received the award', 'Mira of the Fens'],
            'award'     => ['The award', 'Order of the Rose (Rank 4)'],
        ],
        'links' => ['recipient_link' => ['Their profile', 'https://ork.amtgard.com/']],
    ];

    /** Lists every email can use: ParkEmail fills them in. */
    private const LISTS = [
        'park_days' => ['The park\'s regular days', [
            'when' => 'When, as "Every Saturday at 1:00 PM"', 'what' => 'What it is', 'note' => 'The park\'s note', 'next' => 'Next dates',
            'where' => 'Address', 'map' => 'Map (link)', 'google' => 'Add to Google Calendar (link)', 'ics' => 'Add to Apple or Outlook (link)',
        ]],
        'officers' => ['The park\'s officers', ['persona' => 'Persona', 'role' => 'Office', 'does' => 'What they do']],
        'events' => ['Events coming up in the kingdom', [
            'name' => 'Event', 'date' => 'Date', 'host' => 'Park hosting it', 'link' => 'Event page (link)',
        ]],
    ];

    /** @return array<string, mixed>|null one entry of ALL, with every key present */
    public static function Get(string $moment): ?array
    {
        return isset(self::ALL[$moment]) ? self::Complete(self::ALL[$moment]) : null;
    }

    /** Whether it is sent to a group an admin chooses. */
    public static function isMailing(string $moment): bool
    {
        return self::ALL[$moment]['mailing'] ?? false;
    }

    /**
     * An entry with its blanks filled in and the lists every email has.
     *
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    public static function Complete(array $entry): array
    {
        $entry += ['who' => '', 'custom' => false, 'days' => '', 'mailing' => false, 'account' => false, 'tags' => [], 'links' => [], 'lists' => [], 'requires' => []];
        if (!$entry['account']) {
            $entry['lists'] += self::LISTS;
        }

        return $entry;
    }

    /**
     * Every tag an email may use, by group.
     *
     * @param array<string, mixed> $moment Get()
     *
     * @return array{tags: array<string, string>, links: array<string, string>, images: array<string, string>} name => label
     */
    public static function Tags(array $moment): array
    {
        $label = static fn (array $t): string => $t[0];
        $general = !$moment['account'];

        return [
            'tags'   => array_map($label, $moment['tags'] + ($general ? EmailRender::TAGS : [])),
            'links'  => array_map($label, $moment['links']) + ($general ? EmailRender::LINKS : []),
            'images' => $general ? EmailRender::IMAGES : ['amtgard_logo' => EmailRender::IMAGES['amtgard_logo']],
        ];
    }

    /**
     * What a moment brings to an email, made up.
     *
     * @param array<string, mixed> $moment Get()
     *
     * @return array{tags: array<string, string>, lists: array<string, list<array<string, string>>>}
     */
    public static function Sample(array $moment): array
    {
        return [
            'tags'  => array_map(static fn (array $t): string => $t[1], $moment['tags'] + $moment['links']),
            'lists' => array_filter(array_map(static fn (array $l): array => $l[2] ?? [], $moment['lists'])),
        ];
    }
}
