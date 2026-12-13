ALTER TABLE `settings`
  DROP COLUMN IF EXISTS `vod_imdb_enabled`,
  DROP COLUMN IF EXISTS `vod_subtitles_enabled`,
  DROP COLUMN IF EXISTS `vod_metadata_source`,
  DROP COLUMN IF EXISTS `vod_subtitle_providers`,
  DROP COLUMN IF EXISTS `vod_subtitle_languages`,
  DROP COLUMN IF EXISTS `vod_title_overrides`,
  DROP COLUMN IF EXISTS `vod_omdb_api_key`,
  DROP COLUMN IF EXISTS `vod_opensubtitles_api_key`,
  DROP COLUMN IF EXISTS `vod_subdl_api_key`,
  DROP COLUMN IF EXISTS `vod_titlovi_username`,
  DROP COLUMN IF EXISTS `vod_titlovi_password`;
