<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 */

dol_include_once('/onboarding/class/provisioner/provisioner.class.php');
dol_include_once('/onboarding/class/provisioner/http.class.php');

/**
 * Membership of the Vaultwarden organization, through its public import API and the
 * organization's API key.
 *
 * Target: {"type":"vaultwarden","org":"cgw"} (the name is only a label: the key is for
 * one organization). grant() invites the member by email, or restores them; pause and
 * remove both revoke them (Vaultwarden never revokes an Owner this way). That key can
 * invite and revoke, but reads no passwords and lists nobody, so check() cannot tell.
 *
 * Seeing shared collections still takes an organization admin pressing Confirm in the
 * vault: that step hands over the encryption key, which only a person's vault holds.
 */
class OnboardingProvisionerVaultwarden implements OnboardingProvisioner
{
	/** @var DoliDB */
	public $db;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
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
		return OnboardingProvisionerHttp::safe(self::base()) && strpos(getDolGlobalString('ONBOARDING_VAULTWARDEN_CLIENT_ID'), 'organization.') === 0 && getDolGlobalString('ONBOARDING_VAULTWARDEN_KEY') !== '';
	}

	/**
	 * @return array{0:string,1:OnboardingProvisionResult|null} A short-lived token, or a failure
	 */
	private function token()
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
	 * @param object $member Member
	 * @param string $email Their email in the vault
	 * @param bool $deleted Revoke instead of invite
	 * @return OnboardingProvisionResult|null A failure
	 */
	private function import($member, $email, $deleted)
	{
		list($token, $fail) = $this->token();
		if ($fail) {
			return $fail;
		}
		// overwriteExisting false: everyone not named here is left alone.
		$r = OnboardingProvisionerHttp::call('Vaultwarden', 'POST', self::base().'/api/public/organization/import', $token, array(
			'groups' => array(),
			'members' => array(array('email' => $email, 'externalId' => 'dolibarr-m'.((int) $member->rowid), 'deleted' => (bool) $deleted)),
			'overwriteExisting' => false,
			'largeImport' => false,
		));
		return $r['error'] !== '' ? OnboardingProvisionerHttp::failure($r) : null;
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
		return 'unknown';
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
		list(, $fail) = $this->token();
		return array('ok' => !$fail, 'lines' => array($fail ? $fail->message : 'Vaultwarden accepted the organization key.'));
	}
}
