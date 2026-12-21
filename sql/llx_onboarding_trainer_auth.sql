-- Who may train on a tool: appointed by the Zone Boss of the tool's zone (the
-- Zone Boss is a trainer on their zone's tools without a row here). A row is
-- kept when it is revoked, with revoked_at set.
CREATE TABLE llx_onboarding_trainer_auth(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_tool integer NOT NULL,
	fk_adherent integer NOT NULL,
	granted_by varchar(255),
	granted_at datetime,
	revoked_by varchar(255),
	revoked_at datetime
) ENGINE=innodb;
