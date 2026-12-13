# Shared VOD metadata and subtitles

Apply core migration `112_vod_import_enrichment.sql` before updating Watchfolder to 1.4.0. Fresh panel installs include the settings. The module checks for the core services and columns at installation and upgrade.

## Match movies and series

In **Settings → VOD Import**, enable **Use IMDb / OMDb for VOD matching** to allow IMDb searches and IMDb ID overrides. This is off by default. The switch applies to manual imports and all watch folders. TMDb supplies the imported metadata in every mode.

Choose TMDb alone, TMDb with IMDb fallback, or IMDb first with TMDb fallback. A watch folder can set its own search order. A category language takes precedence over the folder language, followed by the panel's TMDb language.

Enter one rule per line, such as `File title = Search title` or `File title = tt1234567`. Matching accounts for case, separators and accents. Plain title rules also work with IMDb disabled. When enabled, an explicit IMDb ID that cannot be resolved stops the match to avoid selecting another title. IMDb searches use the suggestion service and can fall back to OMDb if a key is configured.

## Attach or download subtitles

Network downloads are off by default. For manual imports, enable downloads in **Settings → VOD Import**. Each watch folder has its own download switch. Empty folder provider and language selections use the panel defaults. If no subtitle languages are configured, the importer uses the metadata language or English.

- **Auto-Add Subtitles** in Watchfolder attaches existing files such as `Film.srt` or `Film.ru.ass`. Enabling downloads also enables attachment. MAIN can attach sidecars listed by a remote node. It only downloads for regular local video files.
- Keep API credentials in the panel. SubDL requires a key. OpenSubtitles and Titlovi also have keyless search paths. Subliminal requires its separately installed CLI.
- The importer uses the matched movie or episode. It preserves selected files, names and character sets. A selection stored on another server stays unchanged.
- HTTP downloads and unpacked subtitle files are limited to 8 MiB each. ZIP selection checks episode and language tags and skips ties. The importer converts supported encodings, including UTF-16 with a byte order mark and Russian Windows-1251, to UTF-8.
- All subtitle downloads for one file share a 20-second budget, shortened near the worker deadline. A provider failure or timeout lets the import continue with available subtitles.

## Upgrade and rollback

Both manual imports and Watchfolder use core's `VodItemImporter`. Watchfolder scans directories, passes folder preferences and provides the `watch:relink` command. Core handles provider requests, metadata matching, subtitle files and stream updates. API credentials stay out of per-file payloads.

On upgrade, Watchfolder copies legacy credentials and rules from `watch_settings` into empty core fields. It preserves configured values and keeps the old table until module uninstall. Before rolling back core, back up the shared settings and revert Watchfolder first. The down migration drops the new settings columns. It leaves downloaded files in place.

## Validation

```bash
php tests/phpunit.phar -c tests/phpunit.xml.dist --filter 'Vod|SettingsCheckboxesTest|ReplicaBuilderSecretsTest'
php tests/phpunit.phar -c ../Module_Watchfolder/tests/phpunit.xml
cd tests/e2e
./node_modules/.bin/playwright test --config playwright.vod-local.config.ts
```

The module tests expect the sibling checkout and the panel's test database. The browser suite renders the PHP settings fragment in English and Russian and checks list submission and escaping. Network tests use fixtures. They do not establish the availability of external providers.
