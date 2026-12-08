<?php

/**
 * Model_ImpBrand — thin snake_case facade over ImpBrand (Brand Guidelines),
 * ImpBrandMedia (mark files) and ImpPrintQr's bare matrix. No domain logic:
 * every method delegates after setting the acting user from the session.
 *
 * Closed (Global Constraints, "Module models are closed"): Model::__call
 * would forward any unknown method to a fresh, actor-less ImpBrand, so it is
 * overridden to throw. The lib's actor-free reads for the Press Kit
 * (pressView, ownFacts) are not offered here, and brand_resolve() takes only
 * the 'member' and 'public' audiences.
 */
class Model_ImpBrand extends Model
{
    private const AUDIENCES = ['member', 'public'];

    public function __call($m, $a)
    {
        throw new BadMethodCallException($m);
    }

    // -----------------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------------

    /** The resolved brand: ['Status', 'Error', 'Brand']. 'member' needs a role at the scope; 'public' needs its page on. */
    public function brand_resolve(int $k, int $p, string $audience = 'member'): array
    {
        if (!in_array($audience, self::AUDIENCES, true)) {
            return ['Status' => 1, 'Error' => 'Unknown audience.'];
        }
        return $this->brands()->resolve($k, $p, $audience);
    }

    /** The scope's own raw values for the editors (managers): ['Status', 'Error', 'Own']. */
    public function brand_own(int $k, int $p): array
    {
        return $this->brands()->own($k, $p);
    }

    public function brand_has_own(int $k, int $p): bool
    {
        return $this->brands()->hasOwn($k, $p);
    }

    /** @return array{On:bool, Listed:bool, Url:string} */
    public function brand_public_state(int $k, int $p): array
    {
        return $this->brands()->publicState($k, $p);
    }

    public function brand_log(int $k, int $p, int $limit = 50): array
    {
        return $this->brands()->log($k, $p, $limit);
    }

    /** S1: ['Status', 'Error', 'Base', 'Loaner'] for a park's starter About (managers). */
    public function brand_draft_about(int $k, int $p): array
    {
        return $this->brands()->draftAbout($k, $p);
    }

    /** S7: hints offered to Amtgard-scope managers. */
    public function brand_starter_rules(): array
    {
        return ImpBrand::STARTER_RULES;
    }

    // -----------------------------------------------------------------------
    // Writes (managers; the lib checks)
    // -----------------------------------------------------------------------

    /** @param mixed $value */
    public function brand_save(int $k, int $p, string $element, $value): array
    {
        return $this->brands()->save($k, $p, $element, $value);
    }

    public function brand_reset(int $k, int $p, string $element): array
    {
        return $this->brands()->reset($k, $p, $element);
    }

    public function brand_mark_upload(int $k, int $p, int $markId, string $version, array $in, string $tmpPath, string $mime): array
    {
        return $this->brands()->markUpload($k, $p, $markId, $version, $in, $tmpPath, $mime);
    }

    public function brand_mark_save(int $k, int $p, int $markId, array $in): array
    {
        return $this->brands()->markSave($k, $p, $markId, $in);
    }

    public function brand_mark_remove(int $k, int $p, int $markId, string $version = ''): array
    {
        return $this->brands()->markRemove($k, $p, $markId, $version);
    }

    public function brand_set_public(int $k, int $p, bool $on, bool $listed): array
    {
        return $this->brands()->setPublic($k, $p, $on, $listed);
    }

    // -----------------------------------------------------------------------
    // Files
    // -----------------------------------------------------------------------

    /** May $uid (0 = signed out) be sent this mark file? */
    public function brand_can_serve_file(int $uid, int $fileId): bool
    {
        return $this->brands()->canServeFile($uid, $fileId);
    }

    /** Absolute path of a mark file's master|display|thumb, or null when the file or its mark is gone. */
    public function brand_file_path(int $fileId, string $size): ?string
    {
        $ref = $this->brands()->fileRef($fileId);
        if ($ref === null) {
            return null;
        }
        return Ork3::$Lib->impbrandmedia->path((string) $ref['FileKey'], $size);
    }

    public function brand_mark_size_error(): string
    {
        return ImpBrandMedia::sizeError();
    }

    // -----------------------------------------------------------------------
    // The brand sheet's QR code
    // -----------------------------------------------------------------------

    /**
     * ['size' => int, 'rows' => list<string>] for the public brand page when
     * it is on, else for the group's ORK profile; null on failure.
     */
    public function brand_sheet_qr(int $k, int $p): ?array
    {
        $state = $this->brands()->publicState($k, $p);
        $target = $state['On'] && $state['Url'] !== '' ? (string) $state['Url'] : ImpPrintQr::scopeUrl($k, $p);
        $r = ImpPrintQr::matrixEnvelope($target);
        if ((int) ($r['Status'] ?? 1) !== 0 || !is_array($r['Rows'] ?? null)) {
            return null;
        }
        return ['size' => (int) $r['Size'], 'rows' => array_values($r['Rows'])];
    }

    // -----------------------------------------------------------------------
    // The lib singleton, handed the session user as actor before use
    // -----------------------------------------------------------------------

    private function uid(): int
    {
        return isset($this->session->user_id) ? (int) $this->session->user_id : 0;
    }

    private function brands(): ImpBrand
    {
        $o = Ork3::$Lib->impbrand;
        $o->setActor($this->uid());
        return $o;
    }
}
