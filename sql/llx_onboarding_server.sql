-- The organization's servers that report their waiting updates (servers.php).
-- Each has its own key; its report script (servers/) signs every report with it.
--   kind: truenas, arch, debian or other
--   report: the last report as received, cleaned (JSON)
--   notified: what has been told and not yet cleared: security, silent (comma separated)
CREATE TABLE llx_onboarding_server(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	ref varchar(32) NOT NULL,
	label varchar(100) NOT NULL,
	kind varchar(20) DEFAULT 'other' NOT NULL,
	note varchar(255),
	active integer DEFAULT 1 NOT NULL,
	secret varchar(64),
	report text,
	reported_at datetime,
	notified varchar(50),
	datec datetime,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
