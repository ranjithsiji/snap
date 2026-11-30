-- Public results reports (CampaignReport).
--
-- Applied by the deploy script's `php bin/console schema:update`, which
-- generates exactly these statements; written out here for reviewing or
-- applying by hand on ToolsDB, the same way as
-- 2026-11-30-image-review.sql:
--
--   mariadb --defaults-file=$HOME/replica.my.cnf -h tools.db.svc.wikimedia.cloud \
--       <credential-user>__snap < migrations/2026-11-30-campaign-report.sql
--
-- Purely additive: one new, empty table. Juror comments on votes need no
-- change — vote.comment already exists.

CREATE TABLE campaign_report (
    id INT AUTO_INCREMENT NOT NULL,
    data JSON NOT NULL,
    winner_count INT NOT NULL,
    includes_comments TINYINT NOT NULL,
    published_at DATETIME NOT NULL,
    published_by VARCHAR(255) NOT NULL,
    campaign_id INT NOT NULL,
    UNIQUE INDEX uniq_report_campaign (campaign_id),
    PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4;

ALTER TABLE campaign_report
    ADD CONSTRAINT FK_196C0E29F639F774 FOREIGN KEY (campaign_id) REFERENCES campaign (id) ON DELETE CASCADE;

-- To undo (removes every published report):
--
--   DROP TABLE campaign_report;
