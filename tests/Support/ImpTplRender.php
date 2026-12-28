<?php

declare(strict_types=1);

/**
 * Renders a revised-frontend template with fixture data, for template render
 * tests (plan Ruling P13): include the .tpl with $data extracted into scope and
 * return the HTML it prints.
 */
trait ImpTplRender
{
    private function impRender(string $tpl, array $data): string
    {
        if (!defined('UIR')) {
            define('UIR', 'index.php?Route=');
        }
        if (!defined('HTTP_TEMPLATE')) {
            define('HTTP_TEMPLATE', '/orkui/template/');
        }
        if (!defined('DIR_TEMPLATE')) {
            define('DIR_TEMPLATE', DIR_UI . 'template/');
        }
        $__impTplPath = DIR_TEMPLATE . 'revised-frontend/' . $tpl;
        extract($data);
        ob_start();
        try {
            include $__impTplPath;
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        }

        return (string) ob_get_clean();
    }

    /** The page's window.ImpConfig, decoded. */
    private function impConfig(string $html): array
    {
        $this->assertSame(1, preg_match('#<script>window\.ImpConfig = (.*?);</script>#s', $html, $m), 'window.ImpConfig is printed once');
        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
