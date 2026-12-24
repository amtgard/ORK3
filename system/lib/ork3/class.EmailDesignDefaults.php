<?php

/**
 * The emails that come with the ORK, as designs for the Email Designer, and the
 * layouts a new one can start from. An admin
 * can edit them there; "Restore original" brings back what is here.
 *
 * The combat rules are from amtgard.com's "Learn the Basics".
 */
class EmailDesignDefaults
{
    /** @return array<string, array<string, mixed>> */
    public static function All(): array
    {
        $signOff = [
            ['type' => 'signoff', 'text' => 'Hope to see you {{next_date}}!', 'when' => [['if' => 'has_date']]],
            ['type' => 'signoff', 'text' => 'See you on the field!', 'when' => [['if' => 'no_date']]],
        ];

        return [
            'welcome' => [
                'name'        => 'Welcome email',
                'trigger'     => 'registered',
                'days'        => 21,
                'subject'     => 'Welcome to Amtgard, {{persona}}! Here\'s what\'s next',
                'preview'     => '{{park}} meets {{park_schedule}}. Come back and play!',
                'blocks'      => [
                    ['type' => 'banner', 'heading' => 'Well met, {{persona}}!', 'text' => 'We\'re glad you found **{{park}}** in {{kingdom}}. '
                        . 'You\'re one of us now. Here\'s when we play next, and a few ways to make the game your own.'],
                    ['type' => 'schedule', 'back' => 'white', 'heading' => 'Next at {{park}}'],
                    ['type' => 'steps', 'back' => 'white', 'heading' => 'Where to go from here', 'items' => [
                        ['title' => 'Come back soon.', 'text' => 'The second visit is easier than the first. You\'ll know some faces, and the rules start to click.'],
                        ['title' => 'Try another class.', 'text' => 'A Warrior, a Healer and a Scout all play very differently. Each time you sign in, you earn credit '
                            . 'toward leveling up the class you played. You already have your first credit.', 'when' => [['if' => 'self_registered']]],
                        ['title' => 'Try another class.', 'text' => 'A Warrior, a Healer and a Scout all play very differently. Each time you sign in, you earn credit '
                            . 'toward leveling up the class you played.', 'when' => [['if' => 'officer_registered']]],
                        ['title' => 'Keep borrowing gear.', 'text' => 'Nobody expects you to have your own yet. When you want some, ask people how they made theirs.'],
                        ['title' => 'Find your thing.', 'text' => 'There\'s more here than fighting: quests, crafts, costumes, campouts. Ask what\'s coming up.'],
                        ['title' => 'Check your waiver.', 'text' => 'If you haven\'t signed one yet, do it before you next play. If you\'re under 18, a parent or guardian needs to sign.',
                            'when' => [['if' => 'no_waiver']]],
                    ]],
                    ['type' => 'officers', 'text' => '**People to know.** Ask them anything.'],
                    ['type' => 'text', 'back' => 'shade', 'heading' => 'The basics, one more time', 'text' => "First days go by fast, so here's a refresher.\n\n"
                        . "**Torso hit?** You're dead. Shoulders, chest, stomach and back all count.\n\n"
                        . "**Arm or leg hit?** You lose it. Arm behind your back, or knee on the ground.\n\n"
                        . "**Second limb gone?** You're dead.\n\n**Head and neck:** never a target.\n\n"
                        . 'The rest comes with playing. If you like to read ahead, there\'s [Learn the Basics]({{basics_link}}) and the [Rules of Play]({{rules_link}}).'],
                    ['type' => 'text', 'back' => 'white', 'heading' => 'Your ORK account', 'text' => "The Online Record Keeper (ORK) keeps your story from here on: every sign-in, class level and award.\n\n"
                        . 'Your username is **{{username}}**.'],
                    ['type' => 'text', 'when' => [['if' => 'officer_registered']], 'text' => 'An officer set up your account, so start by [getting your password]({{password_link}}) '
                        . 'with that username and this email address.'],
                    ['type' => 'text', 'text' => 'Sign in to add a photo and a coat of arms, watch your progress, and choose [which emails you get]({{preferences_link}}).'],
                    ['type' => 'button', 'label' => 'See your profile', 'url' => '{{profile_link}}'],
                    ['type' => 'text', 'text' => '**Explore:** [{{kingdom_name}} and its events]({{kingdom_link}}) | [AmtWiki]({{amtwiki_link}})'],
                    ...$signOff,
                ],
            ],
            'missed_you' => [
                'name'        => 'We missed you',
                'trigger'     => 'lapsed',
                'days'        => 21,
                'subject'     => 'We missed you at {{park}}, {{persona}}!',
                'preview'     => 'There\'s still a place for you at {{park}}.',
                'blocks'      => [
                    ['type' => 'banner', 'heading' => 'We missed you, {{persona}}!', 'text' => 'It\'s been a few weeks since your last sign-in. Life gets busy, and that\'s fine. '
                        . 'There\'s still a place for you at **{{park}}**, and we\'d love to see you back.'],
                    ['type' => 'schedule', 'back' => 'white', 'heading' => 'Next at {{park}}'],
                    ['type' => 'steps', 'back' => 'white', 'heading' => 'Coming back is easy', 'items' => [
                        ['title' => 'Nothing to catch up on.', 'text' => 'Your credits are just as you left them.'],
                        ['title' => 'No gear? No problem.', 'text' => 'Ask to borrow some, same as before.'],
                        ['title' => 'Bring a friend.', 'text' => 'It\'s more fun with someone you know, and new people are always welcome.'],
                        ['title' => 'Something not working for you?', 'text' => 'Tell an officer. They\'d much rather hear it than lose you.'],
                    ]],
                    ['type' => 'officers', 'text' => '**People to know.** Ask them anything.'],
                    ['type' => 'text', 'back' => 'shade', 'text' => "**Been playing?** Your sign-ins may not be in the ORK yet. An officer can check, so you get your credit.\n\n"
                        . '**Moved, or the schedule doesn\'t fit?** [Find another park]({{find_park_link}}), or see [what\'s coming up in {{kingdom}}]({{kingdom_link}}).'],
                    ...$signOff,
                ],
            ],
            'rec_granted' => self::award(
                'Your recommendation was granted',
                'Your recommendation for **{{recipient}}** ({{award}}) was granted.',
                'rec_granted'
            ),
            'second_granted' => self::award(
                'A recommendation you seconded was granted',
                '**{{recipient}}** received {{award}}. You seconded the recommendation.',
                'second_granted'
            ),
            'password_reset' => [
                'name'    => 'Password resets',
                'trigger' => 'password_reset',
                'subject' => 'Reset ORK Password (Expires in 24 hours)',
                'preview' => 'Your temporary password works for 24 hours.',
                'blocks'  => [
                    ['type' => 'text', 'back' => 'white', 'heading' => 'ORK Password Reset', 'text' => 'We have generated a temporary password that will **expire in 24 hours**. '
                        . 'You will need to log in immediately and reset your password.'],
                    ['type' => 'button', 'label' => 'Log in temporarily', 'url' => '{{sign_in_link}}'],
                    ['type' => 'text', 'text' => 'Or log in with this temporary password: **{{temporary_password}}**'],
                    ['type' => 'text', 'text' => "Regards,\nORK Team"],
                ],
            ],
            'sign_in_code' => [
                'name'    => 'Verification codes',
                'trigger' => 'sign_in_code',
                'subject' => 'Your Amtgard verification code',
                'preview' => 'It expires in 10 minutes.',
                'blocks'  => [
                    ['type' => 'text', 'back' => 'white', 'text' => 'Your Amtgard verification code is:'],
                    ['type' => 'big', 'text' => '{{code}}'],
                    ['type' => 'text', 'text' => "It expires in 10 minutes. Enter it in all caps.\n\n"
                        . 'Open your [Amtgard Sign-In profile]({{sign_in_profile_link}}) and enter the code to link your ORK player record.'],
                ],
            ],
        ];
    }

    /**
     * Layouts for a new email: [name, design].
     *
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function Starters(): array
    {
        return [
            'simple' => ['A simple layout', [
                'trigger' => 'lapsed',
                'days'    => 21,
                'blocks'  => [
                    ['type' => 'banner', 'heading' => 'Hail, {{persona}}!'],
                    ['type' => 'text', 'back' => 'white'],
                    ['type' => 'schedule', 'back' => 'white', 'heading' => 'Next at {{park}}'],
                    ['type' => 'signoff', 'text' => 'See you on the field!'],
                ],
            ]],
            'newsletter' => ['A newsletter', [
                'trigger' => 'newsletter',
                'subject' => 'Amtgard news: ',
                'blocks'  => [
                    ['type' => 'banner', 'heading' => 'Amtgard News', 'text' => '{{today}}'],
                    ['type' => 'text', 'back' => 'white', 'heading' => 'The big story', 'text' => 'Hail, {{persona}}!'],
                    ['type' => 'button', 'label' => 'Read more', 'url' => 'https://www.amtgard.com/'],
                    ['type' => 'columns', 'back' => 'white', 'heading' => 'Around the kingdoms', 'across' => '2', 'items' => [
                        ['title' => 'First story'], ['title' => 'Second story'],
                    ]],
                    ['type' => 'list', 'back' => 'shade', 'heading' => 'Coming up in {{kingdom}}', 'source' => 'events', 'look' => 'cards',
                        'text' => "**[{{item.name}}]({{item.link}})**\n{{item.date}}\n{{item.host}}", 'max' => 5,
                        'empty' => 'Nothing is on the calendar yet.'],
                    ['type' => 'signoff', 'back' => 'white', 'text' => 'See you on the field!'],
                ],
            ]],
            'announcement' => ['An announcement or promotion', [
                'trigger' => 'announcement',
                'blocks'  => [
                    ['type' => 'image', 'size' => 'edge'],
                    ['type' => 'big', 'back' => 'dark', 'align' => 'center', 'text' => 'Your headline'],
                    ['type' => 'text', 'align' => 'center'],
                    ['type' => 'button', 'align' => 'center', 'label' => 'Find out more', 'url' => 'https://www.amtgard.com/'],
                    ['type' => 'text', 'back' => 'white', 'heading' => 'The details', 'text' => "- When:\n- Where:\n- What to bring:"],
                ],
            ]],
        ];
    }

    /** @return array<string, mixed> */
    private static function award(string $name, string $text, string $moment): array
    {
        return [
            'name'    => $name,
            'trigger' => $moment,
            'subject' => $name,
            'preview' => '{{recipient}}: {{award}}',
            'blocks'  => [
                ['type' => 'text', 'back' => 'white', 'text' => $text],
                ['type' => 'button', 'label' => 'View their profile', 'url' => '{{recipient_link}}'],
            ],
        ];
    }
}
