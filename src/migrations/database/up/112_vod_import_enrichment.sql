-- Shared VOD metadata/subtitle settings. All network enrichment is opt-in.
ALTER TABLE `settings`
  ADD COLUMN IF NOT EXISTS `vod_imdb_enabled` tinyint(1) NOT NULL DEFAULT '0',
  ADD COLUMN IF NOT EXISTS `vod_subtitles_enabled` tinyint(1) NOT NULL DEFAULT '0',
  ADD COLUMN IF NOT EXISTS `vod_metadata_source` varchar(32) NOT NULL DEFAULT 'tmdb_imdb',
  ADD COLUMN IF NOT EXISTS `vod_subtitle_providers` text DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `vod_subtitle_languages` text DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `vod_title_overrides` text DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `vod_omdb_api_key` varchar(1024) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS `vod_opensubtitles_api_key` varchar(1024) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS `vod_subdl_api_key` varchar(1024) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS `vod_titlovi_username` varchar(1024) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS `vod_titlovi_password` varchar(1024) NOT NULL DEFAULT '';
