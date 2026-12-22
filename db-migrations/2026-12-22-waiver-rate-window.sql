-- Digital waivers: a tiny fixed-window counter shared by every web request, so the
-- "I've signed" poll (Waiver/check) can be throttled per player and per kingdom provider key
-- without any in-process state. One row per scope_key ('p:<mundane_id>' / 'k:<kingdom_id>:<mode>');
-- window_start is a unix timestamp rounded down to the window, hits the attempts in that window.
CREATE TABLE IF NOT EXISTS ork_waiver_rate (
    scope_key    VARCHAR(64)  NOT NULL,
    window_start INT UNSIGNED NOT NULL,
    hits         INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (scope_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
