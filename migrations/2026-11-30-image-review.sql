-- Image review: juror flags, manual disqualify/requalify, file-type rule.
--
-- The normal way to apply this is the deploy script, which runs
-- `php bin/console schema:update` and generates exactly these statements
-- from the entity mappings. This file is the same change written out, for
-- reviewing it first or applying it by hand on ToolsDB:
--
--   mariadb --defaults-file=$HOME/replica.my.cnf -h tools.db.svc.wikimedia.cloud \
--       <credential-user>__snap < migrations/2026-11-30-image-review.sql
--
-- (`php bin/console db:check` prints the exact database name.)
--
-- Purely additive: one new table, new columns with defaults. Existing rows
-- keep their behaviour — the file-type rule starts switched off, and no
-- image carries a manual decision. Running schema:update afterwards finds
-- nothing left to do.

-- A juror's report that an image is ineligible, kept after an organizer
-- resolves it (ImageFlag).
CREATE TABLE image_flag (
    id INT AUTO_INCREMENT NOT NULL,
    reason VARCHAR(500) NOT NULL,
    created_at DATETIME NOT NULL,
    resolved_at DATETIME DEFAULT NULL,
    resolved_by VARCHAR(255) DEFAULT NULL,
    resolution VARCHAR(16) DEFAULT NULL,
    image_id INT NOT NULL,
    juror_id INT NOT NULL,
    INDEX IDX_23CE01043DA5256D (image_id),
    INDEX IDX_23CE01049FE7A4F5 (juror_id),
    INDEX idx_flag_open (image_id, resolved_at),
    UNIQUE INDEX uniq_flag_image_juror (image_id, juror_id),
    PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4;

ALTER TABLE image_flag
    ADD CONSTRAINT FK_23CE01043DA5256D FOREIGN KEY (image_id) REFERENCES round_image (id) ON DELETE CASCADE;
ALTER TABLE image_flag
    ADD CONSTRAINT FK_23CE01049FE7A4F5 FOREIGN KEY (juror_id) REFERENCES round_juror (id) ON DELETE CASCADE;

-- The file-type rule (RoundFileSettings), off by default.
ALTER TABLE round
    ADD disqualify_by_file_type TINYINT DEFAULT 0 NOT NULL,
    ADD allowed_file_types VARCHAR(255) DEFAULT 'jpeg,png,tiff,webp' NOT NULL;

-- An organizer's own decision on an image, which the rules then leave
-- alone (RoundImage::$manualStatus).
ALTER TABLE round_image
    ADD manual_status VARCHAR(16) DEFAULT NULL,
    ADD manual_by VARCHAR(255) DEFAULT NULL,
    ADD manual_at DATETIME DEFAULT NULL;

-- To undo (drops every flag and manual decision recorded since):
--
--   DROP TABLE image_flag;
--   ALTER TABLE round DROP disqualify_by_file_type, DROP allowed_file_types;
--   ALTER TABLE round_image DROP manual_status, DROP manual_by, DROP manual_at;
