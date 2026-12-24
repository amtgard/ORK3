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

    /** The choices the editor offers. */
    public function options(): array
    {
        return [
            'tags'     => array_map(static fn (array $t): string => $t[0], EmailRender::TAGS),
            'links'    => EmailRender::LINKS,
            'when'     => EmailRender::WHEN,
            'triggers' => EmailDesign::TRIGGERS,
            'limits'   => EmailDesign::BLOCKS,
            'days'     => [EmailDesign::MIN_DAYS, EmailDesign::MAX_DAYS],
        ];
    }

    public function create(string $name, string $copy, int $uid): ?string
    {
        return Ork3::$Lib->emaildesign->Create($name, $copy, $uid);
    }

    public function save(string $type, int $revision, array $design, int $uid): ?int
    {
        return Ork3::$Lib->emaildesign->Save($type, $revision, $design, $uid);
    }

    public function publish(string $type, int $revision, int $uid): array
    {
        return Ork3::$Lib->emaildesign->Publish($type, $revision, $uid);
    }

    public function stop(string $type, int $revision, int $uid): ?int
    {
        return Ork3::$Lib->emaildesign->Stop($type, $revision, $uid);
    }

    public function delete(string $type): bool
    {
        return Ork3::$Lib->emaildesign->Delete($type);
    }

    public function preview(string $type, array $design, string $as, int $uid): ?array
    {
        return Ork3::$Lib->emaildesign->Preview($type, $design, $as, $uid);
    }

    public function test(string $type, array $design, string $as, int $uid): string
    {
        return Ork3::$Lib->emaildesign->Test($type, $design, $as, $uid);
    }
}
