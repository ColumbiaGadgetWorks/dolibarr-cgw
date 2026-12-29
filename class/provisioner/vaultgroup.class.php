<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 */

dol_include_once('/onboarding/class/provisioner/vaultwarden.class.php');

/**
 * A group in the main Vaultwarden organization: Finance, Admin.
 *
 * Target: {"type":"vaultgroup","group":"Finance"}. What the group opens is chosen in the
 * vault (the group's collections), never here. It uses the public import API and the
 * organization's API key, which reads no passwords: Dolibarr never holds the key that
 * opens this organization. So the first time someone is let into it, a person presses
 * Confirm in the vault; after that every group is given and taken with no more steps.
 *
 * The import replaces a group's members with the list sent, so each change sends everyone
 * who holds the target. Someone added to the group by hand in the vault is taken out.
 * Taking a group away leaves the person in the organization, with whatever else they were
 * given there by hand.
 */
class OnboardingProvisionerVaultgroup implements OnboardingProvisioner
{
	const TYPE = 'vaultgroup';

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
		return self::TYPE;
	}

	/**
	 * @return bool
	 */
	public function configured()
	{
		return OnboardingProvisionerHttp::safe(OnboardingProvisionerVaultwarden::base()) && OnboardingProvisionerVaultwarden::hasOrgKey();
	}

	/**
	 * @param string $group Group name
	 * @return int[]|null Member cards that hold it now; null when they could not be read
	 */
	private function holders($group)
	{
		global $conf;
		$res = $this->db->query("SELECT DISTINCT fk_adherent FROM ".$this->db->prefix()."onboarding_access_grant WHERE entity = ".((int) $conf->entity)." AND target = '".$this->db->escape(self::TYPE.':'.$group)."' AND status IN ('active', 'warned')");
		if (!$res) {
			return null;
		}
		$out = array();
		while ($o = $this->db->fetch_object($res)) {
			$out[] = (int) $o->fk_adherent;
		}
		return $out;
	}

	/**
	 * Send the group's member list, making the group if it is not there yet.
	 *
	 * @param string $group Group name
	 * @param int $add Member card to let in, 0 for none
	 * @param int $drop Member card to leave out, 0 for none
	 * @param array<int,array<string,mixed>> $people Members to invite or restore first
	 * @return OnboardingProvisionResult|null A failure
	 */
	public function sync($group, $add = 0, $drop = 0, $people = array())
	{
		$ids = $this->holders($group);
		if ($ids === null) {
			// An empty list would take everyone out.
			return OnboardingProvisionResult::failed('Who holds '.$group.' could not be read.', true);
		}
		$ids = array_diff(array_unique(array_merge($ids, $add ? array((int) $add) : array())), array((int) $drop));
		return OnboardingProvisionerVaultwarden::orgImport($people, array(array(
			'name' => $group,
			'externalId' => 'dolibarr-'.trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($group)), '-'),
			'memberExternalIds' => array_values(array_map(array('OnboardingProvisionerVaultwarden', 'externalId'), $ids)),
		)));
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
		$group = (string) $target['group'];
		$fail = $this->sync($group, (int) $member->rowid, 0, array(array('email' => $email, 'externalId' => OnboardingProvisionerVaultwarden::externalId($member->rowid), 'deleted' => false)));
		return $fail ? $fail : OnboardingProvisionResult::done('present', $email, 'put '.$email.' in the vault group '.$group);
	}

	/**
	 * @param object $member Member
	 * @param array<string,mixed> $target Target
	 * @param string $mode pause or remove
	 * @return OnboardingProvisionResult
	 */
	public function revoke($member, $target, $mode)
	{
		$group = (string) $target['group'];
		$fail = $this->sync($group, 0, (int) $member->rowid);
		return $fail ? $fail : OnboardingProvisionResult::done('absent', '', 'took them out of the vault group '.$group);
	}

	/**
	 * @param object $member Member
	 * @param array<string,mixed> $target Target
	 * @return string The organization's API key lists nobody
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
}
