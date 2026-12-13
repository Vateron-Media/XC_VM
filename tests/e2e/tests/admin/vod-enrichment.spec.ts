import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
const root = path.resolve(__dirname, '../../../..');
function render(language: string, values = {}) {
  const code = `require $argv[1].'/src/vendor/autoload.php';
    \\XcVm\\Core\\Localization\\Translator::init($argv[1].'/src/Core/Localization/lang','');
    \\XcVm\\Core\\Localization\\Translator::setLanguage($argv[2]);
    $language=\\XcVm\\Core\\Localization\\Translator::class;
    $rSettings=json_decode($argv[3],true);
    include $argv[1].'/src/Public/Views/admin/vod_enrichment_settings.php';`;
  return execFileSync('php', ['-r', code, root, language, JSON.stringify(values)], { encoding: 'utf8' });
}
for (const language of ['en', 'ru']) {
  test(`${language}: IMDb switch and provider lists serialize correctly`, async ({ page }) => {
    await page.route('http://settings.test/', r => r.fulfill({ contentType: 'text/html; charset=utf-8', body: `<form><input type="hidden" name="submit_settings" value="1">${render(language)}<button>Save</button></form><script>document.querySelector('form').onsubmit=e=>{e.preventDefault();document.body.dataset.payload=new URLSearchParams(new FormData(e.target)).toString();};</script>` }));
    await page.goto('http://settings.test/');
    await expect(page.locator('#vod_imdb_enabled')).not.toBeChecked();
    await expect(page.locator('label[for="vod_imdb_enabled"]')).toContainText(language === 'ru' ? 'Использовать IMDb' : 'Use IMDb');
    await page.locator('#vod_imdb_enabled').check();
    await page.locator('#vod_metadata_source').selectOption('imdb');
    await page.locator('#vod_subtitle_providers').selectOption(['subdl']);
    await page.locator('#vod_subtitle_languages').selectOption(['en', 'ru']);
    await page.locator('#vod_title_overrides').fill('Južni Vetar = tt10952900');
    await page.getByRole('button', { name: 'Save' }).click();
    let data = new URLSearchParams((await page.locator('body').getAttribute('data-payload'))!);
    expect(data.get('vod_imdb_enabled')).toBe('1');
    expect(data.get('vod_metadata_source')).toBe('imdb');
    expect(data.getAll('vod_subtitle_providers[]')).toEqual(['subdl']);
    expect(data.getAll('vod_subtitle_languages[]').sort()).toEqual(['en', 'ru']);
    expect(data.get('vod_title_overrides')).toBe('Južni Vetar = tt10952900');
    await page.locator('#vod_imdb_enabled').uncheck();
    await page.locator('#vod_subtitle_providers').selectOption([]);
    await page.getByRole('button', { name: 'Save' }).click();
    data = new URLSearchParams((await page.locator('body').getAttribute('data-payload'))!);
    expect(data.has('vod_imdb_enabled')).toBe(false);
    expect(data.get('submit_settings')).toBe('1');
    expect(data.get('vod_subtitle_providers')).toBe('[]');
  });
}
test('stored settings render checked without markup injection', async ({ page }) => {
  await page.setContent(`<form>${render('en', { vod_imdb_enabled: 1, vod_title_overrides: '</textarea><img src=x onerror=alert(1)>', vod_titlovi_password: '" onfocus="alert(1)' })}</form>`);
  await expect(page.locator('#vod_imdb_enabled')).toBeChecked();
  await expect(page.locator('#vod_title_overrides')).toHaveValue('</textarea><img src=x onerror=alert(1)>');
  await expect(page.locator('img')).toHaveCount(0);
  await expect(page.locator('#vod_titlovi_password')).not.toHaveAttribute('onfocus');
});
