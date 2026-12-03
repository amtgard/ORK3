<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Bonus credits',
    'description' => 'Credits a kingdom or park grants outside sign-ins, by category. [List the categories](op:listBonusCreditCategories) an organisation offers; a kingdom\'s CREATE officers [define a category](op:createBonusCreditCategory) and [archive](op:archiveBonusCreditCategory) or [restore](op:restoreBonusCreditCategory) it. See [which kingdoms adopted a category](op:listBonusCreditCategoryAdoptions); a kingdom [adopts](op:setKingdomBonusCreditAdoption) an Amtgard-wide category or [withdraws](op:deleteKingdomBonusCreditAdoption) it, [chooses](op:setKingdomBonusCreditOutsideSetting) [whether outside credits reach it](op:getKingdomBonusCreditOutsideSetting), and [names](op:createKingdomBonusCreditGranter) or [removes](op:deleteKingdomBonusCreditGranter) [the granters](op:listKingdomBonusCreditGranters) who may hand its credits out. '
        . 'Before granting, check [a player\'s remaining allowance](op:getBonusCreditCategoryAllowance), then [grant the credit](op:createPlayerBonusCredit) from the park or kingdom page it is given at. [A player\'s bonus credits](op:listPlayerBonusCredits) and [who holds a category](op:listBonusCreditCategoryCredits) show what was given; a credit\'s [class or amount can be changed](op:updateBonusCredit) and [it can be revoked](op:deleteBonusCredit) by the player\'s own officers, the defining kingdom\'s people or its giver.',
    'operations' => [
        'listBonusCreditCategories',
        'createBonusCreditCategory',
        'archiveBonusCreditCategory',
        'restoreBonusCreditCategory',
        'listBonusCreditCategoryAdoptions',
        'setKingdomBonusCreditAdoption',
        'deleteKingdomBonusCreditAdoption',
        'getKingdomBonusCreditOutsideSetting',
        'setKingdomBonusCreditOutsideSetting',
        'listKingdomBonusCreditGranters',
        'createKingdomBonusCreditGranter',
        'deleteKingdomBonusCreditGranter',
        'getBonusCreditCategoryAllowance',
        'listPlayerBonusCredits',
        'createPlayerBonusCredit',
        'deleteBonusCredit',
        'updateBonusCredit',
        'listBonusCreditCategoryCredits',
    ],
];
