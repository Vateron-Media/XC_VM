<?php
use XcVm\Domain\Vod\Import\VodImportOptions;
use XcVm\Core\Reference\LocaleReference;
$vodOptions = VodImportOptions::get($rSettings);
$vodEscape = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
?>
<div class="mb-6">
    <div class="form-check form-switch mb-2">
        <input class="form-check-input" type="checkbox" name="vod_imdb_enabled" id="vod_imdb_enabled" value="1" <?= !empty($rSettings['vod_imdb_enabled']) ? 'checked' : '' ?>>
        <label class="form-check-label" for="vod_imdb_enabled"><?= $language::get('vod_imdb_enabled') ?></label>
    </div>
    <p class="text-body-secondary"><?= $language::get('vod_imdb_help') ?></p>
    <label class="form-label" for="vod_metadata_source"><?= $language::get('vod_metadata_source') ?></label>
    <select class="form-select mb-4" id="vod_metadata_source" name="vod_metadata_source">
        <?php foreach (VodImportOptions::METADATA_SOURCES as $vodMode): ?>
        <option value="<?= $vodMode ?>" <?= $vodOptions['default_metadata_source'] === $vodMode ? 'selected' : '' ?>><?= $language::get('vod_metadata_' . $vodMode) ?></option>
        <?php endforeach; ?>
    </select>
    <label class="form-label" for="vod_title_overrides"><?= $language::get('vod_title_overrides') ?></label>
    <textarea class="form-control" id="vod_title_overrides" name="vod_title_overrides" rows="4" maxlength="20000"><?= $vodEscape($vodOptions['title_overrides']) ?></textarea>
    <p class="text-body-secondary"><?= $language::get('vod_title_overrides_help') ?></p>
    <div class="form-check form-switch mb-2">
        <input class="form-check-input" type="checkbox" name="vod_subtitles_enabled" id="vod_subtitles_enabled" value="1" <?= !empty($rSettings['vod_subtitles_enabled']) ? 'checked' : '' ?>>
        <label class="form-check-label" for="vod_subtitles_enabled"><?= $language::get('vod_subtitles_enabled') ?></label>
    </div>
    <p class="text-body-secondary"><?= $language::get('vod_subtitle_help') ?></p>
    <div class="row g-3 mb-4">
        <div class="col-md-6">
            <label class="form-label" for="vod_subtitle_providers"><?= $language::get('vod_subtitle_providers') ?></label>
            <input type="hidden" name="vod_subtitle_providers" value="[]">
            <select class="form-select" id="vod_subtitle_providers" name="vod_subtitle_providers[]" multiple>
                <?php foreach (VodImportOptions::PROVIDERS as $vodKey => $vodLabel): ?>
                <option value="<?= $vodEscape($vodKey) ?>" <?= in_array($vodKey, $vodOptions['default_subtitle_providers'], true) ? 'selected' : '' ?>><?= $vodEscape($vodLabel) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-6">
            <label class="form-label" for="vod_subtitle_languages"><?= $language::get('vod_subtitle_languages') ?></label>
            <input type="hidden" name="vod_subtitle_languages" value="[]">
            <select class="form-select" id="vod_subtitle_languages" name="vod_subtitle_languages[]" multiple>
                <?php foreach (LocaleReference::tmdbLanguages() as $vodKey => $vodLabel): if ($vodKey === '') continue; ?>
                <option value="<?= $vodEscape($vodKey) ?>" <?= in_array($vodKey, $vodOptions['default_subtitle_languages'], true) ? 'selected' : '' ?>><?= $vodEscape($vodLabel) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <h6><?= $language::get('vod_provider_keys') ?></h6>
    <div class="row g-3">
        <?php foreach (['omdb_api_key', 'opensubtitles_api_key', 'subdl_api_key', 'titlovi_username', 'titlovi_password'] as $vodKey): ?>
        <div class="col-md-6">
            <label class="form-label" for="vod_<?= $vodKey ?>"><?= $language::get('vod_' . $vodKey) ?></label>
            <input class="form-control" type="<?= $vodKey === 'titlovi_username' ? 'text' : 'password' ?>" id="vod_<?= $vodKey ?>" name="vod_<?= $vodKey ?>" value="<?= $vodEscape($rSettings['vod_' . $vodKey] ?? '') ?>" maxlength="1024" autocomplete="off">
        </div>
        <?php endforeach; ?>
    </div>
</div>
