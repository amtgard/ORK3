<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * RecommendationVisibility::listAccess: what a kingdom or park Recommendations
 * tab lists for a viewer. "Public" means any signed-in player; a visitor with
 * no session is told to log in whatever the kingdom chose, which is the rule
 * the player profile already applies.
 */
final class RecommendationListAccessTest extends TestCase
{
    public function testSignedOutViewerMustLogInEvenWhenTheKingdomPublishesRecs(): void
    {
        $this->assertSame('login', RecommendationVisibility::listAccess(0, true, false));
        $this->assertSame('login', RecommendationVisibility::listAccess(0, false, false));
        $this->assertSame('login', RecommendationVisibility::listAccess(-1, true, true));
    }

    public function testSignedInPlayerSeesEverythingWhenPublic(): void
    {
        $this->assertSame('all', RecommendationVisibility::listAccess(42, true, false));
    }

    public function testSignedInPlayerSeesOnlyTheirOwnWhenPrivate(): void
    {
        $this->assertSame('own', RecommendationVisibility::listAccess(42, false, false));
    }

    public function testManagersSeeEverythingWhateverTheSetting(): void
    {
        $this->assertSame('all', RecommendationVisibility::listAccess(42, false, true));
        $this->assertSame('all', RecommendationVisibility::listAccess(42, true, true));
    }
}
