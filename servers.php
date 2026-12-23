<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * Server updates: which servers report their waiting updates, what they said
 * last, and who is told (class/server.class.php). Administrators only.
 */

$res = 0;
foreach (array('../main.inc.php', '../../main.inc.php', '../../../main.inc.php') as $path) {
	if (!$res && file_exists(__DIR__.'/'.$path)) {
		$res = @include __DIR__.'/'.$path;
	}
}
if (!$res) {
	die('Include of main fails');
}

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
dol_include_once('/onboarding/class/server.class.php');

if (!isModEnabled('onboarding') || !$user->admin) {
	accessforbidden();
}
$svc = new OnboardingService($db);
$sv = new OnboardingServers($db, $svc);
$form = new Form($db);
$action = GETPOST('action', 'aZ09');
$id = (int) GETPOST('id', 'int');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$shownKey = '';

if ($post && $action == 'save') {
	$in = array();
	foreach (array('ref', 'label', 'kind', 'note') as $k) {
		$in[$k] = GETPOST($k, 'alphanohtml');
	}
	$in['active'] = GETPOST('active', 'int');
	$r = $sv->save($in, $user, $id);
	setEventMessages($r['ok'] ? 'Saved.' : $r['error'], null, $r['ok'] ? 'mesgs' : 'errors');
	if ($r['ok']) {
		header('Location: '.$_SERVER['PHP_SELF'].'?action=edit&id='.$r['id']);
		exit;
	}
	$action = 'edit';
	$typed = (object) $in;
}
if ($post && $action == 'delete') {
	$r = $sv->delete($id, $user);
	setEventMessages($r['ok'] ? 'Deleted.' : $r['error'], null, $r['ok'] ? 'mesgs' : 'errors');
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}
if ($post && $action == 'newkey') {
	$shownKey = $sv->newKey($id, $user);
	if ($shownKey === '') {
		setEventMessages('No key was made.', null, 'errors');
	}
	$action = 'edit';
}
if ($post && $action == 'settings') {
	$sv->saveSettings(array(
		'group' => GETPOST('group', 'int'),
		'discord' => GETPOST('discord', 'int'),
		'day' => GETPOST('day', 'int'),
		'hour' => GETPOST('hour', 'int'),
		'silent' => GETPOST('silent', 'int'),
	));
	setEventMessages('Saved.', null, 'mesgs');
	header('Location: '.$_SERVER['PHP_SELF'].'#settings');
	exit;
}
if ($post && $action == 'testme') {
	list($subject, $body) = $sv->digest($sv->servers(true));
	$me = trim((string) $user->email);
	$ok = $me !== '' && $sv->notify('(test) '.$subject, $body, array($me));
	setEventMessages($ok ? 'Sent to '.$me.' only.' : 'Not sent: your Dolibarr user has no email address.', null, $ok ? 'mesgs' : 'errors');
	header('Location: '.$_SERVER['PHP_SELF'].'#settings');
	exit;
}
if ($post && $action == 'runnow') {
	setEventMessages($sv->run(), null, 'mesgs');
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

$hidden = '<input type="hidden" name="token" value="'.newToken().'">';
llxHeader('', 'Servers');
print load_fiche_titre('Servers', '<a class="butAction" href="'.$_SERVER['PHP_SELF'].'?action=edit">New server</a>', 'technic');
print '<p class="opacitymedium">The organization\'s servers send a report of their waiting updates once a day. Dolibarr holds no login to them: each one signs its report with its own key, made here. The people below are told every week when a server needs updates (security updates included), and right away only when a server stops reporting.</p>';

// ---------------------------------------------------------------- the list
print '<div class="div-table-responsive"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>Server</td><td>State</td><td>System</td><td class="right">Updates</td><td>Last report</td><td></td></tr>';
$servers = $sv->servers();
foreach ($servers as $s) {
	$d = $s->data ? $s->data : array();
	print '<tr class="oddeven'.($s->active ? '' : ' opacitymedium').'" data-ref="'.dol_escape_htmltag($s->ref).'">';
	print '<td><strong>'.dol_escape_htmltag($s->label).'</strong> <span class="opacitymedium small">'.dol_escape_htmltag($s->ref).' · '.dol_escape_htmltag(OnboardingServers::KINDS[$s->kind] ?? $s->kind).'</span>'
		.($s->note !== '' && $s->note !== null ? '<br><span class="small opacitymedium">'.dol_escape_htmltag($s->note).'</span>' : '').'</td>';
	print '<td><span class="badge badge-status'.OnboardingServers::BADGES[$s->state].'" data-state="'.$s->state.'">'.OnboardingServers::STATES[$s->state].'</span></td>';
	print '<td>'.dol_escape_htmltag(isset($d['os']) ? $d['os'] : '').'</td>';
	$upd = '';
	if ($d) {
		$upd = ((int) $d['pending']).((int) $d['security'] > 0 ? ' <span class="badge badge-status8">'.((int) $d['security']).' security</span>' : '').(!empty($d['reboot']) ? ' <span class="badge badge-status1">restart</span>' : '').(!empty($d['apps']) ? ' <span class="opacitymedium">+'.count($d['apps']).' apps</span>' : '');
	}
	print '<td class="right">'.$upd.'</td>';
	print '<td>'.($s->reported ? dol_print_date($s->reported, 'dayhour', 'tzuserrel') : '<span class="opacitymedium">none yet</span>').(strlen((string) $s->secret) < 32 ? ' <span class="badge badge-status8">no key</span>' : '').'</td>';
	print '<td class="right nowraponall"><a class="button smallpaddingimp" href="'.$_SERVER['PHP_SELF'].'?action=edit&id='.((int) $s->rowid).'">Edit</a></td></tr>';
	if ($d && (!empty($d['important']) || !empty($d['apps']) || !empty($d['note']))) {
		print '<tr class="oddeven"><td></td><td colspan="5"><pre class="small" style="margin:0;white-space:pre-wrap">'.dol_escape_htmltag($sv->describe($s), 0, 1).'</pre></td></tr>';
	}
}
if (!$servers) {
	print '<tr><td colspan="6"><span class="opacitymedium">No servers yet. Press New server.</span></td></tr>';
}
print '</table></div>';
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" class="inline-block">'.$hidden.'<button class="button smallpaddingimp" name="action" value="runnow">Check now</button></form>';
print ' <span class="opacitymedium small">Looks for servers that stopped reporting, and sends the weekly summary if it is due. It also runs every hour by itself.</span>';

// ---------------------------------------------------------------- one server
if ($action == 'edit') {
	$s = isset($typed) ? $typed : ($id ? $sv->server($id) : null);
	if ($id && !$s) {
		print '<div class="error">No such server.</div>';
	} else {
		$v = function ($k, $default = '') use ($s) {
			return dol_escape_htmltag($s && isset($s->$k) ? (string) $s->$k : $default);
		};
		print '<br>'.load_fiche_titre($id ? 'Edit: '.$v('label') : 'New server', '', '');
		if ($shownKey !== '') {
			$url = dol_buildpath('/onboarding/public/server.php', 2);
			print '<div class="warning" data-newkey><p><strong>The new key is shown only now.</strong> Put these three lines in the server\'s report settings file (see the README in the module\'s <code>servers</code> folder). The old key no longer works.</p>';
			print '<pre data-key="'.dol_escape_htmltag($shownKey).'">REPORT_URL='.dol_escape_htmltag($url)."\nREPORT_HOST=".$v('ref')."\nREPORT_KEY=".dol_escape_htmltag($shownKey).'</pre>';
			print '<p class="small opacitymedium">On the organization\'s network the server can use Dolibarr\'s own address instead of the public one, e.g. <code>http://DOLIBARR-LAN-ADDRESS:PORT/custom/onboarding/public/server.php</code>.</p></div>';
		}
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">'.$hidden.'<input type="hidden" name="action" value="save"><input type="hidden" name="id" value="'.$id.'">';
		print '<table class="border centpercent">';
		$row = function ($label, $field, $help = '') {
			print '<tr><td class="titlefield">'.$label.'</td><td>'.$field.($help !== '' ? '<br><span class="opacitymedium small">'.$help.'</span>' : '').'</td></tr>';
		};
		$row('Name', '<input name="label" class="minwidth300" value="'.$v('label').'" required maxlength="100">', 'As people see it, e.g. TrueNAS (CGW).');
		$row('Id', '<input name="ref" class="minwidth200" value="'.$v('ref').'" required pattern="[a-z0-9][a-z0-9\-]*" maxlength="32">', 'Lowercase letters, digits and dashes, e.g. truenas. The report script sends it as REPORT_HOST.');
		$ksel = '<select name="kind">';
		foreach (OnboardingServers::KINDS as $k => $label) {
			$ksel .= '<option value="'.$k.'"'.($v('kind', 'other') == $k ? ' selected' : '').'>'.$label.'</option>';
		}
		$row('Kind', $ksel.'</select>', 'Which report script it runs: servers/report-truenas.py or servers/report-arch.py.');
		$row('Note', '<input name="note" class="quatrevingtpercent" value="'.$v('note').'" maxlength="250">', 'Anything worth knowing, e.g. where it is, or what to stop before updating.');
		$row('Checked', '<input type="checkbox" name="active" value="1"'.(!$s || !empty($s->active) ? ' checked' : '').'>', 'Off: its reports are refused and nobody is told about it.');
		print '</table>';
		print '<div class="center"><button class="button button-save" type="submit">Save</button> <a class="button button-cancel" href="'.$_SERVER['PHP_SELF'].'">Close</a></div>';
		print '</form>';
		if ($id) {
			$hasKey = !empty($s->secret) && strlen((string) $s->secret) >= 32;
			print '<div class="center">';
			print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" class="inline-block"'.($hasKey ? ' onsubmit="return confirm(\'Make a new key? The server\\\'s current key stops working at once.\');"' : '').'>'.$hidden.'<input type="hidden" name="id" value="'.$id.'"><button class="button" name="action" value="newkey">'.($hasKey ? 'Make a new key' : 'Make its key').'</button></form> ';
			print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" class="inline-block" onsubmit="return confirm(\'Delete this server and its last report?\');">'.$hidden.'<input type="hidden" name="id" value="'.$id.'"><button class="button butActionDelete" name="action" value="delete">Delete</button></form>';
			print '</div>';
		}
	}
}

// ---------------------------------------------------------------- who is told
print '<br><div id="settings">'.load_fiche_titre('Who is told, and when', '', '');
$days = array(1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday');
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'#settings">'.$hidden.'<input type="hidden" name="action" value="settings">';
print '<table class="border centpercent">';
$to = $sv->recipients();
print '<tr><td class="titlefield">Tell this group</td><td>'.$form->select_dolgroups(getDolGlobalInt(OnboardingServers::GROUP), 'group', 1).'<br><span class="opacitymedium small">Its active users with an email address are emailed. None chosen: the alerts address on the setup page. Now: '.($to ? dol_escape_htmltag(implode(', ', $to)) : '<span class="error">nobody</span>').'</span></td></tr>';
print '<tr><td>Also on Discord</td><td><input type="checkbox" name="discord" value="1"'.(getDolGlobalInt(OnboardingServers::DISCORD) ? ' checked' : '').'><br><span class="opacitymedium small">Post each notice in the Discord Alerts thread too, mentioning those people. With Discord\'s "Also email" off, Discord takes the place of the email.</span></td></tr>';
$dsel = '<select name="day">';
foreach ($days as $k => $label) {
	$dsel .= '<option value="'.$k.'"'.(OnboardingServers::digestDay() == $k ? ' selected' : '').'>'.$label.'</option>';
}
$hsel = '<select name="hour">';
for ($h = 0; $h < 24; $h++) {
	$hsel .= '<option value="'.$h.'"'.(OnboardingServers::digestHour() == $h ? ' selected' : '').'>'.sprintf('%02d:00', $h).'</option>';
}
print '<tr><td>Weekly summary</td><td>'.$dsel.'</select> at '.$hsel.'</select> <span class="opacitymedium small">(shop time)</span><br><span class="opacitymedium small">Sent only when a server needs something. Last sent on: '.dol_escape_htmltag(getDolGlobalString(OnboardingServers::LAST_DIGEST, 'never')).'.</span></td></tr>';
print '<tr><td>Not reporting after</td><td><input name="silent" class="width50" value="'.OnboardingServers::silentDays().'"> days<br><span class="opacitymedium small">The servers report once a day; this many days without a report and the people above are told right away.</span></td></tr>';
print '</table>';
print '<div class="center"><button class="button button-save" type="submit">Save</button></div></form>';
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'#settings" class="center">'.$hidden.'<button class="button smallpaddingimp" name="action" value="testme">Send me this week\'s summary</button> <span class="opacitymedium small">To '.dol_escape_htmltag(trim((string) $user->email) !== '' ? $user->email : 'your email (none set)').' only, by email, whatever the day.</span></form></div>';

llxFooter();
$db->close();
