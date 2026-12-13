<?php

namespace XcVm\Domain\Vod\Cron;

use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Database\QueryHelper;
use XcVm\Core\Util\ImageUtils;
use XcVm\Core\Util\StreamUtils;
use XcVm\Domain\Vod\Catalog\SeriesService;
use XcVm\Domain\Vod\Import\VodItemImporter;
use XcVm\Domain\Vod\Metadata\TMDbService;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * TmdbCron
 *
 * Крон обработки очереди \TMDB (watch_refresh).
 *
 * Ответственность:
 *   - Обработка очереди watch_refresh (фильмы, сериалы, эпизоды)
 *   - Поиск совпадений в \TMDB API
 *   - Обновление метаданных в БД
 *
 * @package XC_VM_Domain_Vod
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

class TmdbCron {
	use DatabaseAware;

	/**
	 * Создать \TMDB-клиент с корректным языком.
	 *
	 * Приоритет: язык потока → глобальная настройка → без языка.
	 *
	 * @param string|null $streamLang Язык потока (tmdb_language)
	 */
	private static function createTmdbClient(?string $streamLang = null): \TMDB {
		if ((string) $streamLang !== '') {
			return new \TMDB(SettingsManager::getString('tmdb_api_key'), $streamLang);
		}
		if (SettingsManager::getString('tmdb_language') !== '') {
			return new \TMDB(SettingsManager::getString('tmdb_api_key'), SettingsManager::getString('tmdb_language'));
		}
		return new \TMDB(SettingsManager::getString('tmdb_api_key'));
	}

	/**
	 * Найти лучшее совпадение в \TMDB по названию.
	 *
	 * Выполняет поиск дважды: сначала с годом, затем без.
	 * Возвращает \TMDB ID или 0.
	 *
	 * @param \TMDB        $tmdb       Инстанс клиента
	 * @param string      $title      Основной заголовок
	 * @param string|null $altTitle    Альтернативный заголовок
	 * @param string|null $year       Год выпуска
	 * @param string      $searchType 'movie' или 'tv'
	 * @return int \TMDB ID (0 — не найден)
	 */
	private static function findBestMatch(\TMDB $tmdb, string $title, ?string $altTitle, ?string $year, string $searchType = 'movie'): int {
		$rMatch = null;
		$rMatches = [];
		$rPercentageMatch = SettingsManager::getInt('percentage_match');

		foreach (range(0, 1) as $rIgnoreYear) {
			if ($rIgnoreYear) {
				if ($year) {
					$year = null;
				} else {
					break;
				}
			}

			$rResults = ($searchType === 'movie')
				? $tmdb->searchMovie($title, $year)
				: $tmdb->searchTVShow($title, $year);

			foreach ($rResults as $rResultArr) {
				$rPercentage = 0;
				$rPercentageAlt = 0;
				$rResultName = (string) ($rResultArr->get('title') ?: $rResultArr->get('name'));

				similar_text(
					strtoupper($title),
					strtoupper($rResultName),
					$rPercentage
				);

				if ($altTitle) {
					similar_text(
						strtoupper($altTitle),
						strtoupper($rResultName),
						$rPercentageAlt
					);
				}

				if ($rPercentageMatch <= $rPercentage
					|| $rPercentageMatch <= $rPercentageAlt
				) {
					if (!$year || in_array(
						intval(substr((string) ($rResultArr->get('release_date') ?: $rResultArr->get('first_air_date')), 0, 4)),
						range(intval($year) - 1, intval($year) + 1)
					)
					) {
						if ($altTitle && strtolower($rResultName) == strtolower($altTitle)) {
							$rMatches = [['percentage' => 100, 'data' => $rResultArr]];
							break;
						}
						if (strtolower($rResultName) == strtolower($title) && !$altTitle) {
							$rMatches = [['percentage' => 100, 'data' => $rResultArr]];
							break;
						}
						$rMatches[] = ['percentage' => $rPercentage, 'data' => $rResultArr];
					}
				}
			}

			if (0 < count($rMatches)) {
				break;
			}
		}

		if (0 >= count($rMatches)) {
			return 0;
		}

		$rMax = max(array_column($rMatches, 'percentage'));
		$rKeys = array_filter(array_map(function ($rMatches) use ($rMax) {
			return ($rMatches['percentage'] == $rMax ? $rMatches['data'] : null);
		}, $rMatches));
		list($rMatch) = array_values($rKeys);

		return intval($rMatch->get('id'));
	}

	/**
	 * Обработать обновление фильма (type=1).
	 *
	 * Ищет в \TMDB по названию/файлу, загружает метаданные,
	 * обновляет streams и watch_refresh.
	 *
	 * @param array $row Строка из watch_refresh
	 */
	private static function processMovie(array $row): void {
		$db = self::db();

		$db->query('SELECT * FROM `streams` WHERE `id` = ?;', $row['stream_id']);
		if ($db->num_rows() != 1) {
			$db->query('UPDATE `watch_refresh` SET `status` = -2 WHERE `id` = ?;', $row['id']);
			return;
		}

		$rStream = $db->get_row();
		$rTMDB = self::createTmdbClient($rStream['tmdb_language']);

		/* --- Определяем \TMDB ID --- */
		if ($rStream['tmdb_id']) {
			$rTMDBID = $rStream['tmdb_id'];
		} else {
			if ((string) $rStream['movie_properties'] !== '') {
				$rTMDBID = intval(json_decode($rStream['movie_properties'], true)['tmdb_id'] ?? 0);
			} else {
				$rTMDBID = 0;
			}
		}

		/* --- Если \TMDB ID неизвестен — ищем --- */
		if ($rTMDBID == 0) {
			// A stream with no source has no file name to search by, and an empty
			// title is no search: its display name alone is tried.
			$rFilename = pathinfo(StreamUtils::firstSource($rStream['stream_source']))['filename'];
			foreach (array_filter([$rFilename, (string) $rStream['stream_display_name']], static fn(string $rTitle): bool => $rTitle !== '') as $rStreamTitle) {
				$rRelease = VodItemImporter::parserelease($rStreamTitle, (string) SettingsManager::get('parse_type'));
				$rTitle = VodItemImporter::releaseTitle($rRelease);

				$rAltTitle = null;
				if (isset($rRelease['group'])) {
					$rAltTitle = $rTitle . '-' . $rRelease['group'];
				} else {
					if (isset($rRelease['alternative_title'])) {
						$rAltTitle = $rTitle . ' - ' . $rRelease['alternative_title'];
					}
				}

				if (isset($rRelease['season'])) {
					$rTitle .= $rRelease['season'];
				}

				$rYear = $rRelease['year'] ?? null;
				if (!$rTitle) {
					$rTitle = $rStreamTitle;
				}

				$rTMDBID = self::findBestMatch($rTMDB, $rTitle ?? '', $rAltTitle, $rYear, 'movie');
				if ($rTMDBID > 0) {
					break;
				}
			}
		}

		/* --- Загружаем данные фильма --- */
		if (0 < $rTMDBID) {
			$rMovie = $rTMDB->getMovie($rTMDBID);
			$rMovieData = json_decode($rMovie->getJSON(), true);
			// The TMDb client turns an error answer (rate limit, 404, network) into an
			// empty object. Writing that back set the movie's name, year and metadata to
			// NULL, and the NULL title then broke player_api. Treat it as no match.
			if (empty($rMovieData['title'])) {
				$db->query('UPDATE `watch_refresh` SET `status` = -1 WHERE `id` = ?;', $row['id']);
				return;
			}
			$rMovieData['trailer'] = $rMovie->getTrailer();

			$rThumb = ($rMovieData['poster_path']
				? 'https://image.tmdb.org/t/p/w600_and_h900_bestv2' . $rMovieData['poster_path']
				: '');
			$rBG = ($rMovieData['backdrop_path']
				? 'https://image.tmdb.org/t/p/w1280' . $rMovieData['backdrop_path']
				: '');

			if (SettingsManager::getBool('download_images')) {
				if (!empty($rThumb)) {
					$rThumb = ImageUtils::downloadImage($rThumb, 2);
				}
				if (!empty($rBG)) {
					$rBG = ImageUtils::downloadImage($rBG);
				}
			}

			if ($rBG) {
				$rBG = [$rBG];
			}

			$rCast = [];
			foreach (($rMovieData['credits']['cast'] ?? []) as $rMember) {
				if (count($rCast) < 5) {
					$rCast[] = $rMember['name'];
				}
			}

			$rDirectors = [];
			foreach (($rMovieData['credits']['crew'] ?? []) as $rMember) {
				if (count($rDirectors) < 5 && ($rMember['department'] == 'Directing' || $rMember['known_for_department'] == 'Directing') && !in_array($rMember['name'], $rDirectors)) {
					$rDirectors[] = $rMember['name'];
				}
			}

			$rCountry = '';
			if (isset($rMovieData['production_countries'][0]['name'])) {
				$rCountry = $rMovieData['production_countries'][0]['name'];
			}

			$rGenres = [];
			foreach ($rMovieData['genres'] as $rGenre) {
				if (count($rGenres) < 3) {
					$rGenres[] = $rGenre['name'];
				}
			}

			$rSeconds = intval($rMovieData['runtime']) * 60;

			$rProperties = [
				'kinopoisk_url'        => 'https://www.themoviedb.org/movie/' . $rMovieData['id'],
				'tmdb_id'              => $rMovieData['id'],
				'name'                 => $rMovieData['title'],
				'o_name'               => $rMovieData['original_title'],
				'cover_big'            => $rThumb,
				'movie_image'          => $rThumb,
				'release_date'         => $rMovieData['release_date'],
				'episode_run_time'     => $rMovieData['runtime'],
				'youtube_trailer'      => $rMovieData['trailer'],
				'director'             => implode(', ', $rDirectors),
				'actors'               => implode(', ', $rCast),
				'cast'                 => implode(', ', $rCast),
				'description'          => $rMovieData['overview'],
				'plot'                 => $rMovieData['overview'],
				'age'                  => '',
				'mpaa_rating'          => '',
				'rating_count_kinopoisk' => 0,
				'country'              => $rCountry,
				'genre'                => implode(', ', $rGenres),
				'backdrop_path'        => $rBG,
				'duration_secs'        => $rSeconds,
				'duration'             => sprintf('%02d:%02d:%02d', $rSeconds / 3600, ($rSeconds / 60) % 60, $rSeconds % 60),
				'video'                => [],
				'audio'                => [],
				'bitrate'              => 0,
				'rating'               => $rMovieData['vote_average'],
			];

			$rTitle   = $rMovieData['title'];
			$rYear    = null;
			$rRating  = ($rMovieData['vote_average'] ?: 0);

			if ((string) $rMovieData['release_date'] !== '') {
				$rYear = intval(substr($rMovieData['release_date'], 0, 4));
			}

			$db->query('UPDATE `watch_refresh` SET `status` = 1 WHERE `id` = ?;', $row['id']);
			$db->query(
				'UPDATE `streams` SET `stream_display_name` = ?, `year` = ?, `movie_properties` = ?, `rating` = ? WHERE `id` = ?;',
				$rTitle,
				$rYear,
				json_encode($rProperties, JSON_UNESCAPED_UNICODE),
				$rRating,
				$row['stream_id']
			);
		} else {
			$db->query('UPDATE `watch_refresh` SET `status` = -1 WHERE `id` = ?;', $row['id']);
		}
	}

	/**
	 * Обработать обновление сериала (type=2).
	 *
	 * Ищет в \TMDB по названию, загружает метаданные шоу,
	 * обновляет streams_series и watch_refresh.
	 *
	 * @param array $row           Строка из watch_refresh
	 */
	private static function processSeries(array $row): void {
		$db = self::db();

		$db->query('SELECT * FROM `streams_series` WHERE `id` = ?;', $row['stream_id']);
		if ($db->num_rows() != 1) {
			$db->query('UPDATE `watch_refresh` SET `status` = -2 WHERE `id` = ?;', $row['id']);
			return;
		}

		$rStream = $db->get_row();
		$rTMDB = self::createTmdbClient($rStream['tmdb_language']);
		$rTMDBID = intval($rStream['tmdb_id']);

		/* --- Если \TMDB ID неизвестен — ищем --- */
		if ($rTMDBID == 0) {
			$rFilename = $rStream['title'];
			$rRelease = VodItemImporter::parserelease($rFilename, (string) SettingsManager::get('parse_type'));
			$rTitle = VodItemImporter::releaseTitle($rRelease);

			$rAltTitle = null;
			if (isset($rRelease['group'])) {
				$rAltTitle = $rTitle . '-' . $rRelease['group'];
			} else {
				if (isset($rRelease['alternative_title'])) {
					$rAltTitle = $rTitle . ' - ' . $rRelease['alternative_title'];
				}
			}

			$rYear = $rRelease['year'];
			if (!$rTitle) {
				$rTitle = $rFilename;
			}

			$rTMDBID = self::findBestMatch($rTMDB, $rTitle, $rAltTitle, $rYear, 'tv');
		}

		/* --- Загружаем данные шоу --- */
		if (0 < $rTMDBID) {
			$rShow = $rTMDB->getTVShow($rTMDBID);
			$rShowData = json_decode($rShow->getJSON(), true);
			// An error answer comes back empty (see processMovie): without an id,
			// getSeriesTrailer(int) threw and stopped the refresh run.
			if (empty($rShowData['id']) || empty($rShowData['name'])) {
				$db->query('UPDATE `watch_refresh` SET `status` = -1 WHERE `id` = ?;', $row['id']);
				return;
			}

			$rSeriesArray = $rStream;
			$rSeriesArray['title']           = $rShowData['name'];
			$rSeriesArray['tmdb_id']         = $rShowData['id'];
			$rSeriesArray['plot']            = $rShowData['overview'];
			$rSeriesArray['rating']          = $rShowData['vote_average'];
			$rSeriesArray['release_date']    = $rShowData['first_air_date'];
			$rSeriesArray['youtube_trailer'] = TMDbService::getSeriesTrailer($rShowData['id']);
			$rSeriesArray['cover']           = ($rShowData['poster_path']
				? 'https://image.tmdb.org/t/p/w600_and_h900_bestv2' . $rShowData['poster_path']
				: '');
			$rSeriesArray['cover_big']       = $rSeriesArray['cover'];
			$rSeriesArray['backdrop_path']   = [];

			$rBG = ($rShowData['backdrop_path']
				? 'https://image.tmdb.org/t/p/w1280' . $rShowData['backdrop_path']
				: '');

			if (SettingsManager::getBool('download_images')) {
				if (!empty($rSeriesArray['cover'])) {
					$rSeriesArray['cover'] = ImageUtils::downloadImage($rSeriesArray['cover'], 2);
				}
				if (!empty($rBG)) {
					$rBG = ImageUtils::downloadImage($rBG);
				}
			}

			if (!empty($rBG)) {
				$rSeriesArray['backdrop_path'][] = $rBG;
			}

			$rCast = [];
			foreach ($rShowData['credits']['cast'] as $rMember) {
				if (count($rCast) < 5) {
					$rCast[] = $rMember['name'];
				}
			}
			$rSeriesArray['cast'] = implode(', ', $rCast);

			$rDirectors = [];
			foreach ($rShowData['credits']['crew'] as $rMember) {
				if (count($rDirectors) < 5 && ($rMember['department'] == 'Directing' || $rMember['known_for_department'] == 'Directing') && !in_array($rMember['name'], $rDirectors)) {
					$rDirectors[] = $rMember['name'];
				}
			}
			$rSeriesArray['director'] = implode(', ', $rDirectors);

			$rGenres = [];
			foreach ($rShowData['genres'] as $rGenre) {
				if (count($rGenres) < 3) {
					$rGenres[] = $rGenre['name'];
				}
			}
			$rSeriesArray['genre'] = implode(', ', $rGenres);

			$rSeriesArray['episode_run_time'] = intval($rShowData['episode_run_time'][0]);

			$rPrepare = QueryHelper::prepareArray($rSeriesArray);
			$rQuery = 'REPLACE INTO `streams_series`(' . $rPrepare['columns'] . ') VALUES(' . $rPrepare['placeholder'] . ');';

			if ($db->query($rQuery, ...$rPrepare['data'])) {
				$rInsertID = $db->last_insert_id();
				SeriesService::updateFromTMDB(intval($rInsertID));
				$db->query('UPDATE `watch_refresh` SET `status` = 1 WHERE `id` = ?;', $row['id']);
			} else {
				$db->query('UPDATE `watch_refresh` SET `status` = -2 WHERE `id` = ?;', $row['id']);
			}
		} else {
			$db->query('UPDATE `watch_refresh` SET `status` = -1 WHERE `id` = ?;', $row['id']);
		}
	}

	/**
	 * Обработать обновление эпизода (type=3).
	 *
	 * Получает данные сезона/эпизода из \TMDB,
	 * обновляет streams, streams_episodes и watch_refresh.
	 *
	 * @param array $row           Строка из watch_refresh
	 * @param array &$updateSeries Массив ID сериалов для последующего updateSeries()
	 */
	private static function processEpisode(array $row, array &$updateSeries): void {
		$db = self::db();

		$db->query('SELECT * FROM `streams` WHERE `id` = ?;', $row['stream_id']);
		if ($db->num_rows() != 1) {
			$db->query('UPDATE `watch_refresh` SET `status` = -2 WHERE `id` = ?;', $row['id']);
			return;
		}
		$rStream = $db->get_row();

		$db->query('SELECT * FROM `streams_episodes` WHERE `stream_id` = ?;', $row['stream_id']);
		if ($db->num_rows() != 1) {
			$db->query('UPDATE `watch_refresh` SET `status` = -3 WHERE `id` = ?;', $row['id']);
			return;
		}
		$rSeriesEpisode = $db->get_row();

		$db->query('SELECT * FROM `streams_series` WHERE `id` = ?;', $rSeriesEpisode['series_id']);
		if ($db->num_rows() != 1) {
			$db->query('UPDATE `watch_refresh` SET `status` = -4 WHERE `id` = ?;', $row['id']);
			return;
		}
		$rSeries = $db->get_row();

		$rTMDB = self::createTmdbClient($rSeries['tmdb_language']);

		if (0 >= strlen($rSeries['tmdb_id'])) {
			$db->query('UPDATE `watch_refresh` SET `status` = -5 WHERE `id` = ?;', $row['id']);
			return;
		}

		$rShow = $rTMDB->getTVShow($rSeries['tmdb_id']);
		$rShowData = json_decode($rShow->getJSON(), true);

		if (!isset($rShowData['name'], $rShowData['id'])) {
			return;
		}

		$rFilename = pathinfo(StreamUtils::firstSource($rStream['stream_source']))['filename'];
		$rRelease = VodItemImporter::parserelease($rFilename, (string) SettingsManager::get('parse_type'));
		$rReleaseSeason = $rRelease['season'] ?? null;

		if (is_array($rRelease['episode'] ?? null)) {
			$rReleaseEpisode = $rRelease['episode'][0];
		} else {
			$rReleaseEpisode = $rRelease['episode'] ?? null;
		}

		if (!$rReleaseSeason || !$rReleaseEpisode) {
			$rReleaseSeason  = $rSeriesEpisode['season_num'];
			$rReleaseEpisode = $rSeriesEpisode['episode_num'];
		}

		if (is_array($rRelease['episode'] ?? null) && count($rRelease['episode']) == 2) {
			$rTitle = $rShowData['name'] . ' - S' . sprintf('%02d', intval($rReleaseSeason))
				. 'E' . sprintf('%02d', $rRelease['episode'][0])
				. '-' . sprintf('%02d', $rRelease['episode'][1]);
		} else {
			$rTitle = $rShowData['name'] . ' - S' . sprintf('%02d', intval($rReleaseSeason))
				. 'E' . sprintf('%02d', $rReleaseEpisode);
		}

		$rEpisodes = json_decode($rTMDB->getSeason($rShowData['id'], intval($rReleaseSeason))->getJSON(), true);
		if (!is_array($rEpisodes['episodes'] ?? null)) {
			return; // A missing season response must not complete the refresh queue item.
		}
		$rProperties = [];
		$rDownloadImages = SettingsManager::getBool('download_images');

		foreach ($rEpisodes['episodes'] as $rEpisode) {
			if (is_array($rEpisode) && isset($rEpisode['id'], $rEpisode['episode_number']) && intval($rEpisode['episode_number']) == $rReleaseEpisode) {
				$rImage = null;
				if ((string) ($rEpisode['still_path'] ?? '') !== '') {
					$rImage = 'https://image.tmdb.org/t/p/w1280' . $rEpisode['still_path'];
					if ($rDownloadImages) {
						$rImage = ImageUtils::downloadImage($rImage, 5);
					}
				}
				if ((string) ($rEpisode['name'] ?? '') !== '') {
					$rTitle .= ' - ' . $rEpisode['name'];
				}
				$rSeconds = intval($rShowData['episode_run_time'][0] ?? 0) * 60;
				$rProperties = [
					'tmdb_id'       => $rEpisode['id'],
					'release_date'  => $rEpisode['air_date'] ?? '',
					'plot'          => $rEpisode['overview'] ?? '',
					'duration_secs' => $rSeconds,
					'duration'      => sprintf('%02d:%02d:%02d', $rSeconds / 3600, ($rSeconds / 60) % 60, $rSeconds % 60),
					'movie_image'   => $rImage,
					'video'         => [],
					'audio'         => [],
					'bitrate'       => 0,
					'rating'        => $rEpisode['vote_average'] ?? 0,
					'season'        => $rReleaseSeason,
				];
				if ($rImage === null) {
					unset($rProperties['movie_image']);
				}
				break;
			}
		}
		if ($rProperties === []) {
			return;
		}

		$db->query('UPDATE `watch_refresh` SET `status` = 1 WHERE `id` = ?;', $row['id']);
		$db->query(
			'UPDATE `streams` SET `stream_display_name` = ?, `movie_properties` = ? WHERE `id` = ?;',
			$rTitle,
			json_encode($rProperties, JSON_UNESCAPED_UNICODE),
			$row['stream_id']
		);
		$db->query(
			'UPDATE `streams_episodes` SET `season_num` = ?, `episode_num` = ? WHERE `stream_id` = ?;',
			$rReleaseSeason,
			$rReleaseEpisode,
			$row['stream_id']
		);

		if (!in_array($rSeries['id'], $updateSeries)) {
			$updateSeries[] = $rSeries['id'];
		}
	}

	/**
	 * Основная точка входа — обработка всей очереди watch_refresh.
	 *
	 * Подключает библиотеки \TMDB, выбирает записи из очереди
	 * и делегирует обработку по типу.
	 */
	public static function run(): void {
		$db = self::db();

		TMDbService::requireLibrary();

		$rUpdateSeries = [];

		$db->query('SELECT `id`, `type`, `stream_id` FROM `watch_refresh` WHERE `status` = 0 ORDER BY `stream_id` ASC;');

		foreach ($db->get_rows() as $rRow) {
			if ($rRow['type'] == 1) {
				self::processMovie($rRow);
			} elseif ($rRow['type'] == 2) {
				self::processSeries($rRow);
			} elseif ($rRow['type'] == 3) {
				self::processEpisode($rRow, $rUpdateSeries);
			} else {
				/* type=4 — запрос на updateSeries */
				if (!in_array($rRow['stream_id'], $rUpdateSeries)) {
					$db->query('UPDATE `watch_refresh` SET `status` = 1 WHERE `id` = ?;', $rRow['id']);
					$rUpdateSeries[] = intval($rRow['stream_id']);
				}
			}
		}

		foreach ($rUpdateSeries as $rSeriesID) {
			SeriesService::updateFromTMDB(intval($rSeriesID));
		}
	}
}
