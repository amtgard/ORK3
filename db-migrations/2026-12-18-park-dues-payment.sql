-- Dues Pay Helper: each park can configure how its members pay dues online.
-- dues_instructions: free text shown in the dues-payment modal (plain text).
-- dues_cta_type:     which button the modal offers. 'None' = feature off for the
--                    park; 'PrimeMinister' = disabled button pointing members at
--                    the park's Prime Minister.
-- dues_cta_url:      payment link (PayPal/Venmo/CashApp) or, for Zelle, the
--                    email/phone members send to. Stored already normalized.
ALTER TABLE `ork_park`
  ADD COLUMN IF NOT EXISTS `dues_instructions` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `dues_cta_type` enum('None','PayPal','Zelle','CashApp','Venmo','PrimeMinister') NOT NULL DEFAULT 'None',
  ADD COLUMN IF NOT EXISTS `dues_cta_url` varchar(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '';
