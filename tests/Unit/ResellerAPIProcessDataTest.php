<?php

use PHPUnit\Framework\TestCase;
use XcVm\Domain\User\ResellerAPI;
use XcVm\Infrastructure\Database\DatabaseFactory;

/**
 * ResellerAPI::processData() — the whitelist every reseller save goes through.
 *
 * Two fields a reseller could use against other people's subscriptions are
 * decided here: `trial` (a trial is issued with a new subscription, never on an
 * edit, where the per-period trial quota — counted by created_at — does not
 * see it) and `pair_id` (pairing copies the paired line's subscription onto
 * this one, so only a line the reseller manages may be named).
 */
final class ResellerAPIProcessDataTest extends TestCase {
	public function testOmittedMagMetadataKeepsStoredValues(): void {
		$source = (string) file_get_contents(MAIN_HOME . 'Domain/User/ResellerAPI.php');
		$start = strpos($source, "foreach (['parent_password', 'sn', 'stb_type'");
		$end = strpos($source, "\n\t\t\t\$rUserArray['reseller_notes']", $start);
		$this->assertNotFalse($start);
		$this->assertNotFalse($end);
		$rArray = ['sn' => 'saved', 'ver' => 'old'];
		$rData = ['ver' => 'new'];
		eval(substr($source, $start, $end - $start));
		$this->assertSame(['sn' => 'saved', 'ver' => 'new'], $rArray);
	}

	protected function tearDown(): void {
		unset($GLOBALS['rUserInfo'], $GLOBALS['rPermissions']);
	}

	public function testDropsKeysOutsideTheWhitelist(): void {
		$rData = ResellerAPI::processData('line', ['username' => 'u', 'member_group_id' => 1, 'exp_date' => 1]);
		$this->assertSame(['username' => 'u'], $rData);
	}

	public function testTrialOnlyWhenCreating(): void {
		foreach (['line', 'mag', 'enigma'] as $rType) {
			$this->assertSame('1', ResellerAPI::processData($rType, ['trial' => '1'])['trial'] ?? null, $rType . ' create');
			$this->assertArrayNotHasKey('trial', ResellerAPI::processData($rType, ['edit' => '7', 'trial' => '1']), $rType . ' edit');
		}
	}

	public function testPairIdNeedsALineTheResellerManages(): void {
		// No reseller context loaded: Authorization::check() answers false.
		foreach (['line', 'mag', 'enigma'] as $rType) {
			$this->assertArrayNotHasKey('pair_id', ResellerAPI::processData($rType, ['pair_id' => '42']), $rType);
		}
	}

	/**
	 * A line's restrictions (allowed addresses and user agents, the blocked
	 * user agents' bypass, the ISP lock) are a reseller's to set only with
	 * allow_restrictions. The save skipped its restrictions block without it,
	 * but a new line had already been filled from what was posted.
	 */
	public function testRestrictionsNeedThePermission(): void {
		$rPosted = ['username' => 'u', 'allowed_ips' => ['203.0.113.9'], 'allowed_ua' => ['x'], 'bypass_ua' => '1', 'is_isplock' => '1', 'isp_clear' => ''];
		$rBefore = ResellerAPI::$rPermissions;
		try {
			ResellerAPI::$rPermissions = ['allow_restrictions' => 0];
			foreach (['line', 'mag', 'enigma'] as $rType) {
				$rKept = array_keys(ResellerAPI::processData($rType, $rPosted));
				$this->assertSame([], array_values(array_intersect($rKept, ['allowed_ips', 'allowed_ua', 'bypass_ua', 'is_isplock', 'isp_clear'])), $rType);
			}
			ResellerAPI::$rPermissions = ['allow_restrictions' => 1];
			$this->assertSame($rPosted, ResellerAPI::processData('line', $rPosted), 'with the permission: as posted');
		} finally {
			ResellerAPI::$rPermissions = $rBefore;
		}
	}

	public function testMagUserAgentFieldsRequireRestrictionPermissionAndNeverAcceptObservedHeader(): void {
		$rBefore = ResellerAPI::$rPermissions;
		$rPosted = ['ua_policy_present' => '1', 'lock_user_agent' => '1', 'allowed_user_agents' => ['Player'], 'last_user_agent' => 'FORGED'];
		try {
			ResellerAPI::$rPermissions = ['allow_restrictions' => 0];
			$this->assertSame([], ResellerAPI::processData('mag', $rPosted));
			ResellerAPI::$rPermissions = ['allow_restrictions' => 1];
			unset($rPosted['last_user_agent']);
			$this->assertSame($rPosted, ResellerAPI::processData('mag', $rPosted + ['last_user_agent' => 'FORGED']));
		} finally { ResellerAPI::$rPermissions = $rBefore; }
	}

	public function testResellerCannotChangeItsOwnBouquetAllowance(): void {
		$this->assertSame([], ResellerAPI::processData('user', ['allowed_bouquets' => [1, 2], 'bouquet_limit_enabled' => '0', 'can_set_forced_country' => '1']));
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	public function testProfileSaveKeepsApiKeyWhenFieldIsOmitted(): void {
		if (!defined('STATUS_SUCCESS')) {
			define('STATUS_SUCCESS', 1);
		}
		$db = new TestDb();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, password VARCHAR(255), email VARCHAR(255), reseller_dns VARCHAR(255), theme INT, hue VARCHAR(32), timezone VARCHAR(64), api_key VARCHAR(32), lang VARCHAR(8));');
		$db->query('INSERT INTO users (id, api_key) VALUES (7, ?);', str_repeat('a', 32));
		DatabaseFactory::set($db);
		ResellerAPI::$rUserInfo = ['id' => 7, 'password' => 'existing-hash', 'api_key' => str_repeat('a', 32)];
		ResellerAPI::$rPermissions = ['minimum_password_length' => 8];
		$GLOBALS['allowedLangs'] = ['en'];

		$result = ResellerAPI::editResellerProfile(['email' => '', 'password' => '', 'reseller_dns' => '', 'theme' => 0, 'hue' => '', 'timezone' => 'UTC', 'lang' => 'en']);
		$db->query('SELECT api_key FROM users WHERE id = 7;');
		$this->assertSame(STATUS_SUCCESS, $result['status']);
		$this->assertSame(str_repeat('a', 32), $db->get_row()['api_key']);
	}
}
