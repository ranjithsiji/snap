-- Standalone campaigns: a campaign need not belong to a project.
--
-- Applied by the deploy script's `php bin/console schema:update`, which
-- generates exactly this statement; written out for applying by hand on
-- ToolsDB, the same way as the other files here.
--
-- Existing campaigns keep their project. A campaign created without one is
-- managed by admins and run by the organizers appointed to it.

ALTER TABLE campaign CHANGE project_id project_id INT DEFAULT NULL;

-- To undo (refused while any campaign has no project):
--
--   ALTER TABLE campaign CHANGE project_id project_id INT NOT NULL;
