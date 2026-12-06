-- API v2 H-08 (performance pass): ork_awards has no index that starts with award_id (it is the second
-- column of idx_awards_mundane_award_rank_date), so the award-catalogue reference counts read the whole
-- table: ApiDataAwardCatalog::award_references ("player_awards") and the NOT EXISTS guard in
-- ::delete_award each scan all ~401k index entries (30-44 ms on the local mirror) for one award id.
-- With this index both are a ref lookup. Deploy before the code (the code does not depend on it; it only
-- gets faster). Idempotent.
ALTER TABLE `ork_awards` ADD INDEX IF NOT EXISTS `idx_awards_award_id` (`award_id`);
