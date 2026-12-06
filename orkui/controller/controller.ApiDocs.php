<?php

/**
 * Controller_ApiDocs - the in-app API v2 documentation explorer (F-26).
 *
 * Route=ApiDocs                the RapiDoc explorer, rendered from the committed spec
 * Route=ApiDocs/spec           streams orkservice/Api/spec/openapi.v2.json to the explorer (same origin)
 * Route=ApiDocs/legacy         the v1 reference: docs/api/v1-reference.md and the list of v1 methods (V-08)
 * Route=ApiDocs/migration      the v1 to v2 migration guide: docs/api/v2-migration.md and the full map (V-09)
 *
 * Access (decision U9): every action needs an ORK login (any logged-in player; logged out
 * goes to the login page and returns here), is noindex, and loads no third-party script (F-33
 * flag). This is a speed bump against drive-by scanning of the spec, NOT a security control:
 * the source is public and the design assumes the spec is public knowledge.
 *
 * The page never carries the viewer's website session token. Try-it calls go to the origin
 * the page is served from (the CSP below also restricts connect-src to 'self'), so a dev or
 * staging box never calls production.
 */
class Controller_ApiDocs extends Controller
{
    /** Constant path (the committed spec); never influenced by the request. */
    private const SPEC_FILE = DIR_SERVICE . 'Api/spec/openapi.v2.json';

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->data['no_index'] = true;
    }

    public function index($p = null)
    {
        if (!$this->require_login('ApiDocs')) {
            return;
        }
        $this->shell('ApiDocs_index.tpl', 'API Documentation');
        $this->data['SpecUrl'] = UIR . 'ApiDocs/spec';
        // A publishable, public-scope docs key, when the deployment configures one, so public
        // operations (GET /v2/ping) work in Try-it without the developer pasting a key.
        // The config files define ORK_API_DOCS_KEY from the environment (empty when unset).
        $key = defined('ORK_API_DOCS_KEY') ? (string)ORK_API_DOCS_KEY : '';
        if ($key === '') {
            $key = (string)getenv('ORK_API_DOCS_KEY');
        }
        $parsed = $key === '' ? null : ApiKey::parse_key($key);
        $this->data['DocsKey'] = ($parsed !== null && $parsed['type'] === 'publishable') ? $key : '';
    }

    public function spec($p = null)
    {
        if (!$this->require_login('ApiDocs')) {
            return;
        }
        $json = is_file(self::SPEC_FILE) ? file_get_contents(self::SPEC_FILE) : false;
        if (!headers_sent()) {
            header('X-Robots-Tag: noindex');
            header('Cache-Control: private, no-store');
        }
        if (!is_string($json) || $json === '') {
            if (!headers_sent()) {
                http_response_code(503);
                header('Content-Type: application/json');
                header('Retry-After: 60');
            }
            echo json_encode(['error' => 'spec_unavailable', 'detail' => 'The OpenAPI document is not available.']);
            exit;
        }
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
        }
        echo $json;
        exit;
    }

    public function legacy($p = null)
    {
        if (!$this->require_login('ApiDocs/legacy')) {
            return;
        }
        $this->load_model('ApiDocs');
        $this->shell('ApiDocs_legacy.tpl', 'API v1 Reference');
        $this->guide_data('legacy');
        $this->data['Deprecation'] = $this->ApiDocs->deprecation();
        $this->data['Methods'] = $this->ApiDocs->legacy_rows(null, $this->ApiDocs->migration_anchors());
    }

    public function migration($p = null)
    {
        if (!$this->require_login('ApiDocs/migration')) {
            return;
        }
        $this->load_model('ApiDocs');
        $this->shell('ApiDocs_migration.tpl', 'API Migration Guide');
        $this->guide_data('migration');
        $this->data['Deprecation'] = $this->ApiDocs->deprecation();
        $this->data['Mapping'] = $this->ApiDocs->mapping_rows($this->ApiDocs->migration_anchors());
    }

    /** The rendered Markdown guide for a page, in the variables the shared guide partial reads. */
    private function guide_data(string $page): void
    {
        $g = $this->ApiDocs->guide($page);
        $this->data['GuideHtml'] = $g['html'];
        $this->data['GuideToc'] = $g['toc'];
        $this->data['GuideUpdated'] = $g['updated'];
        $this->data['Error'] = $g['error'];
    }

    /** Template, title and the page-level headers every action of this controller shares. */
    private function shell(string $template, string $title): void
    {
        $this->template = '../revised-frontend/' . $template;
        $this->data['page_title'] = $title;
        $this->data['suppress_third_party_scripts'] = true;
        if (!headers_sent()) {
            header('X-Robots-Tag: noindex');
            header('Cache-Control: no-store');
            header("Content-Security-Policy: frame-ancestors 'none'; connect-src 'self'");
        }
    }
}
