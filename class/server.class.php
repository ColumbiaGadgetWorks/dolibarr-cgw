<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * Server updates: the organization's servers (the TrueNAS, the DL380...) each
 * run a small report script (servers/) once a day. It posts what updates are
 * waiting to public/server.php, signed with that server's own key, and this
 * class keeps the last report. Dolibarr holds no login to any server: it only
 * reads what they send.
 *
 * Who hears about it, and when, is set on the Servers page (servers.php):
 * - a weekly summary on the chosen day, only when a server needs something;
 * - right away when a server reports security updates, and when one stops
 *   reporting (and once more when it reports again).
 * Notices go by email to the members of the chosen user group, and also to the
 * Discord Alerts thread when that is ticked.
 */

dol_include_once('/onboarding/class/onboarding.class.php');

class OnboardingServers
{
	/** User group whose members are told (empty: the alerts address) */
	const GROUP = 'ONBOARDING_SERVERS_GROUP';
	/** 1: also post notices in the Discord Alerts thread */
	const DISCORD = 'ONBOARDING_SERVERS_DISCORD';
	/** Day of the weekly summary, 1 (Monday) to 7 (Sunday) */
	const DAY = 'ONBOARDING_SERVERS_DAY';
	const DEFAULT_DAY = 2;
	/** Hour of the weekly summary, shop time */
	const HOUR = 'ONBOARDING_SERVERS_HOUR';
	const DEFAULT_HOUR = 9;
	/** A server silent this many days is "not reporting" */
	const SILENT = 'ONBOARDING_SERVERS_SILENT_DAYS';
	const DEFAULT_SILENT = 3;
	/** Shop date of the last weekly summary (Y-m-d) */
	const LAST_DIGEST = 'ONBOARDING_SERVERS_LAST_DIGEST';
	/** A report signed longer ago than this (seconds) is refused, so a copied one can't be sent again later */
	const MAX_AGE = 900;
	const MAX_LINES = 40;

	const KINDS = array('truenas' => 'TrueNAS', 'arch' => 'Arch Linux', 'debian' => 'Debian / Ubuntu', 'other' => 'Other');
	const STATES = array(
		'security' => 'Security updates waiting',
		'silent' => 'Not reporting',
		'reboot' => 'Restart needed',
		'updates' => 'Updates waiting',
		'new' => 'Waiting for its first report',
		'ok' => 'Up to date',
		'off' => 'Not checked',
	);
	/** Badge colour per state (Dolibarr badge-statusN) */
	const BADGES = array('security' => 8, 'silent' => 8, 'reboot' => 1, 'updates' => 1, 'new' => 0, 'ok' => 4, 'off' => 5);

	/** @var DoliDB */
	public $db;
	/** @var OnboardingService */
	public $svc;

	/**
	 * @param DoliDB $db Database handler
	 * @param OnboardingService|null $svc Service
	 */
	public function __construct($db, $svc = null)
	{
		$this->db = $db;
		$this->svc = $svc ? $svc : new OnboardingService($db);
	}

	// ---------------------------------------------------------------- settings

	/**
	 * @return int Days of silence before a server counts as not reporting
	 */
	public static function silentDays()
	{
		$n = getDolGlobalInt(self::SILENT, self::DEFAULT_SILENT);
		return $n >= 1 ? $n : self::DEFAULT_SILENT;
	}

	/**
	 * @return int Day of the weekly summary, 1 (Monday) to 7 (Sunday)
	 */
	public static function digestDay()
	{
		$n = getDolGlobalInt(self::DAY, self::DEFAULT_DAY);
		return $n >= 1 && $n <= 7 ? $n : self::DEFAULT_DAY;
	}

	/**
	 * @return int Hour of the weekly summary, 0 to 23, shop time
	 */
	public static function digestHour()
	{
		$n = getDolGlobalString(self::HOUR) === '' ? self::DEFAULT_HOUR : getDolGlobalInt(self::HOUR);
		return $n >= 0 && $n <= 23 ? $n : self::DEFAULT_HOUR;
	}

	/**
	 * @param int $t Unix time
	 * @return DateTime That moment in the shop's time zone
	 */
	public static function shopTime($t)
	{
		$d = new DateTime('@'.((int) $t));
		try {
			$d->setTimezone(new DateTimeZone(getDolGlobalString('ONBOARDING_TRAINING_TZ', 'America/Chicago')));
		} catch (Exception $e) {
			$d->setTimezone(new DateTimeZone('UTC'));
		}
		return $d;
	}

	/**
	 * Save the settings block of the Servers page.
	 *
	 * @param array $in group, discord, day, hour, silent
	 * @return void
	 */
	public function saveSettings($in)
	{
		global $conf;
		require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
		$group = (int) $in['group'];
		$day = (int) $in['day'];
		$hour = (int) $in['hour'];
		$silent = (int) $in['silent'];
		dolibarr_set_const($this->db, self::GROUP, $group > 0 ? (string) $group : '', 'chaine', 0, 'User group told about server updates', $conf->entity);
		dolibarr_set_const($this->db, self::DISCORD, !empty($in['discord']) ? '1' : '0', 'chaine', 0, 'Server update notices also go to the Discord Alerts thread', $conf->entity);
		dolibarr_set_const($this->db, self::DAY, (string) ($day >= 1 && $day <= 7 ? $day : self::DEFAULT_DAY), 'chaine', 0, 'Day of the weekly server updates summary (1 = Monday)', $conf->entity);
		dolibarr_set_const($this->db, self::HOUR, (string) ($hour >= 0 && $hour <= 23 ? $hour : self::DEFAULT_HOUR), 'chaine', 0, 'Hour of the weekly server updates summary, shop time', $conf->entity);
		dolibarr_set_const($this->db, self::SILENT, (string) ($silent >= 1 && $silent <= 60 ? $silent : self::DEFAULT_SILENT), 'chaine', 0, 'Days without a report before a server counts as not reporting', $conf->entity);
	}

	// ---------------------------------------------------------------- the list

	/**
	 * @param bool $activeOnly Only the servers being checked
	 * @return object[] Servers, by name
	 */
	public function servers($activeOnly = false)
	{
		global $conf;
		$out = array();
		$sql = "SELECT * FROM ".$this->db->prefix()."onboarding_server WHERE entity = ".((int) $conf->entity).($activeOnly ? " AND active = 1" : "")." ORDER BY label, rowid";
		$res = $this->db->query($sql);
		while ($res && ($o = $this->db->fetch_object($res))) {
			$out[] = $this->decorate($o);
		}
		return $out;
	}

	/**
	 * @param int $id Row id
	 * @return object|null
	 */
	public function server($id)
	{
		global $conf;
		$res = $this->db->query("SELECT * FROM ".$this->db->prefix()."onboarding_server WHERE entity = ".((int) $conf->entity)." AND rowid = ".((int) $id));
		$o = $res ? $this->db->fetch_object($res) : null;
		return $o ? $this->decorate($o) : null;
	}

	/**
	 * @param string $ref Server id, as its report script sends it
	 * @return object|null
	 */
	public function byRef($ref)
	{
		global $conf;
		if (!preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/', (string) $ref)) {
			return null;
		}
		$res = $this->db->query("SELECT * FROM ".$this->db->prefix()."onboarding_server WHERE entity = ".((int) $conf->entity)." AND ref = '".$this->db->escape($ref)."'");
		$o = $res ? $this->db->fetch_object($res) : null;
		return $o ? $this->decorate($o) : null;
	}

	/**
	 * Adds the decoded report, the report time as a timestamp and the state.
	 *
	 * @param object $o Row
	 * @return object
	 */
	private function decorate($o)
	{
		$r = json_decode((string) $o->report, true);
		$o->data = is_array($r) ? $r : null;
		$o->reported = $o->reported_at ? (int) $this->db->jdate($o->reported_at) : 0;
		$o->created = $o->datec ? (int) $this->db->jdate($o->datec) : 0;
		$o->flags = array_values(array_filter(explode(',', (string) $o->notified), 'strlen'));
		$o->state = self::stateOf($o, OnboardingService::now());
		return $o;
	}

	/**
	 * @param object $o Decorated row (active, data, reported, created)
	 * @param int $now Unix time
	 * @return string A key of STATES
	 */
	public static function stateOf($o, $now)
	{
		if (empty($o->active)) {
			return 'off';
		}
		$limit = self::silentDays() * 86400;
		if (!$o->reported) {
			return $o->created && $now - $o->created > $limit ? 'silent' : 'new';
		}
		if ($now - $o->reported > $limit) {
			return 'silent';
		}
		$d = $o->data ? $o->data : array();
		if (!empty($d['security']) && (int) $d['security'] > 0) {
			return 'security';
		}
		if (!empty($d['reboot'])) {
			return 'reboot';
		}
		if ((!empty($d['pending']) && (int) $d['pending'] > 0) || !empty($d['apps'])) {
			return 'updates';
		}
		return 'ok';
	}

	/**
	 * Add or change a server.
	 *
	 * @param array $in ref, label, kind, note, active
	 * @param User $user Who
	 * @param int $id Row to change; 0 to add
	 * @return array{ok:bool,error?:string,id?:int}
	 */
	public function save($in, $user, $id = 0)
	{
		global $conf;
		$ref = strtolower(trim((string) $in['ref']));
		$label = trim((string) $in['label']);
		$kind = isset(self::KINDS[$in['kind']]) ? $in['kind'] : 'other';
		$note = dol_trunc(trim((string) $in['note']), 250, 'right', 'UTF-8', 1);
		$active = !empty($in['active']) ? 1 : 0;
		if (!preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/', $ref)) {
			return array('ok' => false, 'error' => 'The id takes lowercase letters, digits and dashes (at most 32), e.g. truenas.');
		}
		if ($label === '' || dol_strlen($label) > 100) {
			return array('ok' => false, 'error' => 'Give the server a name (at most 100 characters).');
		}
		$other = $this->byRef($ref);
		if ($other && (int) $other->rowid !== (int) $id) {
			return array('ok' => false, 'error' => 'Another server already has the id '.$ref.'.');
		}
		$p = $this->db->prefix();
		if ($id) {
			if (!$this->server($id)) {
				return array('ok' => false, 'error' => 'No such server.');
			}
			$sql = "UPDATE ".$p."onboarding_server SET ref = '".$this->db->escape($ref)."', label = '".$this->db->escape($label)."', kind = '".$this->db->escape($kind)."', note = '".$this->db->escape($note)."', active = ".$active
				." WHERE entity = ".((int) $conf->entity)." AND rowid = ".((int) $id);
			if (!$this->db->query($sql)) {
				return array('ok' => false, 'error' => $this->db->lasterror());
			}
		} else {
			$sql = "INSERT INTO ".$p."onboarding_server (entity, ref, label, kind, note, active, datec) VALUES (".((int) $conf->entity).", '".$this->db->escape($ref)."', '".$this->db->escape($label)."', '".$this->db->escape($kind)."', '".$this->db->escape($note)."', ".$active.", '".$this->db->idate(OnboardingService::now())."')";
			if (!$this->db->query($sql)) {
				return array('ok' => false, 'error' => $this->db->lasterror());
			}
			$id = (int) $this->db->last_insert_id($p.'onboarding_server');
		}
		dol_syslog('Onboarding: server '.$ref.' saved by '.$user->login);
		return array('ok' => true, 'id' => (int) $id);
	}

	/**
	 * @param int $id Row id
	 * @param User $user Who
	 * @return array{ok:bool,error?:string}
	 */
	public function delete($id, $user)
	{
		global $conf;
		$s = $this->server($id);
		if (!$s) {
			return array('ok' => false, 'error' => 'No such server.');
		}
		$this->db->query("DELETE FROM ".$this->db->prefix()."onboarding_server WHERE entity = ".((int) $conf->entity)." AND rowid = ".((int) $id));
		dol_syslog('Onboarding: server '.$s->ref.' deleted by '.$user->login);
		return array('ok' => true);
	}

	/**
	 * Give a server a new key. The old one stops working at once.
	 *
	 * @param int $id Row id
	 * @param User $user Who
	 * @return string The key, to copy into the server's report settings; '' on failure
	 */
	public function newKey($id, $user)
	{
		global $conf;
		$s = $this->server($id);
		if (!$s) {
			return '';
		}
		$key = bin2hex(random_bytes(24));
		if (!$this->db->query("UPDATE ".$this->db->prefix()."onboarding_server SET secret = '".$this->db->escape($key)."' WHERE entity = ".((int) $conf->entity)." AND rowid = ".((int) $id))) {
			return '';
		}
		dol_syslog('Onboarding: new report key for server '.$s->ref.' made by '.$user->login);
		return $key;
	}

	// ---------------------------------------------------------------- reports

	/**
	 * @param string $secret The server's key
	 * @param string $time Unix time the script signed at
	 * @param string $raw Request body
	 * @return string Hex HMAC-SHA256 of "time.body"
	 */
	public static function signature($secret, $time, $raw)
	{
		return hash_hmac('sha256', $time.'.'.$raw, $secret);
	}

	/**
	 * @param object|null $s The server the report says it comes from
	 * @param string $raw Request body
	 * @param string $time X-Server-Time
	 * @param string $given X-Server-Signature
	 * @return string '' when the report may be read, else why not
	 */
	public static function check($s, $raw, $time, $given)
	{
		if (!$s || empty($s->active) || strlen((string) $s->secret) < 32) {
			return 'unknown server, not checked, or no key made yet';
		}
		if (!preg_match('/^\d{9,11}$/', $time) || abs(OnboardingService::now() - (int) $time) > self::MAX_AGE) {
			return 'time missing or too far off';
		}
		if (!hash_equals(self::signature($s->secret, $time, $raw), strtolower(trim($given)))) {
			return 'signature did not match';
		}
		return '';
	}

	/**
	 * @param mixed $s Text from a report
	 * @param int $max Longest kept
	 * @return string One line, no control characters
	 */
	private static function clean($s, $max)
	{
		$s = is_scalar($s) ? (string) $s : '';
		$s = (string) preg_replace('/[\x00-\x1F\x7F]|[\x{10000}-\x{10FFFF}]/u', ' ', $s);
		$s = trim((string) preg_replace('/\s+/u', ' ', $s));
		return dol_trunc($s, $max, 'right', 'UTF-8', 1);
	}

	/**
	 * @param mixed $list Lines from a report
	 * @return string[] At most MAX_LINES clean, non-empty lines
	 */
	private static function lines($list)
	{
		$out = array();
		foreach (is_array($list) ? $list : array() as $l) {
			$l = self::clean($l, 200);
			if ($l !== '' && count($out) < self::MAX_LINES) {
				$out[] = $l;
			}
		}
		return $out;
	}

	/**
	 * Keep a report, and tell people what changed: security updates that were
	 * not there before, or a server that was silent reporting again.
	 *
	 * @param object $s The server (checked)
	 * @param array $in The report: os, pending, security, reboot, important, apps, last_update, note
	 * @return string What was kept
	 */
	public function receive($s, $in)
	{
		global $conf;
		$now = OnboardingService::now();
		$sec = isset($in['security']) && is_numeric($in['security']) ? (int) $in['security'] : -1;
		$r = array(
			'os' => self::clean(isset($in['os']) ? $in['os'] : '', 100),
			'pending' => isset($in['pending']) && is_numeric($in['pending']) ? max(0, (int) $in['pending']) : 0,
			'security' => $sec < 0 ? -1 : $sec,
			'reboot' => !empty($in['reboot']),
			'important' => self::lines(isset($in['important']) ? $in['important'] : array()),
			'apps' => self::lines(isset($in['apps']) ? $in['apps'] : array()),
			'last_update' => isset($in['last_update']) && is_numeric($in['last_update']) && (int) $in['last_update'] > 0 ? (int) $in['last_update'] : 0,
			'note' => self::clean(isset($in['note']) ? $in['note'] : '', 500),
		);
		$was = $s->flags;
		$flags = array_values(array_diff($was, array('silent')));
		$told = array();
		if (in_array('silent', $was, true)) {
			$this->notify($s->label.' is reporting again', $s->label.' ('.$s->ref.') sent its update report again after being silent.'."\n\n".$this->describe($s, $r));
			$told[] = 'back';
		}
		if ($r['security'] > 0 && !in_array('security', $flags, true)) {
			$this->notify('Security updates on '.$s->label, $s->label.' ('.$s->ref.') has '.$r['security'].' security update'.($r['security'] == 1 ? '' : 's').' waiting. Please install them soon.'."\n\n".$this->describe($s, $r));
			$flags[] = 'security';
			$told[] = 'security';
		} elseif ($r['security'] <= 0) {
			$flags = array_values(array_diff($flags, array('security')));
		}
		$sql = "UPDATE ".$this->db->prefix()."onboarding_server SET report = '".$this->db->escape(json_encode($r))."', reported_at = '".$this->db->idate($now)."', notified = '".$this->db->escape(implode(',', $flags))."'"
			." WHERE entity = ".((int) $conf->entity)." AND rowid = ".((int) $s->rowid);
		$this->db->query($sql);
		return 'kept: '.$r['pending'].' updates waiting'.($r['security'] > 0 ? ', '.$r['security'].' security' : '').($r['reboot'] ? ', restart needed' : '').($r['apps'] ? ', '.count($r['apps']).' apps' : '').($told ? '; told: '.implode(', ', $told) : '');
	}

	/**
	 * @param object $s Server
	 * @param array|null $r Its report (default: its last one)
	 * @return string Several lines: what is waiting
	 */
	public function describe($s, $r = null)
	{
		$r = $r !== null ? $r : ($s->data ? $s->data : array());
		$out = array();
		if (!empty($r['os'])) {
			$out[] = 'System: '.$r['os'];
		}
		if (isset($r['pending'])) {
			$sec = isset($r['security']) ? (int) $r['security'] : -1;
			$out[] = 'Updates waiting: '.((int) $r['pending']).($sec > 0 ? ' ('.$sec.' security)' : ($sec < 0 ? ' (security not known)' : ''));
		}
		if (!empty($r['reboot'])) {
			$out[] = 'A restart is needed to finish earlier updates.';
		}
		if (!empty($r['last_update'])) {
			$out[] = 'Last updated: '.dol_print_date((int) $r['last_update'], 'day', 'tzserver');
		}
		foreach (array('important' => 'Worth a look', 'apps' => 'Apps') as $k => $label) {
			if (!empty($r[$k])) {
				$out[] = $label.":\n  - ".implode("\n  - ", $r[$k]);
			}
		}
		if (!empty($r['note'])) {
			$out[] = 'Note: '.$r['note'];
		}
		return implode("\n", $out);
	}

	// ---------------------------------------------------------------- telling people

	/**
	 * @return string[] Email addresses told about server updates
	 */
	public function recipients()
	{
		$group = getDolGlobalInt(self::GROUP);
		$to = array();
		if ($group > 0) {
			$p = $this->db->prefix();
			$res = $this->db->query("SELECT DISTINCT u.email FROM ".$p."usergroup_user AS ug JOIN ".$p."user AS u ON u.rowid = ug.fk_user WHERE ug.fk_usergroup = ".$group." AND u.statut = 1 AND u.email IS NOT NULL AND u.email <> ''");
			while ($res && ($o = $this->db->fetch_object($res))) {
				$to[] = trim($o->email);
			}
		} else {
			$to = array_map('trim', explode(',', $this->svc->alertTo()));
		}
		return array_values(array_unique(array_filter($to, 'strlen')));
	}

	/**
	 * Tell the people set on the Servers page, by email and on Discord when ticked.
	 *
	 * @param string $subject Subject
	 * @param string $body Text
	 * @param string[]|null $only Only these addresses (a test from the page)
	 * @return bool Someone was told
	 */
	public function notify($subject, $body, $only = null)
	{
		$to = $only !== null ? $only : $this->recipients();
		$body .= "\n\nServers and who is told: ".dol_buildpath('/onboarding/servers.php', 2);
		dol_syslog('Onboarding: server notice: '.$subject);
		$told = false;
		if ($only === null && getDolGlobalInt(self::DISCORD)) {
			dol_include_once('/onboarding/class/discord.class.php');
			if (OnboardingDiscord::on()) {
				$told = (new OnboardingDiscord($this->db, $this->svc))->alert($subject, $body, implode(', ', $to));
			}
		}
		if ($told && !OnboardingDiscord::emailToo()) {
			return true;
		}
		if (!$to) {
			dol_syslog('Onboarding: nobody to tell about servers (Servers page: Who is told)', LOG_WARNING);
			return $told;
		}
		return $this->svc->mail(implode(', ', $to), '[Servers] '.$subject, $body) || $told;
	}

	/**
	 * @param object[] $servers Servers being checked
	 * @return array{0:string,1:string,2:int} Subject, body and how many need something
	 */
	public function digest($servers)
	{
		$need = array();
		foreach ($servers as $s) {
			if (!in_array($s->state, array('ok', 'off', 'new'), true)) {
				$need[] = $s;
			}
		}
		$lines = array();
		foreach ($need as $s) {
			$head = '* '.$s->label.' ('.$s->ref.'): '.self::STATES[$s->state];
			if ($s->state == 'silent') {
				$head .= $s->reported ? ', last report '.dol_print_date($s->reported, 'dayhour', 'tzserver') : ', no report yet';
				$lines[] = $head;
				continue;
			}
			$lines[] = $head."\n".preg_replace('/^/m', '    ', $this->describe($s));
		}
		$ok = count($servers) - count($need);
		$subject = count($need).' of '.count($servers).' server'.(count($servers) == 1 ? '' : 's').' need'.(count($need) == 1 ? 's' : '').' updates';
		$body = "This week's server updates.\n\n".implode("\n\n", $lines).($ok > 0 ? "\n\n".$ok.' more '.($ok == 1 ? 'is' : 'are').' up to date or waiting for a first report.' : '');
		return array($subject, $body, count($need));
	}

	/**
	 * The hourly job: notice servers that stopped reporting, and send the weekly
	 * summary on its day and hour.
	 *
	 * @param bool $forceDigest Send the summary now, whatever the day
	 * @return string What it did
	 */
	public function run($forceDigest = false)
	{
		global $conf;
		$now = OnboardingService::now();
		$servers = $this->servers(true);
		$out = array();
		foreach ($servers as $s) {
			if ($s->state == 'silent' && !in_array('silent', $s->flags, true)) {
				$since = $s->reported ? 'since '.dol_print_date($s->reported, 'dayhour', 'tzserver') : 'since it was added on '.dol_print_date($s->created, 'day', 'tzserver');
				$this->notify($s->label.' stopped reporting', $s->label.' ('.$s->ref.') has not sent an update report '.$since.'. Its report job may have stopped, or the server may be down. Check the server and its report script (the README in the module\'s servers folder).');
				$flags = array_merge($s->flags, array('silent'));
				$this->db->query("UPDATE ".$this->db->prefix()."onboarding_server SET notified = '".$this->db->escape(implode(',', $flags))."' WHERE entity = ".((int) $conf->entity)." AND rowid = ".((int) $s->rowid));
				$out[] = $s->ref.' silent';
			}
		}
		$shop = self::shopTime($now);
		$today = $shop->format('Y-m-d');
		$due = (int) $shop->format('N') == self::digestDay() && (int) $shop->format('G') >= self::digestHour() && getDolGlobalString(self::LAST_DIGEST) !== $today;
		if (($due || $forceDigest) && $servers) {
			list($subject, $body, $need) = $this->digest($this->servers(true));
			if ($need > 0) {
				$this->notify($subject, $body);
			}
			require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
			dolibarr_set_const($this->db, self::LAST_DIGEST, $today, 'chaine', 0, 'Shop date of the last weekly server updates summary', $conf->entity);
			$out[] = $need > 0 ? 'weekly summary sent ('.$need.' need updates)' : 'weekly summary: nothing waiting, not sent';
		}
		return 'servers: '.($out ? implode(', ', $out) : count($servers).' checked');
	}

	/**
	 * @return array{0:int,1:bool} Servers needing something, and whether any is urgent
	 */
	public function attention()
	{
		$n = 0;
		$urgent = false;
		foreach ($this->servers(true) as $s) {
			if (in_array($s->state, array('security', 'silent', 'reboot', 'updates'), true)) {
				$n++;
				$urgent = $urgent || in_array($s->state, array('security', 'silent'), true);
			}
		}
		return array($n, $urgent);
	}
}
