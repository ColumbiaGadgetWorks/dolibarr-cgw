<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * Access requests for members and approvers (class/accessrequest.class.php). No login.
 *
 *   GET  .../public/access.php                       a form for your email; a link is mailed to it
 *   GET  ...?m=MEMBER&x=EXPIRES&k=SIGNATURE          your link: what you may ask for, and the form
 *   GET  ...?r=REQUEST&e=EMAIL&a=approve|reject&k=SIGNATURE   an approver's link
 *   POST the same plus t=TOKEN (the time the page was shown), answered with a redirect
 *
 * Opening a link only shows; a press counts only with the page's token and not the
 * moment it loaded (mail scanners). Only while access requests are turned on.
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

dol_include_once('/onboarding/class/accessrequest.class.php');

/**
 * @param string $title Heading
 * @param string $html Body, already escaped
 * @param int $code HTTP status
 * @return never
 */
function onboarding_access_page($title, $html, $code = 200)
{
	global $db;
	http_response_code($code);
	header('Content-Type: text/html; charset=utf-8');
	header('X-Robots-Tag: noindex');
	header('Referrer-Policy: no-referrer');
	header('Cache-Control: no-store');
	$org = dol_escape_htmltag(getDolGlobalString('MAIN_INFO_SOCIETE_NOM', 'Dolibarr'));
	print '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
	print '<meta name="robots" content="noindex"><title>'.dol_escape_htmltag($title).' - '.$org.'</title>';
	print '<style>body{font-family:system-ui,sans-serif;max-width:40rem;margin:3rem auto;padding:0 1rem;line-height:1.5;color:#222}';
	print 'h1{font-size:1.4rem}h2{font-size:1.1rem;margin:0}.meta{color:#555}dl{display:grid;grid-template-columns:8rem 1fr;gap:.2rem 1rem}dt{color:#555}dd{margin:0}';
	print '.svc{border:1px solid #ddd;border-radius:8px;padding:.8rem 1rem;margin:.8rem 0}.state{color:#555}';
	print 'input[type=email],textarea{width:100%;font:inherit;padding:.4rem;box-sizing:border-box}';
	print 'button{font-size:1rem;padding:.5rem 1.2rem;border:0;border-radius:6px;color:#fff;cursor:pointer;background:#2d6a4f}.no{background:#9b2226}.quiet{background:#666}.key{display:block;width:100%;box-sizing:border-box;padding:.6rem;border:1px solid #ccc;background:#f3f3f3;border-radius:6px;font:1rem monospace}';
	print '.ok{color:#2d6a4f;font-weight:600}.err{color:#9b2226;font-weight:600}</style></head><body>';
	print '<p class="meta">'.$org.'</p><h1>'.dol_escape_htmltag($title).'</h1>'.$html.OnboardingPurchase::pressOnceScript().'</body></html>';
	$db->close();
	exit;
}

/**
 * @param string $url Full link
 * @param array<string,string> $add More parameters
 * @return never
 */
function onboarding_access_back($url, $add)
{
	global $db;
	header('Location: '.preg_replace('#^https?://[^/]+#', '', $url).'&'.http_build_query($add), true, 303);
	$db->close();
	exit;
}

if (!isModEnabled('onboarding') || !OnboardingAccess::enabled()) {
	onboarding_access_page('Not available', '<p>Access requests are not open yet.</p>', 503);
}
$ar = new OnboardingAccessRequest($db);
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$hidden = function ($fields) {
	$out = '';
	foreach ($fields as $k => $v) {
		$out .= '<input type="hidden" name="'.dol_escape_htmltag($k).'" value="'.dol_escape_htmltag((string) $v).'">';
	}
	return $out;
};
$self = dol_escape_htmltag($_SERVER['PHP_SELF']);

// ---------------------------------------------------------------- "I've confirmed them", from the daily vault reminder
if (GETPOSTISSET('v')) {
	$id = (int) GETPOST('v', 'int');
	$email = OnboardingService::cleanEmail(GETPOST('e', 'alphanohtml'));
	$key = GETPOST('k', 'alphanohtml');
	dol_include_once('/onboarding/class/security.class.php');
	if (!$ar->checkConfirmedLink($id, $email, $key) || !in_array($email, (new OnboardingSecurity($db, $ar->svc))->owners(), true)) {
		onboarding_access_page('Link not valid', '<p>This link is not valid (any more).</p>', 403);
	}
	$m = $ar->pu->memberById($id);
	if (!$m) {
		onboarding_access_page('Member not found', '<p>This member card no longer exists.</p>', 404);
	}
	$who = dol_escape_htmltag(trim($m->firstname.' '.$m->lastname).' ('.$m->email.')');
	$again = '';
	if ($post) {
		$check = $ar->checkFormToken('v:'.$id.':'.$email, GETPOST('t', 'alphanohtml'));
		if ($check == 'ok' && $ar->vaultConfirmed($id, $email)) {
			onboarding_access_back($ar->confirmedLink($id, $email), array('res' => 'done'));
		}
		$again = $check == 'ok' ? 'It could not be saved. Please try again.' : ($check == 'fast' ? 'Please press the button again.' : 'Please use the button on this page.');
	}
	if (!$ar->vaultWaiting($id)) {
		onboarding_access_page('Done', '<p class="ok">'.$who.' is marked as confirmed. No more reminders about them.</p>');
	}
	onboarding_access_page('Confirmed in the vault?', '<p>'.$who.'</p><p>First press Confirm for them on '.'<a href="'.dol_escape_htmltag(OnboardingAccessRequest::vaultMembersUrl()).'" target="_blank" rel="noopener">the vault\'s Members page</a>. If it says Invited, they have not accepted yet: leave this for later.</p>'
		.($again !== '' ? '<p class="err">'.dol_escape_htmltag($again).'</p>' : '')
		.'<form method="post" action="'.$self.'">'.$hidden(array('v' => $id, 'e' => $email, 'k' => $key, 't' => $ar->formToken('v:'.$id.':'.$email))).'<button type="submit">I\'ve confirmed them</button></form>');
}

// ---------------------------------------------------------------- an approver's link
if (GETPOSTISSET('r')) {
	$id = (int) GETPOST('r', 'int');
	$email = OnboardingService::cleanEmail(GETPOST('e', 'alphanohtml'));
	$act = GETPOST('a', 'aZ09');
	$key = GETPOST('k', 'alphanohtml');
	if (!$ar->checkApproverLink($id, $email, $act, $key)) {
		onboarding_access_page('Link not valid', '<p>This link is not valid.</p>', 403);
	}
	$row = $ar->fetch($id);
	if (!$row) {
		onboarding_access_page('Request not found', '<p>This request no longer exists.</p>', 404);
	}
	$again = '';
	if ($post) {
		$check = $ar->checkFormToken('r:'.$id.':'.$email.':'.$act, GETPOST('t', 'alphanohtml'));
		if ($check == 'ok') {
			$result = $ar->decide($id, $email, $act, $act == 'reject' ? (string) GETPOST('reason', 'restricthtml') : '');
			onboarding_access_back($ar->approverLink($id, $email, $act), array('res' => $result));
		}
		$again = $check == 'fast' ? 'Please press the button again.' : 'Please use the button on this page.';
	}
	$facts = '<dl><dt>Request</dt><dd>'.dol_escape_htmltag($row->ref).'</dd>'
		.'<dt>Member</dt><dd>'.dol_escape_htmltag(trim($row->firstname.' '.$row->lastname)).' ('.dol_escape_htmltag($row->email).')</dd>'
		.'<dt>Asks for</dt><dd>'.dol_escape_htmltag($row->service_label).'</dd>'
		.'<dt>Why</dt><dd>'.nl2br(dol_escape_htmltag($row->reason)).'</dd>';
	$names = array();
	foreach (OnboardingAccessRequest::approvalsOf($row) as $a) {
		$names[] = $a['name'];
	}
	if ($names) {
		$facts .= '<dt>Approved by</dt><dd>'.dol_escape_htmltag(implode(', ', $names)).'</dd>';
	}
	$facts .= '</dl>';
	$said = GETPOST('res', 'aZ09');
	$says = array(
		'approved' => 'Thank you. That was the last approval needed: it has been given and the member told.',
		'done' => 'Thank you. Your approval is recorded; it is waiting for the others.',
		'rejected' => 'Rejected. The member has been told.',
		'already' => 'You had already approved it.',
		'self' => 'Someone else can approve this, so you cannot decide your own request.',
		'not-approver' => 'You are not one of the people who may decide this request (any more).',
	);
	if ($said !== '' && isset($says[$said])) {
		$ok = in_array($said, array('approved', 'done', 'rejected', 'already'), true);
		$extra = $said == 'approved' && $row->status == 'failed' ? ' Giving it did not work yet; the administrators were alerted.' : ($said == 'approved' ? rtrim(' '.$ar->leftToDo($row)) : '');
		onboarding_access_page($ok ? 'Done' : 'Not allowed', '<p class="'.($ok ? 'ok' : 'err').'">'.OnboardingAccessRequest::linked($says[$said].$extra).'</p>'.$facts, $ok ? 200 : 403);
	}
	if ($row->status != 'pending') {
		onboarding_access_page('Already decided', '<p>'.dol_escape_htmltag($row->ref).' is already '.dol_escape_htmltag($row->status).'. Nothing changed.</p>'.$facts);
	}
	$s = $ar->ac->service((int) $row->fk_service);
	if (!$s || !in_array($email, $ar->approvers($s, (string) $row->email), true)) {
		onboarding_access_page('Not allowed', '<p>You are not one of the people who may decide this request (any more).</p>'.$facts, 403);
	}
	$yes = $act == 'approve';
	$form = '<form method="post" action="'.$self.'">'.$hidden(array('r' => $id, 'e' => $email, 'a' => $act, 'k' => $key, 't' => $ar->formToken('r:'.$id.':'.$email.':'.$act)));
	if (!$yes) {
		$form .= '<p><label for="reason">Why not? The member sees this in their email.</label><br><textarea id="reason" name="reason" rows="4" maxlength="1000"></textarea></p>';
	}
	$form .= '<button type="submit" class="'.($yes ? '' : 'no').'">'.($yes ? 'Approve' : 'Reject').' '.dol_escape_htmltag($row->ref).'</button></form>';
	onboarding_access_page(($yes ? 'Approve' : 'Reject').' this request?', $facts.($again !== '' ? '<p class="err">'.dol_escape_htmltag($again).'</p>' : '').$form);
}

// ---------------------------------------------------------------- a member's link
if (GETPOSTISSET('m')) {
	$mid = (int) GETPOST('m', 'int');
	$x = (int) GETPOST('x', 'int');
	$key = GETPOST('k', 'alphanohtml');
	$state = $ar->checkMemberLink($mid, $x, $key);
	if ($state != 'ok') {
		onboarding_access_page($state == 'expired' ? 'Link expired' : 'Link not valid', '<p>'.($state == 'expired' ? 'This link has expired.' : 'This link is not valid.').' <a href="'.$self.'">Get a new one</a>.</p>', $state == 'expired' ? 410 : 403);
	}
	$m = $ar->pu->memberById($mid);
	if (!$m || (int) $m->statut != 1) {
		onboarding_access_page('Not available', '<p>Your membership is not active.</p>', 403);
	}
	$link = $ar->memberLink($mid, $x);
	$msg = '';
	if ($post) {
		$check = $ar->checkFormToken('m:'.$mid, GETPOST('t', 'alphanohtml'));
		if ($check == 'ok' && GETPOST('do', 'aZ09') == 'cancel') {
			onboarding_access_back($link, array('said' => $ar->cancel((int) GETPOST('req', 'int'), $mid) ? 'Withdrawn.' : 'It could not be withdrawn (already decided?).'));
		}
		if ($check == 'ok' && GETPOST('do', 'aZ09') == 'signup') {
			// The invitation again (a new one if it ran out): for an email that got lost.
			$sid = (int) GETPOST('service', 'int');
			$waiting = array_filter($ar->ac->grants(array('fk_adherent' => $mid, 'fk_service' => $sid, 'status' => 'invited')));
			$r = $sid > 0 && $waiting ? $ar->ac->grant($mid, $sid, (string) $m->email) : array('ok' => false, 'links' => array());
			if (!empty($r['links'])) {
				header('Location: '.array_values($r['links'])[0], true, 303);
				$db->close();
				exit;
			}
			onboarding_access_back($link, array('said' => $r['ok'] ? 'Your account is made already, and you have it now.' : 'That did not work. Try again in a few minutes.', 'ok' => $r['ok'] ? 1 : 0));
		}
		if ($check == 'ok' && GETPOST('do', 'aZ09') == 'key') {
			list($apiKey, $error) = $ar->ac->issueKey($mid, (int) GETPOST('service', 'int'), (string) $m->email);
			if ($error !== '') {
				dol_syslog('Onboarding: no API key for member '.$mid.': '.$error, LOG_WARNING);
				onboarding_access_back($link, array('said' => 'No key was made. Try again in a few minutes, or ask an administrator.', 'ok' => 0));
			}
			// Shown on this answer only: not stored, not logged, not mailed.
			onboarding_access_page('Your API key', '<p class="err">Copy it now and save it somewhere safe: this is the only time it is shown.</p>'
				.'<p><input type="password" id="apikey" class="key" readonly autocomplete="off" spellcheck="false" aria-label="Your API key" data-api-key value="'.dol_escape_htmltag($apiKey).'"></p>'
				.'<p><button type="button" id="showkey" class="quiet">Show</button> <button type="button" id="copykey">Copy</button> <span id="copied" class="ok" role="status"></span></p>'
				.'<script>(function(){var k=document.getElementById("apikey"),s=document.getElementById("showkey"),said=document.getElementById("copied");'
				.'s.onclick=function(){var hide=k.type==="text";k.type=hide?"password":"text";s.textContent=hide?"Show":"Hide";};'
				.'function byHand(){k.type="text";s.textContent="Hide";k.focus();k.select();said.textContent="Press Ctrl+C (or Cmd+C) to copy it.";}'
				.'document.getElementById("copykey").onclick=function(){if(!navigator.clipboard){byHand();return;}'
				.'navigator.clipboard.writeText(k.value).then(function(){said.textContent="Copied.";},byHand);};})();</script>'
				.'<p>Address (OpenAI compatible): <code>'.dol_escape_htmltag(rtrim(trim(getDolGlobalString('ONBOARDING_LITELLM_URL')), '/')).'/v1</code></p>'
				.'<p>Keep it to yourself, like a password. If you lose it, make a new one on your access page; any key you had before has stopped working.</p>'
				.'<p><a href="'.dol_escape_htmltag(preg_replace('#^https?://[^/]+#', '', $link)).'">Back to your access page</a></p>');
		}
		if ($check == 'ok') {
			$r = $ar->submit($mid, (int) GETPOST('service', 'int'), (string) GETPOST('reason', 'restricthtml'), getUserRemoteIP());
			onboarding_access_back($link, array('said' => $r['message'], 'ok' => $r['ok'] ? 1 : 0));
		}
		$msg = '<p class="err">'.($check == 'fast' ? 'Please press the button again.' : 'Please use the buttons on this page.').'</p>';
	}
	if (GETPOSTISSET('said')) {
		$msg = '<p class="'.(GETPOST('ok', 'int') ? 'ok' : 'err').'">'.dol_escape_htmltag(dol_trunc((string) GETPOST('said', 'alphanohtml'), 300, 'right', 'UTF-8', 1)).'</p>';
	}
	$token = $ar->formToken('m:'.$mid);
	$states = array('have' => 'You have it.', 'invited' => 'Approved. Create your account to use it: it is ready within 15 minutes of signing up, and we email you then.', 'pending' => 'Asked, waiting for a decision.', 'paused' => '', 'cannot' => '');
	$html = '<p>Hello '.dol_escape_htmltag(trim($m->firstname)).'. These are the systems you can ask for. An approver decides, and you get an email either way.</p>'.$msg;
	$list = $ar->catalogue($mid);
	if (!$list) {
		$html .= '<p>Nothing can be asked for yet.</p>';
	}
	$open = array();
	foreach ($ar->requests(array('fk_adherent' => $mid, 'status' => 'pending')) as $r) {
		$open[$r->ref] = (int) $r->rowid;
	}
	foreach ($list as $c) {
		$html .= '<div class="svc" data-service="'.dol_escape_htmltag($c['ref']).'" data-state="'.dol_escape_htmltag($c['state']).'"><h2>'.dol_escape_htmltag($c['label']).'</h2>';
		if ($c['description'] !== '') {
			$html .= '<p>'.nl2br(dol_escape_htmltag($c['description'])).'</p>';
		}
		if ($c['state'] == 'can') {
			$html .= '<form method="post" action="'.$self.'">'.$hidden(array('m' => $mid, 'x' => $x, 'k' => $key, 't' => $token, 'service' => $c['id']))
				.'<p><label>What do you need it for?<br><textarea name="reason" rows="2" maxlength="1000" required></textarea></label></p><button type="submit">Ask for it</button></form>';
		} else {
			$html .= '<p class="state">'.dol_escape_htmltag($states[$c['state']] !== '' ? $states[$c['state']] : $c['why']).($c['request'] !== '' ? ' ('.dol_escape_htmltag($c['request']).')' : '').'</p>';
			if ($c['state'] == 'invited') {
				$html .= '<form method="post" action="'.$self.'">'.$hidden(array('m' => $mid, 'x' => $x, 'k' => $key, 't' => $token, 'do' => 'signup', 'service' => $c['id'])).'<button type="submit">Create your account</button></form>';
			}
			if ($c['state'] == 'pending' && isset($open[$c['request']])) {
				$html .= '<form method="post" action="'.$self.'">'.$hidden(array('m' => $mid, 'x' => $x, 'k' => $key, 't' => $token, 'do' => 'cancel', 'req' => $open[$c['request']])).'<button type="submit" class="quiet">Withdraw</button></form>';
			}
		}
		if ($c['key']) {
			$html .= '<form method="post" action="'.$self.'">'.$hidden(array('m' => $mid, 'x' => $x, 'k' => $key, 't' => $token, 'do' => 'key', 'service' => $c['id']))
				.'<p>Your API key works straight away. It is shown only once, so have somewhere to save it. Making a new one stops the one you had.</p><button type="submit">Show my API key</button></form>';
		}
		$html .= '</div>';
	}
	$html .= '<p class="meta">This link works until '.dol_escape_htmltag(dol_print_date($x, 'dayhour', 'tzuserrel')).'.</p>';
	onboarding_access_page('Ask for access', $html);
}

// ---------------------------------------------------------------- asking for a link
if ($post) {
	$check = $ar->checkFormToken('link', GETPOST('t', 'alphanohtml'));
	if ($check != 'ok') {
		onboarding_access_page('Ask for access', '<p class="err">Please press the button again.</p>'.'<form method="post" action="'.$self.'">'.$hidden(array('t' => $ar->formToken('link'))).'<p><label>Your email<br><input type="email" name="email" required value="'.dol_escape_htmltag(GETPOST('email', 'alphanohtml')).'"></label></p><button type="submit">Send me a link</button></form>');
	}
	$r = $ar->sendLink((string) GETPOST('email', 'alphanohtml'), getUserRemoteIP());
	if (!$r['ok'] && $r['error'] == 'slow') {
		onboarding_access_page('Too many tries', '<p>Too many links were asked for. Try again in an hour.</p>', 429);
	}
	if (!$r['ok']) {
		onboarding_access_page('Ask for access', '<p class="err">That is not an email address.</p><p><a href="'.$self.'">Try again</a>.</p>', 400);
	}
	onboarding_access_page('Check your email', '<p class="ok">If that email is on a member card, a link is on its way to it. It works for '.OnboardingAccessRequest::LINK_HOURS.' hours.</p><p>Nothing arrived? Use the email you joined with, and check your spam folder.</p>');
}
onboarding_access_page('Ask for access', '<p>Members can ask here for access to our systems (the single sign-on, the password vault and so on). Type the email on your member card and we will send you a link.</p>'
	.'<form method="post" action="'.$self.'">'.$hidden(array('t' => $ar->formToken('link'))).'<p><label>Your email<br><input type="email" name="email" required></label></p><button type="submit">Send me a link</button></form>');
