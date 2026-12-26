<?php

declare(strict_types=1);

/**
 * For tests that assert on the text of templates, scripts and controllers.
 */
trait ReadsSourceFiles
{
    private static function read(string $rel): string
    {
        $path = dirname(__DIR__, 2) . '/' . $rel;
        self::assertFileExists($path, $rel . ' is missing');
        return (string) file_get_contents($path);
    }

    /**
     * Source with COMMENTS REMOVED -- PHP block/line comments and HTML comments.
     * For "this file must not do X" assertions: the files explain at length what
     * they deliberately do NOT do, and raw text would fail on the explanation
     * rather than on the mistake.
     */
    private static function code(string $rel): string
    {
        $out = '';
        foreach (token_get_all(self::read($rel)) as $t) {
            if (is_array($t)) {
                if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) {
                    continue;
                }
                $out .= $t[1];
            } else {
                $out .= $t;
            }
        }
        $out = preg_replace('/<!--.*?-->/s', '', $out);
        return (string) preg_replace('#/\*.*?\*/#s', '', $out);
    }

    /**
     * Functions that belong to _ka_modal_core.tpl. The admin consoles use them
     * and must not define their own.
     *
     * @return list<array{string}>
     */
    public static function engineInternalProvider(): array
    {
        return array_map(static fn ($n) => [$n], [
            'kaOpenModal', 'kaCloseModal', 'kaConfirm', 'kaCloseConfirm',
            'kaFeedback', 'kaClearFeedback', 'kaMarkClean', 'kaIsDirty',
            'kaSnapshot', 'kaResetFields', 'kaFocusFirst', 'kaFocusables',
            'kaRestoreFocus', 'kaOpenerNow', 'kaBoxOf', 'kaTop',
            'kaRegisterModal', 'kaEsc', 'kaPost', 'kaAc', 'kaPlayerFlags',
        ]);
    }
}
