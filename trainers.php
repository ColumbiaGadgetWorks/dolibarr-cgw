<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * Who trains on each tool. The Boss of a tool's zone appoints trainers (the
 * President where a zone has no Boss); the Boss trains on their zone's tools
 * without being appointed. Trainers get the training requests for their tools
 * on Discord, and can start a training on the spot from the website.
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

if (!isModEnabled('onboarding')) {
	accessforbidden();
}
$bk = new OnboardingBooking($db);
$sch = $bk->schedule();
$tools = array_values($sch->tools(true));
$mine = array();
foreach ($tools as $t) {
	if ($sch->mayAppoint($user, $t)) {
		$mine[(int) $t->rowid] = true;
	}
}
if (!$user->hasRight('onboarding', 'training', 'read') && !$mine) {
	accessforbidden('Only Zone Bosses, the President and the training team can see this page.');
}
$byName = trim($user->firstname.' '.$user->lastname) !== '' ? trim($user->firstname.' '.$user->lastname) : $user->login;
$action = GETPOST('action', 'aZ09');

if ($action == 'appoint' && !empty($mine[(int) GETPOST('tool', 'int')])) {
	$r = $sch->appoint((int) GETPOST('tool', 'int'), (int) GETPOST('member', 'int'), $byName, $user);
	setEventMessages($r['ok'] ? 'Trainer added. They now get the training requests for this tool.' : $r['error'], null, $r['ok'] ? 'mesgs' : 'errors');
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}
if ($action == 'remove') {
	$authId = (int) GETPOST('auth', 'int');
	$toolOf = 0;
	foreach ($sch->appointments() as $a) {
		if ((int) $a->rowid == $authId) {
			$toolOf = (int) $a->fk_tool;
		}
	}
	if ($toolOf && !empty($mine[$toolOf]) && $sch->unappoint($authId, $byName, $user)) {
		setEventMessages('Removed. Trainings they already took stay with them.', null);
	}
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

// Current members, for the pickers.
$members = array();
$res = $db->query("SELECT rowid, firstname, lastname FROM ".$db->prefix()."adherent WHERE entity IN (".getEntity('adherent').") AND statut = ".((int) Adherent::STATUS_VALIDATED)." ORDER BY firstname, lastname");
while ($res && ($o = $db->fetch_object($res))) {
	$members[(int) $o->rowid] = trim($o->firstname.' '.$o->lastname);
}
$appointed = array();
foreach ($sch->appointments() as $a) {
	$appointed[(int) $a->fk_tool][] = $a;
}

llxHeader('', 'Trainers');
print load_fiche_titre('Trainers', '', 'members');
print '<p class="opacitymedium">Who may train people on each tool. The Boss of a zone trains on its tools and appoints other trainers; the President appoints where a zone has no Boss. A trainer must be a current member trained on the tool. Trainers get the training requests for their tools in the #training channel on Discord (or by email). To train someone who is with you now, use "I\'m a trainer: train someone now" on the website\'s training booking page.</p>';

print '<table class="noborder centpercent"><tr class="liste_titre"><th>Tool</th><th>Zone</th><th>Trainers</th><th>Add a trainer</th></tr>';
foreach ($tools as $t) {
	$can = !empty($mine[(int) $t->rowid]);
	$cells = array();
	$byAuth = array();
	foreach (isset($appointed[(int) $t->rowid]) ? $appointed[(int) $t->rowid] : array() as $a) {
		$byAuth[(int) $a->fk_adherent] = $a;
	}
	foreach ($sch->trainers($t) as $mid => $tr) {
		$line = dol_escape_htmltag(trim($tr->firstname.' '.$tr->lastname)).' <span class="opacitymedium">('.dol_escape_htmltag($tr->how).')</span>';
		if ($can && isset($byAuth[$mid]) && $tr->how == 'appointed') {
			$line .= ' <a class="reposition" href="'.$_SERVER['PHP_SELF'].'?action=remove&auth='.((int) $byAuth[$mid]->rowid).'&token='.newToken().'" title="Remove">'.img_delete().'</a>';
		}
		$cells[] = $line;
	}
	// Appointed people whose membership lapsed are not trainers now; show them so they can be removed.
	foreach ($byAuth as $mid => $a) {
		if ((int) $a->statut != Adherent::STATUS_VALIDATED) {
			$line = '<span class="opacitymedium">'.dol_escape_htmltag(trim($a->firstname.' '.$a->lastname)).' (appointed, not a current member)</span>';
			if ($can) {
				$line .= ' <a class="reposition" href="'.$_SERVER['PHP_SELF'].'?action=remove&auth='.((int) $a->rowid).'&token='.newToken().'" title="Remove">'.img_delete().'</a>';
			}
			$cells[] = $line;
		}
	}
	print '<tr class="oddeven"><td>'.dol_escape_htmltag($t->label).($t->ref === OnboardingSchedule::ORIENTATION ? '<br><span class="opacitymedium">Every trainer gives it too.</span>' : '').'</td>';
	print '<td>'.dol_escape_htmltag($t->zone !== '' ? $t->zone : '-').'</td>';
	print '<td>'.($cells ? implode('<br>', $cells) : '<span class="error">No trainer: nobody can be trained on it.</span>').'</td><td>';
	if ($can) {
		print '<form method="post" action="'.$_SERVER['PHP_SELF'].'"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="appoint"><input type="hidden" name="tool" value="'.((int) $t->rowid).'">';
		print '<select name="member" class="minwidth200"><option value="">Pick a member</option>';
		foreach ($members as $mid => $name) {
			print '<option value="'.$mid.'">'.dol_escape_htmltag($name).'</option>';
		}
		print '</select> <input type="submit" class="button smallpaddingimp" value="Add"></form>';
	} else {
		print '<span class="opacitymedium">The zone\'s Boss adds trainers.</span>';
	}
	print '</td></tr>';
}
print '</table>';

llxFooter();
$db->close();
