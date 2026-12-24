<?php

/**
 * The email a new player gets once, when they register or an officer registers
 * them. Most have just had their first day, so it is about coming back: when
 * the park next meets, what to try, who to ask, and how to sign in.
 *
 * Sent for registrations made on the site (Model_Player), not for players
 * created through the public API or an import.
 */
class WelcomeEmail
{
    /**
     * Queue the welcome for a new player. Never throws: they are registered
     * whether or not it can be sent.
     *
     * @param bool $selfRegistered they filled in the form and chose their own password
     */
    public function Queue(int $mundaneId, bool $selfRegistered): bool
    {
        try {
            // From tomorrow: today's park day is probably the one they registered at.
            $data = ParkEmail::Data($mundaneId, date('Y-m-d', strtotime('+1 day')));
            if ($data === null) {
                return false;
            }
            $message = self::Compose($data + ['self' => $selfRegistered]);

            return Ork3::$Lib->mailqueue->Add(
                $mundaneId,
                'welcome',
                $message['subject'],
                $message['html'],
                $message['text'],
                'welcome:' . $mundaneId
            );
        } catch (\Throwable $e) {
            error_log('Welcome email for player ' . $mundaneId . ' not queued: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @param array<string, mixed> $w ParkEmail::Data plus 'self', whether they registered themselves
     *
     * @return array{subject: string, html: string, text: string}
     */
    public static function Compose(array $w): array
    {
        return [
            'subject' => 'Welcome to Amtgard, ' . $w['persona'] . '! Here\'s what\'s next',
            'html'    => ParkEmail::Render('welcome', $w),
            'text'    => self::text($w),
        ];
    }

    /** @param array<string, mixed> $w */
    private static function text(array $w): string
    {
        $out = ['Welcome to Amtgard, ' . $w['persona'] . '!', ''];
        $out[] = 'We\'re glad you found ' . $w['park']['name'] . ' in ' . $w['kingdom']['in'] . '. You\'re one of us now. Here\'s when we play next, and a few ways to make the game your own.';
        $out[] = '';
        array_push($out, ...ParkEmail::ScheduleText($w));
        $out[] = '';
        $out[] = 'WHERE TO GO FROM HERE';
        foreach (self::Steps($w) as $i => [$title, $detail]) {
            $out[] = ($i + 1) . '. ' . $title . ' ' . $detail;
        }
        array_push($out, ...ParkEmail::PeopleText($w));
        $out[] = '';
        $out[] = 'THE BASICS, ONE MORE TIME';
        foreach (self::Rules() as [$title, $detail]) {
            $out[] = '* ' . $title . ' ' . $detail;
        }
        $out[] = '';
        $out[] = 'YOUR ORK ACCOUNT';
        $out[] = 'Username: ' . $w['username'];
        if (!$w['self']) {
            $out[] = 'Choose your password: ' . $w['links']['password'];
        }
        $out[] = 'Your profile: ' . $w['links']['profile'];
        $out[] = 'Email preferences: ' . $w['links']['prefs'];
        $out[] = '';
        $out[] = 'LEARN MORE';
        $out[] = 'Learn the basics: ' . $w['links']['basics'];
        $out[] = 'Rules of Play: ' . $w['links']['rules'];
        $out[] = 'AmtWiki: ' . $w['links']['wiki'];
        $out[] = $w['kingdom']['name'] . ' and its events: ' . $w['kingdom']['url'];

        return implode("\n", $out);
    }

    /**
     * Reasons to come back, for someone who has probably just had their first day.
     *
     * @param array<string, mixed> $w
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function Steps(array $w): array
    {
        $steps = [
            ['Come back soon.', 'The second visit is easier than the first. You\'ll know some faces, and the rules start to click.'],
            ['Try another class.', 'A Warrior, a Healer and a Scout all play very differently. Each time you sign in, you earn credit toward leveling up the class you played.'
                . ($w['self'] ? ' You already have your first credit.' : '')],
            ['Keep borrowing gear.', 'Nobody expects you to have your own yet. When you want some, ask people how they made theirs.'],
            ['Find your thing.', 'There\'s more here than fighting: quests, crafts, costumes, campouts. Ask what\'s coming up.'],
        ];
        if (!$w['waivered']) {
            $steps[] = ['Check your waiver.', 'If you haven\'t signed one yet, do it before you next play. If you\'re under 18, a parent or guardian needs to sign.'];
        }

        return $steps;
    }

    /** @return list<array{0: string, 1: string}> */
    public static function Rules(): array
    {
        return [
            ['Torso hit?', 'You\'re dead. Shoulders, chest, stomach and back all count.'],
            ['Arm or leg hit?', 'You lose it. Arm behind your back, or knee on the ground.'],
            ['Second limb gone?', 'You\'re dead.'],
            ['Head and neck:', 'never a target.'],
        ];
    }
}
