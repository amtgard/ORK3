<?php

/**
 * Controller_ApiDocs - the in-app API v2 documentation explorer (F-26).
 *
 * Route=ApiDocs                the RapiDoc explorer, rendered from the committed spec
 * Route=ApiDocs/spec           streams orkservice/Api/spec/openapi.v2.json to the explorer (same origin)
 * Route=ApiDocs/legacy         the v1 reference (placeholder until Phase 5)
 * Route=ApiDocs/migration      the v1 to v2 migration guide (placeholder until Phase 5)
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
        // KEY_RE ends in a bare `$`, which accepts a trailing newline; refuse any surrounding whitespace.
        $parsed = ($key === '' || $key !== trim($key)) ? null : ApiKey::parse_key($key);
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
        $this->shell('ApiDocs_placeholder.tpl', 'API v1 Reference');
        $this->data['PlaceholderTitle'] = 'API v1 reference';
        $this->data['PlaceholderText'] = 'The v1 reference and its deprecation status are coming soon.';
    }

    public function migration($p = null)
    {
        if (!$this->require_login('ApiDocs/migration')) {
            return;
        }
        $this->shell('ApiDocs_placeholder.tpl', 'API Migration Guide');
        $this->data['PlaceholderTitle'] = 'Migrating from v1 to v2';
        $this->data['PlaceholderText'] = 'The v1 to v2 migration guide is coming soon.';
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
