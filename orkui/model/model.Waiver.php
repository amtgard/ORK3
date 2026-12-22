<?php

/**
 * Thin pass-through to the Waiver domain class (system/lib/ork3/class.Waiver.php):
 * digital waivers. No SQL and no business logic here; every method forwards
 * unchanged. The trusted writers and Waiver::ingest are deliberately not
 * exposed. Domain methods take the acting user's id, which the controller reads
 * from the session.
 */
class Model_Waiver extends Model
{
    // ---- Config ----------------------------------------------------------

    public function get_config(int $kid): array
    {
        return Waiver::getConfig($kid);
    }

    public function can_configure(int $uid, int $kid): bool
    {
        return Waiver::canConfigure($uid, $kid);
    }

    public function save_config(int $uid, int $kid, array $in): array
    {
        return Waiver::saveConfig($uid, $kid, $in);
    }

    public function test_connection(int $uid, int $kid, array $in): array
    {
        return Waiver::testConnection($uid, $kid, $in);
    }

    public function rotate_webhook(int $uid, int $kid): array
    {
        return Waiver::rotateWebhook($uid, $kid);
    }

    public function modes_for_ui(): array
    {
        return Waiver::modesForUi();
    }

    public function signing_available(int $kid): bool
    {
        return Waiver::signingAvailable($kid);
    }

    public function preview_link_url(int $uid, int $kid, string $tpl): array
    {
        return Waiver::previewLinkUrl($uid, $kid, $tpl);
    }

    // ---- Status ----------------------------------------------------------

    public function status_for(int $mid, bool $repair = false): array
    {
        return Waiver::statusFor($mid, $repair);
    }

    public function notice_for(array $status): ?array
    {
        return Waiver::noticeFor($status);
    }

    public function officer_view(int $uid, int $mid): ?array
    {
        return Waiver::officerView($uid, $mid);
    }

    public function can_verify_player(int $uid, int $mid): bool
    {
        return Waiver::canVerifyPlayer($uid, $mid);
    }

    // ---- Signing ---------------------------------------------------------

    public function begin_signing(int $mid, string $via): array
    {
        return Waiver::beginSigning($mid, $via);
    }

    public function check_pending(int $mid, bool $manual = false): array
    {
        return Waiver::checkPending($mid, $manual);
    }

    public function handle_webhook(string $mode, int $kid, string $token, string $raw, array $post, array $headers = []): array
    {
        return Waiver::handleWebhook($mode, $kid, $token, $raw, $post, $headers);
    }

    public function sync_player(int $uid, int $mid): array
    {
        return Waiver::syncPlayer($uid, $mid);
    }

    public function sync_kingdom(int $uid, int $kid): array
    {
        return Waiver::syncKingdom($uid, $kid);
    }

    public function install_webhook(int $uid, int $kid): array
    {
        return Waiver::installWebhook($uid, $kid);
    }

    public function remove_webhook(int $uid, int $kid): array
    {
        return Waiver::removeWebhook($uid, $kid);
    }

    // ---- Tokens ----------------------------------------------------------

    public function issue_sign_token(int $uid, int $mid): array
    {
        return Waiver::issueSignToken($uid, $mid);
    }

    public function verify_sign_token(string $t): ?array
    {
        return Waiver::verifySignToken($t);
    }

    public function clean_token(string $t): string
    {
        return Waiver::cleanToken($t);
    }

    // ---- Officer lists ---------------------------------------------------

    public function roster(int $uid, int $kid, string $filter, int $parkId = 0): array
    {
        return Waiver::roster($uid, $kid, $filter, $parkId);
    }

    public function counts(int $kid): array
    {
        return Waiver::counts($kid);
    }

    // ---- URLs ------------------------------------------------------------

    public function ui_route(string $r): string
    {
        return Waiver::uiRoute($r);
    }
}
