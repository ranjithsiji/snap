-- Campaign activity logs: links each activity entry to its campaign.
--
-- Applied by the deploy script's `php bin/console schema:update`, which
-- generates exactly these statements. The deploy then runs
-- `php bin/console activity:backfill`, which fills campaign_id on entries
-- written before the column existed; the UPDATEs below are the same
-- back-fill, for applying everything by hand on ToolsDB:
--
--   mariadb --defaults-file=$HOME/replica.my.cnf -h tools.db.svc.wikimedia.cloud \
--       <credential-user>__snap < migrations/2026-11-30-activity-campaign.sql
--
-- Additive: one nullable column and an index. Entries about rounds that
-- have since been deleted cannot be traced and stay unlinked; new ones
-- record their campaign as they are written.

ALTER TABLE activity_log ADD campaign_id INT DEFAULT NULL;
CREATE INDEX idx_activity_campaign ON activity_log (campaign_id, created_at);

UPDATE activity_log SET campaign_id = subject_id
WHERE campaign_id IS NULL AND subject_type = 'Campaign' AND subject_id IS NOT NULL;

UPDATE activity_log l JOIN round r ON r.id = l.subject_id
SET l.campaign_id = r.campaign_id
WHERE l.campaign_id IS NULL AND l.subject_type = 'Round';

UPDATE activity_log l
JOIN round_image ri ON ri.id = l.subject_id
JOIN round r ON r.id = ri.round_id
SET l.campaign_id = r.campaign_id
WHERE l.campaign_id IS NULL AND l.subject_type = 'RoundImage';

-- To undo:
--
--   DROP INDEX idx_activity_campaign ON activity_log;
--   ALTER TABLE activity_log DROP campaign_id;
