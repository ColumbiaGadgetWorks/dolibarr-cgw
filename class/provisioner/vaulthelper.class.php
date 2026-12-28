<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 */

dol_include_once('/onboarding/class/provisioner/provisioner.class.php');
dol_include_once('/onboarding/class/provisioner/http.class.php');

/**
 * The vault helper: an account in Vaultwarden that is an Admin of one organization, the
 * members-only one, and does there what an administrator would do by hand: invite,
 * choose the collections, and Confirm.
 *
 * Confirming hands the new person the organization's encryption key, so the helper has
 * to be able to open that key. It can therefore open every password in that
 * organization, and nothing in any other: board and administrator logins belong in a
 * different one.
 *
 * join() makes the account from an invitation link, with a random master password that
 * is not kept, so nobody can sign in to the web vault as the helper. What is kept
 * (SECRET, which Dolibarr encrypts because of its name): its API key, which signs in,
 * and its private key, which opens the organization key.
 */
class OnboardingVaultHelper
{
	/** JSON {org, user, email, apikey, private, device} */
	const SECRET = 'ONBOARDING_VAULT_HELPER_SECRET';
	/** Collection ids new members get, comma separated. Empty: the only one there is. */
	const COLLECTIONS = 'ONBOARDING_VAULT_COLLECTIONS';
	const KDF_ITERATIONS = 600000;
	/** Vaultwarden's member types and states. */
	const TYPE_USER = 2;
	const REVOKED = -1;
	const INVITED = 0;
	const ACCEPTED = 1;
	const CONFIRMED = 2;

	/** @var DoliDB */
	public $db;
	/** @var string The vault's address, without a trailing slash */
	private $base;
	/** @var string */
	private $token = '';

	/**
	 * @param DoliDB $db Database handler
	 * @param string $base The vault's address, without a trailing slash
	 */
	public function __construct($db, $base)
	{
		$this->db = $db;
		$this->base = $base;
	}

	/**
	 * @return array<string,string> What is stored, or empty
	 */
	private static function stored()
	{
		$s = getDolGlobalString(self::SECRET);
		if (strpos($s, 'dolcrypt:') === 0 && function_exists('dolDecrypt')) {
			$s = (string) dolDecrypt($s);
		}
		$j = json_decode($s, true);
		return is_array($j) && !empty($j['org']) && !empty($j['private']) ? $j : array();
	}

	/**
	 * @return bool Whether the helper's account has been made
	 */
	public static function exists()
	{
		return (bool) self::stored();
	}

	/**
	 * @return string The helper's email in the vault
	 */
	public static function email()
	{
		$s = self::stored();
		return $s ? (string) $s['email'] : '';
	}

	// ---------------------------------------------------------------- encryption, as the Bitwarden apps do it

	/**
	 * @param string $plain Text
	 * @param string $key 64 bytes: 32 to encrypt, 32 to sign
	 * @return string Type 2: AES-256-CBC with HMAC-SHA256
	 */
	private static function seal($plain, $key)
	{
		$iv = random_bytes(16);
		$ct = openssl_encrypt($plain, 'aes-256-cbc', substr($key, 0, 32), OPENSSL_RAW_DATA, $iv);
		return '2.'.base64_encode($iv).'|'.base64_encode($ct).'|'.base64_encode(hash_hmac('sha256', $iv.$ct, substr($key, 32, 32), true));
	}

	/**
	 * @param string $sealed Type 2 text
	 * @param string $key 64 bytes
	 * @return string|null null when it was not made with this key
	 */
	private static function unseal($sealed, $key)
	{
		$p = strpos($sealed, '2.') === 0 ? array_map('base64_decode', explode('|', substr($sealed, 2))) : array();
		if (count($p) != 3 || !hash_equals(hash_hmac('sha256', $p[0].$p[1], substr($key, 32, 32), true), (string) $p[2])) {
			return null;
		}
		$t = openssl_decrypt($p[1], 'aes-256-cbc', substr($key, 0, 32), OPENSSL_RAW_DATA, $p[0]);
		return $t === false ? null : $t;
	}

	/**
	 * @param string $der Key in DER
	 * @param string $what PUBLIC or PRIVATE
	 * @return string PEM
	 */
	private static function pem($der, $what)
	{
		return '-----BEGIN '.$what." KEY-----\n".chunk_split(base64_encode($der), 64, "\n").'-----END '.$what." KEY-----\n";
	}

	/**
	 * @param string $pem PEM
	 * @return string DER
	 */
	private static function der($pem)
	{
		return (string) base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $pem));
	}

	// ---------------------------------------------------------------- calls

	/**
	 * @param string $method Method
	 * @param string $path Path under the vault's address
	 * @param array<string,mixed>|null $body JSON body
	 * @return array{code:int,json:mixed,error:string}
	 */
	private function call($method, $path, $body = null)
	{
		if ($this->token === '') {
			$s = self::stored();
			$r = OnboardingProvisionerHttp::call('Vaultwarden', 'POST', $this->base.'/identity/connect/token', '', array(
				'grant_type' => 'client_credentials',
				'scope' => 'api',
				'client_id' => 'user.'.$s['user'],
				'client_secret' => $s['apikey'],
				'device_identifier' => $s['device'],
				'device_name' => 'Dolibarr',
				'device_type' => 14,
			), true);
			if ($r['error'] !== '') {
				return $r;
			}
			if (empty($r['json']['access_token'])) {
				return array('code' => 0, 'json' => null, 'error' => 'Vaultwarden gave no token.');
			}
			$this->token = (string) $r['json']['access_token'];
		}
		return OnboardingProvisionerHttp::call('Vaultwarden', $method, $this->base.$path, $this->token, $body);
	}

	/**
	 * @param string $path Path under the organization
	 * @return string
	 */
	private function org($path)
	{
		return '/api/organizations/'.self::stored()['org'].$path;
	}

	/**
	 * Make the helper's account from the invitation an owner sent it, and accept.
	 *
	 * @param string $link The link in the invitation email
	 * @return string '' or what went wrong
	 */
	public function join($link)
	{
		global $conf;
		$query = array();
		$link = html_entity_decode(trim($link), ENT_QUOTES, 'UTF-8');
		parse_str(str_replace('+', '%2B', (string) substr((string) strrchr($link, '?'), 1)), $query);
		foreach (array('organizationId', 'organizationUserId', 'email', 'token') as $k) {
			if (empty($query[$k]) || !is_string($query[$k])) {
				return 'That is not an invitation link. Copy the whole address of the Join button in the invitation email.';
			}
		}
		$uuid = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i';
		if (!preg_match($uuid, $query['organizationId']) || !preg_match($uuid, $query['organizationUserId'])) {
			return 'That is not an invitation link.';
		}
		if (stripos($link, $this->base.'/') !== 0) {
			return 'That invitation is not from '.$this->base.' .';
		}
		if (strcasecmp(getDolGlobalString('ONBOARDING_VAULTWARDEN_CLIENT_ID'), 'organization.'.$query['organizationId']) === 0) {
			return 'That invitation is to the main organization (the one whose client id is below). The helper can open every password in the organization it joins, so invite it to a separate one for members only.';
		}
		$email = strtolower($query['email']);
		// A random master password, forgotten at the end of this function.
		$master = hash_pbkdf2('sha256', bin2hex(random_bytes(32)), $email, self::KDF_ITERATIONS, 32, true);
		// The password hash is one more round, salted with the password; random is as good.
		$hash = base64_encode(random_bytes(32));
		$stretched = hash_hmac('sha256', "enc\x01", $master, true).hash_hmac('sha256', "mac\x01", $master, true);
		$userKey = random_bytes(64);
		$pair = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
		$pem = '';
		if (!$pair || !openssl_pkey_export($pair, $pem) || strpos($pem, 'BEGIN PRIVATE KEY') === false) {
			return 'This server could not make an encryption key.';
		}
		$private = self::der($pem);
		$public = base64_encode(self::der(openssl_pkey_get_details($pair)['key']));
		$r = OnboardingProvisionerHttp::call('Vaultwarden', 'POST', $this->base.'/identity/accounts/register/finish', '', array(
			'email' => $email,
			'masterPasswordHash' => $hash,
			'key' => self::seal($userKey, $stretched),
			'kdf' => 0,
			'kdfIterations' => self::KDF_ITERATIONS,
			'userAsymmetricKeys' => array('publicKey' => $public, 'encryptedPrivateKey' => self::seal($private, $userKey)),
			'organizationUserId' => $query['organizationUserId'],
			'orgInviteToken' => $query['token'],
		));
		if ($r['error'] !== '') {
			return 'The helper\'s account was not made. '.$r['error'].' (Each invitation works once, and the address must not have an account in the vault yet.)';
		}
		$device = preg_replace('/^(.{8})(.{4})(.{4})(.{4})(.{12})$/', '$1-$2-$3-$4-$5', bin2hex(random_bytes(16)));
		$r = OnboardingProvisionerHttp::call('Vaultwarden', 'POST', $this->base.'/identity/connect/token', '', array(
			'grant_type' => 'password',
			'username' => $email,
			'password' => $hash,
			'scope' => 'api offline_access',
			'client_id' => 'web',
			'device_identifier' => $device,
			'device_name' => 'Dolibarr',
			'device_type' => 14,
		), true);
		if ($r['error'] !== '' || empty($r['json']['access_token'])) {
			return 'The helper\'s account was made, but it could not sign in. '.$r['error'];
		}
		$this->token = (string) $r['json']['access_token'];
		$me = $this->call('GET', '/api/accounts/profile');
		$api = $this->call('POST', '/api/accounts/api-key', array('masterPasswordHash' => $hash));
		$accept = $this->call('POST', '/api/organizations/'.$query['organizationId'].'/users/'.$query['organizationUserId'].'/accept', array('token' => $query['token']));
		foreach (array($me, $api, $accept) as $r) {
			if ($r['error'] !== '') {
				return 'The helper\'s account was made, but not finished. '.$r['error'];
			}
		}
		$this->token = '';
		$keep = json_encode(array('org' => $query['organizationId'], 'user' => $me['json']['id'], 'email' => $email, 'apikey' => $api['json']['apiKey'], 'private' => base64_encode($private), 'device' => $device));
		require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
		dolibarr_del_const($this->db, self::COLLECTIONS, $conf->entity);
		if (dolibarr_set_const($this->db, self::SECRET, $keep, 'chaine', 0, 'The vault helper (setup page, Access requests)', $conf->entity) < 0) {
			return 'The helper\'s account was made, but its key could not be saved.';
		}
		$conf->global->{self::SECRET} = $keep;
		return '';
	}

	/**
	 * Forget the helper. Its account stays in the vault until an owner removes it.
	 *
	 * @return void
	 */
	public function forget()
	{
		global $conf;
		require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
		dolibarr_del_const($this->db, self::SECRET, $conf->entity);
		dolibarr_del_const($this->db, self::COLLECTIONS, $conf->entity);
		unset($conf->global->{self::SECRET}, $conf->global->{self::COLLECTIONS});
	}

	/**
	 * The organization as the helper sees it.
	 *
	 * @return array{0:array{name:string,key:string}|null,1:array{code:int,json:mixed,error:string}} The organization, or a failed call
	 */
	private function organization()
	{
		$s = self::stored();
		$r = $this->call('GET', '/api/accounts/profile');
		if ($r['error'] !== '') {
			return array(null, $r);
		}
		foreach (isset($r['json']['organizations']) ? $r['json']['organizations'] : array() as $o) {
			if ($o['id'] !== $s['org'] || (int) $o['status'] !== self::CONFIRMED) {
				continue;
			}
			if ((int) $o['type'] > 1) {
				return array(null, array('code' => 400, 'json' => null, 'error' => 'The vault helper must be an Admin of '.$o['name'].'.'));
			}
			$key = '';
			if (strpos((string) $o['key'], '4.') === 0 && openssl_private_decrypt((string) base64_decode(substr($o['key'], 2)), $key, self::pem(base64_decode($s['private']), 'PRIVATE'), OPENSSL_PKCS1_OAEP_PADDING) && strlen($key) == 64) {
				return array(array('name' => (string) $o['name'], 'key' => $key), $r);
			}
			return array(null, array('code' => 400, 'json' => null, 'error' => 'The vault helper cannot open the key of '.$o['name'].'.'));
		}
		return array(null, array('code' => 400, 'json' => null, 'error' => 'The vault helper is not confirmed yet: an owner of the members organization presses Confirm for '.$s['email'].' in the vault, once.'));
	}

	/**
	 * For the setup page.
	 *
	 * @return array{ok:bool,name:string,error:string,collections:array<string,string>,chosen:string[]}
	 */
	public function status()
	{
		list($org, $r) = $this->organization();
		$out = array('ok' => (bool) $org, 'name' => $org ? $org['name'] : '', 'error' => $org ? '' : $r['error'], 'collections' => array(), 'chosen' => array());
		if ($org) {
			$c = $this->call('GET', $this->org('/collections'));
			foreach ($c['error'] === '' && isset($c['json']['data']) ? $c['json']['data'] : array() as $o) {
				$name = self::unseal((string) $o['name'], $org['key']);
				$out['collections'][(string) $o['id']] = $name === null ? (string) $o['id'] : $name;
			}
			asort($out['collections']);
			list($out['chosen'], $f) = $this->collections($c);
			if ($f['error'] !== '') {
				$out['ok'] = false;
				$out['error'] = $f['error'];
			}
		}
		return $out;
	}

	/**
	 * @param array{code:int,json:mixed,error:string}|null $r The list, if it was read already
	 * @return array{0:string[],1:array{code:int,json:mixed,error:string}} Collections members get, and the call or a failure
	 */
	private function collections($r = null)
	{
		$r = $r ? $r : $this->call('GET', $this->org('/collections'));
		if ($r['error'] !== '') {
			return array(array(), $r);
		}
		$all = array_map('strval', array_column(isset($r['json']['data']) ? $r['json']['data'] : array(), 'id'));
		$want = array_filter(explode(',', getDolGlobalString(self::COLLECTIONS)));
		$ids = $want ? array_values(array_intersect($all, $want)) : (count($all) == 1 ? $all : array());
		if (!$ids) {
			$r['code'] = 400;
			$r['error'] = 'Choose which collections members get: Onboarding setup, Password vault helper.';
		}
		return array($ids, $r);
	}

	/**
	 * @return array{0:array<int,array<string,mixed>>,1:array{code:int,json:mixed,error:string}} The organization's members, and the call
	 */
	public function people()
	{
		$r = $this->call('GET', $this->org('/users?includeCollections=true&includeGroups=true'));
		return array($r['error'] === '' && isset($r['json']['data']) ? $r['json']['data'] : array(), $r);
	}

	/**
	 * @param array<int,array<string,mixed>> $people From people()
	 * @param string $id Membership id, if known
	 * @param string $email Email
	 * @return array<string,mixed>|null
	 */
	public static function find($people, $id, $email)
	{
		foreach (array('id' => $id, 'email' => $email) as $k => $v) {
			foreach ($v !== '' ? $people : array() as $p) {
				if (strcasecmp((string) $p[$k], $v) === 0) {
					return $p;
				}
			}
		}
		return null;
	}

	/**
	 * Invite someone, or put back what is missing: restore them, add the collections, and
	 * send the invitation again if they have not opened it.
	 *
	 * @param string $id Membership id, if known
	 * @param string $email Email
	 * @return OnboardingProvisionResult external_id is the membership id
	 */
	public function give($id, $email)
	{
		list($org, $r) = $this->organization();
		if (!$org) {
			return OnboardingProvisionerHttp::failure($r);
		}
		list($ids, $r) = $this->collections();
		if ($r['error'] !== '') {
			return OnboardingProvisionerHttp::failure($r);
		}
		list($people, $r) = $this->people();
		if ($r['error'] !== '') {
			return OnboardingProvisionerHttp::failure($r);
		}
		$want = array_map(function ($c) {
			return array('id' => $c, 'readOnly' => true, 'hidePasswords' => false, 'manage' => false);
		}, $ids);
		$p = self::find($people, $id, $email);
		if (!$p) {
			$r = $this->call('POST', $this->org('/users/invite'), array('emails' => array($email), 'groups' => array(), 'type' => self::TYPE_USER, 'collections' => $want));
			if ($r['error'] !== '') {
				return OnboardingProvisionerHttp::failure($r);
			}
			list($people) = $this->people();
			$p = self::find($people, '', $email);
			return OnboardingProvisionResult::done('present', $p ? (string) $p['id'] : $email, 'invited '.$email.' to '.$org['name']);
		}
		$one = $this->org('/users/'.$p['id']);
		if ((int) $p['type'] !== self::TYPE_USER) {
			return OnboardingProvisionResult::done('present', (string) $p['id'], $p['email'].' runs '.$org['name'].' already');
		}
		$back = (int) $p['status'] === self::REVOKED;
		if ($back) {
			$r = $this->call('PUT', $one.'/restore');
			if ($r['error'] !== '') {
				return OnboardingProvisionerHttp::failure($r);
			}
			list($people) = $this->people();
			$p = self::find($people, (string) $p['id'], '') ?: $p;
		}
		$have = isset($p['collections']) ? $p['collections'] : array();
		$missing = array_filter($want, function ($c) use ($have) {
			return !in_array($c['id'], array_column($have, 'id'), true);
		});
		if ($missing) {
			// This replaces the lists, so what an owner gave them is sent along.
			$r = $this->call('PUT', $one, array('type' => self::TYPE_USER, 'groups' => isset($p['groups']) ? $p['groups'] : array(), 'collections' => array_merge($have, array_values($missing))));
			if ($r['error'] !== '') {
				return OnboardingProvisionerHttp::failure($r);
			}
		}
		$again = (int) $p['status'] === self::INVITED;
		if ($again) {
			$r = $this->call('POST', $one.'/reinvite');
			if ($r['error'] !== '') {
				return OnboardingProvisionerHttp::failure($r);
			}
		}
		return OnboardingProvisionResult::done('present', (string) $p['id'], ($again ? 'invited '.$p['email'].' again to ' : $p['email'].' is in ').$org['name'].($back ? ' (restored)' : ''));
	}

	/**
	 * @param string $id Membership id, if known
	 * @param string $email Email
	 * @return OnboardingProvisionResult
	 */
	public function take($id, $email)
	{
		list($people, $r) = $this->people();
		if ($r['error'] !== '') {
			return OnboardingProvisionerHttp::failure($r);
		}
		$p = self::find($people, $id, $email);
		if (!$p) {
			return OnboardingProvisionResult::done('absent', '', $email.' is not in the members vault');
		}
		if ((int) $p['type'] !== self::TYPE_USER) {
			return OnboardingProvisionResult::done('absent', (string) $p['id'], $p['email'].' runs the members vault, so they were left in it');
		}
		if ((int) $p['status'] !== self::REVOKED) {
			$r = $this->call('PUT', $this->org('/users/'.$p['id'].'/revoke'));
			if ($r['error'] !== '') {
				return OnboardingProvisionerHttp::failure($r);
			}
		}
		return OnboardingProvisionResult::done('absent', (string) $p['id'], 'revoked '.$p['email'].' in the members vault');
	}

	/**
	 * Confirm the people Dolibarr gave the vault to who have accepted since: encrypt the
	 * organization's key to each one's public key. Anyone else waiting is left to an owner.
	 *
	 * @param array<int,array{id:string,email:string}> $given Whom Dolibarr gave it to
	 * @return array{confirmed:string[],errors:string[],down:bool} down: the vault could not be reached; tried again next time
	 */
	public function confirm($given)
	{
		$out = array('confirmed' => array(), 'errors' => array(), 'down' => false);
		$fail = function ($r, $who) use (&$out) {
			if (OnboardingProvisionerHttp::failure($r)->retryable) {
				$out['down'] = true;
			} else {
				$out['errors'][] = $who.$r['error'];
			}
			return $out;
		};
		list($people, $r) = $this->people();
		if ($r['error'] !== '') {
			return $fail($r, '');
		}
		$ready = array();
		foreach ($given as $g) {
			$p = self::find($people, $g['id'], $g['email']);
			if ($p && (int) $p['status'] === self::ACCEPTED && (int) $p['type'] === self::TYPE_USER) {
				$ready[(string) $p['id']] = $p;
			}
		}
		if (!$ready) {
			return $out;
		}
		list($org, $r) = $this->organization();
		if (!$org) {
			return $fail($r, '');
		}
		foreach ($ready as $id => $p) {
			$r = $this->call('GET', '/api/users/'.$p['userId'].'/public-key');
			if ($r['error'] === '') {
				$sealed = '';
				if (!openssl_public_encrypt($org['key'], $sealed, self::pem((string) base64_decode((string) $r['json']['publicKey']), 'PUBLIC'), OPENSSL_PKCS1_OAEP_PADDING)) {
					$out['errors'][] = $p['email'].': their public key could not be used';
					continue;
				}
				$r = $this->call('POST', $this->org('/users/'.$id.'/confirm'), array('key' => '4.'.base64_encode($sealed)));
			}
			if ($r['error'] !== '') {
				$fail($r, $p['email'].': ');
				continue;
			}
			$out['confirmed'][] = (string) $p['email'];
		}
		return $out;
	}
}
