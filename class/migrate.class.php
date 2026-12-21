<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 */

/**
 * Schema changes to tables that already exist. The CREATE TABLE files in sql/
 * describe a fresh install in full; a step here brings an older database to the
 * same shape. Run from modOnboarding::init(), keyed to the module version, so
 * nothing depends on Dolibarr ignoring "column already exists".
 *
 * To change a table: edit its CREATE TABLE file, add a step here with the module
 * version that ships it, and bump the module version.
 */
class OnboardingMigrations
{
	/**
	 * Each step adds one column. 'since' is the module version that ships it: a
	 * database already migrated to that version or later skips it. Every step is
	 * also skipped when the column is already there, so running twice is safe.
	 * Columns added before 0.23.0 (once in the .key.sql files) are listed under
	 * 0.23.0, the first version with migrations: databases that have never been
	 * migrated check them all.
	 */
	const STEPS = array(
		array('0.23.0', 'onboarding_applicant', 'training_only', 'integer DEFAULT 0 NOT NULL'),
		array('0.23.0', 'onboarding_applicant', 'birthdate', 'date'),
		array('0.23.0', 'onboarding_applicant', 'guardian_name', 'varchar(200)'),
		array('0.23.0', 'onboarding_applicant', 'guardian_relation', 'varchar(50)'),
		array('0.23.0', 'onboarding_applicant', 'guardian_email', 'varchar(255)'),
		array('0.23.0', 'onboarding_applicant', 'token_salt', 'varchar(32)'),
		array('0.23.0', 'onboarding_purchase', 'needs', 'varchar(100)'),
		array('0.23.0', 'onboarding_purchase', 'items', 'text'),
		array('0.23.0', 'onboarding_purchase', 'amount_final', 'double(24,8)'),
		array('0.23.0', 'onboarding_stmt', 'note', 'varchar(12)'),
		array('0.23.0', 'onboarding_stmt_file', 'begin_balance', 'double(24,8)'),
		array('0.23.0', 'onboarding_stmt_file', 'begin_date', 'date'),
		array('0.23.0', 'onboarding_training', 'source', "varchar(10) DEFAULT 'paid' NOT NULL"),
		array('0.23.0', 'onboarding_training', 'fk_booking', 'integer'),
		array('0.23.0', 'onboarding_training', 'fk_tool', 'integer'),
		array('0.23.0', 'onboarding_training', 'free_reason', 'varchar(255)'),
		array('0.23.0', 'onboarding_training', 'fk_user', 'integer'),
		array('0.23.0', 'onboarding_training', 'amount_net', 'double(24,8)'),
		array('0.31.0', 'onboarding_purchase', 'decided_by', 'varchar(255)'),
		array('0.31.0', 'onboarding_purchase', 'fk_task', 'integer'),
		array('0.38.0', 'onboarding_gb_bank', 'fk_bank_refund', 'integer'),
		array('0.38.0', 'onboarding_gb_bank', 'refunded_at', 'datetime'),
		array('0.38.1', 'onboarding_vote_mail', 'tried_at', 'datetime'),
		array('0.42.0', 'onboarding_tool', 'gate', 'integer DEFAULT 1 NOT NULL'),
		array('0.42.0', 'onboarding_tool', 'min_age', 'integer DEFAULT 0 NOT NULL'),
		array('0.42.0', 'onboarding_booking', 'asked_at', 'datetime'),
		array('0.42.0', 'onboarding_booking', 'pay_method', 'varchar(12)'),
	);

	/**
	 * Data added only when an existing database is upgraded, never on a fresh
	 * install (a new makerspace sets up its own tools): the shop's training tools
	 * and prices as decided on 2026-12-21, the trainers who already had a weekly
	 * time, and shop orientation for everyone who was a member before it began.
	 * Each skips what is already there, so running twice is safe.
	 */
	const UPGRADES = array(
		array('0.42.0', 'tools'),
		array('0.42.0', "UPDATE llx_onboarding_tool SET fee = 10, seats = 5, trainer_share = 0, gate = 1, min_age = 16 WHERE ref = '3d-printers'"),
		array('0.42.0', "INSERT INTO llx_onboarding_trainer_auth (entity, fk_tool, fk_adherent, granted_by, granted_at) SELECT DISTINCT s.entity, s.fk_tool, s.fk_adherent, 'Weekly training time (before 0.42.0)', NOW() FROM llx_onboarding_trainer_slot AS s WHERE s.active = 1 AND NOT EXISTS (SELECT 1 FROM llx_onboarding_trainer_auth AS x WHERE x.fk_tool = s.fk_tool AND x.fk_adherent = s.fk_adherent AND x.revoked_at IS NULL)"),
		array('0.42.0', "INSERT INTO llx_onboarding_training (entity, gb_transaction_id, email, firstname, lastname, fk_adherent, zone, tool, fk_tool, amount, amount_net, zone_amount, trainer_amount, transacted_at, status, source, free_reason, datec) SELECT a.entity, CONCAT('orientation-', a.rowid), LOWER(a.email), a.firstname, a.lastname, a.rowid, '', t.label, t.rowid, 0, 0, 0, 0, NOW(), 'recorded', 'free', 'Member before orientation began', NOW() FROM llx_adherent AS a JOIN llx_onboarding_tool AS t ON t.ref = 'orientation' AND t.entity = a.entity WHERE a.statut = 1 AND NOT EXISTS (SELECT 1 FROM llx_onboarding_training AS x WHERE x.fk_adherent = a.rowid AND x.fk_tool = t.rowid)"),
	);

	/**
	 * The training tools added on upgrade: ref, label, zone, base fee (members
	 * pay half), seats, youngest age. Trainers get no share for now.
	 */
	const TOOLS = array(
		array('orientation', 'Shop orientation', '', 0, 10, 0),
		array('laser-cutter', 'Laser cutter', 'Digital Fab', 20, 5, 16),
		array('cnc-router', 'CNC router', 'Digital Fab', 20, 2, 18),
		array('table-saw', 'Table saw', 'Woodworking', 20, 2, 18),
		array('mill', 'Mill', 'Machining', 20, 2, 18),
		array('lathe', 'Lathe', 'Machining', 20, 2, 18),
		array('welding', 'Welding (flux core, TIG, stick)', 'Metalworking', 20, 2, 18),
		array('metal-melting', 'Metal melting furnace', 'Metalworking', 10, 2, 18),
		array('kiln', 'Kiln', 'Crafting', 20, 2, 18),
	);

	/**
	 * Data fixes, run once after the columns, in the same way: 'since' is the
	 * module version that ships it. Each must be safe to run twice. llx_ is the
	 * table prefix.
	 */
	const FIXES = array(
		// Statement transaction ids stored with the quotes Venmo's CSV puts around them.
		array('0.27.1', "UPDATE llx_onboarding_stmt SET ref = TRIM(SUBSTRING(ref, 2, CHAR_LENGTH(ref) - 2)) WHERE CHAR_LENGTH(ref) >= 2 AND ref LIKE '\"%\"'"),
		array('0.27.1', "UPDATE llx_onboarding_stmt SET ref = TRIM(SUBSTRING(ref, 3, CHAR_LENGTH(ref) - 3)) WHERE CHAR_LENGTH(ref) >= 3 AND ref LIKE '=\"%\"'"),
	);

	/**
	 * @param DoliDB $db Database handler
	 * @param string $table Table name without the prefix
	 * @param string $column Column
	 * @return bool
	 */
	public static function hasColumn($db, $table, $column)
	{
		$res = $db->DDLDescTable($db->prefix().$table, $column);
		return $res && $db->num_rows($res) > 0;
	}

	/**
	 * Add the TOOLS that are not there yet, in every entity that has the module's
	 * tables (entity 1 on a single-company Dolibarr).
	 *
	 * @param DoliDB $db Database handler
	 * @return string[] Errors
	 */
	public static function addTools($db)
	{
		$p = $db->prefix();
		$entities = array(1);
		$res = $db->query("SELECT DISTINCT entity FROM ".$p."onboarding_tool");
		while ($res && ($o = $db->fetch_object($res))) {
			$entities[] = (int) $o->entity;
		}
		$errors = array();
		foreach (array_unique($entities) as $entity) {
			foreach (self::TOOLS as $t) {
				list($ref, $label, $zone, $fee, $seats, $age) = $t;
				$have = $db->query("SELECT rowid FROM ".$p."onboarding_tool WHERE entity = ".((int) $entity)." AND ref = '".$db->escape($ref)."'");
				if ($have && $db->fetch_object($have)) {
					continue;
				}
				$sql = "INSERT INTO ".$p."onboarding_tool (entity, ref, label, zone, fee, member_discount, trainer_share, seats, minutes, bookable, active, gate, min_age, datec)";
				$sql .= " VALUES (".((int) $entity).", '".$db->escape($ref)."', '".$db->escape($label)."', '".$db->escape($zone)."', ".((float) $fee).", 50, 0, ".((int) $seats).", ".($ref == 'orientation' ? 30 : 60).", ".($ref == 'orientation' ? 0 : 1).", 1, ".($ref == 'orientation' ? 0 : 1).", ".((int) $age).", NOW())";
				if (!$db->query($sql)) {
					$errors[] = 'tool '.$ref.': '.$db->lasterror();
				}
			}
		}
		return $errors;
	}

	/**
	 * Apply the steps newer than the version the database was last migrated to.
	 *
	 * @param DoliDB $db Database handler
	 * @param string $to Module version being installed
	 * @return string[] Errors; empty if all went well
	 */
	public static function run($db, $to)
	{
		require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
		$from = getDolGlobalString('ONBOARDING_SCHEMA_VERSION');
		$errors = array();
		foreach (self::STEPS as $step) {
			list($since, $table, $column, $def) = $step;
			if ($from !== '' && version_compare($from, $since, '>=')) {
				continue;
			}
			if (self::hasColumn($db, $table, $column)) {
				continue;
			}
			if (!$db->query("ALTER TABLE ".$db->prefix().$table." ADD COLUMN ".$column." ".$def)) {
				$errors[] = $table.'.'.$column.': '.$db->lasterror();
			}
		}
		foreach (self::FIXES as $fix) {
			list($since, $sql) = $fix;
			if ($from !== '' && version_compare($from, $since, '>=')) {
				continue;
			}
			if (!$db->query(str_replace('llx_', $db->prefix(), $sql))) {
				$errors[] = 'fix '.$since.': '.$db->lasterror();
			}
		}
		if ($from !== '') {
			foreach (self::UPGRADES as $up) {
				list($since, $sql) = $up;
				if (version_compare($from, $since, '>=')) {
					continue;
				}
				if ($sql === 'tools') {
					$errors = array_merge($errors, self::addTools($db));
				} elseif (!$db->query(str_replace('llx_', $db->prefix(), $sql))) {
					$errors[] = 'upgrade '.$since.': '.$db->lasterror();
				}
			}
		}
		if ($errors) {
			dol_syslog('Onboarding: schema migration failed: '.implode('; ', $errors), LOG_ERR);
			return $errors;
		}
		if ($from === '' || version_compare($from, $to, '<')) {
			// Schema is shared by every entity: stored once, for entity 0.
			dolibarr_set_const($db, 'ONBOARDING_SCHEMA_VERSION', $to, 'chaine', 0, 'Module version the onboarding tables were last migrated to', 0);
		}
		return array();
	}
}
