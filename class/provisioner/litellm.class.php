<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 */

dol_include_once('/onboarding/class/provisioner/provisioner.class.php');
dol_include_once('/onboarding/class/provisioner/http.class.php');

/**
 * An API key on the AI gateway (LiteLLM), one per member, named member-<card id>.
 *
 * Target: {"type":"litellm","key":"member"}. The key belongs to the LiteLLM team on
 * the setup page, which decides the models and any budget. Dolibarr's own key there
 * is that of a plain team member allowed to make, list and delete that team's keys,
 * so it can touch no other key.
 *
 * LiteLLM shows a key only when it is made, and Dolibarr never stores or mails one:
 * grant() makes the member's key, and issue(), pressed by the member on their own
 * page, replaces it with a new one shown to them once. Pause and Remove delete it.
 */
class OnboardingProvisionerLitellm implements OnboardingProvisioner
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
		return 'litellm';
	}

	/**
	 * @return string The gateway's address, without a trailing slash
	 */
	public static function base()
	{
		return rtrim(trim(getDolGlobalString('ONBOARDING_LITELLM_URL')), '/');
	}

	/**
	 * @return bool
	 */
	public function configured()
	{
		return OnboardingProvisionerHttp::safe(self::base()) && getDolGlobalString('ONBOARDING_LITELLM_KEY') !== '' && getDolGlobalString('ONBOARDING_LITELLM_TEAM') !== '';
	}

	/**
	 * @param string $method GET or POST
	 * @param string $path Path
	 * @param array<string,mixed>|null $body JSON body
	 * @return array{code:int,json:mixed,error:string}
	 */
	private function api($method, $path, $body = null)
	{
		return OnboardingProvisionerHttp::call('LiteLLM', $method, self::base().$path, getDolGlobalString('ONBOARDING_LITELLM_KEY'), $body);
	}

	/**
	 * @param object $member Member
	 * @return string The key's name in LiteLLM
	 */
	private static function alias($member)
	{
		return 'member-'.((int) $member->rowid);
	}

	/**
	 * @param object $member Member
	 * @return array{0:string[],1:OnboardingProvisionResult|null} Hashes of the member's keys, or a failure
	 */
	private function keysOf($member)
	{
		$alias = self::alias($member);
		$r = $this->api('GET', '/key/list?'.http_build_query(array('key_alias' => $alias, 'return_full_object' => 'true', 'size' => 100)));
		if ($r['error'] !== '') {
			return array(array(), OnboardingProvisionerHttp::failure($r));
		}
		if (!is_array($r['json']) || !isset($r['json']['keys']) || !is_array($r['json']['keys'])) {
			return array(array(), OnboardingProvisionResult::failed('LiteLLM did not list its keys.', true));
		}
		$out = array();
		foreach ($r['json']['keys'] as $k) {
			// Checked here too: only the member's own key is ever deleted.
			if (is_array($k) && isset($k['key_alias'], $k['token']) && $k['key_alias'] === $alias) {
				$out[] = (string) $k['token'];
			}
		}
		return array($out, null);
	}

	/**
	 * @param object $member Member
	 * @return array{0:string,1:OnboardingProvisionResult|null} The new key, or a failure
	 */
	private function make($member)
	{
		$r = $this->api('POST', '/key/generate', array(
			'key_alias' => self::alias($member),
			'team_id' => getDolGlobalString('ONBOARDING_LITELLM_TEAM'),
			'models' => array('all-team-models'),
			'metadata' => array('member' => trim($member->firstname.' '.$member->lastname), 'made_by' => 'dolibarr'),
		));
		if ($r['error'] !== '') {
			return array('', OnboardingProvisionerHttp::failure($r));
		}
		if (!is_array($r['json']) || empty($r['json']['key']) || !is_string($r['json']['key'])) {
			return array('', OnboardingProvisionResult::failed('LiteLLM made no key.', true));
		}
		return array($r['json']['key'], null);
	}

	/**
	 * @param object $member Member
	 * @return array{0:int,1:OnboardingProvisionResult|null} Keys deleted, or a failure
	 */
	private function drop($member)
	{
		list($keys, $fail) = $this->keysOf($member);
		if ($fail) {
			return array(0, $fail);
		}
		if ($keys) {
			$r = $this->api('POST', '/key/delete', array('keys' => $keys));
			if ($r['error'] !== '') {
				return array(0, OnboardingProvisionerHttp::failure($r));
			}
		}
		return array(count($keys), null);
	}

	/**
	 * @param object $member Member
	 * @param array<string,mixed> $target Target
	 * @return OnboardingProvisionResult
	 */
	public function grant($member, $target)
	{
		list($keys, $fail) = $this->keysOf($member);
		if ($fail) {
			return $fail;
		}
		if ($keys) {
			return OnboardingProvisionResult::done('present', self::alias($member), 'already had the API key '.self::alias($member));
		}
		list(, $fail) = $this->make($member);
		return $fail ? $fail : OnboardingProvisionResult::done('present', self::alias($member), 'made the API key '.self::alias($member).'; the member shows it to themselves on their access page');
	}

	/**
	 * Replace the member's key with a new one, to show them once.
	 *
	 * @param object $member Member
	 * @return array{0:string,1:string} The key, and an error ('' if fine)
	 */
	public function issue($member)
	{
		if (!$this->configured()) {
			return array('', 'The litellm connection is not set up.');
		}
		list(, $fail) = $this->drop($member);
		if (!$fail) {
			list($key, $fail) = $this->make($member);
		}
		return $fail ? array('', $fail->message) : array($key, '');
	}

	/**
	 * @param object $member Member
	 * @param array<string,mixed> $target Target
	 * @param string $mode pause or remove: both delete the key
	 * @return OnboardingProvisionResult
	 */
	public function revoke($member, $target, $mode)
	{
		list($n, $fail) = $this->drop($member);
		return $fail ? $fail : OnboardingProvisionResult::done('absent', '', $n ? 'deleted the API key '.self::alias($member) : 'had no API key');
	}

	/**
	 * @param object $member Member
	 * @param array<string,mixed> $target Target
	 * @return string
	 */
	public function check($member, $target)
	{
		list($keys, $fail) = $this->keysOf($member);
		return $fail ? 'unknown' : ($keys ? 'present' : 'absent');
	}

	/**
	 * @param array<string,mixed> $target Target
	 * @return string[]|null Keys carry no email to match a member card with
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
			return array('ok' => false, 'lines' => array('Set the AI gateway address (https://...), key and team first.'));
		}
		$r = $this->api('GET', '/key/list?size=1');
		return array('ok' => $r['error'] === '', 'lines' => array($r['error'] !== '' ? $r['error'] : 'LiteLLM accepted the key and lets it list its keys.'));
	}
}
