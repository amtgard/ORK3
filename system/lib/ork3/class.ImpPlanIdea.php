<?php

/**
 * Marketing Planner starter captions: the "Start from an idea" list on a post,
 * and the caption (or notes) each promotion timeline item starts with.
 * Pure: no SQL, no I/O, all static. The user picks an idea; nothing here is
 * added to a plan by itself.
 *
 * Patterns are plain text with {facts}. A fact that is missing never leaves a
 * gap behind: a [part in square brackets] that needs it is dropped, and
 * otherwise the whole line is. So write one thought per line, and put only
 * true-for-everyone wording outside the facts: no "free", no "we have loaner
 * gear", nothing a park may not offer.
 *
 * Facts (ImpPlanAnchor fills them; '' = not known):
 *   event, event_day (Saturday), event_when (Saturday, January 16, or
 *   Friday, January 15 to Sunday, January 17), event_info (event_when with its
 *   time and place), event_time, event_where (at Camp Oak), event_place,
 *   price ($12.00), url
 *   meet (Park day | Fighter practice | Arts day | Our next get-together),
 *   meet_lc (the same mid-sentence), meet_day (Saturday), meet_date
 *   (Saturday, January 2), meet_info (meet_date with its time and place),
 *   online ('1' when it is held online)
 *   group (the park, kingdom or Amtgard)
 */
class ImpPlanIdea
{
    public const GROUPS = [
        'event'   => 'For this event',
        'meet'    => 'Park days',
        'new'     => 'Bring in new players',
        'people'  => 'Celebrate people',
        'talk'    => 'Get people talking',
        'news'    => 'News and notices',
    ];

    /** A starter caption ends with every required brand hashtag, topped up to this many. */
    private const TAGS = 3;

    /**
     * The ideas, in the order shown. needs: facts an idea makes no sense
     * without (it is left out when one is missing). tip: advice for the person
     * writing, shown beside the idea and never part of the caption.
     */
    public const IDEAS = [
        // ---- an event -------------------------------------------------------
        ['key' => 'event_announce', 'group' => 'event', 'label' => 'Announce it', 'needs' => ['event', 'event_when'],
            'title' => 'Announce {event}',
            'tip' => 'Use a photo from last time with faces and action in it.',
            'caption' => "Mark your calendar: {event} is {event_info}.\n\nNever been to an Amtgard event? Come anyway. New players are welcome, and we'd love to meet you.\n\nCost: {price}\nAll the details: {url}"],
        ['key' => 'event_details', 'group' => 'event', 'label' => 'When, where and how much', 'needs' => ['event', 'event_when'],
            'title' => 'The details for {event}',
            'tip' => 'Save this one for a few weeks out, when people are deciding.',
            'caption' => "Thinking about {event}? Here's the short version.\n\nWhen: {event_when}[, {event_time}]\nWhere: {event_place}\nCost: {price}\nMore: {url}\n\nIf it's your first event, ask us anything in the comments."],
        ['key' => 'event_rides', 'group' => 'event', 'label' => 'Rides and carpools', 'needs' => ['event', 'event_when'],
            'title' => 'Rides to {event}',
            'tip' => 'Works best on Discord or in a Facebook group, where people can answer each other.',
            'caption' => "Need a ride to {event}, or have a spare seat?\n\nSay so in the comments, with where you're leaving from and when. Let's get everyone there.\n\nIt's {event_info}."],
        ['key' => 'event_pack', 'group' => 'event', 'label' => 'What to bring', 'needs' => ['event', 'event_when'],
            'title' => 'What to bring to {event}',
            'tip' => 'Add anything this site needs: a tent, feast gear, cash for the gate.',
            'caption' => "Packing for {event}? Start with water, snacks, comfortable shoes and an extra layer for when the sun goes down.\n\nWhat's the one thing you always bring? Tell the new folks in the comments.\n\nIt's {event_info}.\nDetails: {url}"],
        ['key' => 'event_help', 'group' => 'event', 'label' => 'Ask for helpers', 'needs' => ['event', 'event_when'],
            'title' => 'Helpers for {event}',
            'tip' => 'Name one or two jobs you still need filled. Small, clear asks get answers.',
            'caption' => "We could use a few more hands at {event}.\n\nAn hour helps, and it's one of the best ways to get to know people. New players too.\n\nIt's {event_info}. Comment or send us a message if you can pitch in."],
        ['key' => 'event_soon', 'group' => 'event', 'label' => "It's almost here", 'needs' => ['event', 'event_when'],
            'title' => '{event} is almost here',
            'tip' => 'Good for the last week.',
            'caption' => "{event} is almost here: {event_info}.\n\nBring a friend who has never tried Amtgard. We'll be glad to see you both.\n\nDetails: {url}\n\nAre you coming?"],
        ['key' => 'event_thanks', 'group' => 'event', 'label' => 'Thank you, with photos', 'needs' => ['event'],
            'title' => 'Thank you + photos · {event}',
            'tip' => 'Post it within two days, while people are still talking about it.',
            'caption' => "Thank you to everyone who came to {event}, and to everyone who worked to make it happen.\n\nWhat was your favorite moment? Tell us in the comments.\n\nMissed it? {meet} is {meet_info}. Come see what it's all about."],

        // ---- park days ------------------------------------------------------
        ['key' => 'meet_next', 'group' => 'meet', 'label' => 'See you there', 'needs' => ['meet', 'meet_lc', 'meet_day', 'meet_info'],
            'title' => 'See you {meet_day}',
            'tip' => 'Post it two days before. A photo from last week beats a logo.',
            'caption' => "{meet} is {meet_info}.\n\nNew here? Come say hello. You don't need any experience, and it's fine to just watch.\n\nWho's coming?"],
        ['key' => 'meet_friend', 'group' => 'meet', 'label' => 'Bring a friend', 'needs' => ['meet', 'meet_lc', 'meet_day', 'meet_info'],
            'title' => 'Bring a friend {meet_day}',
            'tip' => 'Ask people to tag the friend they want to bring.',
            'caption' => "Got a friend who would love this? Bring them along.\n\n{meet} is {meet_info}. New players are always welcome.\n\nTag someone who should come with you."],
        ['key' => 'meet_working', 'group' => 'meet', 'label' => 'What are you working on?', 'needs' => ['meet', 'meet_lc', 'meet_day', 'meet_info'],
            'title' => 'What are you working on {meet_day}?',
            'tip' => 'Show something other than fighting: garb, a banner, people sitting and talking.',
            'caption' => "Fighting, crafting or catching up with friends: what's your plan for {meet_day}?\n\n{meet} is {meet_info}. If it's your first time, just come up and say hi."],
        ['key' => 'meet_recap', 'group' => 'meet', 'label' => 'Photos from last time', 'needs' => ['group'],
            'title' => 'Photos from park day',
            'tip' => 'Three to five photos is plenty. Include one of people laughing.',
            'caption' => "Thanks to everyone who came out to play with us at {group}!\n\nSpot yourself or a friend? Tag them.\n\n{meet} is {meet_info}. Come join us."],
        ['key' => 'meet_off', 'group' => 'meet', 'label' => "It's called off", 'needs' => ['meet_lc', 'meet_day', 'meet_date'],
            'title' => 'No {meet_lc} {meet_day}',
            'tip' => 'Post it everywhere you post, as early as you can, and say why if you like.',
            'caption' => "Heads up: {meet_lc} on {meet_date} is called off.\n\nSorry for the change. Please pass it on to anyone who was planning to come."],

        // ---- new players ----------------------------------------------------
        ['key' => 'new_try', 'group' => 'new', 'label' => 'Never tried it?', 'needs' => ['group'],
            'title' => 'Never tried Amtgard?',
            'tip' => 'Use a photo of a new or ordinary-looking player having fun, not your best armor.',
            'caption' => "Ever wanted to swing a foam sword with a bunch of friendly people?\n\nThat's us. You don't need experience, a costume or your own gear to come and find out what it's like.\n\n{meet} is {meet_info}.\n\nQuestions? Ask them here."],
        ['key' => 'new_what', 'group' => 'new', 'label' => 'What is Amtgard?', 'needs' => ['group'],
            'title' => 'What is Amtgard?',
            'tip' => 'Pin this one to the top of your page.',
            'caption' => "What is Amtgard? Foam-sword fighting, a bit of fantasy, and a lot of making things: clothes, banners, songs, food.\n\nSome of us come to fight, some to craft, and some for the company. There's room for all of it at {group}.\n\nWant to see it for yourself? {meet} is {meet_info}."],
        ['key' => 'new_first', 'group' => 'new', 'label' => 'Your first day', 'needs' => ['group'],
            'title' => 'What to expect on your first day',
            'tip' => 'Change the steps to match what really happens at your park.',
            'caption' => "Nervous about your first day at {group}? Here's how to make it easy.\n\n1. Wear something you can move in, and bring water.\n2. Walk up to anyone and say it's your first time.\n3. Watch for as long as you like, then join in when you're ready.\n\n{meet} is {meet_info}."],
        ['key' => 'new_welcome', 'group' => 'new', 'label' => 'Welcome new players', 'needs' => ['group'],
            'title' => 'Welcome, new players',
            'tip' => 'Ask before you name or show someone new, and use the name they play under.',
            'caption' => "A big welcome to everyone who has just joined us at {group}. We're glad you're here!\n\nOld hands: what's one thing you wish you'd known on your first day?"],

        // ---- people ---------------------------------------------------------
        ['key' => 'people_award', 'group' => 'people', 'label' => 'Congratulate award winners', 'needs' => ['group'],
            'title' => 'Congratulations on your awards',
            'tip' => 'Add their persona names and what each award was for. That line is what people share.',
            'caption' => "Congratulations to everyone at {group} who was recently recognized for their work, their art and their fighting.\n\nLeave them a kind word below. They earned it."],
        ['key' => 'people_thanks', 'group' => 'people', 'label' => 'Thank a volunteer', 'needs' => ['group'],
            'title' => 'Thank you to our volunteers',
            'tip' => 'Better still, thank one person by persona name and say what they did.',
            'caption' => "{group} runs on people who show up early, stay late and carry the heavy things.\n\nThank you, all of you.\n\nWho has helped you lately? Tag them and say thanks."],

        // ---- talk -----------------------------------------------------------
        ['key' => 'talk_made', 'group' => 'talk', 'label' => 'Show us what you made', 'needs' => ['group'],
            'title' => 'Show us what you made',
            'tip' => "Start it off with a photo of something from your own park, with the maker's OK.",
            'caption' => "Garb, a shield, a poem, a pie: what have you made lately?\n\nShare a photo in the comments. Half-finished counts."],
        ['key' => 'talk_why', 'group' => 'talk', 'label' => 'How did you find us?', 'needs' => ['group'],
            'title' => 'How did you find us?',
            'tip' => 'The answers tell you which posts and flyers are working.',
            'caption' => "How did you first hear about {group}?\n\nA friend, a flyer, or people with foam swords in a park? Tell us your story."],
        ['key' => 'talk_class', 'group' => 'talk', 'label' => 'What do you play?', 'needs' => [],
            'title' => 'What class do you play?',
            'tip' => 'An easy one for a quiet week.',
            'caption' => "What class do you play most, and what would you tell someone trying it for the first time?"],

        // ---- news -----------------------------------------------------------
        ['key' => 'news_photos', 'group' => 'news', 'label' => 'Ask for photos', 'needs' => ['group'],
            'title' => 'Send us your photos',
            'tip' => 'Only share photos of adults who are happy to be in them.',
            'caption' => "Did you take photos at {group} lately? We'd love to share them.\n\nSend us your favorites, and tell us who took them so we can give credit."],
        ['key' => 'news_change', 'group' => 'news', 'label' => 'New time or place', 'needs' => ['meet', 'meet_lc', 'meet_day', 'meet_info'],
            'title' => 'New time or place',
            'tip' => 'Check the time and place below: they come from the park day on your ORK page.',
            'caption' => "Please note the change: {meet_lc} is now {meet_info}.\n\nPass it on to anyone who might miss this."],
    ];

    /** What a timeline item starts with, by template key: 'caption' for a post, 'notes' for other work. */
    public const TIMELINE = [
        'major.1'   => ['caption' => 'event_announce'],
        'major.2'   => ['notes' => 'listing'],
        'major.3'   => ['notes' => 'flyer'],
        'major.4'   => ['caption' => 'event_details'],
        'major.5'   => ['caption' => 'ask_parks'],
        'major.6'   => ['caption' => 'event_rides'],
        'major.7'   => ['caption' => 'event_pack'],
        'major.8'   => ['caption' => 'tomorrow'],
        'major.9'   => ['caption' => 'live'],
        'major.10'  => ['caption' => 'event_thanks'],
        'major.11'  => ['caption' => 'court'],
        'day.1'     => ['caption' => 'event_announce'],
        'day.2'     => ['notes' => 'listing'],
        'day.3'     => ['caption' => 'event_soon'],
        'day.4'     => ['caption' => 'tomorrow'],
        'day.5'     => ['caption' => 'event_thanks'],
        'meeting.1' => ['notes' => 'meeting_notice'],
        'meeting.2' => ['caption' => 'meeting_notice'],
        'meeting.3' => ['caption' => 'meeting_reminder'],
        'demo.1'    => ['notes' => 'flyer'],
        'demo.2'    => ['notes' => 'listing'],
        'demo.3'    => ['caption' => 'demo'],
        'demo.4'    => ['notes' => 'demo_kit'],
        'demo.5'    => ['caption' => 'demo_welcome'],
    ];

    /** Timeline wording that is not also an idea. */
    private const TEXTS = [
        'listing' => "Ready to paste into the listing:\n\n{event}\nWhen: {event_when}[, {event_time}]\nWhere: {event_place}\nCost: {price}\n\nNever been to an Amtgard event? New players are welcome. Come say hello and we'll introduce you around.\n\nDetails: {url}",
        'flyer' => "Ask before you leave flyers. Good places: game stores, libraries, coffee shops and college boards.\nTake one down the day after {event}.",
        'ask_parks' => "{event} is {event_info}, and we'd love your help spreading the word.\n\nPlease share this with your park, and bring someone who has never been to an event.\n\nDetails: {url}",
        'tomorrow' => "{event} is tomorrow![ See you {event_where}.]\n\nStill deciding? Come along. New players are welcome.\n\nDetails: {url}",
        'live' => "We're here! {event} is under way[ {event_where}].\n\nIf you're here too, share your photos and tag us.",
        'court' => "Congratulations to everyone recognized in court at {event}!\n\nWere you there? Tell us who you were cheering for.",
        'meeting_notice' => "{event} is {event_info}.\n\nCome and have your say. If there's something you'd like talked about, tell us before then.\n\nDetails: {url}",
        'meeting_reminder' => "Reminder: {event} is {event_info}. Hope to see you there.",
        'demo' => "Ever wanted to swing a foam sword? Come find us at {event}: {event_info}.\n\nStop by, ask questions and give it a try. You don't need any experience.",
        'demo_kit' => "Give every new person a flyer with your park day on it, and ask how they'd like to hear from you.",
        'demo_welcome' => "It was great to meet so many of you at {event}!\n\nWant to try it again? {meet} is {meet_info}.\n\nQuestions before you come? Ask us here.",
    ];

    /** A repeating park-day post takes turns through these ideas, so no two weeks in a row read the same. */
    private const PARKDAY_TURNS = ['meet_next', 'meet_friend', 'meet_working', 'new_first'];

    /**
     * The ideas these facts can fill, ready to use: [{Key, Group, GroupLabel,
     * Label, Title, Caption, Tip}], in GROUPS order.
     *
     * @param array<string, string> $facts
     * @param list<string> $tags the hashtags every caption ends with (brandTags())
     * @return list<array<string, string>>
     */
    public static function listing(array $facts, array $tags = []): array
    {
        $out = [];
        foreach (self::IDEAS as $i) {
            foreach ($i['needs'] as $need) {
                if (trim((string) ($facts[$need] ?? '')) === '') {
                    continue 2;
                }
            }
            $out[] = [
                'Key' => $i['key'],
                'Group' => $i['group'],
                'GroupLabel' => self::GROUPS[$i['group']],
                'Label' => $i['label'],
                'Title' => mb_substr(self::fill($i['title'], $facts), 0, ImpPlanTemplate::TITLE_MAX),
                'Caption' => self::withTags(self::fill($i['caption'], $facts), $tags),
                'Tip' => $i['tip'],
            ];
        }
        return $out;
    }

    /** The starter caption for a timeline row; '' when it has none. */
    public static function timelineCaption(string $templateKey, array $facts, array $tags = []): string
    {
        $text = self::textOf(self::TIMELINE[$templateKey]['caption'] ?? '');
        return $text === '' ? '' : self::withTags(self::fill($text, $facts), $tags);
    }

    /** The starter notes for a timeline row that is not a post; '' when it has none. */
    public static function timelineNotes(string $templateKey, array $facts): string
    {
        return self::fill(self::textOf(self::TIMELINE[$templateKey]['notes'] ?? ''), $facts);
    }

    /** The caption for the $turn-th week of a repeating park-day post. */
    public static function parkdayCaption(int $turn, array $facts, array $tags = []): string
    {
        // "Your first day" is about turning up in person to a park day, not an arts night or a call.
        $inPerson = ($facts['meet'] ?? '') === 'Park day' && ($facts['online'] ?? '') === '';
        $turns = $inPerson ? self::PARKDAY_TURNS : array_slice(self::PARKDAY_TURNS, 0, 3);
        $n = count($turns);
        return self::withTags(self::fill(self::textOf($turns[(($turn % $n) + $n) % $n]), $facts), $tags);
    }

    /**
     * Fill a pattern (see the class comment): a [part] with a missing fact is
     * dropped, then any line still missing one, then the blank lines that
     * leaves doubled. Facts are inserted as they are, never read as patterns.
     */
    public static function fill(string $pattern, array $facts): string
    {
        $value = static fn (string $name): string => trim(preg_replace('/\s+/u', ' ', (string) ($facts[$name] ?? '')) ?? '');
        $complete = static function (string $s) use ($value): bool {
            preg_match_all('/\{([a-z_]+)\}/', $s, $m);
            foreach ($m[1] as $name) {
                if ($value($name) === '') {
                    return false;
                }
            }
            return true;
        };
        $lines = [];
        foreach (explode("\n", $pattern) as $line) {
            $line = preg_replace_callback('/\[([^\[\]]*)\]/', static fn (array $m): string => $complete($m[1]) ? $m[1] : '', $line) ?? '';
            if (!$complete($line)) {
                continue;
            }
            $lines[] = trim((string) preg_replace_callback(
                '/\{([a-z_]+)\}/',
                static fn (array $m): string => $value($m[1]),
                $line
            ));
        }
        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)) ?? '');
    }

    /**
     * The hashtags starter captions use, from a brand's words.hashtags
     * ([{tag, required}], required first): all the required ones, topped up
     * to TAGS with the others.
     *
     * @return list<string>
     */
    public static function brandTags(array $hashtags): array
    {
        $out = [];
        foreach ($hashtags as $h) {
            $tag = is_array($h) ? ltrim(trim((string) ($h['tag'] ?? '')), '#') : '';
            if ($tag !== '' && (!empty($h['required']) || count($out) < self::TAGS)) {
                $out[] = $tag;
            }
        }
        return $out;
    }

    /** $caption with the hashtags it does not have yet as its last line. */
    private static function withTags(string $caption, array $tags): string
    {
        $add = [];
        foreach ($tags as $t) {
            $t = ltrim(trim((string) $t), '#');
            if ($t === '' || preg_match('/\s/u', $t) === 1 || mb_stripos($caption, '#' . $t) !== false) {
                continue;
            }
            $add[mb_strtolower($t)] ??= '#' . $t;
        }
        return $caption === '' || $add === [] ? $caption : $caption . "\n\n" . implode(' ', $add);
    }

    // ---- facts --------------------------------------------------------------

    /** '2027-01-16' → "Saturday, January 16"; '' for a bad date. */
    public static function dayLabel(string $date): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10));
        return $d === false ? '' : $d->format('l, F j');
    }

    /** '19:00:00' → "7 PM", '12:00' → "noon", '18:30' → "6:30 PM"; '' for midnight, which the ORK stores for "not set". */
    public static function timeLabel(string $time): string
    {
        if (preg_match('/^(\d{1,2}):(\d{2})/', trim($time), $m) !== 1 || (int) $m[1] > 23 || ((int) $m[1] === 0 && (int) $m[2] === 0)) {
            return '';
        }
        [$h, $min] = [(int) $m[1], (int) $m[2]];
        if ($h === 12 && $min === 0) {
            return 'noon';
        }
        return ($h % 12 ?: 12) . ($min > 0 ? sprintf(':%02d', $min) : '') . ($h < 12 ? ' AM' : ' PM');
    }

    /** "Saturday, January 16 at 10 AM, at Camp Oak": the parts that are known, read as one phrase. */
    public static function info(string $when, string $time, string $where): string
    {
        $out = $when . ($when !== '' && $time !== '' ? ' at ' . $time : '');
        return $out === '' || $where === '' ? $out : $out . ($time !== '' ? ', ' : ' ') . $where;
    }

    /**
     * An event's facts. $place reads after $prep ("at" a park, "in" a city).
     *
     * @return array<string, string>
     */
    public static function eventFacts(string $name, string $start, string $end, string $prep, string $place, float $price, string $url): array
    {
        $first = self::dayLabel($start);
        $last = self::dayLabel($end);
        $multi = $last !== '' && substr($end, 0, 10) > substr($start, 0, 10);
        $when = $multi ? $first . ' to ' . $last : $first;
        // The start time of a weekend event is when the gate opens at best, so only a one-day event states it.
        $time = $multi ? '' : self::timeLabel(substr($start, 11));
        $where = trim($place) === '' ? '' : $prep . ' ' . trim($place);
        return [
            'event' => $name,
            'event_day' => (string) strtok($first, ','),
            'event_when' => $when,
            'event_info' => self::info($when, $time, $where),
            'event_time' => $time,
            'event_where' => $where,
            'event_place' => $place,
            'price' => $price > 0 ? '$' . (fmod($price, 1.0) === 0.0 ? number_format($price) : number_format($price, 2)) : '',
            'url' => $url,
        ];
    }

    /** The pattern behind an idea key or a timeline wording key; '' for an unknown one. */
    private static function textOf(string $key): string
    {
        if ($key === '' || isset(self::TEXTS[$key])) {
            return self::TEXTS[$key] ?? '';
        }
        foreach (self::IDEAS as $i) {
            if ($i['key'] === $key) {
                return $i['caption'];
            }
        }
        return '';
    }
}
