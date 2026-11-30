-- Court Planner notes: the people a non-award line is about ("officer changeover":
-- the outgoing and incoming Champion; "autocrat announcements": the autocrat).
-- Optional, any number per note. A join table rather than a text column so each
-- person is a real player link: the planner shows them as pills, the Order of Court
-- and Court Cards print their personas, and a persona change follows them.
-- Rows go with their note (Court::removeNote deletes both); the note's row_version
-- is bumped whenever its people change, so the planner heartbeat carries the edit.
CREATE TABLE IF NOT EXISTS ork_court_note_person (
    court_note_id  INT UNSIGNED NOT NULL,
    mundane_id     INT UNSIGNED NOT NULL,
    sort_order     INT NOT NULL DEFAULT 0,
    PRIMARY KEY (court_note_id, mundane_id),
    KEY idx_mundane (mundane_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
