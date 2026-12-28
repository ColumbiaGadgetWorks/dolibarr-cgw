<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 */

/**
 * One HTTP call for the LiteLLM and Vaultwarden provisioners. Redirects are not
 * followed, so a key only ever goes to the address on the setup page, and what is
 * sent is never part of an error.
 */
class OnboardingProvisionerHttp
{
	/**
	 * @param string $url An address from the setup page
	 * @return bool https, or http in the sandbox: keys never travel in the clear
	 */
	public static function safe($url)
	{
		return (bool) preg_match('#^https://[^/\s]+#i', $url) || (getenv('ONBOARDING_SANDBOX') === '1' && preg_match('#^http://[^/\s]+#i', $url));
	}

	/**
	 * @param string $who Name of the system, for errors
	 * @param string $method GET or POST
	 * @param string $url Full address
	 * @param string $bearer Token ('' for none)
	 * @param array<string,mixed>|null $body Sent as JSON, or as a form
	 * @param bool $form Send the body as a form
	 * @return array{code:int,json:mixed,error:string}
	 */
	public static function call($who, $method, $url, $bearer = '', $body = null, $form = false)
	{
		$headers = array('Accept: application/json', 'User-Agent: CGW-Dolibarr-onboarding');
		if ($bearer !== '') {
			$headers[] = 'Authorization: Bearer '.$bearer;
		}
		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => 20,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CUSTOMREQUEST => $method,
		));
		if ($body !== null) {
			$headers[] = 'Content-Type: '.($form ? 'application/x-www-form-urlencoded' : 'application/json');
			curl_setopt($ch, CURLOPT_POSTFIELDS, $form ? http_build_query($body) : json_encode($body));
		}
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		$content = curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlError = curl_error($ch);
		curl_close($ch);
		$json = is_string($content) && $content !== '' ? json_decode($content, true) : null;
		if ($code >= 200 && $code < 300) {
			return array('code' => $code, 'json' => $json, 'error' => '');
		}
		if ($code == 0) {
			return array('code' => 0, 'json' => null, 'error' => 'could not reach '.$who.($curlError !== '' ? ': '.$curlError : ''));
		}
		$detail = '';
		if (is_array($json)) {
			foreach (array(array('error', 'message'), array('detail', 'error'), array('detail'), array('message')) as $path) {
				$v = $json;
				foreach ($path as $k) {
					$v = is_array($v) && isset($v[$k]) ? $v[$k] : null;
				}
				if (is_string($v) && $v !== '') {
					$detail = $v;
					break;
				}
			}
		}
		return array('code' => $code, 'json' => $json, 'error' => $who.' answered '.$code.($detail !== '' ? ': '.dol_trunc($detail, 200, 'right', 'UTF-8', 1) : ''));
	}

	/**
	 * @param array{code:int,json:mixed,error:string} $r A failed call
	 * @return OnboardingProvisionResult Tried again later after a timeout, a 429 or a 5xx
	 */
	public static function failure($r)
	{
		$c = (int) $r['code'];
		return OnboardingProvisionResult::failed($r['error'], $c == 0 || $c == 429 || $c >= 500);
	}
}
