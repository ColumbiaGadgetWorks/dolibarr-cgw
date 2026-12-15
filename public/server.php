<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * A server's daily update report (servers/report-*.py). Each server signs its
 * report with its own key from the Servers page; anything else is refused.
 *
 *   POST .../custom/onboarding/public/server.php
 *   Headers X-Server-Host: <id>, X-Server-Time: <unix time>,
 *           X-Server-Signature: hex HMAC-SHA256 of "<time>.<body>" with the key
 *   Body    JSON: os, pending, security, reboot, important[], apps[], last_update, note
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

dol_include_once('/onboarding/class/server.class.php');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/**
 * @param int $code HTTP status
 * @param array $body Reply
 * @return void
 */
function onboarding_server_reply($code, $body)
{
	http_response_code($code);
	echo json_encode($body);
	exit;
}

if (!isModEnabled('onboarding')) {
	onboarding_server_reply(503, array('ok' => false, 'error' => 'not set up'));
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
	onboarding_server_reply(405, array('ok' => false, 'error' => 'POST only'));
}
$raw = (string) file_get_contents('php://input', false, null, 0, 65537);
if (strlen($raw) > 65536) {
	onboarding_server_reply(413, array('ok' => false, 'error' => 'too large'));
}
$host = isset($_SERVER['HTTP_X_SERVER_HOST']) ? strtolower(trim((string) $_SERVER['HTTP_X_SERVER_HOST'])) : '';
$time = isset($_SERVER['HTTP_X_SERVER_TIME']) ? (string) $_SERVER['HTTP_X_SERVER_TIME'] : '';
$sig = isset($_SERVER['HTTP_X_SERVER_SIGNATURE']) ? (string) $_SERVER['HTTP_X_SERVER_SIGNATURE'] : '';
$svc = new OnboardingService($db);
$servers = new OnboardingServers($db, $svc);
$s = $servers->byRef($host);
$why = OnboardingServers::check($s, $raw, $time, $sig);
if ($why !== '') {
	dol_syslog('Onboarding: server report refused ('.dol_trunc($host, 32).'): '.$why, LOG_WARNING);
	onboarding_server_reply(401, array('ok' => false, 'error' => $why));
}
$report = json_decode($raw, true);
if (!is_array($report)) {
	onboarding_server_reply(400, array('ok' => false, 'error' => 'not JSON'));
}
onboarding_server_reply(200, array('ok' => true, 'result' => $servers->receive($s, $report)));
