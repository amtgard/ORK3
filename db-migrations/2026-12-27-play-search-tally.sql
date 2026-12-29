-- ============================================================================
-- play.amtgard.com search tallies: what happens when someone looks for a park.
--
-- Written by PlayStats::Record() (called by the play site's own proxy) and read
-- by the ORK-admin report Reports/play_amtgard.
--
-- ANONYMOUS BY DESIGN, like ork_signin_tally and ork_api_tally: daily counts
-- only. No IP, no player, no session and no typed text. A location is kept only
-- for searches that found no parks, rounded to 0.1 degree (about 10 km).
--
-- Additive and re-runnable. Apply BEFORE or WITH the code deploy; if the code
-- lands first the inserts fail silently and the play site is unaffected.
-- ============================================================================

-- step 'started' = a search began; 'clicked' = the first park opened from that
-- search (at most one per search); every other step is how the search ended.
CREATE TABLE IF NOT EXISTS `ork_play_search_tally` (
  `day`      date             NOT NULL,
  `method`   varchar(16)      NOT NULL,
  `step`     varchar(24)      NOT NULL,
  `searches` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`day`, `method`, `step`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `ork_play_click_tally` (
  `day`        date             NOT NULL,
  `park_id`    int(11)          NOT NULL,
  `click_type` varchar(16)      NOT NULL,
  `clicks`     int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`day`, `park_id`, `click_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `ork_play_gap_tally` (
  `day`       date             NOT NULL,
  `latitude`  decimal(4,1)     NOT NULL,
  `longitude` decimal(5,1)     NOT NULL,
  `searches`  int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`day`, `latitude`, `longitude`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Names for the areas above, looked up from Google once per area when the report
-- is opened. Empty strings mean Google had no name for it (open water, say).
CREATE TABLE IF NOT EXISTS `ork_play_area` (
  `latitude`    decimal(4,1) NOT NULL,
  `longitude`   decimal(5,1) NOT NULL,
  `city`        varchar(100) NOT NULL DEFAULT '',
  `province`    varchar(100) NOT NULL DEFAULT '',
  `postal_code` varchar(20)  NOT NULL DEFAULT '',
  PRIMARY KEY (`latitude`, `longitude`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
