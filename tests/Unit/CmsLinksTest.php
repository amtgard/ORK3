<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** CmsLinks — which links a page holds, and which of them a visitor cannot follow. */
final class CmsLinksTest extends TestCase
{
    public function testFindsButtonsCardsAndLinksInText(): void
    {
        $links = (new CmsLinks())->LinksIn([
            'heading' => 'Welcome',
            'body'    => '<p>See <a href="/orkui/index.php?Route=Atlas">the map</a>.</p>',
            'ctas'    => [['label' => 'Join', 'href' => '#join'], ['label' => '', 'href' => '#']],
            'image'   => ['media_id' => 4, 'url' => '/assets/cms-media/x.jpg'],
        ]);
        self::assertSame([
            ['href' => '/orkui/index.php?Route=Atlas', 'label' => 'the map'],
            ['href' => '#join', 'label' => 'Join'],
        ], $links, 'A photo is not a link, and a button with no words on it is not drawn.');
    }

    public function testVerdictsThatNeedNoDatabase(): void
    {
        $links = new CmsLinks();
        self::assertSame('', $links->Problem('mailto:someone@example.com', 'global', 0));
        self::assertSame('', $links->Problem('#meet', 'global', 0));
        self::assertSame('', $links->Problem('https://example.com/x', 'global', 0));
        self::assertNotSame('', $links->Problem('#', 'global', 0));
    }
}
