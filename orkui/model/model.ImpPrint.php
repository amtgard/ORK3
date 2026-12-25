<?php

/**
 * Model_ImpPrint — thin snake_case facade over ImpPrint (fill from events
 * and park days), ImpPrintQr (QR codes) and ImpDesign (saved designs). No
 * domain logic: every method delegates after setting the acting user from
 * the session.
 *
 * Closed (Global Constraints, "Module models are closed"): Model::__call
 * would forward any unknown method to a fresh, actor-less ImpPrint, so it is
 * overridden to throw. The suite hooks (suiteRecent, suiteParkRows,
 * suiteParkTransferred) are the shell's, not this model's.
 *
 * Photo reads, the scope gate and CSRF stay on Model_Imp.
 */
class Model_ImpPrint extends Model
{
    public function __call($m, $a)
    {
        throw new BadMethodCallException($m);
    }

    // -----------------------------------------------------------------------
    // Fill: events and park days
    // -----------------------------------------------------------------------

    /** ['Status', 'Error', 'Events'] — upcoming events for the picker. */
    public function print_events(int $k, int $p): array
    {
        return $this->prints()->events($k, $p);
    }

    /** ['Status', 'Error', 'Event'] — one event's facts for a flyer. */
    public function print_event(int $k, int $p, int $eventId, int $detailId = 0): array
    {
        return $this->prints()->event($k, $p, $eventId, $detailId);
    }

    /** ['Status', 'Error', 'Park'] — a park's facts and park days (park scopes only). */
    public function print_park(int $k, int $p): array
    {
        return $this->prints()->park($k, $p);
    }

    // -----------------------------------------------------------------------
    // QR
    // -----------------------------------------------------------------------

    /** ['Status', 'Error', 'Qr'] — the code for one target in [k,p]. */
    public function print_qr(int $k, int $p, array $target): array
    {
        return $this->qrs()->build($k, $p, $target);
    }

    /** print_qr() with a counted short link in the code. Payload Qr (with Code) and Scans (the design's visits so far). */
    public function print_link(int $k, int $p, array $target, int $designId): array
    {
        return $this->qrs()->buildCounted($k, $p, $target, $designId);
    }

    /** @return array{PublicHost:string, IsTestServer:bool} */
    public function print_qr_env(): array
    {
        return [
            'PublicHost' => (string) parse_url(ImpPrintQr::publicBase(), PHP_URL_HOST),
            'IsTestServer' => ImpPrintQr::isTestServer(),
        ];
    }

    // -----------------------------------------------------------------------
    // Saved designs
    // -----------------------------------------------------------------------

    /** $in: DesignId, Name, Doc, Rev, TemplateSourceId. A stale Rev answers Status 1, Conflict true, Rev. */
    public function design_save(int $k, int $p, array $in): array
    {
        return $this->designs()->save($k, $p, $in);
    }

    public function design_get(int $designId, int $k, int $p): array
    {
        return $this->designs()->get($designId, $k, $p);
    }

    public function design_list(int $k, int $p): array
    {
        return $this->designs()->listFor($k, $p);
    }

    public function design_rename(int $designId, string $name): array
    {
        return $this->designs()->rename($designId, $name);
    }

    public function design_delete(int $designId): array
    {
        return $this->designs()->delete($designId);
    }

    /** ['Status', 'Error', 'Templates'] — templates open from [k,p]: enabled ancestors' (nearest first), then own. */
    public function design_templates(int $k, int $p): array
    {
        return $this->designs()->templatesFor($k, $p);
    }

    /** Publish or stop sharing a design as a template (managers of its scope). Payload IsTemplate. */
    public function design_set_template(int $designId, bool $on): array
    {
        return $this->designs()->setTemplate($designId, $on);
    }

    public function design_duplicate(int $designId, int $k, int $p): array
    {
        return $this->designs()->duplicate($designId, $k, $p);
    }

    /** A design as another module shows it (with its current Rev), or null. */
    public function design_summary(int $designId, int $k, int $p): ?array
    {
        return $this->designs()->summary($designId, $k, $p);
    }

    // -----------------------------------------------------------------------
    // The Planner handoff (spec §7.4 item 3)
    // -----------------------------------------------------------------------

    /**
     * Model_ImpPlan::item_handoff() for a plan item opened in Print Studio at
     * [k,p], or null: no item, the Planner is not shipped, the item is not
     * attachable from here, or anything in the Planner fails (the studio
     * still opens, without the attach buttons).
     */
    public function print_plan(int $planItemId, int $k, int $p, int $replaceAssetId = 0): ?array
    {
        if ($planItemId <= 0 || !ImpSuite::shipped('planner')) {
            return null;
        }
        try {
            if (!class_exists('Model_ImpPlan', false)) {
                require_once __DIR__ . '/model.ImpPlan.php';
            }
            $plan = new Model_ImpPlan();
            $plan->session = $this->session;
            $h = $plan->item_handoff($planItemId, $k, $p, max(0, $replaceAssetId));
            return is_array($h) ? $h : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    // -----------------------------------------------------------------------
    // The lib singletons, handed the session user as actor before use
    // -----------------------------------------------------------------------

    private function uid(): int
    {
        return isset($this->session->user_id) ? (int) $this->session->user_id : 0;
    }

    private function prints(): ImpPrint
    {
        $o = Ork3::$Lib->impprint;
        $o->setActor($this->uid());
        return $o;
    }

    private function qrs(): ImpPrintQr
    {
        $o = Ork3::$Lib->impprintqr;
        $o->setActor($this->uid());
        return $o;
    }

    private function designs(): ImpDesign
    {
        $o = Ork3::$Lib->impdesign;
        $o->setActor($this->uid());
        return $o;
    }
}
