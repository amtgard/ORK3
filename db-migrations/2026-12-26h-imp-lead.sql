-- IMP: Marketing leads, people who run Marketing for a group without holding office.
--
-- ork_imp_member.role   'member' uses the tools; 'lead' also approves, publishes
--     and manages members, in that one group only. Officers (ORK admins for
--     Amtgard) appoint leads. Everyone already on a team stays a member.
--
-- Idempotent: MODIFY to the same definition is a no-op. DDL only, no data. Safe
-- to re-run. Run after 2026-12-07-imp-foundation.sql.

ALTER TABLE ork_imp_member
  MODIFY COLUMN role ENUM('member', 'lead') NOT NULL DEFAULT 'member';
