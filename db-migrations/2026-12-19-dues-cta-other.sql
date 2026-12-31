-- Dues Pay Helper: add the 'Other' payment type ("Other website") — a park's
-- own https dues-payment page on any host. MODIFY re-states the full enum, so
-- running it again is a no-op.
ALTER TABLE `ork_park`
  MODIFY COLUMN `dues_cta_type` enum('None','PayPal','Zelle','CashApp','Venmo','PrimeMinister','Other') NOT NULL DEFAULT 'None';
