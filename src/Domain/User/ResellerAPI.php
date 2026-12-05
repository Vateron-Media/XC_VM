<?php

namespace XcVm\Domain\User;

use XcVm\Core\Auth\Authenticator;
use XcVm\Core\Auth\Authorization;
use XcVm\Core\Auth\AuthRepository;
use XcVm\Core\Cluster\SignalDispatcher;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Database\QueryHelper;
use XcVm\Core\Reference\UiReference;
use XcVm\Core\Util\AdminHelpers;
use XcVm\Domain\Bouquet\BouquetService;
use XcVm\Domain\Device\DeviceUserAgentPolicy;
use XcVm\Domain\Device\EnigmaService;
use XcVm\Domain\Device\MagService;
use XcVm\Domain\Line\ActiveCodeService;
use XcVm\Domain\Line\ForcedCountryPolicy;
use XcVm\Domain\Line\LineService;
use XcVm\Domain\Line\PackageService;
use XcVm\Domain\Server\ServerRepository;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * Reseller API handler
 *
 * @package XC_VM_Domain_User
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

class ResellerAPI {
	use DatabaseAware;

	public static $rSettings = [];

	public static $rServers = [];

	public static $rProxyServers = [];

	public static $rUserInfo = [];

	public static $rPermissions = [];

	/**
	 * Dispatch a reseller API action by type.
	 *
	 * @param string $rType Action type (line, mag, enigma, user, ticket, ...).
	 * @param array  $rData Request payload.
	 * @return array Action result.
	 */
	public static function processData(string $rType, array $rData) {
		$rArray = ['line' => ['edit', 'trial', 'bouquets_selected', 'bouquets_present', 'bouquet_order', 'pair_id', 'username', 'password', 'member_id', 'package', 'contact', 'telegram', 'reseller_notes', 'allowed_ips', 'allowed_ua', 'bypass_ua', 'is_isplock', 'isp_clear', 'forced_country', 'category_template_id'], 'mag' => ['ua_policy_present', 'lock_user_agent', 'allowed_user_agents', 'edit', 'trial', 'bouquets_selected', 'bouquets_present', 'bouquet_order', 'pair_id', 'mac', 'member_id', 'package', 'parent_password', 'sn', 'stb_type', 'image_version', 'hw_version', 'device_id', 'device_id2', 'ver', 'telegram', 'reseller_notes', 'allowed_ips', 'is_isplock', 'isp_clear', 'forced_country', 'category_template_id'], 'enigma' => ['edit', 'trial', 'bouquets_selected', 'bouquets_present', 'bouquet_order', 'pair_id', 'mac', 'member_id', 'package', 'modem_mac', 'local_ip', 'enigma_version', 'cpu', 'lversion', 'token', 'telegram', 'reseller_notes', 'allowed_ips', 'is_isplock', 'isp_clear', 'forced_country', 'category_template_id'], 'user' => ['edit', 'username', 'password', 'owner_id', 'email', 'reseller_dns', 'notes', 'member_group_id'], 'ticket' => ['edit', 'message', 'title', 'respond'], 'profile' => ['email', 'password', 'api_key', 'reseller_dns', 'theme', 'hue', 'timezone', 'lang']];

		foreach ($rData as $rKey => $rValue) {
			if (!in_array($rKey, $rArray[$rType])) {
				unset($rData[$rKey]);
			}
		}

		if (in_array($rType, ['line', 'mag', 'enigma'], true)) {
			// A line's restrictions (allowed addresses and user agents, the blocked
			// user agents' bypass, the ISP lock) are set with allow_restrictions
			// only. Each save skips its restrictions block without it, but a new
			// line is first filled from what was posted: it kept them.
			if (empty(self::$rPermissions['allow_restrictions'])) {
				unset($rData['ua_policy_present'], $rData['lock_user_agent'], $rData['allowed_user_agents'], $rData['allowed_ips'], $rData['allowed_ua'], $rData['bypass_ua'], $rData['is_isplock'], $rData['isp_clear']);
			}
			// The bouquets chosen are a list of bouquet ids. Anything else is no
			// choice (the line form sends an empty field when none is ticked), and
			// the line gets the bouquets of its package.
			if (isset($rData['bouquets_selected'])) {
				$rData['bouquets_selected'] = (is_array($rData['bouquets_selected']) ? array_map('intval', array_filter($rData['bouquets_selected'], 'is_numeric')) : []);
			}
			// A trial comes with a new subscription. On an edit it reset the expiry
			// for trial_credits (usually 0), and the trial quota — lines counted by
			// created_at — never saw it, so any line could be kept alive for free.
			if (isset($rData['edit'])) {
				unset($rData['trial']);
			}
			// Pairing copies the paired line's expiry and bouquets onto this one
			// (MagService::syncLineDevices), so only a line this reseller manages
			// may be named. Devices checked this; lines stored any id.
			if (isset($rData['pair_id']) && !Authorization::check('line', $rData['pair_id'])) {
				unset($rData['pair_id']);
			}
			// A trial is not paired, and nothing is paired with one: a trial stays
			// the trial it was made as, and the trial allowance counts it. Nor is
			// anything paired with a line that waits for its activation code to
			// be redeemed: it has no term to give yet.
			if (isset($rData['pair_id'])) {
				$rPair = UserRepository::getLineById($rData['pair_id']) ?: [];

				if (!empty($rData['trial']) || !empty($rPair['is_trial']) || ActiveCodeService::lineAwaitsRedemption($rPair)) {
					unset($rData['pair_id']);
				}
			}
			// The category template picked on the form is applied to the line:
			// one of those the reseller may use.
			if (isset($rData['category_template_id']) && 0 < intval($rData['category_template_id'])) {
				$rTemplate = \XcVm\Domain\Stream\CategoryTemplateService::getTemplateById(intval($rData['category_template_id']));
				if (!$rTemplate || !\XcVm\Domain\Stream\CategoryTemplateService::canAccessTemplate($rTemplate, self::$rUserInfo ?: [], false)) {
					unset($rData['category_template_id']);
				}
			}
		}

		return $rData;
	}

	/**
	 * Initialize the reseller API context (permissions, current user).
	 *
	 * @param int|null $rUserID Reseller user id, or null for the current session user.
	 * @return void
	 */
	public static function init(?int $rUserID = null) {
		global $rPermissions;
		self::$rSettings = SettingsManager::getAll();
		self::$rServers = ServerRepository::getStreamingSimple($rPermissions);
		self::$rProxyServers = ServerRepository::getProxySimple($rPermissions);

		if (!$rUserID && isset($_SESSION['reseller'])) {
			$rUserID = $_SESSION['reseller'];
		}

		if ($rUserID) {
			self::$rUserInfo = UserRepository::getRegisteredUserById($rUserID);
			self::$rPermissions = array_merge((AuthRepository::getPermissions(self::$rUserInfo['member_group_id']) ?: []), (AuthRepository::getGroupPermissions(self::$rUserInfo['id']) ?: []));
		}
	}

	/**
	 * Update the current reseller's own profile.
	 *
	 * @param array $rData Submitted profile fields.
	 * @return array Result status payload.
	 */
	public static function editResellerProfile(array $rData) {
		$db = self::db();
		global $allowedLangs;
		$rData = self::processData('profile', $rData);

		if (0 >= strlen($rData['email']) || filter_var($rData['email'], FILTER_VALIDATE_EMAIL)) {
			if ((string) $rData['password'] !== '') {
				if (strlen($rData['password']) >= intval(self::$rPermissions['minimum_password_length'])) {
					$rPassword = Authenticator::hashPassword($rData['password']);
				} else {
					return ['status' => STATUS_INVALID_PASSWORD];
				}
			} else {
				$rPassword = self::$rUserInfo['password'];
			}

			$rData['api_key'] = $rData['api_key'] ?? (self::$rUserInfo['api_key'] ?? '');
			if (!is_string($rData['api_key']) || !ctype_xdigit($rData['api_key']) || strlen($rData['api_key']) != 32) {
				$rData['api_key'] = '';
			}

			if (!in_array($rData['hue'], UiReference::hues())) {
				$rData['hue'] = '';
			}

			if (!in_array($rData['theme'], [0, 1])) {
				$rData['theme'] = 0;
			}

			if (!in_array($rData['lang'] ?? '', $allowedLangs)) {
				$rData['lang'] = 'en';
			}

			$db->query('UPDATE `users` SET `password` = ?, `email` = ?, `reseller_dns` = ?, `theme` = ?, `hue` = ?, `timezone` = ?, `api_key` = ?, `lang` = ? WHERE `id` = ?;', $rPassword, $rData['email'], $rData['reseller_dns'], $rData['theme'], $rData['hue'], $rData['timezone'], $rData['api_key'], $rData['lang'], self::$rUserInfo['id']);

			return ['status' => STATUS_SUCCESS];
		}

		return ['status' => STATUS_INVALID_EMAIL];
	}

	/**
	 * Handle a reseller login request.
	 *
	 * @param array $rData Login payload.
	 * @return array Result status payload.
	 */
	public static function processLogin(array $rData) {
		return Authenticator::resellerLogin($rData);
	}

	/**
	 * Create or update a MAG device line on behalf of a reseller.
	 *
	 * @param array $rData Submitted MAG/line data.
	 * @return array|false Result status payload, or false on authorization/validation failure.
	 */

	/**
	 * The line a device's line is paired with once a reseller saved the device.
	 *
	 * A save that names no line keeps the pairing the device has: the reseller
	 * forms have no such field, so every reseller edit removed a pairing an
	 * administrator had made. A line the reseller may name pairs the device
	 * with it; an empty pair_id asks for none. A device that is a trial is not
	 * paired (see processData).
	 *
	 * @param array $rData   The request, as processData() left it.
	 * @param array $rLine   The device's line: as stored, or new.
	 * @param bool  $rUnpair The request sent an empty pair_id.
	 */
	private static function pairing(array $rData, array $rLine, bool $rUnpair): ?int {
		if (!empty($rLine['is_trial']) || $rUnpair) {
			return null;
		}
		if (isset($rData['pair_id']) && Authorization::check('line', $rData['pair_id'])) {
			return intval($rData['pair_id']);
		}
		return empty($rLine['pair_id']) ? null : intval($rLine['pair_id']);
	}

	public static function processMAG(array $rData) {
		return self::holdingTrials($rData, static fn() => self::saveMAG($rData));
	}

	/**
	 * The save of processMAG().
	 *
	 * @param array $rData Submitted MAG/line data.
	 * @return array|false Result status payload, or false on authorization/validation failure.
	 */
	private static function saveMAG(array $rData) {
		$db = self::db();
		// Read before processData() drops a pair_id it refuses: see pairing().
		$rUnpair = array_key_exists('pair_id', $rData) && empty($rData['pair_id']);
		$rData = self::processData('mag', $rData);

		if (self::$rPermissions['create_mag']) {
			if (isset($rData['edit'])) {
				$rArray = MagService::getById($rData['edit']);

				if ($rArray && Authorization::check('line', $rArray['user_id'])) {
					$rUserArray = UserRepository::getLineById($rArray['user_id']);
				} else {
					return false;
				}
			} else {
				$rArray = QueryHelper::verifyPostTable('mag_devices', $rData);
				$rArray['theme_type'] = self::$rSettings['mag_default_type'];
				$rUserArray = QueryHelper::verifyPostTable('lines', $rData);
				$rUserArray['username'] = AdminHelpers::generateString(32);
				$rUserArray['password'] = AdminHelpers::generateString(32);
				$rUserArray['created_at'] = time();
				unset($rArray['mag_id'], $rUserArray['id']);
			}

			if (isset($rData['ua_policy_present']) && !empty(self::$rPermissions['allow_restrictions'])) {
				try {
					$rAgents = DeviceUserAgentPolicy::normalize($rData['allowed_user_agents'] ?? []);
				} catch (\InvalidArgumentException $rError) {
					return ['status' => STATUS_INVALID_INPUT, 'data' => $rData];
				}
				$rArray['lock_user_agent'] = isset($rData['lock_user_agent']) ? 1 : 0;
				if ($rArray['lock_user_agent'] && !$rAgents) {
					return ['status' => STATUS_INVALID_INPUT, 'data' => $rData];
				}
				$rArray['allowed_user_agents'] = json_encode($rAgents);
			}

			$rUserArray['is_mag'] = 1;
			$rUserArray['is_e2'] = 0;
			$rExpDate = $rUserArray['exp_date'] ?? null;
			$rOriginalLine = $rUserArray;
			$rGenTrials = LineService::canGenerateTrials(self::$rUserInfo['id']);
			$rCost = 0;

			if (!empty($rData['package'])) {
				$rPackage = PackageService::getById($rData['package']);

				if ($rPackage['is_mag']) {
					if (0 < intval($rUserArray['package_id']) && $rPackage['check_compatible']) {
						$rCompatible = PackageService::checkCompatible($rUserArray['package_id'], $rPackage['id']);
					} else {
						$rCompatible = true;
					}

					// A trial is made from a package that offers trials, and a subscription
					// is bought from a package that sells them.
					if ($rPackage && in_array((int) self::$rUserInfo['member_group_id'], PackageService::groupIds($rPackage['groups'] ?? null), true) && (empty($rData['trial']) ? $rPackage['is_official'] : $rPackage['is_trial'])) {
						if (!empty($rData['trial'])) {
							if ($rGenTrials) {
								$rCost = self::amount($rPackage['trial_credits']);
							} else {
								return ['status' => STATUS_NO_TRIALS, 'data' => $rData];
							}
						} else {
							$rOverride = json_decode(self::$rUserInfo['override_packages'], true);

							if (isset($rOverride[$rPackage['id']]['official_credits']) && (string) $rOverride[$rPackage['id']]['official_credits'] !== '') {
								$rCost = self::amount($rOverride[$rPackage['id']]['official_credits']);
							} else {
								$rCost = self::amount($rPackage['official_credits']);
							}
						}

						if ($rCost <= self::amount(self::$rUserInfo['credits'])) {
							if (!empty($rData['trial'])) {
								$rUserArray['exp_date'] = strtotime('+' . intval($rPackage['trial_duration']) . ' ' . $rPackage['trial_duration_in']);
								$rUserArray['is_trial'] = 1;
							} else {
								if (isset($rUserArray['id']) && $rCompatible) {
									if (time() <= $rUserArray['exp_date']) {
										$rUserArray['exp_date'] = strtotime('+' . intval($rPackage['official_duration']) . ' ' . $rPackage['official_duration_in'], intval($rUserArray['exp_date']));
									} else {
										$rUserArray['exp_date'] = strtotime('+' . intval($rPackage['official_duration']) . ' ' . $rPackage['official_duration_in']);
									}
								} else {
									$rUserArray['exp_date'] = strtotime('+' . intval($rPackage['official_duration']) . ' ' . $rPackage['official_duration_in']);
								}

								$rUserArray['is_trial'] = 0;
							}

							$rBouquets = array_values(json_decode($rPackage['bouquets'], true));

							if (self::$rPermissions['allow_change_bouquets'] && 0 < count($rData['bouquets_selected'] ?? [])) {
								$rNewBouquets = [];
								foreach ($rData['bouquets_selected'] as $rBouquetID) {
									if (in_array($rBouquetID, $rBouquets)) {
										$rNewBouquets[] = $rBouquetID;
									}
								}
								if (0 < count($rNewBouquets)) {
									$rBouquets = $rNewBouquets;
								}
							}

							$rUserArray['bouquet'] = AdminHelpers::sortArrayByArray($rBouquets, array_keys(BouquetService::getOrder()));
							$rUserArray['bouquet'] = '[' . implode(',', array_map('intval', $rUserArray['bouquet'])) . ']';
							$rUserArray['max_connections'] = $rPackage['max_connections'];
							$rUserArray['is_restreamer'] = $rPackage['is_restreamer'];
							$rUserArray['force_server_id'] = $rPackage['force_server_id'];
							$rUserArray['is_isplock'] = $rPackage['is_isplock'];
							$rOutputs = [];
							$rAccessOutput = json_decode($rPackage['output_formats'], true) ?: [];

							foreach ($rAccessOutput as $rOutputID) {
								$rOutputs[] = $rOutputID;
							}
							$rUserArray['allowed_outputs'] = '[' . implode(',', array_map('intval', $rOutputs)) . ']';
							$rUserArray['package_id'] = $rPackage['id'];
							$rArray['lock_device'] = $rPackage['lock_device'];
						} else {
							return ['status' => STATUS_INSUFFICIENT_CREDITS, 'data' => $rData];
						}
					} else {
						return ['status' => STATUS_INVALID_PACKAGE, 'data' => $rData];
					}
				} else {
					return ['status' => STATUS_INVALID_TYPE, 'data' => $rData];
				}
			} else {
				if (!isset($rUserArray['id'])) {
					return ['status' => STATUS_INVALID_PACKAGE, 'data' => $rData];
				}

				if (isset($rData['edit']) && $rUserArray['package_id']) {
					$rPackage = PackageService::getById($rUserArray['package_id']);
					$rBouquets = array_values(json_decode($rPackage['bouquets'], true));
					if (self::$rPermissions['allow_change_bouquets'] && 0 < count($rData['bouquets_selected'] ?? [])) {
						$rNewBouquets = [];
						foreach ($rData['bouquets_selected'] as $rBouquetID) {
							if (in_array($rBouquetID, $rBouquets)) {
								$rNewBouquets[] = $rBouquetID;
							}
						}
						if (0 < count($rNewBouquets)) {
							$rBouquets = $rNewBouquets;
						}
					}
					$rUserArray['bouquet'] = AdminHelpers::sortArrayByArray($rBouquets, array_keys(BouquetService::getOrder()));
					$rUserArray['bouquet'] = '[' . implode(',', array_map('intval', $rUserArray['bouquet'])) . ']';
				}
			}

			if (array_key_exists('forced_country', $rData) || !empty($rPackage['forced_country'])
				|| (!empty($rOriginalLine['id']) && !empty($rData['package']) && (int) ($rOriginalLine['package_id'] ?? 0) !== (int) ($rPackage['id'] ?? 0))
			) {
				try {
					$rUserArray['forced_country'] = ForcedCountryPolicy::resolve($rPackage ?? [], self::$rUserInfo, $rData);
				} catch (\InvalidArgumentException) {
					return ['status' => STATUS_INVALID_INPUT, 'data' => $rData];
				}
			}

			foreach (['parent_password', 'sn', 'stb_type', 'image_version', 'hw_version', 'device_id', 'device_id2', 'ver'] as $rKey) {
				if (array_key_exists($rKey, $rData)) {
					$rArray[$rKey] = $rData[$rKey];
				}
			}
			$rUserArray['reseller_notes'] = $rData['reseller_notes'];
			// The subscriber's Telegram username for the expiry reminders, kept when not sent.
			if (array_key_exists('telegram', $rData)) {
				$rUserArray['telegram'] = trim((string) $rData['telegram']);
			}
			$rOwner = $rData['member_id'] ?? null;

			// A trial is held by the reseller that makes it and stays with its
			// holder: the trial allowance counts the trials a reseller holds.
			if (!empty($rUserArray['is_trial'])) {
				$rOwner = (isset($rUserArray['id']) ? $rUserArray['member_id'] : self::$rUserInfo['id']);
			}

			if (Authorization::check('user', $rOwner)) {
				$rUserArray['member_id'] = $rOwner;
			} else {
				$rUserArray['member_id'] = self::$rUserInfo['id'];
			}

			if (self::$rPermissions['allow_restrictions']) {
				if (isset($rData['allowed_ips'])) {
					if (!is_array($rData['allowed_ips'])) {
						$rData['allowed_ips'] = [$rData['allowed_ips']];
					}

					$rUserArray['allowed_ips'] = json_encode($rData['allowed_ips']);
				} else {
					$rUserArray['allowed_ips'] = '[]';
				}
				if (isset($rData['is_isplock'])) {
					$rUserArray['is_isplock'] = 1;
				} else {
					$rUserArray['is_isplock'] = 0;
				}
				if (isset($rData['isp_clear']) && strlen($rData['isp_clear']) == 0) {
					$rUserArray['isp_desc'] = '';
					$rUserArray['as_number'] = null;
				}
			}

			if (filter_var($rData['mac'], FILTER_VALIDATE_MAC)) {
				if (isset($rData['edit'])) {
					$db->query('SELECT `mag_id` FROM `mag_devices` WHERE mac = ? AND `mag_id` <> ? LIMIT 1;', $rArray['mac'], $rData['edit']);
				} else {
					$db->query('SELECT `mag_id` FROM `mag_devices` WHERE mac = ? LIMIT 1;', $rArray['mac']);
				}

				if (0 >= $db->num_rows()) {
					$rArray['mac'] = $rData['mac'];

					$rUserArray['pair_id'] = self::pairing($rData, $rUserArray, $rUnpair);

					if (isset($rData['category_template_id'])) {
						if ($rData['category_template_id'] === '0' || $rData['category_template_id'] === 'none') {
							$rUserArray['custom_data'] = null;
						} elseif (intval($rData['category_template_id']) > 0) {
							$customDataObj = \XcVm\Domain\Stream\CategoryTemplateService::buildCustomData(intval($rData['category_template_id']));
							$rUserArray['custom_data'] = json_encode($customDataObj, JSON_UNESCAPED_UNICODE);
						}
					} elseif (isset($rData['custom_data'])) {
						$rUserArray['custom_data'] = ((string) $rData['custom_data'] !== '')
							? (is_array($rData['custom_data']) ? json_encode($rData['custom_data'], JSON_UNESCAPED_UNICODE) : $rData['custom_data'])
							: null;
					}

					// The price leaves the balance as it is stored now, before anything
					// is sold: a balance that no longer covers it sells nothing.
					$rUserArray = \XcVm\Domain\Bouquet\ResellerBouquetPolicy::apply($rUserArray, $rData, self::$rUserInfo, self::$rPermissions, $db, $rOriginalLine, !empty($rData['package']) ? ($rPackage ?? []) : []);
					if ($rUserArray === null) {
						return ['status' => STATUS_NO_BOUQUETS, 'error' => \XcVm\Core\Localization\Translator::get('renewal_no_bouquets'), 'data' => $rData];
					}

					if (isset($rPackage) && !UserCredits::debit(self::$rUserInfo['id'], $rCost)) {
						return ['status' => STATUS_INSUFFICIENT_CREDITS, 'data' => $rData];
					}

					// The line and its device row are stored together, or neither is.
					$rOwn = !$db->isInTransaction() && $db->beginTransaction();

					if (self::storeLine($rUserArray, $rExpDate, $rOriginalLine)) {
						$rInsertID = ($rUserArray['id'] ?? $db->last_insert_id());
						$rArray['user_id'] = $rInsertID;
						unset($rArray['user'], $rArray['paired']);
						if (!isset($rData['edit'])) {
							$rArray['ver'] = '';
							$rArray['device_id2'] = $rArray['ver'];
							$rArray['device_id'] = $rArray['device_id2'];
							$rArray['hw_version'] = $rArray['device_id'];
							$rArray['stb_type'] = $rArray['hw_version'];
							$rArray['image_version'] = $rArray['stb_type'];
							$rArray['sn'] = $rArray['image_version'];
						}
						$rPrepare = QueryHelper::prepareArray($rArray);
						$rQuery = 'REPLACE INTO `mag_devices`(' . $rPrepare['columns'] . ') VALUES(' . $rPrepare['placeholder'] . ');';
						if ($db->query($rQuery, ...$rPrepare['data'])) {
							$rInsertID = isset($rData['edit']) ? (int) $rData['edit'] : $db->last_insert_id();

							if ($rOwn) {
								$db->commit();
							}

							MagService::syncLineDevices($rArray['user_id']);
							SignalDispatcher::cache(intval(SERVER_ID), ['type' => 'update_line', 'id' => $rArray['user_id']], false, false, $db);
							self::logForcedCountryChange('mag', $rInsertID, $rOriginalLine, $rUserArray);

							if (isset($rPackage)) {
								$rNewCredits = self::amount(UserCredits::balance(self::$rUserInfo['id']));

								// What the save did: made, a package bought for one there is, or edited.
								// A device row has no `id`, so every device save was logged as a new one,
								// and a line saved with its package unchanged as extended.
								$rType = !isset($rData['edit']) ? 'new' : (!empty($rData['package']) ? 'extend' : 'edit');

								$rData = MagService::getById($rInsertID);
								$db->query("INSERT INTO `users_logs`(`owner`, `type`, `action`, `log_id`, `package_id`, `cost`, `credits_after`, `date`, `deleted_info`) VALUES(?, 'mag', ?, ?, ?, ?, ?, ?, ?);", self::$rUserInfo['id'], $rType, $rInsertID, $rPackage['id'], $rCost, $rNewCredits, time(), json_encode($rData));
							} else {
								$db->query("INSERT INTO `users_logs`(`owner`, `type`, `action`, `log_id`, `package_id`, `cost`, `credits_after`, `date`, `deleted_info`) VALUES(?, 'mag', ?, ?, null, ?, ?, ?, ?);", self::$rUserInfo['id'], 'edit', $rInsertID, 0, self::$rUserInfo['credits'], time(), json_encode($rData));
							}

							return ['status' => STATUS_SUCCESS, 'data' => ['insert_id' => $rInsertID]];
						}
						if (!isset($rData['edit'])) {
							$db->query('DELETE FROM `lines` WHERE `id` = ?;', $rInsertID);
						}
					}

					if ($rOwn) {
						$db->rollback();
					}

					// Nothing was sold: the price goes back.
					if (isset($rPackage)) {
						UserCredits::credit(self::$rUserInfo['id'], $rCost);
					}

					return ['status' => STATUS_FAILURE, 'data' => $rData];
				}

				return ['status' => STATUS_EXISTS_MAC, 'data' => $rData];
			}

			return ['status' => STATUS_INVALID_MAC, 'data' => $rData];
		}
		return false;
	}

	private static function logForcedCountryChange(string $rType, int $rResourceID, array $rBefore, array $rAfter): void {
		$rOld = isset($rBefore['id']) ? (trim((string) ($rBefore['forced_country'] ?? '')) ?: null) : null;
		$rNew = trim((string) ($rAfter['forced_country'] ?? '')) ?: null;
		if ($rOld === $rNew) {
			return;
		}

		self::db()->query(
			"INSERT INTO `users_logs` (`owner`, `type`, `action`, `log_id`, `package_id`, `cost`, `credits_after`, `date`, `deleted_info`) VALUES (?, ?, 'forced_country', ?, null, 0, ?, ?, ?);",
			self::$rUserInfo['id'],
			$rType,
			$rResourceID,
			self::amount(UserCredits::balance((int) self::$rUserInfo['id'])),
			time(),
			json_encode(['old' => $rOld, 'new' => $rNew])
		);
	}

	/**
	 * Create or update an Enigma2 device line on behalf of a reseller.
	 *
	 * @param array $rData Submitted Enigma2/line data.
	 * @return array|false Result status payload, or false on authorization/validation failure.
	 */
	public static function processEnigma(array $rData) {
		return self::holdingTrials($rData, static fn() => self::saveEnigma($rData));
	}

	/**
	 * The save of processEnigma().
	 *
	 * @param array $rData Submitted Enigma2/line data.
	 * @return array|false Result status payload, or false on authorization/validation failure.
	 */
	private static function saveEnigma(array $rData) {
		$db = self::db();
		// Read before processData() drops a pair_id it refuses: see pairing().
		$rUnpair = array_key_exists('pair_id', $rData) && empty($rData['pair_id']);
		$rData = self::processData('enigma', $rData);

		if (self::$rPermissions['create_enigma']) {
			if (isset($rData['edit'])) {
				$rArray = EnigmaService::getById($rData['edit']);

				if ($rArray && Authorization::check('line', $rArray['user_id'])) {
					$rUserArray = UserRepository::getLineById($rArray['user_id']);
				} else {
					return false;
				}
			} else {
				$rArray = QueryHelper::verifyPostTable('enigma2_devices', $rData);
				$rUserArray = QueryHelper::verifyPostTable('lines', $rData);
				$rUserArray['username'] = AdminHelpers::generateString(32);
				$rUserArray['password'] = AdminHelpers::generateString(32);
				$rUserArray['created_at'] = time();
				unset($rArray['device_id'], $rUserArray['id']);
			}

			$rUserArray['is_mag'] = 0;
			$rUserArray['is_e2'] = 1;
			$rExpDate = $rUserArray['exp_date'] ?? null;
			$rOriginalLine = $rUserArray;
			$rGenTrials = LineService::canGenerateTrials(self::$rUserInfo['id']);
			$rCost = 0;

			if (!empty($rData['package'])) {
				$rPackage = PackageService::getById($rData['package']);

				if ($rPackage['is_e2']) {
					if (0 < intval($rUserArray['package_id']) && $rPackage['check_compatible']) {
						$rCompatible = PackageService::checkCompatible($rUserArray['package_id'], $rPackage['id']);
					} else {
						$rCompatible = true;
					}

					// A trial is made from a package that offers trials, and a subscription
					// is bought from a package that sells them.
					if ($rPackage && in_array((int) self::$rUserInfo['member_group_id'], PackageService::groupIds($rPackage['groups'] ?? null), true) && (empty($rData['trial']) ? $rPackage['is_official'] : $rPackage['is_trial'])) {
						if (!empty($rData['trial'])) {
							if ($rGenTrials) {
								$rCost = self::amount($rPackage['trial_credits']);
							} else {
								return ['status' => STATUS_NO_TRIALS, 'data' => $rData];
							}
						} else {
							$rOverride = json_decode(self::$rUserInfo['override_packages'], true);

							if (isset($rOverride[$rPackage['id']]['official_credits']) && (string) $rOverride[$rPackage['id']]['official_credits'] !== '') {
								$rCost = self::amount($rOverride[$rPackage['id']]['official_credits']);
							} else {
								$rCost = self::amount($rPackage['official_credits']);
							}
						}

						if ($rCost <= self::amount(self::$rUserInfo['credits'])) {
							if (!empty($rData['trial'])) {
								$rUserArray['exp_date'] = strtotime('+' . intval($rPackage['trial_duration']) . ' ' . $rPackage['trial_duration_in']);
								$rUserArray['is_trial'] = 1;
							} else {
								if (isset($rUserArray['id']) && $rCompatible) {
									if (time() <= $rUserArray['exp_date']) {
										$rUserArray['exp_date'] = strtotime('+' . intval($rPackage['official_duration']) . ' ' . $rPackage['official_duration_in'], intval($rUserArray['exp_date']));
									} else {
										$rUserArray['exp_date'] = strtotime('+' . intval($rPackage['official_duration']) . ' ' . $rPackage['official_duration_in']);
									}
								} else {
									$rUserArray['exp_date'] = strtotime('+' . intval($rPackage['official_duration']) . ' ' . $rPackage['official_duration_in']);
								}

								$rUserArray['is_trial'] = 0;
							}

							$rBouquets = array_values(json_decode($rPackage['bouquets'], true));

							if (self::$rPermissions['allow_change_bouquets'] && 0 < count($rData['bouquets_selected'] ?? [])) {
								$rNewBouquets = [];
								foreach ($rData['bouquets_selected'] as $rBouquetID) {
									if (in_array($rBouquetID, $rBouquets)) {
										$rNewBouquets[] = $rBouquetID;
									}
								}
								if (0 < count($rNewBouquets)) {
									$rBouquets = $rNewBouquets;
								}
							}

							$rUserArray['bouquet'] = AdminHelpers::sortArrayByArray($rBouquets, array_keys(BouquetService::getOrder()));
							$rUserArray['bouquet'] = '[' . implode(',', array_map('intval', $rUserArray['bouquet'])) . ']';
							$rUserArray['max_connections'] = $rPackage['max_connections'];
							$rUserArray['is_restreamer'] = $rPackage['is_restreamer'];
							$rUserArray['force_server_id'] = $rPackage['force_server_id'];
							$rUserArray['is_isplock'] = $rPackage['is_isplock'];
							$rOutputs = [];
							$rAccessOutput = json_decode($rPackage['output_formats'], true) ?: [];

							foreach ($rAccessOutput as $rOutputID) {
								$rOutputs[] = $rOutputID;
							}
							$rUserArray['allowed_outputs'] = '[' . implode(',', array_map('intval', $rOutputs)) . ']';
							$rUserArray['package_id'] = $rPackage['id'];
							$rArray['lock_device'] = $rPackage['lock_device'];
						} else {
							return ['status' => STATUS_INSUFFICIENT_CREDITS, 'data' => $rData];
						}
					} else {
						return ['status' => STATUS_INVALID_PACKAGE, 'data' => $rData];
					}
				} else {
					return ['status' => STATUS_INVALID_TYPE, 'data' => $rData];
				}
			} else {
				if (!isset($rUserArray['id'])) {
					return ['status' => STATUS_INVALID_PACKAGE, 'data' => $rData];
				}

				if (isset($rData['edit']) && $rUserArray['package_id']) {
					$rPackage = PackageService::getById($rUserArray['package_id']);
					$rBouquets = array_values(json_decode($rPackage['bouquets'], true));
					if (self::$rPermissions['allow_change_bouquets'] && 0 < count($rData['bouquets_selected'] ?? [])) {
						$rNewBouquets = [];
						foreach ($rData['bouquets_selected'] as $rBouquetID) {
							if (in_array($rBouquetID, $rBouquets)) {
								$rNewBouquets[] = $rBouquetID;
							}
						}
						if (0 < count($rNewBouquets)) {
							$rBouquets = $rNewBouquets;
						}
					}
					$rUserArray['bouquet'] = AdminHelpers::sortArrayByArray($rBouquets, array_keys(BouquetService::getOrder()));
					$rUserArray['bouquet'] = '[' . implode(',', array_map('intval', $rUserArray['bouquet'])) . ']';
				}
			}

			if (array_key_exists('forced_country', $rData) || !empty($rPackage['forced_country'])
				|| (!empty($rOriginalLine['id']) && !empty($rData['package']) && (int) ($rOriginalLine['package_id'] ?? 0) !== (int) ($rPackage['id'] ?? 0))
			) {
				try {
					$rUserArray['forced_country'] = ForcedCountryPolicy::resolve($rPackage ?? [], self::$rUserInfo, $rData);
				} catch (\InvalidArgumentException) {
					return ['status' => STATUS_INVALID_INPUT, 'data' => $rData];
				}
			}

			foreach (['modem_mac', 'local_ip', 'enigma_version', 'cpu', 'lversion', 'token'] as $rKey) {
				$rArray[$rKey] = $rData[$rKey];
			}
			$rUserArray['reseller_notes'] = $rData['reseller_notes'];
			// The subscriber's Telegram username for the expiry reminders, kept when not sent.
			if (array_key_exists('telegram', $rData)) {
				$rUserArray['telegram'] = trim((string) $rData['telegram']);
			}
			$rOwner = $rData['member_id'] ?? null;

			// A trial is held by the reseller that makes it and stays with its
			// holder: the trial allowance counts the trials a reseller holds.
			if (!empty($rUserArray['is_trial'])) {
				$rOwner = (isset($rUserArray['id']) ? $rUserArray['member_id'] : self::$rUserInfo['id']);
			}

			if (Authorization::check('user', $rOwner)) {
				$rUserArray['member_id'] = $rOwner;
			} else {
				$rUserArray['member_id'] = self::$rUserInfo['id'];
			}

			if (self::$rPermissions['allow_restrictions']) {
				if (isset($rData['allowed_ips'])) {
					if (!is_array($rData['allowed_ips'])) {
						$rData['allowed_ips'] = [$rData['allowed_ips']];
					}

					$rUserArray['allowed_ips'] = json_encode($rData['allowed_ips']);
				} else {
					$rUserArray['allowed_ips'] = '[]';
				}
				if (isset($rData['is_isplock'])) {
					$rUserArray['is_isplock'] = 1;
				} else {
					$rUserArray['is_isplock'] = 0;
				}
				if (isset($rData['isp_clear']) && strlen($rData['isp_clear']) == 0) {
					$rUserArray['isp_desc'] = '';
					$rUserArray['as_number'] = null;
				}
			}

			if (filter_var($rData['mac'], FILTER_VALIDATE_MAC)) {
				if (isset($rData['edit'])) {
					$db->query('SELECT `device_id` FROM `enigma2_devices` WHERE mac = ? AND `device_id` <> ? LIMIT 1;', $rArray['mac'], $rData['edit']);
				} else {
					$db->query('SELECT `device_id` FROM `enigma2_devices` WHERE mac = ? LIMIT 1;', $rArray['mac']);
				}

				if (0 >= $db->num_rows()) {
					$rArray['mac'] = $rData['mac'];

					$rUserArray['pair_id'] = self::pairing($rData, $rUserArray, $rUnpair);

					// The price leaves the balance as it is stored now, before anything
					// is sold: a balance that no longer covers it sells nothing.
					$rUserArray = \XcVm\Domain\Bouquet\ResellerBouquetPolicy::apply($rUserArray, $rData, self::$rUserInfo, self::$rPermissions, $db, $rOriginalLine, !empty($rData['package']) ? ($rPackage ?? []) : []);
					if ($rUserArray === null) {
						return ['status' => STATUS_NO_BOUQUETS, 'error' => \XcVm\Core\Localization\Translator::get('renewal_no_bouquets'), 'data' => $rData];
					}
					$rUserArray = \XcVm\Domain\Stream\CategoryTemplateService::applyCustomData($rData, $rUserArray);

					if (isset($rPackage) && !UserCredits::debit(self::$rUserInfo['id'], $rCost)) {
						return ['status' => STATUS_INSUFFICIENT_CREDITS, 'data' => $rData];
					}

					// The line and its device row are stored together, or neither is.
					$rOwn = !$db->isInTransaction() && $db->beginTransaction();

					if (self::storeLine($rUserArray, $rExpDate, $rOriginalLine)) {
						$rInsertID = ($rUserArray['id'] ?? $db->last_insert_id());
						$rArray['user_id'] = $rInsertID;
						unset($rArray['user'], $rArray['paired']);
						if (!isset($rData['edit'])) {
							$rArray['token'] = '';
							$rArray['lversion'] = $rArray['token'];
							$rArray['cpu'] = $rArray['lversion'];
							$rArray['enigma_version'] = $rArray['cpu'];
							$rArray['local_ip'] = $rArray['enigma_version'];
						}
						$rPrepare = QueryHelper::prepareArray($rArray);
						$rQuery = 'REPLACE INTO `enigma2_devices`(' . $rPrepare['columns'] . ') VALUES(' . $rPrepare['placeholder'] . ');';
						if ($db->query($rQuery, ...$rPrepare['data'])) {
							$rInsertID = isset($rData['edit']) ? (int) $rData['edit'] : $db->last_insert_id();

							if ($rOwn) {
								$db->commit();
							}

							MagService::syncLineDevices($rArray['user_id']);
							SignalDispatcher::cache(intval(SERVER_ID), ['type' => 'update_line', 'id' => $rArray['user_id']], false, false, $db);
							self::logForcedCountryChange('enigma', $rInsertID, $rOriginalLine, $rUserArray);

							if (isset($rPackage)) {
								$rNewCredits = self::amount(UserCredits::balance(self::$rUserInfo['id']));

								// What the save did: made, a package bought for one there is, or edited.
								// A device row has no `id`, so every device save was logged as a new one,
								// and a line saved with its package unchanged as extended.
								$rType = !isset($rData['edit']) ? 'new' : (!empty($rData['package']) ? 'extend' : 'edit');

								$rData = EnigmaService::getById($rInsertID);
								$db->query("INSERT INTO `users_logs`(`owner`, `type`, `action`, `log_id`, `package_id`, `cost`, `credits_after`, `date`, `deleted_info`) VALUES(?, 'enigma', ?, ?, ?, ?, ?, ?, ?);", self::$rUserInfo['id'], $rType, $rInsertID, $rPackage['id'], $rCost, $rNewCredits, time(), json_encode($rData));
							} else {
								$db->query("INSERT INTO `users_logs`(`owner`, `type`, `action`, `log_id`, `package_id`, `cost`, `credits_after`, `date`, `deleted_info`) VALUES(?, 'enigma', ?, ?, null, ?, ?, ?, ?);", self::$rUserInfo['id'], 'edit', $rInsertID, 0, self::$rUserInfo['credits'], time(), json_encode($rData));
							}

							return ['status' => STATUS_SUCCESS, 'data' => ['insert_id' => $rInsertID]];
						}
						if (!isset($rData['edit'])) {
							$db->query('DELETE FROM `lines` WHERE `id` = ?;', $rInsertID);
						}
					}

					if ($rOwn) {
						$db->rollback();
					}

					// Nothing was sold: the price goes back.
					if (isset($rPackage)) {
						UserCredits::credit(self::$rUserInfo['id'], $rCost);
					}

					return ['status' => STATUS_FAILURE, 'data' => $rData];
				}

				return ['status' => STATUS_EXISTS_MAC, 'data' => $rData];
			}

			return ['status' => STATUS_INVALID_MAC, 'data' => $rData];
		}
		return false;
	}

	/**
	 * Create or update a sub-user on behalf of a reseller.
	 *
	 * @param array $rData Submitted user data.
	 * @return array|false Result status payload, or false on authorization/validation failure.
	 */
	public static function processUser(array $rData) {
		$db = self::db();
		$rData = self::processData('user', $rData);
		$rData += ['username' => '', 'password' => ''];

		if (self::$rPermissions['create_sub_resellers']) {
			if (isset($rData['edit'])) {
				$rArray = UserRepository::getRegisteredUserById($rData['edit']);

				if ($rArray && Authorization::check('user', $rArray['id'])) {
					if ($rArray['id'] == self::$rUserInfo['id']) {
						return false;
					}
				} else {
					return false;
				}
			} else {
				$rArray = QueryHelper::verifyPostTable('users', $rData);
				$rArray['date_registered'] = time();
				unset($rArray['id']);
			}

			// An administrator's account is not a reseller's to change, nor an
			// administrator group one it gives a user (GroupService::reservedGroups).
			// The reseller's own group, unless it is an administrator group, is not
			// reserved: the groups are read only when another one is involved.
			$rGroups = array_map('intval', self::$rPermissions['subresellers']);
			$rOthers = array_merge($rGroups, (isset($rArray['id']) ? [intval($rArray['member_group_id'])] : []));

			if (empty(self::$rPermissions['is_admin'])) {
				$rOthers = array_diff($rOthers, [intval(self::$rUserInfo['member_group_id'])]);
			}

			$rReserved = (0 < count($rOthers) ? GroupService::reservedGroups() : []);

			if (isset($rArray['id']) && in_array(intval($rArray['member_group_id']), $rReserved)) {
				return false;
			}

			// Groups there are: one deleted before its id left the list is none.
			$rGroups = array_values(array_intersect(array_diff($rGroups, $rReserved), array_keys(GroupService::getAll())));

			if (!self::$rPermissions['allow_change_username']) {
				if (isset($rArray['id'])) {
					$rData['username'] = $rArray['username'];
				} else {
					$rData['username'] = AdminHelpers::generateString((10 < self::$rPermissions['minimum_username_length'] ? self::$rPermissions['minimum_username_length'] : 10));
				}
			}

			if (!self::$rPermissions['allow_change_password']) {
				if (isset($rArray['id'])) {
					$rData['password'] = '';
				} else {
					$rData['password'] = AdminHelpers::generateString((10 < self::$rPermissions['minimum_password_length'] ? self::$rPermissions['minimum_password_length'] : 10));
				}
			}

			if (strlen($rData['username']) >= self::$rPermissions['minimum_username_length'] || (isset($rData['edit']) && strlen($rData['username']) == 0)) {
				if (strlen($rData['password']) >= self::$rPermissions['minimum_password_length'] || (isset($rData['edit']) && strlen($rData['password']) == 0)) {
					// An edit that sends no name keeps the one the user has.
					if (isset($rArray['id']) && strlen($rData['username']) == 0) {
						$rData['username'] = $rArray['username'];
					}

					// The name that will be stored is the one no other user may have.
					if (!QueryHelper::checkExists('users', 'username', $rData['username'], 'id', $rData['edit'] ?? null)) {
						$rArray['username'] = $rData['username'];

						if ((string) $rData['password'] !== '') {
							$rArray['password'] = Authenticator::hashPassword($rData['password']);
						}

						if (isset($rData['owner_id']) && 0 < count(self::$rPermissions['all_reports']) && in_array(intval($rData['owner_id']), self::$rPermissions['all_reports']) && (!isset($rArray['id']) || $rArray['id'] != $rData['owner_id'])) {
							$rArray['owner_id'] = intval($rData['owner_id']);
						} elseif (isset($rData['owner_id']) || !isset($rArray['id'])) {
							$rArray['owner_id'] = self::$rUserInfo['id'];
						}

						if (!isset($rData['edit'])) {
							$rCost = self::amount(self::$rPermissions['create_sub_resellers_price']);
							if (self::$rUserInfo['credits'] - $rCost < 0) {
								return ['status' => STATUS_INSUFFICIENT_CREDITS, 'data' => $rData];
							}
						}

						if (isset($rData['member_group_id']) && in_array($rData['member_group_id'], $rGroups)) {
							$rArray['member_group_id'] = $rData['member_group_id'];
						} else {
							if (0 < count($rGroups)) {
								$rArray['member_group_id'] = $rGroups[0];
							} else {
								return ['status' => STATUS_INVALID_SUBRESELLER, 'data' => $rData];
							}
						}

						foreach (['email', 'reseller_dns', 'notes'] as $rField) {
							if (array_key_exists($rField, $rData)) {
								$rArray[$rField] = $rData[$rField];
							}
						}

						// The price leaves the balance as it is stored now, before anything
						// is sold: a balance that no longer covers it sells nothing.
						if (isset($rCost) && !UserCredits::debit(self::$rUserInfo['id'], $rCost)) {
							return ['status' => STATUS_INSUFFICIENT_CREDITS, 'data' => $rData];
						}

						if (isset($rArray['id'])) {
							// An edit leaves the user's balance to the statements that move
							// credits: it is not written back from the copy read above.
							$rPrepare = QueryHelper::prepareArray(array_diff_key($rArray, ['id' => 0, 'credits' => 0]));
							$rQuery = 'UPDATE `users` SET ' . $rPrepare['update'] . ' WHERE `id` = ?;';
							$rPrepare['data'][] = $rArray['id'];
						} else {
							$rPrepare = QueryHelper::prepareArray($rArray);
							$rQuery = 'INSERT INTO `users`(' . $rPrepare['columns'] . ') VALUES(' . $rPrepare['placeholder'] . ');';
						}

						if ($db->query($rQuery, ...$rPrepare['data'])) {
							$rInsertID = ($rArray['id'] ?? $db->last_insert_id());
							$rData = UserRepository::getRegisteredUserById($rInsertID);

							if (isset($rCost)) {
								$rNewCredits = self::amount(UserCredits::balance(self::$rUserInfo['id']));
								$db->query("INSERT INTO `users_logs`(`owner`, `type`, `action`, `log_id`, `package_id`, `cost`, `credits_after`, `date`, `deleted_info`) VALUES(?, 'user', ?, ?, null, ?, ?, ?, ?);", self::$rUserInfo['id'], 'new', $rInsertID, $rCost, $rNewCredits, time(), json_encode($rData));
							} else {
								$db->query("INSERT INTO `users_logs`(`owner`, `type`, `action`, `log_id`, `package_id`, `cost`, `credits_after`, `date`, `deleted_info`) VALUES(?, 'user', ?, ?, null, ?, ?, ?, ?);", self::$rUserInfo['id'], 'edit', $rInsertID, 0, self::$rUserInfo['credits'], time(), json_encode($rData));
							}

							return ['status' => STATUS_SUCCESS, 'data' => ['insert_id' => $rInsertID]];
						}

						// Nothing was sold: the price goes back.
						if (isset($rCost)) {
							UserCredits::credit(self::$rUserInfo['id'], $rCost);
						}

						return ['status' => STATUS_FAILURE, 'data' => $rData];
					}

					return ['status' => STATUS_EXISTS_USERNAME, 'data' => $rData];
				}

				return ['status' => STATUS_INVALID_PASSWORD, 'data' => $rData];
			}

			return ['status' => STATUS_INVALID_USERNAME, 'data' => $rData];
		}

		return false;
	}

	/**
	 * Submit a support ticket on behalf of a reseller.
	 *
	 * @param array $rData Ticket payload.
	 * @return array|false Result status payload, or false on authorization failure.
	 */
	public static function submitTicket(array $rData) {
		$db = self::db();
		$rData = self::processData('ticket', $rData);

		if (isset($rData['edit'])) {
			$rArray = TicketRepository::getById($rData['edit']);

			if (!$rArray || !Authorization::check('user', $rArray['member_id'])) {
				return false;
			}
		} else {
			$rArray = QueryHelper::verifyPostTable('tickets', $rData);
			unset($rArray['id']);
		}

		if ((strlen($rData['title']) != 0 || isset($rData['respond'])) && strlen($rData['message']) != 0) {
			$rArray['member_id'] = self::$rUserInfo['id'];

			if (!isset($rData['respond'])) {
				$rArray['title'] = $rData['title'];
				$rArray['status'] = 1;
				$rArray['admin_read'] = 0;
				$rArray['user_read'] = 0;
				$rPrepare = QueryHelper::prepareArray($rArray);
				$rQuery = 'REPLACE INTO `tickets`(' . $rPrepare['columns'] . ') VALUES(' . $rPrepare['placeholder'] . ');';

				if ($db->query($rQuery, ...$rPrepare['data'])) {
					$rInsertID = $db->last_insert_id();
					$db->query('INSERT INTO `tickets_replies`(`ticket_id`, `admin_reply`, `message`, `date`) VALUES(?, 0, ?, ?);', $rInsertID, $rData['message'], time());

					return ['status' => STATUS_SUCCESS, 'data' => ['insert_id' => $rInsertID]];
				}

				return ['status' => STATUS_FAILURE, 'data' => $rData];
			}

			$rTicket = TicketRepository::getById($rData['respond']);

			// A reseller answers its own tickets, or — as their admin — tickets of
			// users in its tree. Any other id used to take the reply too, filed as an
			// admin answer on another reseller's (or an admin's) ticket.
			if ($rTicket && intval(self::$rUserInfo['id']) != intval($rTicket['member_id']) && !Authorization::check('user', $rTicket['member_id'])) {
				return ['status' => STATUS_FAILURE, 'data' => $rData];
			}

			if ($rTicket) {
				if (intval(self::$rUserInfo['id']) == intval($rTicket['member_id'])) {
					$db->query('UPDATE `tickets` SET `admin_read` = 0, `user_read` = 1 WHERE `id` = ?;', $rData['respond']);
					$db->query('INSERT INTO `tickets_replies`(`ticket_id`, `admin_reply`, `message`, `date`) VALUES(?, 0, ?, ?);', $rData['respond'], $rData['message'], time());
				} else {
					$db->query('UPDATE `tickets` SET `admin_read` = 0, `user_read` = 0 WHERE `id` = ?;', $rData['respond']);
					$db->query('INSERT INTO `tickets_replies`(`ticket_id`, `admin_reply`, `message`, `date`) VALUES(?, 1, ?, ?);', $rData['respond'], $rData['message'], time());
				}

				return ['status' => STATUS_SUCCESS, 'data' => ['insert_id' => $rData['respond']]];
			}

			return ['status' => STATUS_FAILURE, 'data' => $rData];
		}

		return ['status' => STATUS_INVALID_DATA, 'data' => $rData];
	}

	/**
	 * Create or update a line on behalf of a reseller.
	 *
	 * @param array $rData Submitted line data.
	 * @return array|false Result status payload, or false on authorization/validation failure.
	 */
	public static function processLine(array $rData) {
		return self::holdingTrials($rData, static fn() => self::saveLine($rData));
	}

	/**
	 * The save of processLine().
	 *
	 * @param array $rData Submitted line data.
	 * @return array|false Result status payload, or false on authorization/validation failure.
	 */
	private static function saveLine(array $rData) {
		$db = self::db();
		$rData = self::processData('line', $rData);
		$rData += ['username' => '', 'password' => ''];

		if (self::$rPermissions['create_line']) {
			if (isset($rData['edit'])) {
				$rArray = UserRepository::getLineById($rData['edit']);

				if (!$rArray || !Authorization::check('line', $rArray['id'])) {
					return false;
				}
				$rOrigCredentials = ['username' => $rArray['username'], 'password' => $rArray['password']];
			} else {
				$rArray = QueryHelper::verifyPostTable('lines', $rData);
				$rArray['created_at'] = time();
				unset($rArray['id']);
				$rOrigCredentials = ['username' => '', 'password' => ''];
			}

			$rArray['is_mag'] = 0;
			$rArray['is_e2'] = 0;
			$rExpDate = $rArray['exp_date'] ?? null;
			$rOriginalLine = $rArray;
			$rGenTrials = LineService::canGenerateTrials(self::$rUserInfo['id']);

			if (!empty($rData['package'])) {
				$rPackage = PackageService::getById($rData['package']);

				if ($rPackage['is_line']) {
					if (0 < intval($rArray['package_id']) && $rPackage['check_compatible']) {
						$rCompatible = PackageService::checkCompatible($rArray['package_id'], $rPackage['id']);
					} else {
						$rCompatible = true;
					}

					// A trial is made from a package that offers trials, and a subscription
					// is bought from a package that sells them.
					if ($rPackage && in_array((int) self::$rUserInfo['member_group_id'], PackageService::groupIds($rPackage['groups'] ?? null), true) && (empty($rData['trial']) ? $rPackage['is_official'] : $rPackage['is_trial'])) {
						if (!empty($rData['trial'])) {
							if ($rGenTrials) {
								$rCost = self::amount($rPackage['trial_credits']);
							} else {
								return ['status' => STATUS_NO_TRIALS, 'data' => $rData];
							}
						} else {
							$rOverride = json_decode(self::$rUserInfo['override_packages'], true);

							if (isset($rOverride[$rPackage['id']]['official_credits']) && (string) $rOverride[$rPackage['id']]['official_credits'] !== '') {
								$rCost = self::amount($rOverride[$rPackage['id']]['official_credits']);
							} else {
								$rCost = self::amount($rPackage['official_credits']);
							}
						}

						if ($rCost <= self::amount(self::$rUserInfo['credits'])) {
							if (!empty($rData['trial'])) {
								$rArray['exp_date'] = strtotime('+' . intval($rPackage['trial_duration']) . ' ' . $rPackage['trial_duration_in']);
								$rArray['is_trial'] = 1;
							} else {
								if (isset($rArray['id']) && $rCompatible) {
									if (time() <= $rArray['exp_date']) {
										$rArray['exp_date'] = strtotime('+' . intval($rPackage['official_duration']) . ' ' . $rPackage['official_duration_in'], intval($rArray['exp_date']));
									} else {
										$rArray['exp_date'] = strtotime('+' . intval($rPackage['official_duration']) . ' ' . $rPackage['official_duration_in']);
									}
								} else {
									$rArray['exp_date'] = strtotime('+' . intval($rPackage['official_duration']) . ' ' . $rPackage['official_duration_in']);
								}

								$rArray['is_trial'] = 0;
							}

							$rBouquets = array_values(json_decode($rPackage['bouquets'], true));

							if (self::$rPermissions['allow_change_bouquets'] && 0 < count($rData['bouquets_selected'] ?? [])) {
								$rNewBouquets = [];
								foreach ($rData['bouquets_selected'] as $rBouquetID) {
									if (in_array($rBouquetID, $rBouquets)) {
										$rNewBouquets[] = $rBouquetID;
									}
								}
								if (0 < count($rNewBouquets)) {
									$rBouquets = $rNewBouquets;
								}
							}

							$rArray['bouquet'] = AdminHelpers::sortArrayByArray($rBouquets, array_keys(BouquetService::getOrder()));
							$rArray['bouquet'] = '[' . implode(',', array_map('intval', $rArray['bouquet'])) . ']';
							$rArray['max_connections'] = $rPackage['max_connections'];
							$rArray['is_restreamer'] = $rPackage['is_restreamer'];
							$rArray['force_server_id'] = $rPackage['force_server_id'];
							$rArray['is_isplock'] = $rPackage['is_isplock'];
							$rArray['package_id'] = $rPackage['id'];
						} else {
							return ['status' => STATUS_INSUFFICIENT_CREDITS, 'data' => $rData];
						}
					} else {
						return ['status' => STATUS_INVALID_PACKAGE, 'data' => $rData];
					}
				} else {
					return ['status' => STATUS_INVALID_TYPE, 'data' => $rData];
				}
			} else {
				if (!isset($rArray['id'])) {
					return ['status' => STATUS_INVALID_PACKAGE, 'data' => $rData];
				}

				if (isset($rData['edit']) && $rArray['package_id']) {
					$rPackage = PackageService::getById($rArray['package_id']);
					$rBouquets = array_values(json_decode($rPackage['bouquets'], true));
					if (self::$rPermissions['allow_change_bouquets'] && 0 < count($rData['bouquets_selected'] ?? [])) {
						$rNewBouquets = [];
						foreach ($rData['bouquets_selected'] as $rBouquetID) {
							if (in_array($rBouquetID, $rBouquets)) {
								$rNewBouquets[] = $rBouquetID;
							}
						}
						if (0 < count($rNewBouquets)) {
							$rBouquets = $rNewBouquets;
						}
					}
					$rArray['bouquet'] = AdminHelpers::sortArrayByArray($rBouquets, array_keys(BouquetService::getOrder()));
					$rArray['bouquet'] = '[' . implode(',', array_map('intval', $rArray['bouquet'])) . ']';
				}
			}

			if (array_key_exists('forced_country', $rData) || !empty($rPackage['forced_country'])
				|| (!empty($rOriginalLine['id']) && !empty($rData['package']) && (int) ($rOriginalLine['package_id'] ?? 0) !== (int) ($rPackage['id'] ?? 0))
			) {
				try {
					$rArray['forced_country'] = ForcedCountryPolicy::resolve($rPackage ?? [], self::$rUserInfo, $rData);
				} catch (\InvalidArgumentException) {
					return ['status' => STATUS_INVALID_INPUT, 'data' => $rData];
				}
			}

			foreach (['contact', 'reseller_notes'] as $rField) {
				if (array_key_exists($rField, $rData)) {
					$rArray[$rField] = $rData[$rField];
				}
			}
			// The subscriber's Telegram username for the expiry reminders, kept when not sent.
			if (array_key_exists('telegram', $rData)) {
				$rArray['telegram'] = trim((string) $rData['telegram']);
			}
			$rOwner = $rData['member_id'] ?? null;

			// A trial is held by the reseller that makes it and stays with its
			// holder: the trial allowance counts the trials a reseller holds.
			if (!empty($rArray['is_trial'])) {
				$rOwner = (isset($rArray['id']) ? $rArray['member_id'] : self::$rUserInfo['id']);
			}

			if (Authorization::check('user', $rOwner)) {
				$rArray['member_id'] = $rOwner;
			} else {
				$rArray['member_id'] = self::$rUserInfo['id'];
			}

			if (!self::$rPermissions['allow_change_username']) {
				if (isset($rArray['id'])) {
					$rData['username'] = $rArray['username'];
				} else {
					$rData['username'] = '';
				}
			}

			if (!self::$rPermissions['allow_change_password']) {
				if (isset($rArray['id'])) {
					$rData['password'] = $rArray['password'];
				} else {
					$rData['password'] = '';
				}
			}

			if (strlen($rData['username']) == 0) {
				if (!isset($rData['edit'])) {
					$rData['username'] = AdminHelpers::generateString((10 < self::$rPermissions['minimum_username_length'] ? self::$rPermissions['minimum_username_length'] : 10));
				} else {
					$rData['username'] = $rArray['username'];
				}
			} else {
				if (strlen($rData['username']) < self::$rPermissions['minimum_username_length']) {
					if (!isset($rData['edit']) || $rData['username'] != $rOrigCredentials['username']) {
						return ['status' => STATUS_INVALID_USERNAME, 'data' => $rData];
					}
				}
			}

			if (strlen($rData['password']) == 0) {
				if (!isset($rData['edit'])) {
					$rData['password'] = AdminHelpers::generateString((10 < self::$rPermissions['minimum_password_length'] ? self::$rPermissions['minimum_password_length'] : 10));
				} else {
					$rData['password'] = $rArray['password'];
				}
			} else {
				if (strlen($rData['password']) < self::$rPermissions['minimum_password_length']) {
					if (!isset($rData['edit']) || $rData['password'] != $rOrigCredentials['password']) {
						return ['status' => STATUS_INVALID_PASSWORD, 'data' => $rData];
					}
				}
			}

			// Neither holds the separator of the line's playback addresses; a
			// line keeps the value it has until it is changed.
			if (!LineService::credentialAllowed($rData['username'], $rOrigCredentials['username'])) {
				return ['status' => STATUS_INVALID_USERNAME, 'data' => $rData];
			}

			if (!LineService::credentialAllowed($rData['password'], $rOrigCredentials['password'])) {
				return ['status' => STATUS_INVALID_PASSWORD, 'data' => $rData];
			}

			if (!empty($rData['username'])) {
				$rArray['username'] = $rData['username'];
			}

			if (!empty($rData['password'])) {
				$rArray['password'] = $rData['password'];
			}

			if (!QueryHelper::checkExists('lines', 'username', $rArray['username'], 'id', $rData['edit'] ?? null)) {
				if (self::$rPermissions['allow_restrictions']) {
					if (isset($rData['allowed_ips'])) {
						if (!is_array($rData['allowed_ips'])) {
							$rData['allowed_ips'] = [$rData['allowed_ips']];
						}

						$rArray['allowed_ips'] = json_encode($rData['allowed_ips']);
					} else {
						$rArray['allowed_ips'] = '[]';
					}
					if (isset($rData['allowed_ua'])) {
						if (!is_array($rData['allowed_ua'])) {
							$rData['allowed_ua'] = [$rData['allowed_ua']];
						}

						$rArray['allowed_ua'] = json_encode($rData['allowed_ua']);
					} else {
						$rArray['allowed_ua'] = '[]';
					}
					if (isset($rData['bypass_ua'])) {
						$rArray['bypass_ua'] = 1;
					} else {
						$rArray['bypass_ua'] = 0;
					}
					if (isset($rData['is_isplock'])) {
						$rArray['is_isplock'] = 1;
					} else {
						$rArray['is_isplock'] = 0;
					}
					if (isset($rData['isp_clear']) && strlen($rData['isp_clear']) == 0) {
						$rArray['isp_desc'] = '';
						$rArray['as_number'] = null;
					}
				}

				if (isset($rPackage)) {
					$rOutputs = [];
					$rAccessOutput = json_decode($rPackage['output_formats'], true) ?: [];
					foreach ($rAccessOutput as $rOutputID) {
						$rOutputs[] = $rOutputID;
					}
					$rArray['allowed_outputs'] = '[' . implode(',', array_map('intval', $rOutputs)) . ']';
				}

				if (isset($rData['category_template_id'])) {
					if ($rData['category_template_id'] === '0' || $rData['category_template_id'] === 'none') {
						$rArray['custom_data'] = null;
					} elseif (intval($rData['category_template_id']) > 0) {
						$customDataObj = \XcVm\Domain\Stream\CategoryTemplateService::buildCustomData(intval($rData['category_template_id']));
						$rArray['custom_data'] = json_encode($customDataObj, JSON_UNESCAPED_UNICODE);
					}
				} elseif (isset($rData['custom_data'])) {
					$rArray['custom_data'] = ((string) $rData['custom_data'] !== '')
						? (is_array($rData['custom_data']) ? json_encode($rData['custom_data'], JSON_UNESCAPED_UNICODE) : $rData['custom_data'])
						: null;
				}

				// $rCost is only set on the charge paths above (package accepted for
				// this reseller group); on edits / non-charge paths it stays unset and
				// nothing is charged. The price leaves the balance as it is stored
				// now, before anything is sold: a balance that no longer covers it
				// sells nothing.
				$rArray = \XcVm\Domain\Bouquet\ResellerBouquetPolicy::apply($rArray, $rData, self::$rUserInfo, self::$rPermissions, $db, $rOriginalLine, !empty($rData['package']) ? ($rPackage ?? []) : []);
				if ($rArray === null) {
					return ['status' => STATUS_NO_BOUQUETS, 'error' => \XcVm\Core\Localization\Translator::get('renewal_no_bouquets'), 'data' => $rData];
				}

				if (isset($rPackage) && !UserCredits::debit(self::$rUserInfo['id'], $rCost ?? 0)) {
					return ['status' => STATUS_INSUFFICIENT_CREDITS, 'data' => $rData];
				}

				if (($rInsertID = self::storeLineWithRefresh($rArray, $rExpDate, $rOriginalLine)) !== null) {
					MagService::syncLineDevices($rInsertID);
					self::logForcedCountryChange('line', $rInsertID, $rOriginalLine, $rArray);

					if (isset($rPackage)) {
						$rNewCredits = self::amount(UserCredits::balance(self::$rUserInfo['id']));

						// What the save did: made, a package bought for one there is, or edited.
						// A device row has no `id`, so every device save was logged as a new one,
						// and a line saved with its package unchanged as extended.
						$rType = !isset($rData['edit']) ? 'new' : (!empty($rData['package']) ? 'extend' : 'edit');

						$rData = UserRepository::getLineById($rInsertID);
						$db->query("INSERT INTO `users_logs`(`owner`, `type`, `action`, `log_id`, `package_id`, `cost`, `credits_after`, `date`, `deleted_info`) VALUES(?, 'line', ?, ?, ?, ?, ?, ?, ?);", self::$rUserInfo['id'], $rType, $rInsertID, $rPackage['id'], $rCost ?? 0, $rNewCredits, time(), json_encode($rData));
					} else {
						$db->query("INSERT INTO `users_logs`(`owner`, `type`, `action`, `log_id`, `package_id`, `cost`, `credits_after`, `date`, `deleted_info`) VALUES(?, 'line', ?, ?, null, ?, ?, ?, ?);", self::$rUserInfo['id'], 'edit', $rInsertID, 0, self::$rUserInfo['credits'], time(), json_encode($rData));
					}

					return ['status' => STATUS_SUCCESS, 'data' => ['insert_id' => $rInsertID]];
				}

				// Nothing was sold: the price goes back.
				if (isset($rPackage)) {
					UserCredits::credit(self::$rUserInfo['id'], $rCost ?? 0);
				}

				return ['status' => STATUS_FAILURE, 'data' => $rData];
			}

			return ['status' => STATUS_EXISTS_USERNAME, 'data' => $rData];
		}

		return false;
	}

	/**
	 * An amount of credits as it is charged and logged: a price or a balance
	 * at the four decimals a balance is kept at (UserCredits). A whole amount
	 * is the integer it has always been.
	 *
	 * @param mixed $rStored The amount as a column or a stored override gives it.
	 * @return int|float
	 */
	public static function amount(mixed $rStored): int|float {
		$rAmount = round(floatval($rStored), 4);

		return ($rAmount == intval($rAmount) ? intval($rAmount) : $rAmount);
	}

	/**
	 * Run the save of a line or a device. A trial is counted against the
	 * reseller's allowance and then stored: the reseller's trials are held from
	 * the count to the save, so that of two requests at once the later one
	 * counts the trial the earlier one made.
	 *
	 * @param array    $rData Request payload.
	 * @param \Closure $rSave The save.
	 * @return array|false What the save answers.
	 */
	private static function holdingTrials(array $rData, \Closure $rSave) {
		if (empty($rData['trial']) || isset($rData['edit'])) {
			return $rSave();
		}

		$rUserID = intval(self::$rUserInfo['id'] ?? 0);
		LineService::lockTrials($rUserID);

		try {
			return $rSave();
		} finally {
			LineService::unlockTrials($rUserID);
		}
	}

	/** Commit MAIN's line and its refresh job together, before device synchronization. */
	private static function storeLineWithRefresh(array $line, mixed $expiry, array $original): ?int {
		$db = self::db();
		if (!SettingsManager::get('enable_cache')) {
			return self::storeLine($line, $expiry, $original) ? (int) ($line['id'] ?? $db->last_insert_id()) : null;
		}
		$own = !$db->isInTransaction();
		if (!($own ? $db->beginTransaction() : $db->query('SAVEPOINT xcvm_reseller_line;'))) {
			return null;
		}
		$committed = false;
		try {
			if (!self::storeLine($line, $expiry, $original)) {
				return null;
			}
			$id = (int) ($line['id'] ?? $db->last_insert_id());
			// Never coalesce with a job a worker may already be processing from
			// before this commit. The new job must remain for its next read.
			if (!SignalDispatcher::cache((int) SERVER_ID, ['type' => 'update_line', 'id' => $id], false, false, $db)) {
				return null;
			}
			$committed = (bool) ($own ? $db->commit() : $db->query('RELEASE SAVEPOINT xcvm_reseller_line;'));
			return $committed ? $id : null;
		} catch (\Throwable $error) {
			return null;
		} finally {
			if (!$committed) {
				if ($own) {
					$db->rollback();
				} else {
					$db->query('ROLLBACK TO SAVEPOINT xcvm_reseller_line;');
					$db->query('RELEASE SAVEPOINT xcvm_reseller_line;');
				}
			}
		}
	}

	/**
	 * Store a line. A change to an existing line is written over the line as
	 * this request read it, and one that moves the expiry was priced on the
	 * expiry it read: it is stored only while the line still has that expiry.
	 * When another request has moved it since, nothing is stored and nothing
	 * is sold, and the term the other request sold stays on the line.
	 *
	 * @param array $rLine    The line to store.
	 * @param mixed $rExpDate The expiry this request read from the line.
	 * @return bool False when the line was not stored.
	 */
	private static function storeLine(array $rLine, mixed $rExpDate, array $original = []): bool {
		$db = self::db();
		$rPrepare = QueryHelper::prepareArray($rLine);

		if (!isset($rLine['id'])) {
			return $db->query('REPLACE INTO `lines`(' . $rPrepare['columns'] . ') VALUES(' . $rPrepare['placeholder'] . ');', ...$rPrepare['data']);
		}

		// Compare the bouquet state that this request read, as well as the priced expiry.
		// A competing selection or order must not be overwritten.
		$where = '`id` = ? AND `exp_date` <=> ? AND `bouquet` <=> ? AND `bouquet_order_custom` <=> ?';
		$expected = [$rLine['id'], $rExpDate, $original['bouquet'] ?? null, $original['bouquet_order_custom'] ?? 0];
		if (!$db->query('UPDATE `lines` SET ' . $rPrepare['update'] . ' WHERE ' . $where . ';', ...array_merge($rPrepare['data'], $expected))) {
			return false;
		}
		return $db->num_rows() == 1 || ($db->query('SELECT `id` FROM `lines` WHERE ' . $where . ';', ...$expected) && $db->num_rows() == 1);
	}
}
