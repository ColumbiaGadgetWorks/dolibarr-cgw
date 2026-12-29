<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 */

dol_include_once('/onboarding/class/provisioner/provisioner.class.php');
dol_include_once('/onboarding/class/provisioner/http.class.php');
dol_include_once('/onboarding/class/provisioner/vaulthelper.class.php');

/**
 * Membership of a Vaultwarden organization.
 *
 * With the vault helper set up (vaulthelper.class.php, setup page), everything happens in
 * the members-only organization the helper is in: approval invites the member with the
 * right collections, and confirmWaiting() confirms them once they have accepted.
 *
 * Without it: the public import API and the organization's API key.
 *
 * Target: {"type":"vaultwarden","org":"cgw"} (the name is only a label: the key is for
 * one organization). grant() invites the member by email, or restores them; pause and
 * remove both revoke them (Vaultwarden never revokes an Owner this way). That key can
 * invite and revoke, but reads no passwords and lists nobody, so check() cannot tell.
 *
 * Then seeing shared passwords still takes an organization admin choosing collections and
 * pressing Confirm in the vault: that hands over the encryption key.
 */
class OnboardingProvisionerVaultwarden implements OnboardingProvisioner
{
	/** @var DoliDB */
	public $db;
	/** @var OnboardingVaultHelper|null null when it is not set up */
	private $helper;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
		$this->helper = OnboardingVaultHelper::exists() ? new OnboardingVaultHelper($db, self::base()) : null;
	}

	/**
	 * @return string
	 */
	public function type()
	{
		return 'vaultwarden';
	}

	/**
	 * @return string The vault's address, without a trailing slash
	 */
	public static function base()
	{
		return rtrim(trim(getDolGlobalString('ONBOARDING_VAULTWARDEN_URL')), '/');
	}

	/**
	 * @return bool
	 */
	public function configured()
	{
		return OnboardingProvisionerHttp::safe(self::base()) && ($this->helper || self::hasOrgKey());
	}

	/**
	 * @return bool Whether the main organization's API key is on the setup page
	 */
	public static function hasOrgKey()
	{
		return strpos(getDolGlobalString('ONBOARDING_VAULTWARDEN_CLIENT_ID'), 'organization.') === 0 && getDolGlobalString('ONBOARDING_VAULTWARDEN_KEY') !== '';
	}

	/**
	 * @param int $memberId Member card
	 * @return string Their id in the vault organization, from us
	 */
	public static function externalId($memberId)
	{
		return 'dolibarr-m'.((int) $memberId);
	}

	/**
	 * @param object $member Member
	 * @return string Their membership id from an earlier grant, or ''
	 */
	private static function membership($member)
	{
		$id = isset($member->external_id) ? (string) $member->external_id : '';
		return strpos($id, '@') === false ? $id : '';
	}

	/**
	 * Confirm the people given the vault who have accepted their invitation since.
	 *
	 * @param array<int,array{id:string,email:string}> $given Whom Dolibarr gave it to
	 * @return array{confirmed:string[],errors:string[],down:bool}
	 */
	public function confirmWaiting($given)
	{
		return $this->helper && $given ? $this->helper->confirm($given) : array('confirmed' => array(), 'errors' => array(), 'down' => false);
	}

	/**
	 * @return array{0:string,1:OnboardingProvisionResult|null} A short-lived token, or a failure
	 */
	private static function token()
	{
		$r = OnboardingProvisionerHttp::call('Vaultwarden', 'POST', self::base().'/identity/connect/token', '', array(
			'grant_type' => 'client_credentials',
			'scope' => 'api.organization',
			'client_id' => getDolGlobalString('ONBOARDING_VAULTWARDEN_CLIENT_ID'),
			'client_secret' => getDolGlobalString('ONBOARDING_VAULTWARDEN_KEY'),
		), true);
		if ($r['error'] !== '') {
			return array('', OnboardingProvisionerHttp::failure($r));
		}
		if (!is_array($r['json']) || empty($r['json']['access_token'])) {
			return array('', OnboardingProvisionResult::failed('Vaultwarden gave no token.', true));
		}
		return array((string) $r['json']['access_token'], null);
	}

	/**
	 * Send people and groups to the main organization's import API.
	 *
	 * @param array<int,array<string,mixed>> $members email, externalId, deleted (revoke instead of invite)
	 * @param array<int,array<string,mixed>> $groups name, externalId, memberExternalIds (the whole list)
	 * @return OnboardingProvisionResult|null A failure
	 */
	public static function orgImport($members, $groups)
	{
		list($token, $fail) = self::token();
		if ($fail) {
			return $fail;
		}
		// overwriteExisting false: everyone not named here is left alone.
		$r = OnboardingProvisionerHttp::call('Vaultwarden', 'POST', self::base().'/api/public/organization/import', $token, array(
			'groups' => $groups,
			'members' => $members,
			'overwriteExisting' => false,
			'largeImport' => false,
		));
		return $r['error'] !== '' ? OnboardingProvisionerHttp::failure($r) : null;
	}

	/**
	 * @param object $member Member
	 * @param string $email Their email in the vault
	 * @param bool $deleted Revoke instead of invite
	 * @return OnboardingProvisionResult|null A failure
	 */
	private function import($member, $email, $deleted)
	{
		return self::orgImport(array(array('email' => $email, 'externalId' => self::externalId($member->rowid), 'deleted' => (bool) $deleted)), array());
	}

	/**
	 * @param object $member Member
	 * @param array<string,mixed> $target Target
	 * @return OnboardingProvisionResult
	 */
	public function grant($member, $target)
	{
		$email = strtolower(trim((string) $member->email));
		if ($email === '' || strpos($email, '@') === false) {
			return OnboardingProvisionResult::failed('The member card has no email, so they cannot be invited to the vault.');
		}
		if ($this->helper) {
			return $this->helper->give(self::membership($member), $email);
		}
		$fail = $this->import($member, $email, false);
		return $fail ? $fail : OnboardingProvisionResult::done('present', $email, 'invited '.$email.' to the vault');
	}

	/**
	 * @param object $member Member (external_id: the email they were invited with)
	 * @param array<string,mixed> $target Target
	 * @param string $mode pause or remove
	 * @return OnboardingProvisionResult
	 */
	public function revoke($member, $target, $mode)
	{
		if ($this->helper) {
			return $this->helper->take(self::membership($member), strtolower(trim((string) $member->email)));
		}
		$email = isset($member->external_id) && strpos((string) $member->external_id, '@') !== false ? (string) $member->external_id : strtolower(trim((string) $member->email));
		$fail = $this->import($member, $email, true);
		return $fail ? $fail : OnboardingProvisionResult::done('absent', $email, 'revoked '.$email.' in the vault (an Owner is never revoked this way)');
	}

	/**
	 * @param object $member Member
	 * @param array<string,mixed> $target Target
	 * @return string
	 */
	public function check($member, $target)
	{
		if (!$this->helper) {
			return 'unknown';
		}
		list($people, $r) = $this->helper->people();
		if ($r['error'] !== '') {
			return 'unknown';
		}
		$p = OnboardingVaultHelper::find($people, self::membership($member), strtolower(trim((string) $member->email)));
		return $p && (int) $p['status'] !== OnboardingVaultHelper::REVOKED ? 'present' : 'absent';
	}

	/**
	 * @param array<string,mixed> $target Target
	 * @return string[]|null
	 */
	public function members($target)
	{
		return null;
	}

	/**
	 * The setup page's connection check. Changes nothing.
	 *
	 * @return array{ok:bool,lines:string[]}
	 */
	public function test()
	{
		if (!$this->configured()) {
			return array('ok' => false, 'lines' => array('Set the vault address (https://...), the client id (organization....) and the key first.'));
		}
		if ($this->helper) {
			$s = $this->helper->status();
			$out = array('ok' => $s['ok'], 'lines' => array($s['ok'] ? 'The vault helper works in '.$s['name'].'.' : $s['error']));
			if (self::hasOrgKey()) {
				list(, $fail) = self::token();
				$out['ok'] = $out['ok'] && !$fail;
				$out['lines'][] = $fail ? $fail->message : 'Vaultwarden accepted the main organization\'s key.';
			}
			return $out;
		}
		list(, $fail) = self::token();
		return array('ok' => !$fail, 'lines' => array($fail ? $fail->message : 'Vaultwarden accepted the organization key.'));
	}
}
