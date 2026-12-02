<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Bonus credits',
    'description' => 'Credits a kingdom or park grants outside sign-ins, by category. [List the categories](op:listBonusCreditCategories) an organisation offers, and see [which kingdoms adopted a category](op:listBonusCreditCategoryAdoptions), [whether outside credits reach a kingdom](op:getKingdomBonusCreditOutsideSetting) and [who may grant](op:listKingdomBonusCreditGranters). '
        . 'Before granting, check [a player\'s remaining allowance](op:getBonusCreditCategoryAllowance); [a player\'s bonus credits](op:listPlayerBonusCredits) and [who holds a category](op:listBonusCreditCategoryCredits) show what was given.',
    'operations' => [
        'listBonusCreditCategories',
        'listBonusCreditCategoryAdoptions',
        'getKingdomBonusCreditOutsideSetting',
        'listKingdomBonusCreditGranters',
        'getBonusCreditCategoryAllowance',
        'listPlayerBonusCredits',
        'listBonusCreditCategoryCredits',
    ],
];
