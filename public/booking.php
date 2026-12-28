<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * The buttons in training booking emails. No login: each link is signed for one
 * booking and one person (trainer or trainee), or for one group class (see
 * OnboardingBooking::link). Opening a link only shows the booking and the
 * choices, because mail scanners open links on their own; nothing changes until
 * a button on the page is pressed.
 *
 *   GET  .../custom/onboarding/public/booking.php?b=BOOKING&w=trainer|trainee&k=SIGNATURE[&a=ACTION]
 *   GET  .../custom/onboarding/public/booking.php?c=CLASS&k=SIGNATURE
 *   GET  .../custom/onboarding/public/booking.php?n=TRAINER&k=SIGNATURE (their training nights)
 *   GET  .../custom/onboarding/public/booking.php?t=TRAINER&x=UNTIL&k=SIGNATURE (on the spot)
 *   POST the same, with do=ACTION and the action's fields
 *
 * Emails link to the website's /training/link/ with the same query, which passes
 * the request here with the website key and shows the answer inside the website
 * (see onboarding_booking_page). Opening this file directly works too.
 */

if (!defined('NOLOGIN')) {
	define('NOLOGIN', '1');
}
if (!defined('NOCSRFCHECK')) {
	define('NOCSRFCHECK', '1');
}
if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}
if (!defined('NOBROWSERNOTIF')) {
	define('NOBROWSERNOTIF', '1');
}
if (!defined('NOIPCHECK')) {
	define('NOIPCHECK', '1');
}

$res = 0;
foreach (array('../../main.inc.php', '../../../main.inc.php', '../../../../main.inc.php') as $path) {
	if (!$res && file_exists(__DIR__.'/'.$path)) {
		$res = @include __DIR__.'/'.$path;
	}
}
if (!$res) {
	http_response_code(500);
	die('Include of main fails');
}

dol_include_once('/onboarding/class/booking.class.php');

/**
 * @param string $title Heading
 * @param string $html Body, already escaped
 * @param int $code HTTP status
 * @return never
 */
function onboarding_booking_page($title, $html, $code = 200)
{
	global $db;
	// Shown inside the website (its /training/link/ passes clicks through with
	// the website key): the website wraps the body in its own page.
	$key = getDolGlobalString('ONBOARDING_API_KEY');
	$given = isset($_SERVER['HTTP_X_ONBOARDING_KEY']) ? (string) $_SERVER['HTTP_X_ONBOARDING_KEY'] : '';
	if ($key !== '' && hash_equals($key, $given)) {
		http_response_code(200);
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store');
		echo json_encode(array('ok' => true, 'status' => $code, 'title' => $title, 'html' => $html));
		$db->close();
		exit;
	}
	http_response_code($code);
	header('Content-Type: text/html; charset=utf-8');
	header('X-Robots-Tag: noindex');
	header('Referrer-Policy: no-referrer');
	header('Cache-Control: no-store');
	$org = dol_escape_htmltag(getDolGlobalString('MAIN_INFO_SOCIETE_NOM', 'Dolibarr'));
	print '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
	print '<meta name="robots" content="noindex"><title>'.dol_escape_htmltag($title).' - '.$org.'</title>';
	print '<style>body{font-family:system-ui,sans-serif;max-width:36rem;margin:2.5rem auto;padding:0 1rem;line-height:1.5;color:#222}';
	print 'h1{font-size:1.4rem}h2{font-size:1.1rem;margin-top:1.8rem}.meta{color:#555}.facts{background:#f4f6f5;border-radius:8px;padding:.8rem 1rem}';
	print 'button{font-size:1rem;padding:.6rem 1.2rem;border:0;border-radius:6px;background:#2d6a4f;color:#fff;cursor:pointer;margin:.3rem 0}';
	print 'button.alt{background:#fff;color:#2d6a4f;border:2px solid #2d6a4f}button.warn{background:#9b2c2c}';
	print 'textarea{width:100%;min-height:5rem;font:inherit;padding:.5rem;box-sizing:border-box}label{display:block;margin:.4rem 0}';
	print 'form{margin:.6rem 0 1.2rem}.ok{color:#2d6a4f;font-weight:600}.err{color:#9b2c2c;font-weight:600}ul.slots{list-style:none;padding:0}ul.slots li{margin:.3rem 0}</style></head><body>';
	print '<p class="meta">'.$org.'</p><h1>'.dol_escape_htmltag($title).'</h1>'.$html.'</body></html>';
	$db->close();
	exit;
}

/**
 * @param array<string,string> $hidden Fields that carry the link
 * @param string $do Action
 * @param string $label Button
 * @param string $extra More fields, already escaped
 * @param string $class Button class
 * @return string A one-button form
 */
function onboarding_booking_form($hidden, $do, $label, $extra = '', $class = '')
{
	// Posts back to the address it was opened at: this file, or the website's /training/link/.
	$h = '<form method="post" action="">';
	foreach ($hidden as $k => $v) {
		$h .= '<input type="hidden" name="'.dol_escape_htmltag($k).'" value="'.dol_escape_htmltag($v).'">';
	}
	$h .= '<input type="hidden" name="do" value="'.dol_escape_htmltag($do).'">'.$extra;
	return $h.'<button type="submit"'.($class ? ' class="'.$class.'"' : '').'>'.dol_escape_htmltag($label).'</button></form>';
}

if (!isModEnabled('onboarding')) {
	onboarding_booking_page('Not available', '<p>Training bookings are switched off.</p>', 503);
}

$bk = new OnboardingBooking($db);
$key = GETPOST('k', 'alphanohtml');
$do = GETPOST('do', 'aZ09');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$now = OnboardingService::now();

// ---------------------------------------------------------------- a trainer's nights: what they took, and when they can't come
$nightsOf = (int) GETPOST('n', 'int');
if ($nightsOf > 0) {
	if (!hash_equals($bk->sign('nights:'.$nightsOf), (string) $key)) {
		onboarding_booking_page('Link not valid', '<p>This link is not valid. Reply to the email it came in and we will sort it out.</p>', 403);
	}
	$hidden = array('n' => (string) $nightsOf, 'k' => $key);
	$nights = $bk->schedule()->nights();
	$html = '';
	$at = (int) GETPOST('start', 'int');
	if ($post && in_array($at, $nights, true) && $do == 'away') {
		$html = '<p class="ok">'.dol_escape_htmltag($bk->trainerAway($nightsOf, $at)).'</p>';
	} elseif ($post && in_array($at, $nights, true) && $do == 'back') {
		$bk->schedule()->setAway($nightsOf, $at, false);
		$html = '<p class="ok">Noted: you can be asked about '.dol_escape_htmltag(OnboardingBooking::fmt($at, 'l j F')).' again.</p>';
	}
	$html .= '<p>You are only asked about a night when someone wants a training on a tool you train on. Nights you can\'t come: say so here and nobody is offered you that night.</p><ul class="slots">';
	foreach ($nights as $s) {
		$names = array();
		foreach ($bk->bookingsWhere("fk_trainer = ".$nightsOf." AND session_start = '".$db->idate($s)."' AND status IN ('paid', 'confirmed') AND source = 'request' AND fk_class IS NULL") as $o) {
			$names[(string) $o->tool][] = OnboardingBooking::shortName($o->firstname, $o->lastname);
		}
		$mine = array();
		foreach ($names as $tool => $who) {
			$mine[] = 'You are training the '.$tool.': '.implode(', ', $who).'.';
		}
		$away = isset($bk->schedule()->awayOn($s)[$nightsOf]);
		$html .= '<li><strong>'.dol_escape_htmltag(OnboardingBooking::fmt($s)).'</strong><br>'.dol_escape_htmltag($mine ? implode(' ', $mine) : ($away ? 'You said you can\'t come.' : 'Nothing yet.'));
		$html .= onboarding_booking_form($hidden + array('start' => (string) $s), $away ? 'back' : 'away', $away ? 'I can come after all' : ($names ? 'I can\'t make it any more' : 'I can\'t that night'), '', $names ? 'warn' : 'alt').'</li>';
	}
	onboarding_booking_page('Your training nights', $html.'</ul>');
}

// ---------------------------------------------------------------- a trainer starts a training on the spot
$trainerId = (int) GETPOST('t', 'int');
if ($trainerId > 0) {
	$until = (int) GETPOST('x', 'int');
	if (!$bk->spots()->spotLinkValid($trainerId, $until, $key)) {
		onboarding_booking_page('Link not valid', '<p>This link is not valid or has run out (it works for '.((int) (OnboardingBooking::SPOT_LINK_MINUTES / 60)).' hours). Ask for a new one on the training booking page: <a href="'.dol_escape_htmltag($bk->bookUrl()).'">'.dol_escape_htmltag($bk->bookUrl()).'</a></p>', 403);
	}
	$res = $db->query("SELECT email FROM ".$db->prefix()."adherent WHERE rowid = ".$trainerId);
	$o = $res ? $db->fetch_object($res) : null;
	$tools = $o ? $bk->spots()->spotTools($bk->memberRow((string) $o->email)) : array();
	$hidden = array('t' => (string) $trainerId, 'x' => (string) $until, 'k' => $key);
	$expires = OnboardingBooking::fmt($now + OnboardingBooking::SPOT_HOURS * 3600, 'g:i A');
	if (!$tools) {
		onboarding_booking_page('Not a trainer now', '<p>This member card has no tool to train on right now: a trainer needs a training time on the tool, a current membership, and to be trained on the tool themselves. Ask the secretary.</p>', 403);
	}
	$done = '';
	if ($post && $do == 'spot') {
		$r = $bk->spots()->spotRequest($trainerId, (int) GETPOST('tool', 'int'), GETPOST('email', 'alphanohtml'));
		if (!empty($r['ok'])) {
			$done = '<p class="ok">Sent. The trainee has an email asking whether they asked for this training ('.dol_escape_htmltag($r['ref']).'). If they say yes, they sign the waiver and pay online; you get an email once they have paid. The request expires at '.dol_escape_htmltag(OnboardingBooking::fmt($r['expires'], 'g:i A')).' if they have not paid by then.</p><h2>Train someone else</h2>';
		} else {
			$done = '<p class="err">'.dol_escape_htmltag($r['error']).'</p>';
		}
	}
	$opts = '';
	foreach ($tools as $t) {
		$opts .= '<option value="'.((int) $t->rowid).'">'.dol_escape_htmltag($t->label.' ($'.number_format(OnboardingBooking::memberPrice($t), 2).' members, $'.number_format((float) $t->fee, 2).' others)').'</option>';
	}
	$fields = '<label>Tool<br><select name="tool" required>'.$opts.'</select></label>';
	$fields .= '<label>Trainee\'s email<br><input type="email" name="email" required maxlength="200" style="width:100%;font:inherit;padding:.4rem;box-sizing:border-box"></label>';
	$html = $done.'<p>Type the email address of the person you are about to train. They get an email asking whether they asked for this training. If they say yes, they sign the waiver (and, for members, the membership agreement) and pay online, at the member price if they are a member. Once they have paid you get an email to record the training.</p>';
	$html .= '<p class="meta">The request expires in '.((int) OnboardingBooking::SPOT_HOURS).' hours (at '.dol_escape_htmltag($expires).' if sent now) if they have not paid by then. Someone already trained on the tool cannot be sent a request.</p>';
	$html .= onboarding_booking_form($hidden, 'spot', 'Send the request to the trainee', $fields);
	$html .= '<p><a href="'.dol_escape_htmltag($bk->nightsLink($trainerId)).'">Your training nights, and nights you can\'t come</a></p>';
	onboarding_booking_page('Train someone now', $html);
}

// ---------------------------------------------------------------- group class list
$classId = (int) GETPOST('c', 'int');
if ($classId > 0) {
	$c = $bk->classes()->klass($classId);
	if (!$c || !hash_equals($bk->sign('class:'.$classId), (string) $key)) {
		onboarding_booking_page('Link not valid', '<p>This link is not valid. Ask the secretary to confirm the class in Dolibarr.</p>', 403);
	}
	$hidden = array('c' => (string) $classId, 'k' => $key);
	$facts = '<div class="facts"><strong>'.dol_escape_htmltag($c->tool).'</strong> training class<br>'.dol_escape_htmltag(OnboardingBooking::fmt($db->jdate($c->session_start))).' &middot; code '.dol_escape_htmltag($c->code).'</div>';
	if ($post && $do == 'finish') {
		$ids = GETPOST('trained', 'array');
		$msg = $bk->classes()->classFinish($c, is_array($ids) ? $ids : array());
		onboarding_booking_page('Class list confirmed', $facts.'<p class="ok">Thank you. '.dol_escape_htmltag($msg).' Everyone trained gets an email.</p>');
	}
	$rows = $bk->bookingsWhere("fk_class = ".((int) $classId)." AND status IN ('confirmed', 'trained')");
	$waiting = array_filter($rows, function ($b) {
		return $b->status == 'confirmed';
	});
	if (!$waiting) {
		$list = '';
		foreach ($rows as $b) {
			$list .= '<li>'.dol_escape_htmltag(OnboardingBooking::shortName($b->firstname, $b->lastname)).' (trained)</li>';
		}
		onboarding_booking_page('Nothing to confirm', $facts.($list ? '<ul>'.$list.'</ul>' : '<p>Nobody signed in to this class.</p>').'<p>Nothing is waiting.</p>');
	}
	if ($now < $db->jdate($c->session_start)) {
		onboarding_booking_page('The class has not started', $facts.'<p>Come back after the class to confirm who was trained.</p>');
	}
	$boxes = '';
	foreach ($rows as $b) {
		if ($b->status == 'trained') {
			$boxes .= '<label><input type="checkbox" checked disabled> '.dol_escape_htmltag(OnboardingBooking::shortName($b->firstname, $b->lastname)).' (already recorded)</label>';
		} else {
			$boxes .= '<label><input type="checkbox" name="trained[]" value="'.((int) $b->rowid).'" checked> '.dol_escape_htmltag(OnboardingBooking::shortName($b->firstname, $b->lastname)).'</label>';
		}
	}
	onboarding_booking_page('Who was trained?', $facts.'<p>Untick anyone who left early or did not finish. Everyone ticked is recorded as trained.</p>'.onboarding_booking_form($hidden, 'finish', 'Confirm the list', $boxes));
}

// ---------------------------------------------------------------- a trainer takes a night's requests (email link)
$claimId = (int) GETPOST('q', 'int');
$claimBy = (int) GETPOST('m', 'int');
if ($claimId > 0) {
	$b = $bk->booking($claimId);
	if (!$b || $claimBy <= 0 || !hash_equals($bk->sign('claim:'.$claimId.':'.$claimBy), (string) $key)) {
		onboarding_booking_page('Link not valid', '<p>This link is not valid. Reply to the email it came in and we will sort it out.</p>', 403);
	}
	$facts = '<div class="facts"><strong>'.dol_escape_htmltag($b->tool).'</strong> training request<br>'.dol_escape_htmltag(OnboardingBooking::fmt($db->jdate($b->session_start))).'</div>';
	if ($post && $do == 'claim') {
		$r = $bk->claim($b, $claimBy);
		onboarding_booking_page($r['ok'] ? 'Done' : 'Not done', $facts.'<p class="'.($r['ok'] ? 'ok' : 'err').'">'.dol_escape_htmltag($r['text']).'</p>', $r['ok'] ? 200 : 409);
	}
	$mine = $b->status == 'confirmed' && (int) $b->fk_trainer == $claimBy && $now < $db->jdate($b->session_start);
	if ($post && $do == 'away' && ($mine || $b->status == 'paid') && $now < $db->jdate($b->session_start)) {
		onboarding_booking_page('Done', $facts.'<p class="ok">'.dol_escape_htmltag($bk->trainerAway($claimBy, $db->jdate($b->session_start))).'</p>');
	}
	$nightsLink = '<p><a href="'.dol_escape_htmltag($bk->nightsLink($claimBy)).'">Your training nights, and nights you can\'t come</a></p>';
	$claimFields = array('q' => (string) $claimId, 'm' => (string) $claimBy, 'k' => $key);
	if ($mine) {
		$names = '';
		foreach ($bk->sessionOf($b, array('paid', 'confirmed')) as $o) {
			$names .= '<li>'.dol_escape_htmltag(OnboardingBooking::shortName($o->firstname, $o->lastname)).'</li>';
		}
		onboarding_booking_page('You are training them', $facts.'<ul>'.$names.'</ul><p>If something comes up, say so as early as you can. Another trainer is asked if there is one; otherwise they pick a new date or a refund.</p>'.onboarding_booking_form($claimFields, 'away', 'I can\'t make it any more', '', 'warn').$nightsLink);
	}
	$open = $b->status == 'paid' && !(int) $b->fk_trainer && $now < $db->jdate($b->session_start);
	if (!$open) {
		$by = $b->status == 'confirmed' ? trim($b->trainer_first.' '.$b->trainer_last) : '';
		onboarding_booking_page('Already settled', $facts.'<p>'.($by !== '' ? dol_escape_htmltag($by).' took it.' : 'This request needs nothing from you now.').'</p>'.$nightsLink);
	}
	$names = '';
	foreach ($bk->waitingGroup($b) as $o) {
		$names .= '<li>'.dol_escape_htmltag(OnboardingBooking::shortName($o->firstname, $o->lastname)).'</li>';
	}
	$html = $facts.'<p>Waiting for a trainer:</p><ul>'.$names.'</ul>';
	$html .= onboarding_booking_form($claimFields, 'claim', 'I\'ll be there');
	$html .= onboarding_booking_form($claimFields, 'away', 'I can\'t that night', '', 'alt');
	$html .= '<p class="meta">The first trainer to say yes takes it. If no trainer does by '.dol_escape_htmltag(OnboardingBooking::fmt($bk->requestDeadline($b))).', they pick a new date or a refund.</p>'.$nightsLink;
	onboarding_booking_page('Can you train them?', $html);
}

// ---------------------------------------------------------------- one booking
$id = (int) GETPOST('b', 'int');
$who = GETPOST('w', 'aZ09');
$b = $id > 0 ? $bk->booking($id) : null;
if (!$b || !in_array($who, array('trainer', 'trainee'), true) || !hash_equals($bk->sign('booking:'.$id.':'.$who), (string) $key)) {
	onboarding_booking_page('Link not valid', '<p>This link is not valid. Reply to the email it came in and we will sort it out.</p>', 403);
}
$hidden = array('b' => (string) $id, 'w' => $who, 'k' => $key);
$start = $db->jdate($b->session_start);
$end = $start + 60 * (int) $b->minutes;
$label = OnboardingBooking::STATUS_LABELS[$b->status];
$facts = '<div class="facts"><strong>'.dol_escape_htmltag($b->tool).'</strong> training ('.dol_escape_htmltag($b->ref).')<br>';
$facts .= ($start ? dol_escape_htmltag(OnboardingBooking::fmt($start)).((int) $b->fk_trainer ? ' with '.dol_escape_htmltag($b->trainer_first) : ' (waiting for a trainer to confirm)') : 'No date yet').'<br>';
$facts .= ($who == 'trainer' ? 'Trainee: '.dol_escape_htmltag(OnboardingBooking::shortName($b->firstname, $b->lastname)).'<br>' : '');
$facts .= '<span class="meta">'.dol_escape_htmltag($label).'</span></div>';
$comment = '<label>Comment<textarea name="comment" maxlength="2000"></textarea></label>';
$message = function ($r, $okText) use ($facts) {
	if (!empty($r['ok'])) {
		onboarding_booking_page('Done', $facts.'<p class="ok">'.dol_escape_htmltag($okText !== '' ? $okText : (isset($r['result']) ? $r['result'] : 'Done.')).'</p>');
	}
	onboarding_booking_page('Not done', $facts.'<p class="err">'.dol_escape_htmltag(isset($r['error']) ? $r['error'] : 'That did not work.').'</p>', 409);
};

if ($b->source == 'spot' && in_array($b->status, array('requested', 'held', 'expired'), true)) {
	$open = $b->status != 'expired' && $db->jdate($b->hold_until) >= $now;
	if ($who == 'trainer') {
		onboarding_booking_page('Waiting for the trainee', $facts.'<p>'.($open ? 'The trainee has not paid yet. The request expires at '.dol_escape_htmltag(OnboardingBooking::fmt($db->jdate($b->hold_until), 'g:i A')).'.' : 'This request has expired.').'</p>');
	}
	if ($post && ($do == 'spot_yes' || $do == 'spot_no')) {
		$r = $bk->spots()->spotAnswer($b, $do == 'spot_yes');
		if (empty($r['ok'])) {
			$message($r, '');
		}
		if ($do == 'spot_no') {
			onboarding_booking_page('Thank you', $facts.'<p class="ok">The request is cancelled and nothing was charged. We have told the secretary, who will look into it.</p>');
		}
		onboarding_booking_page('Sign and pay', $facts.'<p class="ok">Thank you. Next: sign the waiver if it is not on file yet, then pay, before '.dol_escape_htmltag(OnboardingBooking::fmt($db->jdate($b->hold_until), 'g:i A')).'.</p><p><a href="'.dol_escape_htmltag($r['url']).'" style="display:inline-block;padding:.6rem 1.2rem;border-radius:6px;background:#2d6a4f;color:#fff;text-decoration:none">Continue to sign and pay</a></p>');
	}
	if (!$open) {
		onboarding_booking_page('Request expired', $facts.'<p>This request was not paid within '.((int) OnboardingBooking::SPOT_HOURS).' hours, so it has expired and nothing was charged. Ask your trainer to send a new one.</p>');
	}
	$html = $facts.'<p><strong>'.dol_escape_htmltag(trim($b->trainer_first.' '.$b->trainer_last)).'</strong> says you are with them and would like to train you on the '.dol_escape_htmltag($b->tool).' now. Did you ask for this training?</p>';
	$html .= onboarding_booking_form($hidden, 'spot_yes', $b->status == 'held' ? 'Yes: continue to sign and pay' : 'Yes, that\'s me: sign and pay');
	if ($b->status == 'requested') {
		$html .= onboarding_booking_form($hidden, 'spot_no', 'No, I didn\'t ask for this', '', 'warn');
	}
	$html .= '<p class="meta">This request expires at '.dol_escape_htmltag(OnboardingBooking::fmt($db->jdate($b->hold_until), 'g:i A')).', '.((int) OnboardingBooking::SPOT_HOURS).' hours after it was sent.</p>';
	onboarding_booking_page('Did you ask for this training?', $html);
}

if ($who == 'trainer') {
	$before = $now < $start;
	$said = '';
	if ($post) {
		if ($do == 'confirm' && $before && in_array($b->status, array('paid', 'confirmed'), true)) {
			$bk->confirm($b);
			$message(array('ok' => true), 'Thank you. The session is confirmed; you will get a reminder on the day.');
		}
		if ($do == 'cant' && $before && in_array($b->status, array('paid', 'confirmed'), true) && $b->source == 'request') {
			$message(array('ok' => true), 'Thank you for saying so. '.$bk->trainerAway((int) $b->fk_trainer, $start));
		}
		if ($do == 'cant' && $before && in_array($b->status, array('paid', 'confirmed'), true)) {
			$n = $bk->trainerCant($b, 'trainer');
			$message(array('ok' => true), 'Thank you for saying so. '.$n.' trainee'.($n == 1 ? ' was' : 's were').' emailed to reschedule, ask for a refund, or tell us something else; you were copied, and you can reply to talk to them.');
		}
		if ($do == 'all' && !$before) {
			$r = $bk->answerAll($b);
			$message(array('ok' => $r['ok'], 'error' => $r['text']), $r['text']);
		}
		if (in_array($do, array('trained', 'notyet', 'noshow', 'other'), true)) {
			// The page lists everyone on the session: "for" is the one this button is about.
			$one = $b;
			$for = (int) GETPOST('for', 'int');
			foreach ($for && $for != $id && $b->source != 'spot' ? $bk->sessionOf($b, array('paid', 'confirmed')) : array() as $o) {
				$one = (int) $o->rowid == $for ? $o : $one;
			}
			if ($for && (int) $one->rowid != $for) {
				$message(array('ok' => false, 'error' => 'That person was already settled. Nothing changed.'), '');
			}
			$r = $bk->answer($one, $do, GETPOST('comment', 'restricthtml'));
			if (empty($r['ok']) || $b->source == 'spot' || !$bk->sessionOf($b, array('paid', 'confirmed'))) {
				$message($r, '');
			}
			$said = '<p class="ok">'.dol_escape_htmltag(OnboardingBooking::shortName($one->firstname, $one->lastname).': '.$r['result']).'</p>';
			$b = $bk->booking($id);
			$post = false;
		}
	}
	if ($post) {
		$message(array('ok' => false, 'error' => 'This booking has moved on since the email was sent ('.$label.'). Nothing changed.'), '');
	}
	if ($before && in_array($b->status, array('paid', 'confirmed'), true)) {
		$html = $facts.'<h2>Will you be there?</h2>';
		$html .= onboarding_booking_form($hidden, 'confirm', $b->status == 'confirmed' ? 'Yes, still coming' : 'I\'ll be there');
		$html .= onboarding_booking_form($hidden, 'cant', 'I can\'t make it', '', 'warn');
		$html .= '<p class="meta">'.($b->source == 'request' ? '"I can\'t make it" covers every training you have that night. It asks the tool\'s other trainers, if there is one free and it is more than a day away. Otherwise everyone on it picks a new date at no cost, or a refund.' : '"I can\'t make it" cancels this session: everyone on it is asked to pick a new date at no cost, or to ask for a refund.').'</p>';
		onboarding_booking_page('Training booked', $html);
	}
	$open = $before ? array() : ($b->source == 'spot' ? (in_array($b->status, array('confirmed', 'paid'), true) ? array($b) : array()) : $bk->sessionOf($b, array('confirmed', 'paid')));
	if ($open) {
		$many = count($open) > 1;
		$html = ($many || $said !== '' ? '<div class="facts"><strong>'.dol_escape_htmltag($b->tool).'</strong> training<br>'.dol_escape_htmltag(OnboardingBooking::fmt($start)).'</div>' : $facts).$said;
		if ($many) {
			$html .= onboarding_booking_form($hidden, 'all', 'All '.count($open).' came, and I trained them');
		}
		foreach ($open as $o) {
			$n = OnboardingBooking::shortName($o->firstname, $o->lastname);
			$one = $hidden + array('for' => (string) ((int) $o->rowid));
			$html .= '<h2>'.($many ? dol_escape_htmltag($n) : 'How did it go?').'</h2>';
			$html .= onboarding_booking_form($one, 'trained', $n.' showed up, and I performed the training');
			$html .= onboarding_booking_form($one, 'notyet', $n.' came, but is not ready to use it alone yet (another night, free)', '', 'alt');
			$html .= onboarding_booking_form($one, 'noshow', $n.' did not show up, do not mark them as trained', '', 'alt');
			$html .= '<details><summary>Something else</summary><p>Your comment goes to the secretary.</p>'.onboarding_booking_form($one, 'other', 'Send to the secretary', $comment, 'alt').'</details>';
		}
		onboarding_booking_page('How did the training go?', $html);
	}
	onboarding_booking_page('Nothing to do', $facts.'<p>This booking needs nothing from you now.</p>');
}

// The trainee.
// A request can be cancelled or moved up to the start; a booking with a trainer picked, up to the setting.
$cancelBy = $b->source == 'request' ? $start : $start - (int) round(OnboardingBooking::num('TRAINING_CANCEL_HOURS', 2) * 3600);
$freeRebook = OnboardingBooking::freeRebook($b);
$rebookUntil = $freeRebook && $b->answered_at ? $db->jdate($b->answered_at) + (int) round(OnboardingBooking::num('TRAINING_REBOOK_DAYS', 60) * 86400) : 0;
$canChange = (in_array($b->status, array('paid', 'confirmed'), true) && $now < $cancelBy) || ($b->status == 'needs_new_date' && (!$rebookUntil || $now <= $rebookUntil));
$noRefund = $freeRebook;
$action = $post ? $do : GETPOST('a', 'aZ09');

if ($post && $do == 'pick') {
	if (!$canChange) {
		$message(array('ok' => false, 'error' => 'This booking can no longer be moved here. Reply to your booking email.'), '');
	}
	$slotId = (int) GETPOST('slot', 'int');
	$r = $bk->move($b, $slotId, (int) GETPOST('start', 'int'));
	$message($r, $slotId > 0 ? 'Moved. A new confirmation is on its way to your inbox, and your trainer has been asked to confirm.' : 'Moved. The trainers have been asked; you get an email as soon as one confirms.');
}
if ($post && $do == 'refund') {
	if (!$canChange || $noRefund) {
		$message(array('ok' => false, 'error' => $noRefund ? 'After a missed training the fee is not refunded, but you can pick a new date.' : 'It is too late to cancel online. Reply to your booking email.'), '');
	}
	$r = $bk->requestRefund($b, GETPOST('comment', 'restricthtml'));
	$message($r, !empty($r['tab']) ? 'Cancelled. The fee is back on your member tab.' : 'Cancelled. The treasurer has been asked to refund you, and you will get an email when it is done.');
}
if ($post && ($do == 'other' || $do == 'no_trainer')) {
	if (in_array($b->status, array('trained', 'no_show', 'refunded', 'cancelled', 'expired', 'refund_requested'), true)) {
		$message(array('ok' => false, 'error' => 'This booking is closed ('.$label.'). Reply to your booking email.'), '');
	}
	$message($bk->traineeSays($b, $do, GETPOST('comment', 'restricthtml')), 'Thank you. The secretary has your message and will be in touch.');
}

if ($action == 'no_trainer' && in_array($b->status, array('confirmed', 'paid', 'other'), true) && $now >= $start) {
	$html = $facts.'<h2>My trainer didn\'t show up</h2><p>Sorry about that. Tell us what happened and the secretary will offer you a new date or a refund.</p>';
	$html .= onboarding_booking_form($hidden, 'no_trainer', 'Tell the secretary', $comment);
	onboarding_booking_page('Did your training happen?', $html);
}
if (!$canChange) {
	if (in_array($b->status, array('paid', 'confirmed'), true) && $now >= $cancelBy) {
		$html = $facts.'<p>The training is less than '.dol_escape_htmltag((string) OnboardingBooking::num('TRAINING_CANCEL_HOURS', 2)).' hours away, so it can no longer be cancelled or moved online. If something has come up, tell the secretary:</p>';
		$html .= onboarding_booking_form($hidden, 'other', 'Send to the secretary', $comment, 'alt');
		onboarding_booking_page('Too late to change online', $html);
	}
	onboarding_booking_page('Nothing to change', $facts.'<p>This booking cannot be changed here ('.dol_escape_htmltag($label).'). Reply to your booking email if you need something.</p>');
}

$html = $facts;
if ($action == 'refund' && !$noRefund) {
	$html .= '<h2>Cancel and get a refund</h2><p>Your seat is given up and the treasurer refunds you in full.</p>';
	$html .= onboarding_booking_form($hidden, 'refund', 'Cancel and refund me', '<label>Anything we should know? (optional)<textarea name="comment" maxlength="2000"></textarea></label>', 'warn');
	$html .= '<p><a href="'.dol_escape_htmltag($bk->link($b, 'trainee', 'move')).'">Pick a new date instead</a></p>';
	onboarding_booking_page('Cancel your training?', $html);
}
if ($action == 'other') {
	$html .= '<h2>Something else</h2><p>Tell us what you need and the secretary will get back to you.</p>';
	$html .= onboarding_booking_form($hidden, 'other', 'Send to the secretary', $comment);
	onboarding_booking_page('Tell us what you need', $html);
}

// Training nights (a trainer confirms later), and for a booking made with a trainer picked, that trainer's other times.
$slots = $bk->schedule()->requestDates((int) $b->fk_tool, (int) $b->rowid);
if ($b->source != 'request') {
	$slots = array_merge($slots, $bk->schedule()->available((int) $b->fk_tool, (int) $b->rowid));
}
usort($slots, function ($x, $y) {
	return $x['ts'] - $y['ts'];
});
$list = '';
foreach (array_slice($slots, 0, 20) as $s) {
	$list .= '<li>'.onboarding_booking_form($hidden + array('slot' => (string) $s['slot'], 'start' => (string) $s['ts']), 'pick', $s['label'].((int) $s['slot'] ? ' with '.$s['trainer'] : ' (a trainer then confirms)'), '', 'alt').'</li>';
}
$html .= '<h2>'.($b->status == 'needs_new_date' ? 'Pick a new date' : 'Move to another date').'</h2>';
$html .= $list ? '<ul class="slots">'.$list.'</ul>' : '<p>No other times are open right now. Check again in a few days, or tell us below.</p>';
if ($rebookUntil) {
	$html .= '<p class="meta">Your free new date can be picked until '.dol_escape_htmltag(OnboardingBooking::fmt($rebookUntil, 'l j F')).'.</p>';
}
if (!$noRefund) {
	$html .= '<h2>Cancel instead</h2>'.onboarding_booking_form($hidden, 'refund', 'Cancel and refund me', '', 'warn');
}
$html .= '<h2>Something else</h2>'.onboarding_booking_form($hidden, 'other', 'Send to the secretary', $comment, 'alt');
onboarding_booking_page($b->status == 'needs_new_date' ? 'Pick a new date' : 'Need to cancel training?', $html);
