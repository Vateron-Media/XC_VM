<?php

use PHPUnit\Framework\TestCase;
use XcVm\Tests\Support\InstallSchema;

final class StreamNamesUtf8mb4Test extends TestCase {
	private function schema(bool $legacy): TestDb {
		$db = new TestDb();
		$db->exec('SET NAMES utf8mb4');
		foreach (['streams', 'streams_categories', 'streams_series', 'providers_streams'] as $table) {
			$sql = InstallSchema::table($table);
			// Before migration 113 these columns used the tables' three-byte charset.
			if ($legacy) {
				$sql = str_replace(' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci', '', $sql);
			}
			$db->exec($sql);
		}
		// The installer adds the FULLTEXT indexes after the CREATE statements.
		$install = file_get_contents(MAIN_HOME . 'bin/install/database.sql');
		preg_match_all('/^ALTER TABLE `(?:streams|streams_series)` ADD FULLTEXT KEY `search` .*;$/m', $install, $indexes);
		foreach ($indexes[0] as $sql) {
			$db->exec($sql);
		}
		return $db;
	}

	public function testFreshInstallPreservesNames(): void {
		$this->checkNames($this->schema(false));
	}

	public function testUpgradePreservesExistingRowsAndCanRunAgain(): void {
		$db = $this->schema(true);
		$db->exec("INSERT INTO streams (stream_display_name, import_source_hash) VALUES ('Спорт ⚽', REPEAT('a', 64))");
		$sql = InstallSchema::migration('113_stream_names_utf8mb4');
		$db->exec($sql);
		$this->checkNames($db);
		$db->exec($sql);
		$this->assertSame(['Спорт ⚽', '🇪🇸 Sports'], $db->pdo->query('SELECT stream_display_name FROM streams ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
		$this->assertSame('ascii_bin', $db->pdo->query('SELECT COLLATION(import_source_hash) FROM streams WHERE id = 1')->fetchColumn());
	}

	private function checkNames(TestDb $db): void {
		$db->exec("INSERT INTO streams_categories (category_name) VALUES ('🔥 Sports'), ('🎬 Sports')");
		$db->exec("INSERT INTO providers_streams (stream_display_name) VALUES ('🇪🇸 Sports')");
		$db->exec("INSERT INTO streams (stream_display_name) SELECT stream_display_name FROM providers_streams");
		$db->exec("INSERT INTO streams_series (title) VALUES ('🎬 Cinema')");
		$this->assertSame(['🔥 Sports', '🎬 Sports'], $db->pdo->query('SELECT category_name FROM streams_categories ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
		$this->assertSame(2, (int) $db->pdo->query('SELECT COUNT(DISTINCT category_name) FROM streams_categories')->fetchColumn());
		$this->assertSame('🇪🇸 Sports', $db->pdo->query("SELECT stream_display_name FROM streams WHERE MATCH(stream_display_name, stream_source, notes, channel_id) AGAINST ('sports' IN BOOLEAN MODE)")->fetchColumn());
		$this->assertSame('🎬 Cinema', $db->pdo->query("SELECT title FROM streams_series WHERE MATCH(title, plot, `cast`, director) AGAINST ('cinema' IN BOOLEAN MODE)")->fetchColumn());
	}
}
