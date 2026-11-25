<?php

define('AUTH_CREATE', 'create');
define('AUTH_EDIT', 'edit');

define('AUTH_ADMIN', 'admin');
define('AUTH_PARK', 'Park');
define('AUTH_KINGDOM', 'Kingdom');
define('AUTH_EVENT', 'Event');
define('AUTH_UNIT', 'Unit');

class Authorization extends Ork3
{
	// Live sessions a player may hold; the oldest-used is evicted at sign-in
	// once they are over it. Raised 3 -> 6 on 2026-10-20: half of all
	// signed-in players (1,130 of 2,247) sat at 3, so a phone browser, a
	// laptop browser and mORK already filled it and any further app that
	// holds a session (Listmancer, the IdP, a third-party tool) knocked one
	// of those out. Sessions slide out 30 days after last use, so the table
	// stays small whatever the cap.
	const MAX_SESSIONS_PER_USER = 6;
	const TOKEN_LENGTH = 32; // md5 hex length — session tokens are md5(...) → 32 chars

	// API v2 acting keys open a short-lived ork_session row per request for
	// the key's owner, labelled 'ApiKey/<prefix>' (ApiActorSession writes them
	// directly, never through CreateSession). They are not devices: the cap
	// neither counts nor evicts them, and the session list does not show them,
	// so an owner signing in mid-request never loses a device to one.
	private const ACTOR_SESSION_LABEL_PREFIX = 'ApiKey/';

	// SQL predicate selecting device rows only. A fixed literal (no input),
	// compared BYTE-EXACTLY: the column collation is case- and accent-
	// insensitive, so a plain LIKE would also exclude 'ÀpiKey/…', 'ApıKey/…'
	// or full-width 'ＡｐｉＫｅｙ/…', which a login could use for unlimited,
	// unlisted sessions. Only ApiActorSession's exact prefix is excluded.
	private static function deviceSessionsOnly()
	{
		return "user_agent NOT LIKE BINARY '" . self::ACTOR_SESSION_LABEL_PREFIX . "%'";
	}

	public function __construct()
	{
		parent::__construct();
		$this->mundane = new yapo($this->db, DB_PREFIX . 'mundane');
		$this->auth = new yapo($this->db, DB_PREFIX . 'authorization');
		$this->app = new yapo($this->db, DB_PREFIX . 'application');
		$this->app_auth = new yapo($this->db, DB_PREFIX . 'application_auth');
		$this->idp_auth = new yapo($this->db, DB_PREFIX . 'idp_auth');
	}

	/*
	 *	Public API Functions First
	 */

	public function SetApplicationAuthorization($request)
	{
		if (($requester_id = $this->IsAuthorized($request['Token'])) > 0) {
			$this->app_auth->clear();
			$this->app_auth->application_auth_id = $request['ApplicationAuthorizationId'];
			$this->app_auth->mundane_id = $requester_id;
			if ($this->app_auth->find()) {
				switch ($request['Approval']) {
					case 'approved':
					case 'rejected':
						$this->app_auth->approved = $request['Approval'];
				}
				$this->app_auth->save();
			} else {
				return InvalidParameter();
			}
		} else {
			return NoAuthorization();
		}
	}

	public function RegisterApplication($request)
	{
		if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0) {
			$this->app->clear();
			$this->app->name = $request['Name'];
			$this->app->description = $request['Description'];
			$this->app->url = $request['Url'];
			$this->app->mundane_id = $mundane_id;
			$this->app->appid = md5(microtime() . $mundane_id . $request['Name'] . rand());
			$this->app->app_salt = md5(microtime() . $mundane_id . $request['Name'] . rand());
			$this->app->appid_expires = time() + 60 * 60 * 24 * 365;
			$this->app->save();
			Authorization::SaltPassword($this->app->app_salt, $this->app->appid . trim($request['AppSecret']), $this->app->appid_expires);
			return Success($this->app->appid);
		} else {
			return InvalidParameter();
		}
	}

	public function GetApplicationRequests($request)
	{
		$response = array('Status' => NoAuthorization(), 'ApplicationRequests' => array());
		if (($requester_id = $this->IsAuthorized($request['Token'])) > 0) {
			$sql = "select appauth.*, app.*, m.*
						from " . DB_PREFIX . "application_auth appauth
							left join " . DB_PREFIX . "application app on app.application_id = appauth.application_id
								left join " . DB_PREFIX . "mundane m on app.mundane_id = m.mundane_id
						where
							mundane_id = $requester_id";
			$r = $this->db->query($sql);
			if ($r !== false && $r->size() > 0) {
				do {
					$response['ApplicationRequests'][] = array(
						'ApplicationAuthorizationId' => $r->application_auth_id,
						'ApplicationId' => $r->application_id,
						'MundaneId' => $r->mundane_id,
						'Approved' => $r->approved,
						'Name' => $r->name,
						'Url' => $r->url,
						'Persona' => $r->persona,
						'GivenName' => $r->given_name,
						'Surname' => $r->surname,
						'Email' => $r->email
					);
				} while ($r->next());
			}
			$response['Status'] = Success();
		}
		return $response;
	}

	public function RequestAuthorization($request)
	{
		if ($this->ApplicationIsAuthorized($request)) {
			$this->app_auth->clear();
			$this->app_auth->application_id = $this->app->application_id;
			$this->app_auth->mundane_id = $request['MundaneId'];
			$this->app_auth->approved = 'submitted';
			$this->app_auth->appauthkey = md5(microtime() . $this->app->application_id . rand());
			$this->app_auth->save();
			return Success($this->app_auth->appauthkey);
		} else {
			return NoAuthorization();
		}
	}

	public function ResetPassword($request)
	{
		$response = array();
		$this->mundane->clear();
		// Exact match, not like(): see the note in Authorize_h below. Same
		// two failure modes here, and this is the flow a locked-out player
		// would reach for -- an account whose stored username or email
		// carries a trailing space could neither log in nor reset.
		// '_' is especially common in email addresses, where like() would
		// treat it as a single-character wildcard.
		$this->mundane->username = trim($request['UserName']);
		$this->mundane->email = trim($request['Email']);
		if ($this->mundane->find()) {
			// A Legend's account is closed: answer as for a normal reset, send and change nothing.
			if ($this->mundane->is_legend == 1) {
				return Success();
			}
			// Bail out before touching the account if there is nowhere to send the
			// temporary password to. The reset rewrites the stored password, so
			// sending nothing would lock the player out of an account they could
			// still get into a moment ago. Only dev/dist hit this -- prod
			// config.php defines all three.
			if (!(defined('AMAZON_SES_HOST') && AMAZON_SES_HOST !== ''
				&& defined('AMAZON_SES_USERNAME') && AMAZON_SES_USERNAME !== ''
				&& defined('AMAZON_SES_PASSWORD') && AMAZON_SES_PASSWORD !== '')) {
				error_log('ResetPassword: outbound mail is not configured (AMAZON_SES_* empty); no mail sent, account left unchanged.');
				return InvalidParameter(null, 'Password reset is unavailable: outbound mail is not configured on this server.');
			}
			$password = substr(md5(microtime()), 2, 11);
			$this->mundane->password_expires = date("Y-m-d H:i:s", time() + 60 * 60 * 24 * 1);
			/* Only salt on password change or first password
			$this->mundane->password_salt = md5(rand().microtime());
			*/
			if (trimlen($this->mundane->password_salt) == 0) {
				mt_srand(microtime() . microtime());
				$this->mundane->password_salt = md5(mt_rand() . microtime());
			}
			Authorization::SaltPassword($this->mundane->password_salt, strtoupper(trim($request['UserName'])) . trim($password), $this->mundane->password_expires, 1);

			$this->mundane->save();
			$m = new Mail('smtp', AMAZON_SES_HOST, AMAZON_SES_USERNAME, AMAZON_SES_PASSWORD, 587);
			$m->setTo($this->mundane->email);
			$m->setFrom('ork3@amtgard.com');
			$m->setSubject('Reset ORK Password (Expires in 24 hours)');
			$m->setHtml('<h2>ORK Password Reset</h2>We have generated a temporary password that will <b>expire in 24 hours</b>. You will need to log in immediately and reset your password. <p>You can log in with the following link:<p><a rel="nofollow" href="' . UIR . 'Login/login&username=' . $request['UserName'] . '&password=' . $password . '">Click here to be logged in temporarily</a> OR login with this temporary password: ' . $password . '<p>Regards,<p>-ORK Team');
			$m->setSender('ork3@amtgard.com');
			$m->send();
			$response = Success();
			$this->log->Write('ResetPassword Email', 0, LOG_EDIT, array($response));
		} else {
			$response = InvalidParameter(null, "Login and username could not be found.");
		}
		return $response;
	}

	public function GetAuthorizations($request)
	{
		if (is_array($request)) {
			$r = $this->GetAuthorizations_h($request['MundaneId']);
			return array(
				'Status' => (($r === false) ? InvalidParameter(null, $request['MundaneId']) : Success()),
				'Authorizations' => $r
			);
		} else {
			return $this->GetAuthorizations_h($request);
		}
	}

	public function Authorize($request)
	{
		if (isset($_SESSION['is_authorized_mundane_id']))
			unset($_SESSION['is_authorized_mundane_id']);

		$response = array();
		if ($this->IsLocalCall() || true) {
			$response = $this->Authorize_h($request);
			$response['Status']['Detail'] = "Local Authorization Attempt: " . $response['Status']['Detail']; // . print_r($this->trace, true);
		} else {
			$response = $this->Authorize_app($request);
			$response['Status']['Detail'] = "Remote Authorization Attempt: " . $response['Status']['Detail']; // . print_r($this->trace, true);
		}
		return $response;
	}

	public function XSiteAuthorize($request)
	{
		if ($this->IsAuthorized($request)) {
			return $this->Authorize_h($request);
		} else {
			return array('Status' => NoAuthorization());
		}
	}

	public function AddAuthorization($request)
	{
		logtrace('AddAuthorization', $request);
		if (($requester_id = $this->IsAuthorized($request['Token'])) > 0) {
			$response = $this->add_authorization($requester_id, $request);
		} else {
			$response = BadToken();
		}
		return $response;
	}

	public function RemoveAuthorization($request)
	{
		logtrace('RemoveAuthorization', $request);
		$response = array();
		if (is_null($request['AuthorizationId']) || !$request['AuthorizationId'] > 0) {
			$response = ProcessingError("AuthorizationId is not set.");
			return $response;
		} else if (($requester_id = $this->IsAuthorized($request['Token'])) > 0) {
			$this->auth->clear();
			$this->auth->authorization_id = $request['AuthorizationId'];
			if ($this->auth->find()) {
				list($type, $id) = $this->DetermineAuthType();
				if ($this->HasAuthority($requester_id, $type, $id, AUTH_CREATE)) {
					// Any call to an Authorization may have side-effects in the Auth table
					$response = $this->remove_auth_h($request);
				} else if ($type == AUTH_UNIT) {
					// KPM unit bypass, scoped to the parks/kingdoms the unit's roster
					// actually sits in rather than the requester's own.
					if ($this->HasUnitOfficerAuthority($requester_id, $id)) {
						logtrace("RemoveAuthorization(): KPM Unit Bypass: ", $requester_id);
						$response = $this->remove_auth_h($request);
					} else {
						$response = NoAuthorization();
					}
				} else {
					$response = NoAuthorization();
				}
			} else {
				$response = ProcessingError();
			}
		} else {
			logtrace("RemoveAuthorization(): BadToken: ", $requester_id);
			$response = BadToken();
		}
		return $response;
	}

	/*
	 * Utility functions second
	 */

	public function ApplicationIsAuthorized($request)
	{
		$this->app->clear();
		$this->app->appid = $request['AppId'];
		if ($this->app->find()) {
			if (Authorization::KeyExists($this->app->app_salt, trim($request['AppId']) . trim($request['AppSecret']))) {
				return $this->app->application_id;
			}
		}
		return false;
	}

	public function Authorize_app($request)
	{
		$response = array();
		if (trimlen($request['Token']) == 0) {
			if (($app_id = $this->ApplicationIsAuthorized($request)) > 0) {
				$this->app_auth->clear();
				$this->app_auth->application_id = $app_id;
				$this->app_auth->appauthkey = $request['ApplicationAuthorizationKey'];
				$this->app_auth->approved = 'approved';
				if ($this->app_auth->find()) {
					$this->mundane->clear();
					$this->mundane->mundane_id = $this->app_auth->mundane_id;
					if ($this->mundane->find()) {
						if ($this->mundane->penalty_box == 1 || $this->mundane->suspended == 1 || $this->mundane->is_legend == 1) {
							$response['Status'] = NoAuthorization('Your access to the ORK has been restricted.');
						} else {
							$this->app_auth->token = md5(openssl_random_pseudo_bytes(16) . microtime());
							$this->app_auth->token_expires = date('c', time() + LOGIN_TIMEOUT);
							$this->app_auth->save();
							$response['Status'] = Success();
							$response['Token'] = $this->app_auth->token;
							$response['UserId'] = $this->app_auth->mundane_id;
							$response['Timeout'] = $this->app_auth->token_expires;
						}
					} else {
						$response['Status'] = ProcessingError();
					}
				} else {
					$response['Status'] = InvalidParameter();
				}
			} else {
				$response['Status'] = NoAuthorization();
			}
		} else {
			// find the token & refresh it
			$this->app_auth->clear();
			$this->app_auth->token = $request['Token'];
			if ($this->app_auth->find()) {
				$this->mundane->clear();
				$this->mundane->mundane_id = $this->app_auth->mundane_id;
				if ($this->mundane->find()) {
					if ($this->mundane->penalty_box == 1 || $this->mundane->suspended == 1 || $this->mundane->is_legend == 1) {
						$response['Status'] = NoAuthorization('Your access to the ORK has been restricted.');
					} else if (strtotime($this->mundane->token_expires) > time()) {
						$this->app_auth->token = md5(openssl_random_pseudo_bytes(16) . microtime());
						$this->app_auth->token_expires = date('c', time() + LOGIN_TIMEOUT);
						$this->app_auth->save();
						$response['Status'] = Success();
						$response['Token'] = $this->app_auth->token;
						$response['UserId'] = $this->app_auth->mundane_id;
						$response['Timeout'] = $this->app_auth->token_expires;
					} else {
						$response['Status'] = InvalidParameter(null, "Token has expired: " . strtotime($this->mundane->token_expires) . ' <= ' . time());
						$response['Status']['Detail'] = $request['Token'];
					}
				} else {
					$response['Status'] = ProcessingError();
				}
			} else {
				$response['Status'] = InvalidParameter(null, "Token could not be found.");
				$response['Status']['Detail'] = $request['Token'];
			}
		}
		return $response;
	}

	public function Authorize_h($request)
	{
		$response = array();
		$this->mundane->clear();

		if ($request['Token'] == null) {
			// Exact match, not like(). like() built a LIKE clause, which
			// broke logins two ways:
			//   1. MySQL's PAD SPACE collation makes '=' ignore trailing
			//      spaces, but LIKE does NOT -- so a stored username of
			//      'Bunkydoodle ' never matched the typed 'Bunkydoodle',
			//      and find() failed before the password was ever checked.
			//      Prod had 69 such accounts, 45 of them active and with no
			//      SSO fallback: locked out entirely, and no password an
			//      officer set could ever work.
			//   2. '_' and '%' in a username were wildcards, so a lookup
			//      could match a different account and find() take the
			//      wrong row.
			// '=' fixes both and changes nothing else: the collation is
			// utf8mb4_unicode_ci so matching stays case-insensitive, and
			// internal spaces were always literal. Leading spaces are still
			// not forgiven by '=', but prod has none.
			$this->mundane->username = trim($request['UserName']);
			if ($this->mundane->find()) {
				$mundane_id = $this->mundane->mundane_id;
				// Harmonizes old password style with new password style
				if (Authorization::KeyExists($this->mundane->password_salt, trim($request['Password']))) {
					Authorization::SaltPassword($this->mundane->password_salt, strtoupper(trim($request['UserName'])) . trim($request['Password']), $this->mundane->password_expires);
				}
				if (Authorization::KeyExists($this->mundane->password_salt, strtoupper(trim($request['UserName'])) . trim($request['Password']))) {
					if ($this->mundane->is_legend == 1) {
						$response['Status'] = NoAuthorization(Legend::LOGIN_REFUSED);
						$response['Refusal'] = Legend::LOGIN_REFUSED;
					} else if ($this->mundane->penalty_box == 1 || $this->mundane->suspended == 1) {
						$response['Status'] = NoAuthorization('Your access to the ORK has been restricted.');
					} else {
						// jsork (and mORK, which embeds it) self-identifies via a
						// Client field on the login request — see CreateSession.
						$_sessionToken = $this->CreateSession($this->mundane->mundane_id, $request['Client'] ?? null);
						if ($_sessionToken === '') {
							$response['Status'] = ProcessingError("Could not establish a session. Please try again.");
						} else {
							$this->persistVestigialToken($_sessionToken);
							$response['Status'] = Success();
							// The token minted by this call: the mirror now holds its digest.
							$response['Token'] = $_sessionToken;
							$response['UserId'] = $mundane_id;
							$response['Timeout'] = $this->mundane->token_expires;
							$response['PasswordExpires'] = $this->mundane->password_expires;
						}
					}
				} else {
					if (defined('UIR')) {
						$response['Status'] = InvalidParameter(null, "Login could not be found. <a href='" . UIR . "Login/forgotpassword'>Reset forgotten or expired password</a>");
					} else {
						$response['Status'] = InvalidParameter(null, "Login could not be found.");
					}
				}
			} else {
				if (defined('UIR')) {
					$response['Status'] = InvalidParameter(null, "Login and username could not be found. <a href='" . UIR . "Login/forgotpassword'>Reset forgotten or expired password</a>");
				} else {
					$response['Status'] = InvalidParameter(null, "Login and username could not be found.");
				}
			}
		} else {
			// Token-based re-auth (SOAP/mobile). Validate against ork_session so
			// ANY of the user's live device tokens works — not just the most-recent
			// one written to the single ork_mundane.token slot. ValidateSessionByToken
			// also enforces expiry, so no separate token_expires gate is needed.
			$mundane_id = $this->ValidateSessionByToken($request['Token']);
			if ($mundane_id === 0) {
				$response['Status'] = InvalidParameter(null, "Token could not be found or has expired.");
				$response['Status']['Detail'] = $request['Token'];
			} else {
				$this->mundane->clear();
				$this->mundane->mundane_id = $mundane_id;
				if (!$this->mundane->find()) {
					$response['Status'] = ProcessingError();
				} else if ($this->mundane->penalty_box == 1 || $this->mundane->suspended == 1 || $this->mundane->is_legend == 1) {
					$response['Status'] = NoAuthorization('Your access to the ORK has been restricted.');
				} else {
					$_rotated = $this->RotateSession($request['Token']);
					if ($_rotated === '') {
						$_rotated = $this->CreateSession($mundane_id);
					}
					if ($_rotated === '') {
						$response['Status'] = ProcessingError("Could not establish a session. Please try again.");
					} else {
						$this->persistVestigialToken($_rotated);
						$response['Status'] = Success();
						$response['Token'] = $_rotated;
						$response['UserId'] = $mundane_id;
						$response['Timeout'] = $this->mundane->token_expires;
					}
				}
			}
		}
		return $response;
	}

	/**
	 * Read-only token check: who does this token belong to, and is it live?
	 *
	 * Authorize() with a Token validates it and then ROTATES it, so the caller's
	 * old token dies and only the response carries the new one. Right for the
	 * app that owns the token; fragile for third-party verification, where mORK
	 * proves its identity to a site (Listmancer) by handing over its token and
	 * the site would have to relay the rotated one back before anything else or
	 * the player is silently logged out. This call rotates nothing, creates no
	 * session, writes no $_SESSION, and returns no token, so a verifying site
	 * never holds a token it could act with.
	 *
	 * Same validity and restriction rules as Authorize_h's token branch, except
	 * the token is never echoed back in Status.Detail. ValidateSessionByToken's
	 * throttled last_seen/expires slide still applies, as for any API call.
	 *
	 * @param array{Token?: string}|string $request
	 * @return array{Status: array, UserId?: int, Timeout?: string, Client?: string}
	 */
	public function WhoAmI($request)
	{
		global $DB;
		$token = is_array($request) ? (string)($request['Token'] ?? '') : (string)$request;
		$response = array();

		$mundane_id = $this->ValidateSessionByToken($token);
		if ($mundane_id === 0) {
			$response['Status'] = InvalidParameter(null, "Token could not be found or has expired.");
			return $response;
		}

		$this->mundane->clear();
		$this->mundane->mundane_id = $mundane_id;
		if (!$this->mundane->find()) {
			$response['Status'] = ProcessingError();
			return $response;
		}
		if ($this->mundane->penalty_box == 1 || $this->mundane->suspended == 1 || $this->mundane->is_legend == 1) {
			$response['Status'] = NoAuthorization('Your access to the ORK has been restricted.');
			return $response;
		}

		// The row is stored by digest: ValidateSessionByToken above rewrote a
		// transitional raw-form row to its digest when it found it.
		$DB->Clear();
		$DB->token = SessionTokenDigest::digest_token($token);
		$rs = $DB->DataSet("SELECT expires, user_agent FROM " . DB_PREFIX . "session WHERE token = :token LIMIT 1");
		$expires = '';
		$client  = '';
		if ($rs && $rs->Next()) {
			// Same ISO 8601 shape Authorize() uses for Timeout.
			$expires = date('c', strtotime((string)$rs->expires));
			$client  = (string)$rs->user_agent;
		}

		$response['Status']  = Success();
		$response['UserId']  = $mundane_id;
		$response['Timeout'] = $expires;
		$response['Client']  = $client;
		return $response;
	}

	public function AuthorizeIdp()
	{
		$request = [
			'IdpUserId' => $_SESSION['Session_Vars']['IdpUserId'],
			'Email' => $_SESSION['Session_Vars']['Email'],
			'MundaneId' => $_SESSION['Session_Vars']['MundaneId'],
			'AccessToken' => $_SESSION['Session_Vars']['AccessToken'],
			'RefreshToken' => $_SESSION['Session_Vars']['RefreshToken'],
			'ExpiresAt' => $_SESSION['Session_Vars']['ExpiresAt'],
		];

		// Payload deliberately not logged: $request carries the IDP access token.
		error_log("AuthorizeIdp: request received for IdpUserId " . ($request['IdpUserId'] ?? '?'));
		$this->idp_auth->clear();
		$this->idp_auth->idp_user_id = $request['IdpUserId'];

		if ($this->idp_auth->find()) {
			return $this->idpAuthorize($request);
		}

		return $this->linkIdpAuthorization($request);
	}

	private function idpAuthorize($request)
	{
		error_log("AuthorizeIdp: Link found for IDP User ID: " . $request['IdpUserId']);
		// User is already linked
		$this->mundane->clear();
		$this->mundane->mundane_id = $this->idp_auth->mundane_id;
		if (!$this->mundane->find()) {
			error_log("AuthorizeIdp: Linked mundane user not found for ID: " . $this->idp_auth->mundane_id);
			return ['Status' => ProcessingError("Linked user not found.")];
		}

		if ($this->mundane->penalty_box == 1 || $this->mundane->suspended == 1 || $this->mundane->is_legend == 1) {
			return ['Status' => NoAuthorization('Your access to the ORK has been restricted.')];
		}

		$_idpToken = $this->CreateSession($this->mundane->mundane_id);
		if ($_idpToken === '') {
			return ['Status' => ProcessingError("Could not establish a session. Please try again.")];
		}
		$this->persistVestigialToken($_idpToken);
		error_log("AuthorizeIdp: Updated mundane token.");

		// Update tokens
		$this->idp_auth->access_token = $request['AccessToken'];
		$this->idp_auth->refresh_token = $request['RefreshToken'];
		$this->idp_auth->expires_at = date('Y-m-d H:i:s', $request['ExpiresAt']);
		$this->idp_auth->save();
		error_log("AuthorizeIdp: Updated IDP tokens.");

		return [
			'Status' => Success(),
			'Token' => $_idpToken,
			'UserId' => $this->mundane->mundane_id,
			'UserName' => $this->mundane->username,
			'Timeout' => $this->mundane->token_expires
		];
	}

	private function linkIdpAuthorization($request)
	{
		error_log("AuthorizeIdp: No link found. Checking for MundaneId or Email.");

		$this->mundane->clear();
		$found_mundane = false;

		// Try to find by MundaneId first if provided
		if (isset($request['MundaneId']) && $request['MundaneId'] > 0) {
			error_log("AuthorizeIdp: Trying to link by MundaneId: " . $request['MundaneId']);
			$this->mundane->mundane_id = $request['MundaneId'];
			if ($this->mundane->find()) {
				$found_mundane = true;
				error_log("AuthorizeIdp: User found by MundaneId.");
			}
		}

		if (!$found_mundane) {
			error_log("AuthorizeIdp: User not found by MundaneId or Email.");
			return ['Status' => NoAuthorization("User not found and could not be automatically linked.")];
		}

		return $this->createIdpLink($request);
	}

	private function createIdpLink($request)
	{
		error_log("AuthorizeIdp: Creating link for MundaneId: " . $this->mundane->mundane_id);
		if ($this->mundane->is_legend == 1) {
			return ['Status' => NoAuthorization(Legend::REFUSED)];
		}
		// Link found
		$this->idp_auth->clear();
		$this->idp_auth->mundane_id = $this->mundane->mundane_id;
		$this->idp_auth->idp_user_id = $request['IdpUserId'];
		$this->idp_auth->access_token = $request['AccessToken'];
		$this->idp_auth->refresh_token = $request['RefreshToken'];
		$this->idp_auth->expires_at = date('Y-m-d H:i:s', $request['ExpiresAt']);
		$this->idp_auth->created_at = date('Y-m-d H:i:s');
		$this->idp_auth->save();
		error_log("AuthorizeIdp: IDP link created.");

		$_idpToken = $this->CreateSession($this->mundane->mundane_id);
		if ($_idpToken === '') {
			return ['Status' => ProcessingError("Could not establish a session. Please try again.")];
		}
		$this->persistVestigialToken($_idpToken);
		error_log("AuthorizeIdp: Mundane token updated.");

		return [
			'Status' => Success(),
			'Token' => $_idpToken,
			'UserId' => $this->mundane->mundane_id,
			'UserName' => $this->mundane->username,
			'Timeout' => $this->mundane->token_expires
		];
	}

	public static function KeyExists($salt, $password)
	{

		global $DB;
		$DB->query("delete from " . DB_PREFIX . "credential where expiration <= now()");
		$credential = new yapo($DB, DB_PREFIX . 'credential');
		$credential->clear();
		$key = Authorization::CryptStrip512(trim($salt) . mysql_real_escape_string(trim($password)), $salt);
		$credential->key = $key;
		//echo "<!-- $key -->";
		if ($credential->find()) {
			return true;
		}
		return false;
	}

	public static function SaltPassword($salt, $password, $timestamp, $reset = 0)
	{
		global $DB;

		if ($reset) {
			$resetrequest = 1;
		} else {
			$resetrequest = 0;
		}

		if (!is_numeric($timestamp)) {
			$timestamp = strtotime($timestamp);
		}
		if ($timestamp + 20 < time() + 60 * 60 * 24 * 365 || $timestamp - 20 > time() + 60 * 60 * 24 * 365) {
			$timestamp = time() + rand(-20 * 60 * 60 * 24, 20 * 60 * 60 * 24) + 60 * 60 * 24 * 365 * 2;
		}

		if ($resetrequest == 1)
			$sql = "insert into " . DB_PREFIX . "credential (`key`, `expiration`,`resetrequest`) values ('" . Authorization::CryptStrip512(trim($salt) . mysql_real_escape_string(trim($password)), $salt) . "', '" . (date("Y-m-d H:i:s", time() + 24 * 60 * 60)) . "', $resetrequest)";
		else
			$sql = "insert into " . DB_PREFIX . "credential (`key`, `expiration`,`resetrequest`) values ('" . Authorization::CryptStrip512(trim($salt) . mysql_real_escape_string(trim($password)), $salt) . "', '" . (date("Y-m-d H:i:s", $timestamp)) . "', $resetrequest)";
		$DB->query($sql);

		//$DB->query("insert into " . DB_PREFIX . "credential (`key`, `expiration`) values ('" .Authorization::CryptStrip512(rand().microtime(), $salt). "', '" .(date("Y-m-d H:i:s", $timestamp + rand(-60 * 60 * 24 * 182.5, 0))). "')");
		/*
		for ($i = 0; $i < 3; $i++) {
			$DB->query("insert into " . DB_PREFIX . "credential (`key`, `expiration`) values ('" .Authorization::CryptStrip512(rand().microtime(), $salt). "', '" .(date("Y-m-d H:i:s", $timestamp + rand(-60 * 60 * 24 * 182.5, 60 * 60 * 24 * 182.5))). "')");
		}
		*/
	}

	public static function CryptStrip512($string, $salt)
	{
		$salt = '$6$rounds=5000$' . $salt . '$';
		$c = substr(crypt($salt . $string, $salt), strlen($salt));
		return $c;
	}

	public function remove_auth_h($request)
	{
		logtrace('remove_auth_h', $request);
		$_auth_id = (int)$request['AuthorizationId'];
		if (!valid_id($_auth_id)) {
			return ProcessingError();
		}

		// Fresh raw SELECT for the audit snapshot. Reading via the shared
		// $this->auth yapo object here produced rows with mundane_id=0 in
		// prod (probably state pollution from RemoveAuthorization's own
		// find() + the HasAuthority chain that runs before this point —
		// next()/clear()/find() over the same yapo can leave the active
		// record set in an unexpected position). Going straight to the DB
		// for the audit data sidesteps all of that.
		global $DB;
		$DB->Clear();
		$_priorRs = $DB->DataSet("SELECT mundane_id, park_id, kingdom_id, event_id, unit_id, role FROM " . DB_PREFIX . "authorization WHERE authorization_id = " . $_auth_id . " LIMIT 1");
		if (!$_priorRs || !$_priorRs->Next()) {
			return ProcessingError();
		}
		$_prior = [
			'authorization_id' => $_auth_id,
			'mundane_id'       => (int)$_priorRs->mundane_id,
			'park_id'          => (int)$_priorRs->park_id,
			'kingdom_id'       => (int)$_priorRs->kingdom_id,
			'event_id'         => (int)$_priorRs->event_id,
			'unit_id'          => (int)$_priorRs->unit_id,
			'role'             => $_priorRs->role,
		];
		$DB->Clear();

		// Refuse to delete a grant that an officer position depends on. The
		// permissions table renders "via officer" instead of a Remove button for
		// these, but that was the only thing stopping it -- there was no
		// server-side check, so anything reaching this endpoint directly left
		// ork_officer.authorization_id pointing at a row that no longer exists.
		// The officer kept their title and silently lost all authority.
		$_officerRs = $DB->DataSet("SELECT officer_id FROM " . DB_PREFIX . "officer WHERE authorization_id = " . $_auth_id . " LIMIT 1");
		$_backs_officer = $_officerRs && $_officerRs->Next();
		$DB->Clear();
		if ($_backs_officer) {
			return InvalidParameter('This permission comes from an officer position. Remove the officer position instead -- deleting the permission on its own would leave the officer holding a title with no authority.');
		}

		$this->auth->clear();
		$this->auth->authorization_id = $_auth_id;
		if ($this->auth->find()) {
			$_audit_req = $request;
			unset($_audit_req['Token']);
			// $requester_id was never defined in this scope -- the removal was logged
			// against a null actor. Resolve it from the caller's session/token.
			$requester_id = $this->IsAuthorized($request['Token'] ?? null);
			$this->log->Write('Authorization', $requester_id, LOG_REMOVE, $request);
			// Anchor the audit to the affected player so the entry surfaces on
			// the grantee's audit history. Authority changes are security-relevant
			// — they should be discoverable from the player's profile audit.
			Ork3::$Lib->dangeraudit->audit(__CLASS__ . '::RemoveAuthorization', $_audit_req, 'Player', $_prior['mundane_id'], $_prior, null);
			$this->auth->delete();
			$response = Success();
		} else {
			$response = ProcessingError();
		}
		return $response;
	}

	public function add_authorization($requester_id, $request)
	{
		logtrace('add_authorization', $request);
		$response = array();
		switch ($request['Role']) {
			case AUTH_CREATE:
				break;
			case AUTH_EDIT:
				break;
			case AUTH_ADMIN:
				break;
			default:
				$response = InvalidParameter(null, 'Unrecognized Role: $request[Role].');
				return $response;
		}
		if (Legend::isLegend((int)($request['MundaneId'] ?? 0))) {
			return NoAuthorization(Legend::REFUSED);
		}
		if ($this->HasAuthority($requester_id, $request['Type'], $request['Id'], AUTH_CREATE)) {
			$this->log->Write('Authorization', $requester_id, LOG_ADD, $request);
			$response = $this->add_auth_h($request);
			return $response;
		} else if (AUTH_UNIT == $request['Type']) {
			// KPM unit bypass, scoped to the parks/kingdoms the unit's roster
			// actually sits in rather than the requester's own.
			if ($this->HasUnitOfficerAuthority($requester_id, $request['Id'])) {
				$this->log->Write('Authorization:KPM Unit Bypass', $requester_id, LOG_ADD, $request);
				$response = $this->add_auth_h($request);
				return $response;
			}
			// Previously this path fell off the end returning a bare array(). The
			// controller reads $r['Status'], null == 0 is true in PHP, so a denied
			// grant reported success and wrote a phantom audit row.
			$response = NoAuthorization();
		} else {
			$response = NoAuthorization();
		}
		return $response;
	}

	public function add_auth_h($request)
	{
		logtrace('add_auth_h', $request);
		$this->auth->clear();
		$this->auth->mundane_id  = $request['MundaneId'];
		$this->auth->park_id     = 0;
		$this->auth->kingdom_id  = 0;
		$this->auth->event_id    = 0;
		$this->auth->unit_id     = 0;
		switch ($request['Type']) {
			case AUTH_PARK:
				$this->auth->park_id = $request['Id'];
				break;
			case AUTH_KINGDOM:
				$this->auth->kingdom_id = $request['Id'];
				break;
			case AUTH_EVENT:
				$this->auth->event_id = $request['Id'];
				break;
			case AUTH_UNIT:
				$this->auth->unit_id = $request['Id'];
				break;
			case AUTH_ADMIN:
				break;
			default:
				$response = InvalidParameter(null, "Unrecognized Type.");
				return $response;
		}
		$this->auth->role = $request['Role'];
		$this->auth->modified = date('Y-m-d H:i:s');
		$this->auth->save();
		return Success($this->auth->authorization_id);
	}

	public function GetAuthorizations_h($mundane_id)
	{
		if (strlen($mundane_id) == 0)
			false;
		$this->auth->clear();
		$this->auth->mundane_id = $mundane_id;
		$auths = array();
		if ($this->auth->find()) {
			do {
				list($type, $id) = $this->DetermineAuthType();
				$auths[] = array(
					'AuthorizationId' => $this->auth->authorization_id,
					'Type' => $type,
					'Id' => $id,
					'Role' => $this->auth->role,
					'Detail' => $details
				);
			} while ($this->auth->next());
		}
		return $auths;
	}

	private function DetermineAuthType()
	{
		$type = 'None';
		$id = 0;
		if ($this->auth->park_id > 0) {
			$type = AUTH_PARK;
			$id = $this->auth->park_id;
		}
		;
		if ($this->auth->kingdom_id > 0) {
			$type = AUTH_KINGDOM;
			$id = $this->auth->kingdom_id;
		}
		;
		if ($this->auth->event_id > 0) {
			$type = AUTH_EVENT;
			$id = $this->auth->event_id;
		}
		;
		if ($this->auth->unit_id > 0) {
			$type = AUTH_UNIT;
			$id = $this->auth->unit_id;
		}
		;
		if ($this->auth->role == AUTH_ADMIN) {
			$type = AUTH_ADMIN;
			$id = $this->auth->authorization_id;
		}
		return array($type, $id);
	}

	// A unit carries no scope of its own -- ork_unit has neither park_id nor
	// kingdom_id -- so "the unit's scope" is the set of parks and kingdoms its
	// roster actually sits in. Officer authority over a unit must be checked
	// against THAT set. The KPM unit bypass used to check the *requester's* own
	// park and kingdom instead, which meant any park monarch anywhere passed the
	// guard for any unit in the world.
	public function HasUnitOfficerAuthority($mundane_id, $unit_id)
	{
		if (!valid_id($mundane_id) || !valid_id($unit_id)) {
			return false;
		}
		// Unscoped global admins keep system-wide authority.
		if ($this->HasAuthority($mundane_id, AUTH_ADMIN, 0, AUTH_EDIT)) {
			return true;
		}

		$scopes = $this->unit_roster_scopes($unit_id, true);
		if (count($scopes) === 0) {
			// A unit with no active roster has no derivable scope. Fall back to
			// everyone who has ever been on it so an emptied unit does not end up
			// beyond every officer's reach.
			$scopes = $this->unit_roster_scopes($unit_id, false);
		}

		foreach ($scopes as $scope) {
			if (valid_id($scope['kingdom_id'])
				&& $this->HasAuthority($mundane_id, AUTH_KINGDOM, $scope['kingdom_id'], AUTH_EDIT)) {
				return true;
			}
			if (valid_id($scope['park_id'])
				&& $this->HasAuthority($mundane_id, AUTH_PARK, $scope['park_id'], AUTH_EDIT)) {
				return true;
			}
		}
		return false;
	}

	// Distinct (park_id, kingdom_id) pairs across a unit's roster. The result set
	// is drained completely before any HasAuthority call runs, because those
	// calls issue their own queries on the same shared handle.
	private function unit_roster_scopes($unit_id, $active_only)
	{
		global $DB;
		$sql = "SELECT DISTINCT m.park_id, m.kingdom_id FROM " . DB_PREFIX . "unit_mundane um"
			. " JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = um.mundane_id"
			. " WHERE um.unit_id = " . (int)$unit_id;
		if ($active_only) {
			$sql .= " AND um.active = 'Active'";
		}
		$DB->Clear();
		$rs = $DB->DataSet($sql);
		$scopes = array();
		if ($rs) {
			while ($rs->Next()) {
				$scopes[] = array('park_id' => (int)$rs->park_id, 'kingdom_id' => (int)$rs->kingdom_id);
			}
		}
		$DB->Clear();
		return $scopes;
	}

	public function HasAuthority($mundane_id, $type, $id, $role, $visited = array())
	{
		logtrace("HasAuthority", array($mundane_id, $type, $id, $role));

		if (valid_id($mundane_id) && (valid_id($id) || $type == AUTH_ADMIN)) {
			;
		} else if ($type == AUTH_ADMIN && valid_id($mundane_id)) {
			;
		} else {
			return false;
			;
		}
		// Is Ork Admin? Only TRUE global-admin grants — those with no scope
		// attached (park_id / kingdom_id / unit_id / event_id all zero) —
		// may short-circuit here. Scoped admin grants must fall through to
		// the scope-specific check below; otherwise a park admin row would
		// silently confer system-wide authority on any HasAuthority call,
		// which is the bug that let multiple compromised park-officer
		// accounts edit players across other kingdoms.
		$this->auth->clear();
		$this->auth->mundane_id = $mundane_id;
		$this->auth->role = AUTH_ADMIN;
		if ($this->auth->find()) {
			do {
				if ($this->auth->park_id    == 0
				 && $this->auth->kingdom_id == 0
				 && $this->auth->unit_id    == 0
				 && $this->auth->event_id   == 0) {
					return true;
				}
			} while ($this->auth->next());
		}
		// Playing shenanigans
		if (0 == $id)
			return false;

		// Check for bans
		$this->mundane->clear();
		$this->mundane->mundane_id = $mundane_id;
		if (!$this->mundane->find()) {
			return false;
		} else if ($this->mundane->penalty_box == 1) {
			return false;
		}

		$this->auth->clear();
		$this->auth->mundane_id = $mundane_id;
		// Scope-specific lookup. AUTH_ADMIN is intentionally NOT a case here:
		// system-wide admin is handled by the all-zero-scope short-circuit
		// above, and a scoped AUTH_ADMIN request is not meaningful (callers
		// wanting kingdom-level authority should use AUTH_KINGDOM).
		switch ($type) {
			case AUTH_PARK:
				$this->auth->park_id = $id;
				break;
			case AUTH_KINGDOM:
				$this->auth->kingdom_id = $id;
				break;
			case AUTH_EVENT:
				$this->auth->event_id = $id;
				break;
			case AUTH_UNIT:
				$this->auth->unit_id = $id;
				break;
			default:
				return false;
		}
		if ($this->auth->find() && $id != 0) {
			$sufficient = false;
			do {
				switch ($this->auth->role) {
					case AUTH_EDIT:
						$sufficient |= (AUTH_EDIT == $role);
						break;
					case AUTH_CREATE:
						return true;
					case AUTH_ADMIN:
						return true;
				}
			} while ($this->auth->next());
			// Something matched, fly away my pretty!
			if ($sufficient)
				return true;
		}
		if ($type == AUTH_ADMIN)
			return false;
		// Upper-level authority check, we have to find the parents of
		// of the subject, and check their auths
		// !$sufficient is redundant, but I don't trust the next guy to hold the invariant
		if (!$sufficient) {
			switch ($type) {
				case AUTH_PARK:
					$park = new yapo($this->db, DB_PREFIX . 'park');
					$park->clear();
					$park->park_id = $id;
					if ($park->find()) {
						$id = $park->kingdom_id;
						if ($this->HasAuthority($mundane_id, AUTH_KINGDOM, $id, $role))
							return true;
					}
					break;
				case AUTH_EVENT:
					$event = new yapo($this->db, DB_PREFIX . 'event');
					$event->clear();
					$event->event_id = $id;
					if ($event->find()) {
						if ($this->HasAuthority($mundane_id, AUTH_KINGDOM, $event->kingdom_id, $role) || $this->HasAuthority($mundane_id, AUTH_PARK, $event->park_id, $role) || $event->mundane_id == $mundane_id)
							return true;
					}
					break;
				case AUTH_KINGDOM:
					// Principalities are sub-groups of their parent kingdom: parent-kingdom
					// officers hold the same authority over a principality (and its parks)
					// as over the kingdom itself. Walk up the parent_kingdom_id chain.
					// Guard against a corrupt/cyclic parent_kingdom_id (e.g. A->B->A or a
					// self-parent) with a visited-set of kingdom ids plus a hard depth cap,
					// so the recursion can never loop forever.
					$kingdom = new yapo($this->db, DB_PREFIX . 'kingdom');
					$kingdom->clear();
					$kingdom->kingdom_id = $id;
					$visited[] = (int) $id;
					if ($kingdom->find() && valid_id($kingdom->parent_kingdom_id)
						&& !in_array((int) $kingdom->parent_kingdom_id, $visited, true)
						&& count($visited) < 10
						&& $this->HasAuthority($mundane_id, AUTH_KINGDOM, $kingdom->parent_kingdom_id, $role, $visited))
						return true;
					break;
			}
		}
		return $sufficient;
	}

	/**
	 * Per-request memo: a page render fans out to many service calls, each
	 * gating on IsAuthorized(); without this, every call is a DB round-trip.
	 * Scope is a single PHP request, so cross-request revocation (logout,
	 * eviction, suspension) still takes effect on the very next request.
	 * Invalidated by DestroySession / DestroySessionsForUser / RotateSession.
	 * Keyed by the token's digest (the stored form), so eviction, which only
	 * sees stored values, can drop the entry too (memoKeyForStored).
	 */
	private static $token_memo = array();

	public function IsAuthorized_h($token)
	{
		logtrace("IsAuthorized_h($token)", null);
		if (strlen($token) != self::TOKEN_LENGTH)
			return 0;
		$digest = SessionTokenDigest::digest_token($token);
		if (isset(self::$token_memo[$digest]))
			return Legend::isLegend((int)self::$token_memo[$digest]) ? 0 : self::$token_memo[$digest];
		$mundane_id = $this->ValidateSessionByToken($token);
		if ($mundane_id === 0) {
			if (isset($_SESSION['is_authorized_mundane_id']))
				unset($_SESSION['is_authorized_mundane_id']);
			return 0;
		}
		$this->mundane->clear();
		$this->mundane->mundane_id = $mundane_id;
		if (!$this->mundane->find() || $this->mundane->penalty_box == 1 || $this->mundane->is_legend == 1
			|| self::isEffectivelySuspended($this->mundane->suspended, $this->mundane->suspended_until)) {
			unset(self::$token_memo[$digest]);
			return 0;
		}
		logtrace("IsAuthorized(): authorized", null);
		$_SESSION['is_authorized_mundane_id'] = $mundane_id;
		self::$token_memo[$digest] = $mundane_id;
		return $mundane_id;
	}

	/**
	 * Effective suspension, the token-check rule (API v2 overview 5.2): the
	 * flag is set and suspended_until is empty, zero, or today or later. A
	 * past date is a lapsed suspension not yet cleared (Player clears those
	 * lazily), so an existing token keeps working. Deliberately NOT the login
	 * rule: every login path refuses any suspended = 1 whatever the date.
	 * active = 0 is not a restriction.
	 */
	private static function isEffectivelySuspended($suspended, $suspended_until)
	{
		if ((int)$suspended !== 1) {
			return false;
		}
		$until = substr(trim((string)$suspended_until), 0, 10);
		if ($until === '' || $until === '0000-00-00') {
			return true;
		}
		return strcmp($until, date('Y-m-d')) >= 0;
	}

	public function IsAuthorized_app($token)
	{
		logtrace("IsAuthorized_app($token)", null);
		if (strlen($token) == 32)
			return 0;
		$this->app_auth->clear();
		$this->app_auth->token = $token;
		if ($this->app_auth->find()) {
			$this->mundane->clear();
			$this->mundane->mundane_id = $this->app_auth->mundane_id;
			if ($this->mundane->find()) {
				if ($this->mundane->penalty_box == 1 || $this->mundane->is_legend == 1)
					return 0;
				logtrace("IsAuthorized(): authorized", null);
				return $this->app_auth->mundane_id;
			} else {
				return 0;
			}
		}
		return 0;
	}

	public function IsLocalCall()
	{
		$this->trace = debug_backtrace();
		//logtrace('IsLocalCall()', $this->trace);
		foreach ($this->trace as $k => $trace) {
			if (strpos($trace['file'], 'class.APIModel.php') && $trace['function'] == 'call_user_func_array') {
				return true;
			}
		}
		return false;
	}

	public function IsAuthorized($token) {
		logtrace("IsAuthorized($token)", null);
		if ($this->IsLocalCall() || true) {
			$response = $this->IsAuthorized_h($token);
		} else {
			$response = $this->IsAuthorized_app($token);
		}
		logtrace("Authorization():", $response);
		return $response;
	}

	/*
	 * Multi-device session store (ork_session). Authoritative for session
	 * validity; ork_mundane.token is retained only as a vestigial pointer.
	 */

	// Normalize a client-supplied session label: trimmed, control characters
	// collapsed to spaces, capped at the column width. Returns null for an
	// empty/absent value so callers can fall through to header/User-Agent.
	private static function sanitizeClientLabel($value)
	{
		$value = trim((string)$value);
		if ($value === '') {
			return null;
		}
		$value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);
		return substr($value, 0, 255);
	}

	public function CreateSession($mundane_id, $client_label = null)
	{
		global $DB;
		$mundane_id = (int)$mundane_id;
		$now = date('Y-m-d H:i:s');
		$exp = date('Y-m-d H:i:s', time() + LOGIN_TIMEOUT);

		// Insert the session and VERIFY it landed. YapoMysql runs under
		// ERRMODE_WARNING and swallows most INSERT errors, so an unverified
		// insert could return a token no validation will ever match — a
		// confusing self-evicting login loop. Read the row back; retry once
		// with a fresh token on failure (also covers the astronomically rare
		// UNIQUE(token) collision).
		// Device metadata: lets the session UI label entries ("Chrome on Mac
		// from 203.0.x.x") and lets ops trace a hijacked token. Clients may
		// self-identify three ways, most-deliberate first: a Client field in
		// the login request body (CORS-safe for embedded jsork — a custom
		// header would force a preflight the service has never answered),
		// an X-ORK-Client header (native clients, curl), then User-Agent.
		$user_agent = self::sanitizeClientLabel($client_label)
			?? substr((string)($_SERVER['HTTP_X_ORK_CLIENT'] ?? $_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
		// Client IP: behind Cloudflare + the host nginx proxy, REMOTE_ADDR is
		// just the docker bridge gateway — same value for every visitor.
		// Prefer Cloudflare's CF-Connecting-IP (trustworthy because all prod
		// traffic is CF-fronted), then the first X-Forwarded-For hop, then
		// REMOTE_ADDR (correct when hit directly, e.g. local dev curl).
		// Display/forensics metadata only — never used for authorization.
		$ip = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
		if ($ip === '' && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
			$ip = trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
		}
		if ($ip === '') {
			$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
		}
		$ip = substr($ip, 0, 45);
		// A login may not label itself as an API v2 actor session, or it would
		// escape the per-player cap: keep the claimed label, visibly prefixed.
		// Broader than the byte-exact exclusion above (any ASCII casing), so a
		// login label can never equal an actor-session label.
		if (stripos($user_agent, self::ACTOR_SESSION_LABEL_PREFIX) === 0) {
			$user_agent = substr('Client: ' . $user_agent, 0, 255);
		}

		for ($attempt = 0; $attempt < 2; $attempt++) {
			// The caller gets the token; ork_session stores only its digest.
			$token = md5(openssl_random_pseudo_bytes(16) . microtime());
			$digest = SessionTokenDigest::digest_token($token);
			$DB->Clear();
			$DB->token = $digest;
			$DB->user_agent = $user_agent;
			$DB->ip = $ip;
			$DB->Execute("INSERT INTO " . DB_PREFIX . "session (mundane_id, token, created, last_seen, expires, user_agent, ip) "
				. "VALUES (" . $mundane_id . ", :token, '" . $now . "', '" . $now . "', '" . $exp . "', :user_agent, :ip)");
			$DB->Clear();
			$DB->token = $digest;
			$rs = $DB->DataSet("SELECT session_id FROM " . DB_PREFIX . "session WHERE token = :token LIMIT 1");
			if ($rs && $rs->Next()) {
				$this->evictLruSessions($mundane_id, $digest, $user_agent);
				// Anonymous sign-in tally: one (day, client-bucket) counter,
				// deliberately WITHOUT mundane_id/ip/token — per-player login
				// tracking is an overreach; daily counts by client are the
				// usage signal (Release Feature Utilization report). If the
				// table doesn't exist yet (code deployed before migration),
				// ERRMODE_WARNING swallows the failure and login is unaffected.
				$DB->Clear();
				$DB->client = ork_session_client_label($user_agent);
				$DB->Execute("INSERT INTO " . DB_PREFIX . "signin_tally (day, client, signins) "
					. "VALUES (CURDATE(), :client, 1) "
					. "ON DUPLICATE KEY UPDATE signins = signins + 1");
				return $token;
			}
		}
		logtrace("CreateSession(): FAILED to persist ork_session after retry", array('mundane_id' => $mundane_id));
		error_log("CreateSession(): FAILED to persist ork_session for mundane_id=" . $mundane_id);
		return '';
	}

	// A label that names an app rather than a browser: anything a client set
	// itself (X-ORK-Client / the login Client field) instead of a Mozilla UA.
	// Two browsers on two devices routinely share an identical UA string, so
	// a browser label can never be treated as "the same client".
	private static function isAppLabel($label)
	{
		$label = trim((string)$label);
		return $label !== '' && stripos($label, 'Mozilla') !== 0;
	}

	// Memo key for a value read from ork_session.token: the digest itself, or,
	// for a raw-form row not yet hashed (transition), the digest of that token.
	private static function memoKeyForStored($stored)
	{
		$stored = (string)$stored;
		return strlen($stored) == self::TOKEN_LENGTH ? SessionTokenDigest::digest_token($stored) : $stored;
	}

	// $new_stored is the new session's STORED value (its digest), never a token.
	private function evictLruSessions($mundane_id, $new_stored = null, $new_label = null)
	{
		global $DB;
		$mundane_id = (int)$mundane_id;
		$keep = (int)self::MAX_SESSIONS_PER_USER;

		// Over the cap and the new sign-in is an app: drop that app's own
		// earlier sessions first (a re-login or upgrade reuses its slot)
		// instead of whichever browser the player used least recently.
		// Only when over the cap, so an app that signs in on two devices
		// keeps both until the player is actually out of room.
		if ($new_stored !== null && self::isAppLabel($new_label)) {
			$DB->Clear();
			$rs = $DB->DataSet("SELECT COUNT(*) AS c FROM " . DB_PREFIX . "session WHERE mundane_id = " . $mundane_id
				. " AND " . self::deviceSessionsOnly());
			if ($rs && $rs->Next() && (int)$rs->c > $keep) {
				$DB->Clear();
				$DB->label = $new_label;
				$DB->token = $new_stored;
				$rs = $DB->DataSet("SELECT token FROM " . DB_PREFIX . "session "
					. "WHERE mundane_id = " . $mundane_id . " AND user_agent = :label AND token <> :token");
				$stale = array();
				if ($rs) {
					while ($rs->Next()) {
						$stale[] = $rs->token;
						unset(self::$token_memo[self::memoKeyForStored($rs->token)]);
					}
				}
				if (!empty($stale)) {
					$DB->Clear();
					$DB->label = $new_label;
					$DB->token = $new_stored;
					$DB->Execute("DELETE FROM " . DB_PREFIX . "session "
						. "WHERE mundane_id = " . $mundane_id . " AND user_agent = :label AND token <> :token");
					logtrace("evictLruSessions(): replaced same-app sessions", array('mundane_id' => $mundane_id, 'label' => $new_label, 'count' => count($stale)));
				}
			}
		}

		// Memo coherence: fetch the tokens about to be evicted and drop them
		// from the per-request memo, so an eviction triggered mid-request
		// (SOAP flows, tests) can't authorize through a stale memo entry.
		// Only runs at login time, and only when the user is over the cap.
		$DB->Clear();
		$rs = $DB->DataSet(
			"SELECT token FROM " . DB_PREFIX . "session "
			. "WHERE mundane_id = " . $mundane_id . " AND " . self::deviceSessionsOnly() . " AND session_id NOT IN ("
			. "SELECT session_id FROM ("
			. "SELECT session_id FROM " . DB_PREFIX . "session "
			. "WHERE mundane_id = " . $mundane_id . " AND " . self::deviceSessionsOnly() . " "
			. "ORDER BY last_seen DESC, session_id DESC LIMIT " . $keep
			. ") keepers)"
		);
		if ($rs) {
			while ($rs->Next()) {
				unset(self::$token_memo[self::memoKeyForStored($rs->token)]);
			}
		}
		// Delete this user's sessions that are NOT among the $keep most-recent
		// by last_seen. Derived-table wrapper is required: MariaDB forbids a
		// direct subselect on the table being deleted from.
		$DB->Clear();
		$DB->Execute(
			"DELETE FROM " . DB_PREFIX . "session "
			. "WHERE mundane_id = " . $mundane_id . " AND " . self::deviceSessionsOnly() . " AND session_id NOT IN ("
			. "SELECT session_id FROM ("
			. "SELECT session_id FROM " . DB_PREFIX . "session "
			. "WHERE mundane_id = " . $mundane_id . " AND " . self::deviceSessionsOnly() . " "
			. "ORDER BY last_seen DESC, session_id DESC LIMIT " . $keep
			. ") keep)"
		);
		logtrace("evictLruSessions(): enforced session cap", array('mundane_id' => $mundane_id, 'keep' => $keep));
	}

	// NOTE: not a pure read — on a session older than 60s this also slides
	// last_seen/expires forward (see the throttled UPDATE below).
	public function ValidateSessionByToken($token)
	{
		global $DB;
		if (strlen($token) != self::TOKEN_LENGTH) {
			return 0;
		}
		$row = $this->findLiveSession($token, true);
		if ($row === null) {
			return 0;
		}
		$session_id = $row['session_id'];
		$mundane_id = $row['mundane_id'];
		$last_seen  = strtotime($row['last_seen']);

		// Slide expiry, throttled to at most once per 60s per session so a
		// page that fires many API calls doesn't cause a write storm.
		if ($last_seen < time() - 60) {
			$now = date('Y-m-d H:i:s');
			$exp = date('Y-m-d H:i:s', time() + LOGIN_TIMEOUT);
			$DB->Clear();
			$DB->Execute("UPDATE " . DB_PREFIX . "session SET last_seen = '" . $now . "', expires = '" . $exp . "' "
				. "WHERE session_id = " . $session_id);
		}
		return $mundane_id;
	}

	/**
	 * The live ork_session row for a presented token, or null.
	 *
	 * Rows store SessionTokenDigest::digest_token($token). TRANSITION (remove
	 * 30 days after the digest migration, the sliding session lifetime): rows
	 * written before this code deployed still hold the 32-character token
	 * itself until db-migrations/*-session-token-digest.sql hashes them, so a
	 * stored value of exactly 32 characters that equals the presented token
	 * byte for byte is accepted too, and with $rewrite that row is rewritten
	 * to its digest on the hit. This is the only raw-form read in the code
	 * base; every other reader binds the digest only.
	 *
	 * @return array{session_id:int, mundane_id:int, last_seen:string}|null
	 */
	private function findLiveSession($token, $rewrite)
	{
		global $DB;
		$token = (string)$token;
		$digest = SessionTokenDigest::digest_token($token);
		$DB->Clear();
		$DB->digest = $digest;
		$DB->token = $token;
		$rs = $DB->DataSet("SELECT session_id, mundane_id, last_seen, token FROM " . DB_PREFIX . "session "
			. "WHERE (token = :digest OR (token = :token AND CHAR_LENGTH(token) = " . (int)self::TOKEN_LENGTH . ")) "
			. "AND expires > NOW() ORDER BY CHAR_LENGTH(token) DESC LIMIT 1");
		if (!$rs || !$rs->Next()) {
			return null;
		}
		$row = array(
			'session_id' => (int)$rs->session_id,
			'mundane_id' => (int)$rs->mundane_id,
			'last_seen'  => (string)$rs->last_seen,
		);
		$stored = (string)$rs->token;
		if (strlen($stored) == self::TOKEN_LENGTH) {
			// Raw-form row. The column's collation is case-insensitive; the
			// token is not, so require the exact bytes, as the digest does.
			if (!hash_equals($stored, $token)) {
				return null;
			}
			if ($rewrite) {
				$DB->Clear();
				$DB->digest = $digest;
				$DB->token = $token;
				$DB->Execute("UPDATE " . DB_PREFIX . "session SET token = :digest "
					. "WHERE session_id = " . $row['session_id'] . " AND token = :token");
			}
		}
		return $row;
	}

	public function RotateSession($old_token)
	{
		global $DB;
		if (strlen($old_token) != self::TOKEN_LENGTH) {
			return '';
		}
		// No rewrite on a raw-form hit: the row's token is replaced just below.
		$row = $this->findLiveSession($old_token, false);
		if ($row === null) {
			return '';
		}
		$session_id = $row['session_id'];
		$new_token = md5(openssl_random_pseudo_bytes(16) . microtime());
		$now = date('Y-m-d H:i:s');
		$exp = date('Y-m-d H:i:s', time() + LOGIN_TIMEOUT);
		$DB->Clear();
		$DB->new_token = SessionTokenDigest::digest_token($new_token);
		$DB->Execute("UPDATE " . DB_PREFIX . "session SET token = :new_token, last_seen = '" . $now . "', expires = '" . $exp . "' "
			. "WHERE session_id = " . $session_id);
		unset(self::$token_memo[SessionTokenDigest::digest_token($old_token)]);
		return $new_token;
	}

	public function DestroySession($request)
	{
		global $DB;
		$token = is_array($request) ? ($request['Token'] ?? '') : $request;
		if (strlen($token) != self::TOKEN_LENGTH) {
			return;
		}
		$digest = SessionTokenDigest::digest_token($token);
		// The raw form too (TRANSITION, see findLiveSession): logout must kill a
		// row not yet hashed, or the digest migration would revive it.
		$DB->Clear();
		$DB->digest = $digest;
		$DB->token = $token;
		$DB->Execute("DELETE FROM " . DB_PREFIX . "session WHERE token = :digest "
			. "OR (token = :token AND CHAR_LENGTH(token) = " . (int)self::TOKEN_LENGTH . ")");
		// Also clear the vestigial ork_mundane.token pointer if it matches this
		// token, so the legacy SOAP re-auth path (Authorize_h else-branch, which
		// finds the user by ork_mundane.token) can't revive a logged-out session.
		$DB->Clear();
		$DB->digest = $digest;
		$DB->token = $token;
		$DB->Execute("UPDATE " . DB_PREFIX . "mundane SET token = '' WHERE token = :digest "
			. "OR (token = :token AND CHAR_LENGTH(token) = " . (int)self::TOKEN_LENGTH . ")");
		unset(self::$token_memo[$digest]);
	}

	/**
	 * Destroy every session belonging to the caller's account ("log out
	 * everywhere"). The presented token must itself be a live session — the
	 * caller proves account ownership by holding one.
	 *
	 * KeepCurrent=true destroys every session EXCEPT the presented one
	 * ("log out everywhere else"); false (default) destroys them all,
	 * including the caller's.
	 */
	public function DestroySessionsForUser($request)
	{
		global $DB;
		$token = is_array($request) ? ($request['Token'] ?? '') : $request;
		$keep_current = is_array($request) && !empty($request['KeepCurrent']);
		if (strlen($token) != self::TOKEN_LENGTH) {
			return NoAuthorization();
		}
		$mundane_id = $this->ValidateSessionByToken($token);
		if ($mundane_id === 0) {
			return NoAuthorization();
		}
		if ($keep_current) {
			// ValidateSessionByToken above rewrote a raw-form current row to its
			// digest; the raw form is kept out of the delete too (TRANSITION).
			$DB->Clear();
			$DB->digest = SessionTokenDigest::digest_token($token);
			$DB->token = $token;
			$DB->Execute("DELETE FROM " . DB_PREFIX . "session "
				. "WHERE mundane_id = " . (int)$mundane_id . " AND token <> :digest AND token <> :token");
		} else {
			// No bound params here — a stray binding on a placeholder-free
			// query fails silently under ERRMODE_WARNING (yapo poison).
			$DB->Clear();
			$DB->Execute("DELETE FROM " . DB_PREFIX . "session "
				. "WHERE mundane_id = " . (int)$mundane_id);
			// Vestigial pointer cleanup, same rationale as DestroySession.
			$DB->Clear();
			$DB->Execute("UPDATE " . DB_PREFIX . "mundane SET token = '' "
				. "WHERE mundane_id = " . (int)$mundane_id);
		}
		// Cross-request revocation is handled by the deleted rows; the memo
		// only spans this request, but clear it for coherence.
		self::$token_memo = array();
		logtrace("DestroySessionsForUser()", array('mundane_id' => $mundane_id, 'keep_current' => $keep_current));
		return Success();
	}

	/**
	 * List the caller's live sessions (for the logout-everywhere modal and,
	 * eventually, a session-management page). The presented token must itself
	 * be a live session. Rows ordered most-recently-active first; 'current'
	 * marks the presented token's own row.
	 *
	 * @return array<int, array{session_id:int, created:string, last_seen:string, user_agent:string, ip:string, current:bool}>
	 */
	public function ListSessionsForToken($token)
	{
		global $DB;
		if (strlen((string)$token) != self::TOKEN_LENGTH) {
			return array();
		}
		$mundane_id = $this->ValidateSessionByToken($token);
		if ($mundane_id === 0) {
			return array();
		}
		$DB->Clear();
		$rs = $DB->DataSet(
			"SELECT session_id, token, created, last_seen, user_agent, ip "
			. "FROM " . DB_PREFIX . "session "
			. "WHERE mundane_id = " . (int)$mundane_id . " AND expires > NOW() AND " . self::deviceSessionsOnly() . " "
			. "ORDER BY last_seen DESC, session_id DESC"
		);
		// The stored value is read only to mark the current row; it is never
		// returned. ValidateSessionByToken above has already rewritten a
		// raw-form current row to its digest.
		$digest = SessionTokenDigest::digest_token((string)$token);
		$sessions = array();
		if ($rs) {
			while ($rs->Next()) {
				$sessions[] = array(
					'session_id' => (int)$rs->session_id,
					'created'    => (string)$rs->created,
					'last_seen'  => (string)$rs->last_seen,
					'user_agent' => (string)$rs->user_agent,
					'ip'         => (string)$rs->ip,
					'current'    => hash_equals($digest, (string)$rs->token),
				);
			}
		}
		return $sessions;
	}

	// Writes the vestigial ork_mundane.token pointer (ork_session is authoritative):
	// the token's digest, never the token, so the mirror holds nothing usable.
	// token_expires is still written; the admin last-login report reads it.
	private function persistVestigialToken($token)
	{
		$this->mundane->token = SessionTokenDigest::digest_token((string)$token);
		$this->mundane->token_expires = date('Y-m-d H:i:s', time() + LOGIN_TIMEOUT);
		$this->mundane->save();
	}
}


?>