<?php

/**
 * Thin pass-through to the EmailDesign domain class
 * (system/lib/ork3/class.EmailDesign.php). No SQL and no business logic here.
 */
class Model_EmailDesign extends Model
{
    public function all(): array
    {
        return Ork3::$Lib->emaildesign->All();
    }

    public function load(string $type): ?array
    {
        return Ork3::$Lib->emaildesign->Load($type);
    }

    /** How players see an email in Email Preferences. */
    public function preference(array $design): array
    {
        return EmailDesign::Preference($design);
    }

    /** Whether a design is sent to a group an admin chooses. */
    public function is_mailing(array $design): bool
    {
        return EmailMoment::isMailing($design['trigger']);
    }

    /** @return list<array{block: int, text: string}> */
    public function problems(array $design): array
    {
        return EmailDesign::Problems($design);
    }

    /** Layouts a new email can start from: key => name. */
    public function starters(): array
    {
        return array_map(static fn (array $s): string => $s[0], EmailDesignDefaults::Starters());
    }

    /** The choices the editor offers. */
    public function options(): array
    {
        $moments = [];
        foreach (array_keys(EmailMoment::ALL) as $key) {
            $moment = EmailMoment::Get($key);
            // Only what the editor shows: not the samples.
            $moments[$key] = [
                'lists' => (object) array_map(static fn (array $l): array => array_slice($l, 0, 2), $moment['lists']),
                'own'   => (object) array_map(static fn (array $t): string => $t[0], $moment['tags']),
            ] + array_map(static fn (array $group): object => (object) $group, EmailMoment::Tags($moment)) + $moment;
        }

        return [
            'moments' => $moments,
            'when'    => EmailRender::WHEN,
            'compare' => EmailRender::COMPARE,
            'limits'  => array_map(static fn (array $l): object => (object) $l, EmailDesign::BLOCKS),
            'items'   => EmailDesign::ITEMS,
            'choices' => array_map(static fn (array $fields): array => array_map(static fn (array $o): object => (object) $o, $fields), EmailDesign::CHOICES),
            'first'   => array_map(static fn (array $fields): object => (object) array_map(
                static fn (array $o): string => (string) array_key_first($o),
                $fields
            ), EmailDesign::CHOICES),
            'style'   => EmailRender::STYLE,
            'days'    => [EmailDesign::MIN_DAYS, EmailDesign::MAX_DAYS],
            'rows'    => EmailDesign::MAX_ROWS,
            'max'     => ['items' => EmailDesign::MAX_ITEMS, 'when' => EmailDesign::MAX_WHEN],
            'account' => EmailSwitch::ACCOUNT,
        ];
    }

    /** @return array{url: string, error: string} */
    public function image(string $path): array
    {
        return EmailDesign::Image($path);
    }

    public function create(string $name, string $from, int $uid): ?string
    {
        return Ork3::$Lib->emaildesign->Create($name, $from, $uid);
    }

    public function save(string $type, int $revision, array $design, int $uid): ?int
    {
        return Ork3::$Lib->emaildesign->Save($type, $revision, $design, $uid);
    }

    public function publish(string $type, int $revision, int $uid): array
    {
        return Ork3::$Lib->emaildesign->Publish($type, $revision, $uid);
    }

    public function delete(string $type): bool
    {
        return Ork3::$Lib->emaildesign->Delete($type);
    }

    public function preview(string $type, array $design, string $as, int $uid): ?array
    {
        return Ork3::$Lib->emaildesign->Preview($type, $design, $as, $uid);
    }

    /** @return array{error: string, sent: list<string>, failed: array<string, string>} */
    public function test(string $type, array $design, string $as, string $to, int $uid): array
    {
        return Ork3::$Lib->emaildesign->Test($type, $design, $as, $to, $uid);
    }

    public function own_address(int $uid): string
    {
        return Ork3::$Lib->emaildesign->OwnAddress($uid);
    }
}
