<?php

/**
 * The emails that come with the ORK, as designs for the Email Designer. An admin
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
            ['type' => 'signoff', 'text' => 'Hope to see you {{next_date}}!', 'when' => 'has_date'],
            ['type' => 'signoff', 'text' => 'See you on the field!', 'when' => 'no_date'],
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
                    ['type' => 'schedule', 'heading' => 'Next at {{park}}'],
                    ['type' => 'steps', 'heading' => 'Where to go from here', 'items' => [
                        ['title' => 'Come back soon.', 'text' => 'The second visit is easier than the first. You\'ll know some faces, and the rules start to click.'],
                        ['title' => 'Try another class.', 'text' => 'A Warrior, a Healer and a Scout all play very differently. Each time you sign in, you earn credit '
                            . 'toward leveling up the class you played. You already have your first credit.', 'when' => 'self_registered'],
                        ['title' => 'Try another class.', 'text' => 'A Warrior, a Healer and a Scout all play very differently. Each time you sign in, you earn credit '
                            . 'toward leveling up the class you played.', 'when' => 'officer_registered'],
                        ['title' => 'Keep borrowing gear.', 'text' => 'Nobody expects you to have your own yet. When you want some, ask people how they made theirs.'],
                        ['title' => 'Find your thing.', 'text' => 'There\'s more here than fighting: quests, crafts, costumes, campouts. Ask what\'s coming up.'],
                        ['title' => 'Check your waiver.', 'text' => 'If you haven\'t signed one yet, do it before you next play. If you\'re under 18, a parent or guardian needs to sign.',
                            'when' => 'no_waiver'],
                    ]],
                    ['type' => 'officers', 'text' => '**People to know.** Ask them anything.'],
                    ['type' => 'text', 'heading' => 'The basics, one more time', 'shade' => true, 'text' => "First days go by fast, so here's a refresher.\n\n"
                        . "**Torso hit?** You're dead. Shoulders, chest, stomach and back all count.\n\n"
                        . "**Arm or leg hit?** You lose it. Arm behind your back, or knee on the ground.\n\n"
                        . "**Second limb gone?** You're dead.\n\n**Head and neck:** never a target.\n\n"
                        . 'The rest comes with playing. If you like to read ahead, there\'s [Learn the Basics]({{basics_link}}) and the [Rules of Play]({{rules_link}}).'],
                    ['type' => 'text', 'heading' => 'Your ORK account', 'text' => "The Online Record Keeper (ORK) keeps your story from here on: every sign-in, class level and award.\n\n"
                        . 'Your username is **{{username}}**.'],
                    ['type' => 'text', 'when' => 'officer_registered', 'text' => 'An officer set up your account, so start by [getting your password]({{password_link}}) '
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
                    ['type' => 'schedule', 'heading' => 'Next at {{park}}'],
                    ['type' => 'steps', 'heading' => 'Coming back is easy', 'items' => [
                        ['title' => 'Nothing to catch up on.', 'text' => 'Your credits are just as you left them.'],
                        ['title' => 'No gear? No problem.', 'text' => 'Ask to borrow some, same as before.'],
                        ['title' => 'Bring a friend.', 'text' => 'It\'s more fun with someone you know, and new people are always welcome.'],
                        ['title' => 'Something not working for you?', 'text' => 'Tell an officer. They\'d much rather hear it than lose you.'],
                    ]],
                    ['type' => 'officers', 'text' => '**People to know.** Ask them anything.'],
                    ['type' => 'text', 'shade' => true, 'text' => "**Been playing?** Your sign-ins may not be in the ORK yet. An officer can check, so you get your credit.\n\n"
                        . '**Moved, or the schedule doesn\'t fit?** [Find another park]({{find_park_link}}), or see [what\'s coming up in {{kingdom}}]({{kingdom_link}}).'],
                    ...$signOff,
                ],
            ],
        ];
    }
}
