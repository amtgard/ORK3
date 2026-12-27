-- ORK3 — IMP Marketing Planner: room for every photo credit
-- =============================================================================
-- ork_imp_plan_asset.credit_line holds one "Photo: {credit}" line per
-- credit-required library photo an attachment was made from. An attachment
-- names at most 12 photos (ImpPlanAsset::MAX_PHOTOS) and a credit is at most
-- 120 characters, so the lines can pass the old VARCHAR(500); the server used
-- to cut them to fit, which dropped required credits. TEXT holds them all; the
-- server never truncates a credit line.
--
-- Fresh installs get TEXT from 2026-12-08e-imp-planner.sql; this ALTER brings
-- an existing table up to the same shape.
--
-- Idempotent: MODIFY to the same definition is a no-op on re-run. DDL only, no
-- data change (widening keeps every value).
ALTER TABLE `ork_imp_plan_asset`
  MODIFY COLUMN `credit_line` TEXT
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '';
