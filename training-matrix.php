<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * The training matrix: who is allowed to use which tool on their own. One row
 * per person, one column per tool that needs training, the date they were
 * trained in each cell. Current members by default; everyone ever trained on
 * request. Downloadable as CSV.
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

dol_include_once('/onboarding/class/booking.class.php');

if (!isModEnabled('onboarding') || !$user->hasRight('onboarding', 'training', 'read')) {
	accessforbidden();
}
$bk = new OnboardingBooking($db);
$sch = $bk->schedule();
$who = GETPOST('who', 'aZ09') === 'all' ? 'all' : 'members';
$zone = GETPOST('zone', 'alphanohtml');
$search = trim(GETPOST('search', 'alphanohtml'));
$csv = GETPOST('csv', 'int');

// Columns: shop orientation first, then the tools, by zone.
$tools = array();
$byLabel = array();
foreach ($sch->tools(true) as $t) {
	$byLabel[strtolower(trim((string) $t->label))] = (int) $t->rowid;
	if ($zone !== '' && (string) $t->zone !== $zone && $t->ref !== OnboardingSchedule::ORIENTATION) {
		continue;
	}
	$tools[(int) $t->rowid] = $t;
}
uasort($tools, function ($a, $b) {
	$oa = $a->ref === OnboardingSchedule::ORIENTATION ? 0 : 1;
	$ob = $b->ref === OnboardingSchedule::ORIENTATION ? 0 : 1;
	return $oa !== $ob ? $oa - $ob : strcmp($a->zone.'|'.$a->label, $b->zone.'|'.$b->label);
});
$zones = array();
foreach ($sch->tools(true) as $t) {
	if ((string) $t->zone !== '') {
		$zones[(string) $t->zone] = true;
	}
}
ksort($zones);

// People: current members, and (on request) anyone with a training record.
$p = $db->prefix();
$people = array();
$byEmail = array();
$res = $db->query("SELECT rowid, firstname, lastname, email, statut FROM ".$p."adherent WHERE entity IN (".getEntity('adherent').") AND statut ".($who == 'all' ? "<> ".((int) Adherent::STATUS_EXCLUDED) : "= ".((int) Adherent::STATUS_VALIDATED)));
while ($res && ($o = $db->fetch_object($res))) {
	$k = 'm'.((int) $o->rowid);
	$people[$k] = array('name' => trim($o->firstname.' '.$o->lastname), 'email' => (string) $o->email, 'member' => (int) $o->statut == Adherent::STATUS_VALIDATED ? 'Member' : 'Past member', 'id' => (int) $o->rowid, 'cells' => array());
	if ((string) $o->email !== '') {
		$byEmail[strtolower(trim($o->email))] = $k;
	}
}
$res = $db->query("SELECT email, firstname, lastname, fk_adherent, fk_tool, tool, transacted_at FROM ".$p."onboarding_training WHERE entity = ".((int) $conf->entity)." AND status IN ('recorded', 'trainer_unmatched') ORDER BY transacted_at ASC");
while ($res && ($o = $db->fetch_object($res))) {
	$toolId = (int) $o->fk_tool ? (int) $o->fk_tool : (isset($byLabel[strtolower(trim((string) $o->tool))]) ? $byLabel[strtolower(trim((string) $o->tool))] : 0);
	if (!$toolId) {
		continue;
	}
	$email = strtolower(trim((string) $o->email));
	$k = (int) $o->fk_adherent && isset($people['m'.((int) $o->fk_adherent)]) ? 'm'.((int) $o->fk_adherent) : (isset($byEmail[$email]) ? $byEmail[$email] : '');
	if ($k === '') {
		if ($who != 'all' || $email === '') {
			continue;
		}
		$k = 'e'.$email;
		if (!isset($people[$k])) {
			$people[$k] = array('name' => trim($o->firstname.' '.$o->lastname), 'email' => (string) $o->email, 'member' => 'Not a member', 'id' => 0, 'cells' => array());
		}
	}
	if (!isset($people[$k]['cells'][$toolId])) {
		$people[$k]['cells'][$toolId] = $db->jdate($o->transacted_at);
	}
}
if ($search !== '') {
	$people = array_filter($people, function ($r) use ($search) {
		return stripos($r['name'].' '.$r['email'], $search) !== false;
	});
}
uasort($people, function ($a, $b) {
	return strcasecmp($a['name'], $b['name']);
});
// The counts per tool, for the footer.
$count = array();
foreach ($people as $r) {
	foreach ($r['cells'] as $tid => $when) {
		$count[$tid] = (isset($count[$tid]) ? $count[$tid] : 0) + 1;
	}
}

if ($csv) {
	header('Content-Type: text/csv; charset=utf-8');
	header('Content-Disposition: attachment; filename="training-matrix-'.dol_print_date(dol_now(), '%Y-%m-%d').'.csv"');
	$out = fopen('php://output', 'w');
	$head = array('Name', 'Email', 'Membership');
	foreach ($tools as $t) {
		$head[] = $t->label;
	}
	fputcsv($out, $head);
	foreach ($people as $r) {
		$line = array($r['name'], $r['email'], $r['member']);
		foreach ($tools as $tid => $t) {
			$line[] = isset($r['cells'][$tid]) ? dol_print_date($r['cells'][$tid], '%Y-%m-%d') : '';
		}
		// A leading = + - @ would be read as a formula by a spreadsheet.
		fputcsv($out, array_map(function ($v) {
			return preg_match('/^[=+\-@]/', (string) $v) ? "'".$v : $v;
		}, $line));
	}
	fclose($out);
	$db->close();
	exit;
}

llxHeader('', 'Training matrix');
$qs = 'who='.urlencode($who).'&zone='.urlencode($zone).'&search='.urlencode($search);
print load_fiche_titre('Training matrix', '<a class="butAction" href="'.$_SERVER['PHP_SELF'].'?'.$qs.'&csv=1">Download CSV</a>', 'members');
print '<p class="opacitymedium">Who may use each tool on their own: the date in a cell is when they were trained. A training recorded under a tool\'s old name counts. Shop orientation comes before any tool training.</p>';

print '<form method="get" action="'.$_SERVER['PHP_SELF'].'" class="marginbottomonly">';
print '<select name="who"><option value="members"'.($who == 'members' ? ' selected' : '').'>Current members</option><option value="all"'.($who == 'all' ? ' selected' : '').'>Everyone trained or ever a member</option></select> ';
print '<select name="zone"><option value="">All zones</option>';
foreach (array_keys($zones) as $z) {
	print '<option value="'.dol_escape_htmltag($z).'"'.($z === $zone ? ' selected' : '').'>'.dol_escape_htmltag($z).'</option>';
}
print '</select> <input type="text" name="search" placeholder="Name or email" value="'.dol_escape_htmltag($search).'"> <input type="submit" class="button smallpaddingimp" value="Show"></form>';

print '<div class="div-table-responsive"><table class="noborder centpercent"><tr class="liste_titre"><th>Name</th>';
foreach ($tools as $t) {
	print '<th class="center" title="'.dol_escape_htmltag($t->zone).'">'.dol_escape_htmltag($t->label).'</th>';
}
print '</tr>';
foreach ($people as $r) {
	$name = dol_escape_htmltag($r['name'] !== '' ? $r['name'] : $r['email']);
	if ($r['id']) {
		$name = '<a href="'.DOL_URL_ROOT.'/adherents/card.php?id='.$r['id'].'">'.$name.'</a>';
	}
	print '<tr class="oddeven"><td>'.$name.($r['member'] != 'Member' ? ' <span class="opacitymedium">('.dol_escape_htmltag($r['member']).')</span>' : '').'</td>';
	foreach ($tools as $tid => $t) {
		print '<td class="center nowraponall">'.(isset($r['cells'][$tid]) ? '<span class="badge badge-status4" title="Trained">'.dol_escape_htmltag(dol_print_date($r['cells'][$tid], 'day')).'</span>' : '').'</td>';
	}
	print '</tr>';
}
if (!$people) {
	print '<tr><td colspan="'.(count($tools) + 1).'"><span class="opacitymedium">Nobody matches.</span></td></tr>';
}
print '<tr class="liste_total"><td>'.count($people).' people</td>';
foreach ($tools as $tid => $t) {
	print '<td class="center">'.(isset($count[$tid]) ? (int) $count[$tid] : 0).'</td>';
}
print '</tr></table></div>';

llxFooter();
$db->close();
