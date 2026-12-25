<?php

require_once __DIR__ . '/imp_page.php';

/**
 * Controller_ImpBrand — Brand Guidelines page routes (IMP suite module 'brand').
 *
 * Route=ImpBrand[/index]                no scope: the viewer's first Brand page, else the Marketing landing
 * Route=ImpBrand/index/{scope}          the brand page (members read, managers edit inline)
 * Route=ImpBrand/public/{scope}         the public brand page; no login; 404 unless IMP and its switch are on
 * Route=ImpBrand/file/{fileId}.{size}   mark file bytes; size master|display|thumb; the viewer may be signed out
 *
 * {scope} is one route segment: 'a' (Amtgard), 'k{id}' or 'p{id}'.
 *
 * The index page goes through the shared ImpPage::impGate() (login, module
 * shipped, role at the scope, IMP on) and sets the shell data plus $Brand
 * (the member brand), $BrandOwn (managers, else null), $BrandQr (the sheet's
 * QR matrix, or null), $BrandAboutDraft (managers of a park with no own About:
 * ['base', 'loaner'], else null) and $BrandStarterRules (Amtgard managers,
 * else []). Mutations live in Controller_ImpBrandAjax.
 */
class Controller_ImpBrand extends Controller
{
    use ImpPage;

    private const FILE_ARG = '/^([1-9][0-9]{0,9})\.(master|display|thumb)$/';

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id); // loads Model_ImpBrand into $this->ImpBrand
        $this->impBoot();
    }

    // -----------------------------------------------------------------------
    // index — the brand page. No token: the module's landing.
    // -----------------------------------------------------------------------
    public function index($token = null)
    {
        if (trim((string) $token, '/') === '') {
            $this->impLanding('brand');
            return;
        }
        $scope = $this->impGate('ImpBrand/index', $token, 'brand', 'main');
        if ($scope === null) {
            return;
        }
        $this->template = '../revised-frontend/ImpBrand_index.tpl';
        $k = (int) $scope['kingdom_id'];
        $p = (int) $scope['park_id'];

        $brand = $this->ImpBrand->brand_resolve($k, $p, 'member');
        if ((int) $brand['Status'] !== 0) {
            $this->impDeny('ImpBrand/index/' . $scope['token'], (string) $brand['Error']);
            return;
        }
        $isManager = ($this->data['ImpRole'] ?? '') === 'manager';

        $own = null;
        $draft = null;
        if ($isManager) {
            $r = $this->ImpBrand->brand_own($k, $p);
            $own = (int) $r['Status'] === 0 ? $r['Own'] : null;
            if ($p > 0 && is_array($own) && trim((string) ($own['about']['short'] ?? '')) === '') {
                $d = $this->ImpBrand->brand_draft_about($k, $p);
                if ((int) $d['Status'] === 0) {
                    $draft = ['base' => (string) $d['Base'], 'loaner' => (string) $d['Loaner']];
                }
            }
        }

        $this->data['Brand'] = $brand['Brand'];
        $this->data['BrandOwn'] = $own;
        $this->data['BrandQr'] = $this->ImpBrand->brand_sheet_qr($k, $p);
        $this->data['BrandAboutDraft'] = $draft;
        $this->data['BrandStarterRules'] = $isManager && $k === 0 && $p === 0 ? $this->ImpBrand->brand_starter_rules() : [];
    }

    // -----------------------------------------------------------------------
    // public — the public brand page. No login. Anything short of a live
    // page is the same bare 404 that says nothing about the scope.
    // -----------------------------------------------------------------------
    public function public($token = null)
    {
        $this->template = '../revised-frontend/ImpBrand_public.tpl';
        $this->data['BrandUnavailable'] = true;
        $this->data['no_index'] = true;
        $this->data['page_title'] = 'Brand';

        $scope = $this->Imp->access_resolve_scope(trim((string) $token, '/'));
        $r = $scope === null ? null
            : $this->ImpBrand->brand_resolve((int) $scope['kingdom_id'], (int) $scope['park_id'], 'public');
        if ($r === null || (int) $r['Status'] !== 0 || !is_array($r['Brand'] ?? null)) {
            http_response_code(404);
            header('X-Robots-Tag: noindex');
            return;
        }
        $k = (int) $scope['kingdom_id'];
        $p = (int) $scope['park_id'];
        $brand = $r['Brand'];
        $listed = !empty($brand['public']['listed']);
        if (!$listed) {
            header('X-Robots-Tag: noindex');
        }

        $press = '';
        foreach ($this->Imp->suite_profile_links($k, $p, 0) as $link) {
            if (($link['Key'] ?? '') === 'press') {
                $press = (string) ($link['Route'] ?? '');
                break;
            }
        }

        $this->data['BrandUnavailable'] = false;
        $this->data['no_index'] = !$listed;
        $this->data['BrandPublic'] = $brand;
        $this->data['BrandQr'] = $this->ImpBrand->brand_sheet_qr($k, $p);
        $this->data['PressRoute'] = $press;
        $this->data['page_title'] = (string) ($brand['scope']['fullName'] ?? 'Brand') . ' — Brand';
        $this->data['page_title_verbatim'] = true;
        $this->data['og'] = $this->publicOg($brand, (string) $scope['token']);
    }

    /** The link card of the public brand page: the group's name, its one-line About and its primary mark. */
    private function publicOg(array $brand, string $token): array
    {
        $about = '';
        foreach ($brand['words']['about'] ?? [] as $a) {
            if (($a['from'] ?? '') === $token) {
                $about = (string) (($a['one'] ?? '') !== '' ? $a['one'] : ($a['short'] ?? ''));
                break;
            }
        }
        $file = $brand['marks'][0]['versions']['full'] ?? null;
        $url = is_array($file) ? (string) ($file['url'] ?? '') : '';
        // Mark URLs are root-relative or absolute; a card needs the whole address.
        if ($url !== '' && $url[0] === '/') {
            $at = parse_url($this->Imp->suite_public_url(''));
            $url = ($at['scheme'] ?? 'https') . '://' . ($at['host'] ?? '') . (isset($at['port']) ? ':' . $at['port'] : '') . $url;
        }
        $og = [
            'title' => (string) ($brand['scope']['fullName'] ?? 'Brand') . ' — Brand guide',
            'description' => $about !== '' ? $about : 'Logos, colors, fonts and words to use.',
            'url' => $this->Imp->suite_public_url('ImpBrand/public/' . $token),
        ];
        return $url === '' ? $og : $og + [
            'image' => $url,
            'image:width' => (int) ($file['w'] ?? 0) ?: '',
            'image:height' => (int) ($file['h'] ?? 0) ?: '',
        ];
    }

    // -----------------------------------------------------------------------
    // file — mark bytes, {fileId}.{size}. Every refusal is the bare 404 of Imp/file.
    // -----------------------------------------------------------------------
    public function file($arg = null)
    {
        $uid = $this->impUid();
        $path = null;
        if (preg_match(self::FILE_ARG, trim((string) $arg, '/'), $m)) {
            $fileId = (int) $m[1];
            if ($this->ImpBrand->brand_can_serve_file($uid, $fileId)) {
                $path = $this->ImpBrand->brand_file_path($fileId, $m[2]);
            }
        }

        // Release the session lock so a page of marks loads in parallel.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if ($path === null || !is_file($path) || !is_readable($path)) {
            http_response_code(404);
            header('Cache-Control: no-store');
            header('Content-Length: 0');
            exit;
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $type = match ($ext) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };
        header('Content-Type: ' . $type);
        header('Content-Length: ' . filesize($path));
        // Revalidate on every use, so a removed or internal-again mark stops showing at once.
        header('Cache-Control: private, no-cache');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }
}
