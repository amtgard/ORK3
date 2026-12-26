-- Which A&S entry an award recommendation was made from. The judging form shows a judge the
-- recommendation they already made for the entry in front of them; ork_recommendations only knows the
-- player, so an older, unrelated recommendation for the same player was shown instead (and, under
-- anonymous judging, gave away who the artisan was).
-- Idempotent.
CREATE TABLE IF NOT EXISTS ork_as_entry_recommendation (
    recommendations_id INT NOT NULL PRIMARY KEY,
    entry_id           INT NOT NULL,
    created_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_as_entry_rec_entry (entry_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
