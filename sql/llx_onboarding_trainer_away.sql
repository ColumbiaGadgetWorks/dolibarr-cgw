-- Training nights a trainer said they can't come to: they are not asked, and a
-- tool whose trainers are all away or busy is not offered that night.
CREATE TABLE llx_onboarding_trainer_away(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_adherent integer NOT NULL,
	day date NOT NULL,
	datec datetime
) ENGINE=innodb;
