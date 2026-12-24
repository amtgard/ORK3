-- CMS editor safety.
--   ork_cms_draft           the private working copy of a page or post that is
--                           already public. Saving writes here; "Update live
--                           page" copies it to the page and removes the row.
--   ork_cms_revision.kind   what made this version: 'auto' (autosave, collapsed
--                           so typing cannot push good versions out of the
--                           history), 'save', 'publish' or 'restore'.
--   ork_cms_page.noindex    "Hide from search": noindex tag, left out of the sitemap.
-- Idempotent, DDL only.

CREATE TABLE IF NOT EXISTS `ork_cms_draft` (
  `owner_type`  enum('page','post') NOT NULL,
  `owner_id`    int(11)             NOT NULL,
  `version`     bigint(20) unsigned NOT NULL,
  `meta_json`   longtext            DEFAULT NULL,
  `blocks_json` longtext            DEFAULT NULL,
  `updated_by`  int(11)             DEFAULT NULL,
  `updated_at`  datetime            NOT NULL,
  PRIMARY KEY (`owner_type`,`owner_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `ork_cms_revision`
  ADD COLUMN IF NOT EXISTS `kind` enum('auto','save','publish','restore') NOT NULL DEFAULT 'save' AFTER `author_id`;

ALTER TABLE `ork_cms_page`
  ADD COLUMN IF NOT EXISTS `noindex` tinyint(1) NOT NULL DEFAULT 0 AFTER `meta_description`;
