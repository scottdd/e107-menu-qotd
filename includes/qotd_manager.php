<?php
/**
 * Quote of the Day (qotd_menu) v2.6.3 — Manager & Sync Helper
 *
 * @package     qotd_menu
 * @version     2.6.3
 * @author      cameron / Scott Dowlen <https://github.com/scottdd/e107-menu-qotd>
 * @license     GPL-2.0-or-later
 * @note        Imagined by human, built with AI.
 */
if (!defined('e107_INIT')) { exit; }

$_qotdPluginDir = dirname(__DIR__);
$_qotdLang = defined('e_LANGUAGE') ? e_LANGUAGE : 'English';
if (is_readable($_qotdPluginDir . '/languages/' . $_qotdLang . '/' . $_qotdLang . '_front.php'))
{
	e107::includeLan($_qotdPluginDir . '/languages/' . $_qotdLang . '/' . $_qotdLang . '_front.php');
}
elseif (is_readable($_qotdPluginDir . '/languages/English/English_front.php'))
{
	e107::includeLan($_qotdPluginDir . '/languages/English/English_front.php');
}
if (is_readable($_qotdPluginDir . '/languages/English/English_front.php'))
{
	include_once($_qotdPluginDir . '/languages/English/English_front.php');
}

class e107_qotd_manager
{
	private static $schemaChecked = false;
	private static $lastSyncStats = null;

	/**
	 * Return the actual directory name under e107_plugins/ (e.g. 'qotd_menu' or 'e107_qotd_menu').
	 *
	 * @return string
	 */
	public static function getPluginFolder(): string
	{
		return basename(dirname(__DIR__));
	}

	public static function getLastSyncStats()
	{
		return self::$lastSyncStats;
	}

	public static function getSettings(): array
	{
		$pref = e107::getPref();
		$sourceMode = isset($pref['qotd_source_mode']) ? (string)$pref['qotd_source_mode'] : '';
		if (!in_array($sourceMode, array('db', 'file'), true)) {
			$sourceMode = 'db';
		}

		$rotationMode = isset($pref['qotd_rotation_mode']) ? (string)$pref['qotd_rotation_mode'] : 'daily';
		if (!in_array($rotationMode, array('daily', 'random'), true)) {
			$rotationMode = 'daily';
		}

		$collectionsRaw = isset($pref['qotd_collections']) ? (string)$pref['qotd_collections'] : 'default';
		$collections = array_values(array_filter(array_map('trim', explode(',', $collectionsRaw))));
		if (empty($collections)) {
			$collections = array('default');
		}

		return array(
			'header'         => !empty($pref['qotd_header']) ? (string)$pref['qotd_header'] : (defined('LAN_QOTD_DEFAULT_HEADER') ? LAN_QOTD_DEFAULT_HEADER : 'Quote of the Day'),
			'source_mode'    => $sourceMode,
			'rotation_mode'  => $rotationMode,
			'collections'    => $collections,
			'file'           => !empty($pref['qotd_file']) ? (string)$pref['qotd_file'] : 'quotes/default.json',
			'show_tags'      => isset($pref['qotd_show_tags']) ? (int)$pref['qotd_show_tags'] : 1,
			'show_source'    => isset($pref['qotd_show_source']) ? (int)$pref['qotd_show_source'] : 1,
			'show_next_btn'  => isset($pref['qotd_show_next_btn']) ? (int)$pref['qotd_show_next_btn'] : 1,
			'rendertype'     => isset($pref['qotd_rendertype']) ? (int)$pref['qotd_rendertype'] : 0,
			'github_repo'    => !empty($pref['qotd_github_repo']) ? (string)$pref['qotd_github_repo'] : 'scottdd/qotd-collections',
			'github_branch'  => !empty($pref['qotd_github_branch']) ? (string)$pref['qotd_github_branch'] : 'main',
		);
	}

	public static function ensureSchemaAndSeed(): void
	{
		self::ensureSchema();
	}

	public static function ensureSchema(): void
	{
		if (self::$schemaChecked) {
			return;
		}
		self::$schemaChecked = true;

		$sql = e107::getDb();
		$prefix = MPREFIX;
		$table = $prefix . 'qotd';

		$createSql = "CREATE TABLE IF NOT EXISTS `{$table}` (
			`qotd_id` int(11) unsigned NOT NULL auto_increment,
			`qotd_quote` text NOT NULL,
			`qotd_attribution` varchar(150) NOT NULL default '',
			`qotd_info` varchar(255) NOT NULL default '',
			`qotd_tags` varchar(255) NOT NULL default '',
			`qotd_source_url` varchar(255) NOT NULL default '',
			`qotd_collection` varchar(64) NOT NULL default 'default',
			`qotd_pin_start` date DEFAULT NULL,
			`qotd_pin_end` date DEFAULT NULL,
			`qotd_active` tinyint(1) unsigned NOT NULL default '1',
			PRIMARY KEY (`qotd_id`),
			KEY `qotd_collection` (`qotd_collection`),
			KEY `qotd_active` (`qotd_active`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
		$sql->gen($createSql);

		// Check if upgrading from legacy v2.5 schema (qotd_name, qotd_text)
		$cols = array();
		$colDefaults = array();
		if ($sql->gen("SHOW COLUMNS FROM `{$table}`")) {
			while ($r = $sql->fetch()) {
				if (!empty($r['Field'])) {
					$cols[$r['Field']] = true;
					$colDefaults[$r['Field']] = array_key_exists('Default', $r) ? $r['Default'] : null;
				}
			}
		}

		$alterParts = array();
		if (!isset($cols['qotd_quote'])) {
			$alterParts[] = "ADD COLUMN `qotd_quote` text NOT NULL";
		}
		if (!isset($cols['qotd_attribution'])) {
			$alterParts[] = "ADD COLUMN `qotd_attribution` varchar(150) NOT NULL default ''";
		}
		if (!isset($cols['qotd_info'])) {
			$alterParts[] = "ADD COLUMN `qotd_info` varchar(255) NOT NULL default ''";
		}
		if (!isset($cols['qotd_tags'])) {
			$alterParts[] = "ADD COLUMN `qotd_tags` varchar(255) NOT NULL default ''";
		}
		if (!isset($cols['qotd_source_url'])) {
			$alterParts[] = "ADD COLUMN `qotd_source_url` varchar(255) NOT NULL default ''";
		}
		if (!isset($cols['qotd_collection'])) {
			$alterParts[] = "ADD COLUMN `qotd_collection` varchar(64) NOT NULL default 'default'";
		}
		if (!isset($cols['qotd_pin_start'])) {
			$alterParts[] = "ADD COLUMN `qotd_pin_start` date DEFAULT NULL";
		}
		if (!isset($cols['qotd_pin_end'])) {
			$alterParts[] = "ADD COLUMN `qotd_pin_end` date DEFAULT NULL";
		}
		if (!isset($cols['qotd_active'])) {
			$alterParts[] = "ADD COLUMN `qotd_active` tinyint(1) unsigned NOT NULL default '1'";
		}

		$schemaUpgraded = false;
		if (!empty($alterParts)) {
			$sql->gen("ALTER TABLE `{$table}` " . implode(', ', $alterParts));
			$schemaUpgraded = true;
		}

		// CREATE TABLE IF NOT EXISTS leaves the pre-2.6.2 fallback default in place.
		if (isset($cols['qotd_collection'])) {
			$collectionDefault = isset($colDefaults['qotd_collection']) ? (string)$colDefaults['qotd_collection'] : '';
			if ($collectionDefault !== 'default') {
				$sql->gen("ALTER TABLE `{$table}` MODIFY COLUMN `qotd_collection` varchar(64) NOT NULL default 'default'");
			}
		}

		// Preserve and migrate any legacy v2.5 DB rows (qotd_text, qotd_name)
		if (isset($cols['qotd_text'])) {
			self::migrateLegacyDbRows();
		}

		// Auto-seed bundled collections if table is empty, upgraded from legacy v2.5, or missing bundled quotes
		$count = (int)$sql->count('qotd');
		if ($count === 0) {
			self::$lastSyncStats = self::importFromBundled(array('default', 'personal-qotd', 'spiceworks-wisdom'), false);
		} else {
			$hasOldTypo = (int)$sql->count('qotd', '(*)', "qotd_quote LIKE '%My meory is nearly gone%' OR qotd_quote LIKE '%<i>not</i> making one%' OR qotd_attribution = 'Scott Adams ()' OR qotd_attribution = 'Plato Live, Laugh, Love' OR (qotd_quote LIKE 'An ill-chosen word is the fool%' AND qotd_attribution = '') OR (qotd_quote LIKE 'The wise man never argues with the fool%' AND (qotd_attribution = '' OR qotd_attribution = 'Unknown')) OR (qotd_quote LIKE 'He has read everything%' AND qotd_info = '')");
			$needSync = ($schemaUpgraded || $hasOldTypo > 0);
			$baseDir = dirname(__DIR__) . '/quotes/';
			if (!$needSync && is_file($baseDir . 'personal-qotd.json')) {
				$pCount = (int)$sql->count('qotd', '(*)', "qotd_collection = 'personal-qotd'");
				if ($pCount < 233) {
					$needSync = true;
				}
			}
			if (!$needSync && is_file($baseDir . 'default.json')) {
				$dCount = (int)$sql->count('qotd', '(*)', "qotd_collection = 'default'");
				if ($dCount < 176) {
					$needSync = true;
				}
			}
			if (!$needSync && is_file($baseDir . 'spiceworks-wisdom.json')) {
				$sCount = (int)$sql->count('qotd', '(*)', "qotd_collection = 'spiceworks-wisdom'");
				if ($sCount < 116) {
					$needSync = true;
				}
			}
			if ($needSync) {
				self::$lastSyncStats = self::importFromBundled(array('default', 'personal-qotd', 'spiceworks-wisdom'), false);
			}
		}

		// Preserve and import any pre-existing legacy quote.txt file on disk, then back it up to quote.txt.legacy-bak
		$legacyQuoteFile = dirname(__DIR__) . '/quote.txt';
		if (is_file($legacyQuoteFile)) {
			self::importLegacyQuoteFile($legacyQuoteFile);
		}
	}

	/**
	 * Migrate any legacy v2.5 e107_qotd rows (qotd_text, qotd_name) into the v2.6+ columns
	 * while preserving custom quotes in the 'default' collection.
	 */
	public static function migrateLegacyDbRows(): int
	{
		$sql = e107::getDb();
		$prefix = MPREFIX;
		$table = $prefix . 'qotd';

		$sql->gen("UPDATE `{$table}` SET
			`qotd_quote` = `qotd_text`,
			`qotd_attribution` = IF(`qotd_attribution` = '' OR `qotd_attribution` IS NULL, IFNULL(`qotd_name`, ''), `qotd_attribution`),
			`qotd_collection` = IF(`qotd_collection` = '' OR `qotd_collection` IS NULL, 'default', `qotd_collection`),
			`qotd_tags` = IF(`qotd_tags` = '' OR `qotd_tags` IS NULL, 'legacy', `qotd_tags`)
			WHERE (`qotd_quote` = '' OR `qotd_quote` IS NULL) AND `qotd_text` IS NOT NULL AND `qotd_text` <> ''");

		// Clean up inline attributions (e.g. "Quote - <b>Author</b>") on migrated legacy rows that had an empty qotd_name
		$legacyRows = $sql->retrieve('qotd', 'qotd_id, qotd_quote, qotd_attribution, qotd_info', "qotd_tags = 'legacy' AND (qotd_attribution = '' OR qotd_quote LIKE '%<b>%' OR qotd_quote LIKE '%<br%')", true);
		$cleaned = 0;
		if (is_array($legacyRows)) {
			foreach ($legacyRows as $r) {
				$id = (int)($r['qotd_id'] ?? 0);
				$rawQuote = (string)($r['qotd_quote'] ?? '');
				$curAttr  = trim((string)($r['qotd_attribution'] ?? ''));
				$curInfo  = trim((string)($r['qotd_info'] ?? ''));
				if ($id <= 0 || $rawQuote === '') {
					continue;
				}
				$parsed = self::parseLegacyQuoteLine($rawQuote);
				$newQuote = $parsed['quote'];
				$newAttr  = $curAttr !== '' ? $curAttr : $parsed['attribution'];
				$newInfo  = $curInfo !== '' ? $curInfo : $parsed['info'];
				if ($newQuote !== $rawQuote || $newAttr !== $curAttr || $newInfo !== $curInfo) {
					$sql->update('qotd', array(
						'data' => array(
							'qotd_quote'       => $newQuote,
							'qotd_attribution' => substr($newAttr, 0, 150),
							'qotd_info'        => substr($newInfo, 0, 255),
						),
						'WHERE' => 'qotd_id = ' . $id,
					));
					$cleaned++;
				}
			}
		}
		return $cleaned;
	}

	/**
	 * Import any unique quotes from a pre-existing legacy quote.txt file into the 'default' collection
	 * without duplicating existing database rows, and back up quote.txt to quote.txt.legacy-bak.
	 */
	public static function importLegacyQuoteFile(string $legacyFile = ''): array
	{
		if ($legacyFile === '') {
			$legacyFile = dirname(__DIR__) . '/quote.txt';
		}
		if (!is_file($legacyFile)) {
			return array('added' => 0, 'skipped' => 0, 'backed_up' => false, 'backup_file' => '');
		}

		$isAlreadyBackup = (substr($legacyFile, -11) === '.legacy-bak');
		$backupFile = $isAlreadyBackup ? $legacyFile : ($legacyFile . '.legacy-bak');
		$markerHash = md5($legacyFile . ':' . (string)@filemtime($legacyFile) . ':' . (string)@filesize($legacyFile));
		$markerFile = sys_get_temp_dir() . '/e107_qotd_legacy_' . $markerHash . '.done';
		if (!$isAlreadyBackup && is_file($markerFile)) {
			if (@copy($legacyFile, $backupFile)) {
				@unlink($legacyFile);
			}
			return array('added' => 0, 'skipped' => 0, 'backed_up' => !is_file($legacyFile), 'backup_file' => $backupFile);
		}

		$items = self::parseQuoteFilePath($legacyFile);
		$sql = e107::getDb();
		$existingNorms = array();
		if ($sql) {
			$rows = $sql->retrieve('qotd', 'qotd_id, qotd_quote, qotd_attribution', 'ORDER BY qotd_id ASC', true);
			if (is_array($rows)) {
				foreach ($rows as $r) {
					$qStr = (string)($r['qotd_quote'] ?? '');
					$aStr = (string)($r['qotd_attribution'] ?? '');
					$n1 = self::normKey($qStr);
					$n2 = self::normKey($qStr . ' ' . $aStr);
					if ($n1 !== '') {
						$existingNorms[$n1] = true;
					}
					if ($n2 !== '') {
						$existingNorms[$n2] = true;
					}
				}
			}
		}

		$added = 0;
		$skipped = 0;
		foreach ($items as $item) {
			$q = trim((string)($item['qotd_quote'] ?? ''));
			if ($q === '') {
				continue;
			}
			$attr = substr(trim((string)($item['qotd_attribution'] ?? '')), 0, 150);
			$info = substr(trim((string)($item['qotd_info'] ?? '')), 0, 255);
			$url  = substr(trim((string)($item['qotd_source_url'] ?? '')), 0, 255);
			$rawLine = (string)($item['_raw_line'] ?? '');

			$norm = self::normKey($q);
			$normWithAttr = self::normKey($q . ' ' . $attr);
			$normRaw = $rawLine !== '' ? self::normKey($rawLine) : '';

			if (
				$norm === '' ||
				isset($existingNorms[$norm]) ||
				isset($existingNorms[$normWithAttr]) ||
				($normRaw !== '' && isset($existingNorms[$normRaw]))
			) {
				$skipped++;
				continue;
			}

			if ($sql) {
				$insert = array(
					'qotd_quote'       => $q,
					'qotd_attribution' => $attr,
					'qotd_info'        => $info,
					'qotd_tags'        => 'legacy',
					'qotd_source_url'  => $url,
					'qotd_collection'  => 'default',
					'qotd_active'      => 1,
				);
				if ($sql->insert('qotd', $insert)) {
					$existingNorms[$norm] = true;
					$existingNorms[$normWithAttr] = true;
					if ($normRaw !== '') {
						$existingNorms[$normRaw] = true;
					}
					$added++;
				}
			}
		}

		$backedUp = $isAlreadyBackup;
		if (!$isAlreadyBackup) {
			if (@copy($legacyFile, $backupFile)) {
				@unlink($legacyFile);
				$backedUp = !is_file($legacyFile) && is_file($backupFile);
			}
			if (is_file($legacyFile)) {
				@file_put_contents($markerFile, date('c'));
			}
		}

		return array(
			'added'       => $added,
			'skipped'     => $skipped,
			'backed_up'   => $backedUp,
			'backup_file' => $backupFile,
		);
	}

	public static function importFromBundled(array $collections = array('default', 'personal-qotd', 'spiceworks-wisdom'), bool $replace = false): array
	{
		$sql = e107::getDb();
		$prefix = MPREFIX;
		$table = $prefix . 'qotd';

		if ($replace) {
			$sql->gen("TRUNCATE TABLE `{$table}`");
		}

		$existingByKey = array();
		$existingByCol = array();
		$matchedIds = array();

		$rows = $sql->retrieve('qotd', 'qotd_id, qotd_quote, qotd_attribution, qotd_info, qotd_tags, qotd_source_url, qotd_collection', 'ORDER BY qotd_id ASC', true);
		if (is_array($rows)) {
			foreach ($rows as $r) {
				$id = (int)($r['qotd_id'] ?? 0);
				$c = (string)($r['qotd_collection'] ?? 'default');
				$norm = self::normKey((string)($r['qotd_quote'] ?? ''));
				if ($id > 0 && $norm !== '') {
					$r['_norm'] = $norm;
					$existingByKey[$c . ':' . $norm] = $r;
					$existingByCol[$c][$id] = $r;
				}
			}
		}

		$added = 0;
		$updated = 0;
		$skipped = 0;
		$baseDir = dirname(__DIR__) . '/quotes/';

		foreach ($collections as $col) {
			$col = preg_replace('/[^a-zA-Z0-9_-]/', '', $col);
			$jsonFile = $baseDir . $col . '.json';
			if (!is_file($jsonFile)) {
				continue;
			}
			$items = json_decode((string)file_get_contents($jsonFile), true);
			if (!is_array($items)) {
				continue;
			}

			// Build set of incoming normalized keys so we know which existing DB rows are exact matches
			$incomingNorms = array();
			foreach ($items as $item) {
				$qTmp = trim((string)($item['quote'] ?? ''));
				if ($qTmp !== '') {
					$incomingNorms[self::normKey($qTmp)] = true;
				}
			}

			foreach ($items as $item) {
				$q = trim((string)($item['quote'] ?? ''));
				if ($q === '') {
					continue;
				}
				$attr = substr(trim((string)($item['attribution'] ?? '')), 0, 150);
				$info = substr(trim((string)($item['attribution_info'] ?? '')), 0, 255);
				$tagsArr = isset($item['tags']) && is_array($item['tags']) ? $item['tags'] : array();
				$tagsStr = substr(implode(', ', array_filter(array_map('trim', $tagsArr))), 0, 255);
				$url = substr(trim((string)($item['source_url'] ?? '')), 0, 255);

				$norm = self::normKey($q);
				$k = $col . ':' . $norm;

				if (isset($existingByKey[$k])) {
					$ex = $existingByKey[$k];
					$exId = (int)$ex['qotd_id'];
					$matchedIds[$exId] = true;
					if (
						(string)$ex['qotd_quote'] !== $q ||
						(string)$ex['qotd_attribution'] !== $attr ||
						(string)$ex['qotd_info'] !== $info ||
						(string)$ex['qotd_tags'] !== $tagsStr ||
						(string)$ex['qotd_source_url'] !== $url
					) {
						$sql->update('qotd', array(
							'data' => array(
								'qotd_quote'       => $q,
								'qotd_attribution' => $attr,
								'qotd_info'        => $info,
								'qotd_tags'        => $tagsStr,
								'qotd_source_url'  => $url,
							),
							'WHERE' => 'qotd_id = ' . $exId,
						));
						$updated++;
					} else {
						$skipped++;
					}
					continue;
				}

				// Check if this incoming quote is a typo/spelling fix of an unmatched existing row in the same collection (excluding custom legacy rows)
				$bestMatchId = 0;
				$bestPct = 0.0;
				if (!empty($existingByCol[$col])) {
					foreach ($existingByCol[$col] as $candId => $cand) {
						if (isset($matchedIds[$candId]) || isset($incomingNorms[$cand['_norm']]) || (string)($cand['qotd_tags'] ?? '') === 'legacy') {
							continue;
						}
						$pct = 0.0;
						similar_text($cand['_norm'], $norm, $pct);
						if ($pct >= 85.0 && $pct > $bestPct) {
							$bestPct = $pct;
							$bestMatchId = (int)$candId;
						}
					}
				}

				if ($bestMatchId > 0) {
					$matchedIds[$bestMatchId] = true;
					$sql->update('qotd', array(
						'data' => array(
							'qotd_quote'       => $q,
							'qotd_attribution' => $attr,
							'qotd_info'        => $info,
							'qotd_tags'        => $tagsStr,
							'qotd_source_url'  => $url,
						),
						'WHERE' => 'qotd_id = ' . $bestMatchId,
					));
					$existingByKey[$k] = array('qotd_id' => $bestMatchId);
					$updated++;
					continue;
				}

				$insert = array(
					'qotd_quote'       => $q,
					'qotd_attribution' => $attr,
					'qotd_info'        => $info,
					'qotd_tags'        => $tagsStr,
					'qotd_source_url'  => $url,
					'qotd_collection'  => $col,
					'qotd_active'      => 1,
				);
				if ($sql->insert('qotd', $insert)) {
					$existingByKey[$k] = array('qotd_id' => 0);
					$added++;
				}
			}
		}

		// Also import any pre-existing legacy quote.txt or quote.txt.legacy-bak if present
		$legacyCandidate = dirname(__DIR__) . '/quote.txt';
		if (!is_file($legacyCandidate) && is_file(dirname(__DIR__) . '/quote.txt.legacy-bak')) {
			$legacyCandidate = dirname(__DIR__) . '/quote.txt.legacy-bak';
		}
		if (is_file($legacyCandidate)) {
			$legStats = self::importLegacyQuoteFile($legacyCandidate);
			$added += (int)($legStats['added'] ?? 0);
			$skipped += (int)($legStats['skipped'] ?? 0);
		}

		return array('added' => $added, 'updated' => $updated, 'skipped' => $skipped);
	}

	public static function syncFromGitHub(string $repo = 'scottdd/qotd-collections', string $branch = 'main', array $collections = array('default', 'personal-qotd', 'spiceworks-wisdom')): array
	{
		self::ensureSchema();
		$repo = preg_replace('#[^a-zA-Z0-9_./-]#', '', $repo);
		$branch = preg_replace('#[^a-zA-Z0-9_.-]#', '', $branch);
		$baseDir = dirname(__DIR__) . '/quotes/';
		if (!is_dir($baseDir)) {
			@mkdir($baseDir, 0775, true);
		}

		$fetchedCollections = array();
		$errors = array();

		foreach ($collections as $col) {
			$col = preg_replace('/[^a-zA-Z0-9_-]/', '', $col);
			$url = "https://raw.githubusercontent.com/{$repo}/{$branch}/structured/{$col}.json";
			$ctx = stream_context_create(array(
				'http' => array(
					'timeout' => 10,
					'user_agent' => 'e107-menu-qotd/2.6.3 (+https://dowlen.net)',
				),
			));
			$raw = @file_get_contents($url, false, $ctx);
			if ($raw === false || trim($raw) === '') {
				$errors[] = "Could not fetch {$url}";
				continue;
			}
			$decoded = json_decode($raw, true);
			if (!is_array($decoded)) {
				$errors[] = "Invalid JSON from {$url}";
				continue;
			}
			@file_put_contents($baseDir . $col . '.json', $raw);
			$fetchedCollections[] = $col;
		}

		$importStats = array('added' => 0, 'updated' => 0, 'skipped' => 0);
		if (!empty($fetchedCollections)) {
			$importStats = self::importFromBundled($fetchedCollections, false);
			self::exportDatabaseToFiles();
		}

		return array(
			'fetched' => $fetchedCollections,
			'added'   => $importStats['added'],
			'updated' => $importStats['updated'] ?? 0,
			'skipped' => $importStats['skipped'],
			'errors'  => $errors,
		);
	}

	public static function exportDatabaseToFiles(): array
	{
		self::ensureSchema();
		$sql = e107::getDb();
		$rows = $sql->retrieve('qotd', '*', 'ORDER BY qotd_collection ASC, qotd_id ASC', true);
		if (!is_array($rows)) {
			$rows = array();
		}

		$byCol = array();
		foreach ($rows as $r) {
			$col = !empty($r['qotd_collection']) ? (string)$r['qotd_collection'] : 'default';
			$tags = array_values(array_filter(array_map('trim', explode(',', (string)($r['qotd_tags'] ?? '')))));
			$byCol[$col][] = array(
				'id'               => $col . '-' . str_pad((string)(count($byCol[$col] ?? array()) + 1), 3, '0', STR_PAD_LEFT),
				'quote'            => (string)$r['qotd_quote'],
				'attribution'      => (string)$r['qotd_attribution'],
				'attribution_info' => (string)$r['qotd_info'],
				'tags'             => $tags,
				'source_url'       => (string)$r['qotd_source_url'],
			);
		}

		$baseDir = dirname(__DIR__) . '/quotes/';
		if (!is_dir($baseDir)) {
			@mkdir($baseDir, 0775, true);
		}

		$written = array();
		foreach ($byCol as $col => $items) {
			$jsonPath = $baseDir . $col . '.json';
			$fortunePath = $baseDir . $col . '.fortune';
			$txtPath = $baseDir . $col . '.txt';

			@file_put_contents($jsonPath, json_encode($items, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

			$fortuneBuf = ($col === 'spiceworks-wisdom') ? "// Spiceworks wisdom - Fortune file\n%\n" : "";
			$txtBuf = "";
			foreach ($items as $it) {
				$qPlain = strip_tags($it['quote']);
				if ($col === 'spiceworks-wisdom') {
					$line1 = $qPlain . ($it['attribution'] !== '' ? ' - ' . $it['attribution'] : '');
					$fortuneBuf .= $line1 . "\n";
					if ($it['source_url'] !== '') {
						$fortuneBuf .= $it['source_url'] . "\n";
					}
					$fortuneBuf .= "%\n";
				} else {
					$fortuneBuf .= $qPlain . "\n";
					if ($it['attribution'] !== '') {
						$attrLine = "    — " . $it['attribution'];
						if ($it['attribution_info'] !== '') {
							$attrLine .= ", " . $it['attribution_info'];
						}
						$fortuneBuf .= $attrLine . "\n";
					}
					$fortuneBuf .= "%\n";
				}

				$qHtml = str_replace("\n", "<br/>\n", $it['quote']);
				if ($it['attribution'] !== '') {
					$txtBuf .= $qHtml . "<br/>\n—&nbsp;<b>" . htmlspecialchars($it['attribution'], ENT_QUOTES, 'UTF-8') . "</b>";
					if ($it['attribution_info'] !== '') {
						$txtBuf .= ", " . htmlspecialchars($it['attribution_info'], ENT_QUOTES, 'UTF-8');
					}
					$txtBuf .= "\n%\n";
				} else {
					$txtBuf .= $qHtml . "\n%\n";
				}
			}
			@file_put_contents($fortunePath, $fortuneBuf);
			@file_put_contents($txtPath, $txtBuf);
			$written[$col] = count($items);
		}

		return $written;
	}

	/**
	 * Parse a single legacy 1-line quote entry (supporting both `- <b>Author, Info</b>`
	 * and plain-text `-- Author` / `- Author` attributions).
	 */
	public static function parseLegacyQuoteLine(string $line): array
	{
		$line = trim($line);
		$attr = '';
		$info = '';
		$quoteText = $line;

		if (preg_match('#^(.*?)\s+(?:-|—|--|~)\s*<b>(.*?)</b>\s*$#isu', $line, $m)) {
			$quoteText = trim($m[1]);
			$attrRaw = trim(strip_tags($m[2]));
			if (strpos($attrRaw, ',') !== false) {
				list($attr, $info) = array_map('trim', explode(',', $attrRaw, 2));
			} else {
				$attr = $attrRaw;
			}
		} elseif (stripos($line, '<br') === false && preg_match('#^(.*?)\s+(?:--|—|~|-)\s+([A-Z][\w\s\.\'\-]{1,60}(?:,\s*[^<>\r\n]{1,80})?)\s*$#u', $line, $m)) {
			if (substr(trim($m[2]), -1) !== '.') {
				$quoteText = trim($m[1]);
				$attrRaw = trim(strip_tags($m[2]));
				if (strpos($attrRaw, ',') !== false) {
					list($attr, $info) = array_map('trim', explode(',', $attrRaw, 2));
				} else {
					$attr = $attrRaw;
				}
			}
		}

		$quoteText = trim((string)preg_replace('#<br\s*/?>#i', "\n", $quoteText));
		return array(
			'quote'       => $quoteText,
			'attribution' => $attr,
			'info'        => $info,
		);
	}

	public static function parseQuoteFile(string $relPath): array
	{
		$relPath = ltrim(str_replace('..', '', $relPath), '/');
		$fullPath = dirname(__DIR__) . '/' . $relPath;
		if (!is_file($fullPath)) {
			if ($relPath === 'quote.txt' && is_file(dirname(__DIR__) . '/quote.txt.legacy-bak')) {
				$fullPath = dirname(__DIR__) . '/quote.txt.legacy-bak';
			} elseif ($relPath === 'quote.txt' && is_file(dirname(__DIR__) . '/quotes/default.json')) {
				$fullPath = dirname(__DIR__) . '/quotes/default.json';
			} else {
				return array();
			}
		}
		return self::parseQuoteFilePath($fullPath);
	}

	private static function parseQuoteFilePath(string $fullPath): array
	{
		if (!is_file($fullPath)) {
			return array();
		}

		$raw = (string)file_get_contents($fullPath);
		if (function_exists('mb_check_encoding') && function_exists('mb_convert_encoding') && !mb_check_encoding($raw, 'UTF-8')) {
			$raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
		}

		$ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
		if ($ext === 'json') {
			$decoded = json_decode($raw, true);
			if (!is_array($decoded)) {
				return array();
			}
			$out = array();
			$i = 1;
			foreach ($decoded as $item) {
				$tagsArr = isset($item['tags']) && is_array($item['tags']) ? $item['tags'] : array();
				$out[] = array(
					'qotd_id'          => $i++,
					'qotd_quote'       => (string)($item['quote'] ?? ''),
					'qotd_attribution' => (string)($item['attribution'] ?? ''),
					'qotd_info'        => (string)($item['attribution_info'] ?? ''),
					'qotd_tags'        => implode(', ', $tagsArr),
					'qotd_source_url'  => (string)($item['source_url'] ?? ''),
					'qotd_collection'  => basename($fullPath, '.json'),
					'is_pinned'        => false,
				);
			}
			return $out;
		}

		// Check if fortune format (% delimited)
		if (preg_match('/^%\s*$/m', $raw)) {
			$blocks = preg_split('/^%\s*$/m', $raw);
			$out = array();
			$i = 1;
			foreach ($blocks as $b) {
				$b = trim($b);
				if ($b === '' || strpos($b, '//') === 0) {
					continue;
				}
				$lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $b))));
				$attr = '';
				$info = '';
				$url = '';
				$last = end($lines);
				if ($last !== false && preg_match('/^(?:—|--)\s*(?:&nbsp;|\s)*(.*)$/u', $last, $m)) {
					array_pop($lines);
					$attrRaw = strip_tags($m[1]);
					if (strpos($attrRaw, ',') !== false) {
						list($attr, $info) = array_map('trim', explode(',', $attrRaw, 2));
					} else {
						$attr = trim($attrRaw);
					}
					$quoteText = trim(str_replace(array('<br/>', '<br />', '<br>'), "\n", implode("\n", $lines)));
				} elseif ($last !== false && strpos($last, 'http') === 0 && count($lines) >= 2) {
					$url = array_pop($lines);
					$body = implode(' ', $lines);
					$pos = strrpos($body, ' - ');
					if ($pos !== false) {
						$quoteText = trim(substr($body, 0, $pos));
						$attr = trim(substr($body, $pos + 3));
						$info = 'Spiceworks Community';
					} else {
						$quoteText = trim($body);
					}
				} else {
					$quoteText = trim(str_replace(array('<br/>', '<br />', '<br>'), "\n", implode("\n", $lines)));
				}
				$out[] = array(
					'qotd_id'          => $i++,
					'qotd_quote'       => $quoteText,
					'qotd_attribution' => $attr,
					'qotd_info'        => $info,
					'qotd_tags'        => '',
					'qotd_source_url'  => $url,
					'qotd_collection'  => basename($fullPath),
					'is_pinned'        => false,
				);
			}
			return $out;
		}

		// Legacy 1-line quote.txt format
		$lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $raw))));
		$out = array();
		$i = 1;
		foreach ($lines as $line) {
			$parsed = self::parseLegacyQuoteLine($line);
			if ($parsed['quote'] === '') {
				continue;
			}
			$out[] = array(
				'qotd_id'          => $i++,
				'qotd_quote'       => $parsed['quote'],
				'qotd_attribution' => $parsed['attribution'],
				'qotd_info'        => $parsed['info'],
				'qotd_tags'        => 'legacy',
				'qotd_source_url'  => '',
				'qotd_collection'  => 'default',
				'is_pinned'        => false,
				'_raw_line'        => $line,
			);
		}
		return $out;
	}

	public static function getQuote(bool $forceRandom = false, int $excludeId = 0): array
	{
		self::ensureSchema();
		$settings = self::getSettings();
		$sql = e107::getDb();
		$today = date('Y-m-d');

		// 1. Check active pinned quote date range first (unless user clicked "Another Quote")
		if (!$forceRandom) {
			$pinQuery = "qotd_active = 1 AND qotd_pin_start IS NOT NULL AND qotd_pin_end IS NOT NULL AND qotd_pin_start <= '{$today}' AND qotd_pin_end >= '{$today}' ORDER BY qotd_pin_start DESC, qotd_id DESC LIMIT 1";
			$pinned = $sql->retrieve('qotd', '*', $pinQuery);
			if (is_array($pinned) && !empty($pinned['qotd_quote'])) {
				$pinned['is_pinned'] = true;
				return $pinned;
			}
		}

		// 2. Build pool from either DB or File
		$pool = array();
		if ($settings['source_mode'] === 'file') {
			$pool = self::parseQuoteFile($settings['file']);
		} else {
			$cols = $settings['collections'];
			$escapedCols = array();
			foreach ($cols as $c) {
				$escapedCols[] = "'" . preg_replace('/[^a-zA-Z0-9_-]/', '', $c) . "'";
			}
			$where = "qotd_active = 1";
			if (!empty($escapedCols) && !in_array("'all'", $escapedCols, true)) {
				$where .= " AND qotd_collection IN (" . implode(',', $escapedCols) . ")";
			}
			$rows = $sql->retrieve('qotd', '*', $where . " ORDER BY qotd_id ASC", true);
			if (is_array($rows) && !empty($rows)) {
				$pool = $rows;
			} else {
				// Fallback to any active quote in DB
				$rows = $sql->retrieve('qotd', '*', "qotd_active = 1 ORDER BY qotd_id ASC", true);
				if (is_array($rows)) {
					$pool = $rows;
				}
			}
		}

		if (empty($pool)) {
			return array(
				'qotd_id'          => 0,
				'qotd_quote'       => 'No quotes available.',
				'qotd_attribution' => '',
				'qotd_info'        => '',
				'qotd_tags'        => '',
				'qotd_source_url'  => '',
				'qotd_collection'  => 'default',
				'is_pinned'        => false,
			);
		}

		// Filter out $excludeId when clicking "Another Quote" if more than 1 quote is in pool
		if ($forceRandom && $excludeId > 0 && count($pool) > 1) {
			$filtered = array();
			foreach ($pool as $item) {
				if ((int)($item['qotd_id'] ?? 0) !== $excludeId) {
					$filtered[] = $item;
				}
			}
			if (!empty($filtered)) {
				$pool = $filtered;
			}
		}

		$count = count($pool);
		if ($forceRandom || $settings['rotation_mode'] === 'random') {
			$idx = random_int(0, $count - 1);
		} else {
			// Deterministic daily Quote of the Day based on YYYY-MM-DD
			$seed = abs((int)crc32('dowlen-qotd-' . $today));
			$idx = $seed % $count;
		}

		$chosen = $pool[$idx];
		$chosen['is_pinned'] = false;
		return $chosen;
	}

	public static function formatQuoteBodyHtml(string $quote): string
	{
		// Escape HTML except intentional <i>...</i> emphasis
		$escaped = htmlspecialchars($quote, ENT_QUOTES, 'UTF-8');
		$escaped = str_replace(array('&lt;i&gt;', '&lt;/i&gt;'), array('<em>', '</em>'), $escaped);
		return nl2br($escaped, false);
	}

	public static function renderWidget(?array $quoteRow = null, bool $innerOnly = false): string
	{
		$settings = self::getSettings();
		if ($quoteRow === null) {
			$quoteRow = self::getQuote(false, 0);
		}

		$id = (int)($quoteRow['qotd_id'] ?? 0);
		$quoteHtml = self::formatQuoteBodyHtml((string)($quoteRow['qotd_quote'] ?? ''));
		$attr = trim((string)($quoteRow['qotd_attribution'] ?? ''));
		$info = trim((string)($quoteRow['qotd_info'] ?? ''));
		$url  = trim((string)($quoteRow['qotd_source_url'] ?? ''));
		$tagsRaw = trim((string)($quoteRow['qotd_tags'] ?? ''));
		$isPinned = !empty($quoteRow['is_pinned']);

		$tags = array_values(array_filter(array_map('trim', explode(',', $tagsRaw))));
		$ajaxUrl = e_PLUGIN_ABS . self::getPluginFolder() . '/qotd_ajax.php';

		$inner = '<figure class="qotd-widget" data-qotd-id="' . $id . '">';
		if ($isPinned) {
			$inner .= '<div class="qotd-pinned-row"><span class="qotd-pinned-badge" title="Pinned quote for today">&#128204; Featured Quote</span></div>';
		}
		$inner .= '<blockquote class="qotd-quote-body">';
		$inner .= '<span class="qotd-quote-text">' . $quoteHtml . '</span>';
		$inner .= '</blockquote>';

		if ($attr !== '' || $info !== '' || ($settings['show_source'] && $url !== '')) {
			$inner .= '<figcaption class="qotd-attribution">';
			$inner .= '<span class="qotd-dash" aria-hidden="true">&mdash;&nbsp;</span>';
			if ($attr !== '') {
				$inner .= '<strong class="qotd-author">' . htmlspecialchars($attr, ENT_QUOTES, 'UTF-8') . '</strong>';
			}
			if ($info !== '') {
				if ($attr !== '') {
					$inner .= '<span class="qotd-sep">, </span>';
				}
				$inner .= '<cite class="qotd-info">' . htmlspecialchars($info, ENT_QUOTES, 'UTF-8') . '</cite>';
			}
			if ($settings['show_source'] && $url !== '' && preg_match('#^https?://#i', $url)) {
				$inner .= ' <a class="qotd-source-link" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener noreferrer" title="View quote source">&#8599; ' . htmlspecialchars(defined('LAN_QOTD_SOURCE_LINK') ? LAN_QOTD_SOURCE_LINK : 'Source', ENT_QUOTES, 'UTF-8') . '</a>';
			}
			$inner .= '</figcaption>';
		}

		$hasTags = ($settings['show_tags'] && !empty($tags));
		$hasNext = !empty($settings['show_next_btn']);

		if ($hasTags || $hasNext) {
			$inner .= '<div class="qotd-footer">';
			if ($hasTags) {
				$inner .= '<div class="qotd-tags" aria-label="Quote tags">';
				foreach ($tags as $t) {
					$inner .= '<span class="qotd-tag">#' . htmlspecialchars($t, ENT_QUOTES, 'UTF-8') . '</span>';
				}
				$inner .= '</div>';
			} else {
				$inner .= '<div class="qotd-tags"></div>';
			}
			if ($hasNext) {
				$inner .= '<button type="button" class="qotd-next-btn" data-qotd-action="next" title="Show another quote">';
				$inner .= '<span class="qotd-next-icon" aria-hidden="true">&#8635;</span> ';
				$inner .= '<span class="qotd-next-label">' . htmlspecialchars(defined('LAN_QOTD_ANOTHER_QUOTE') ? LAN_QOTD_ANOTHER_QUOTE : 'Another Quote', ENT_QUOTES, 'UTF-8') . '</span>';
				$inner .= '</button>';
			}
			$inner .= '</div>';
		}

		$inner .= '</figure>';

		if ($innerOnly) {
			return $inner;
		}

		return '<div class="qotd-widget-wrap" data-qotd-ajax-url="' . htmlspecialchars($ajaxUrl, ENT_QUOTES, 'UTF-8') . '" data-qotd-current-id="' . $id . '">' . $inner . '</div>';
	}

	private static function normKey(string $s): string
	{
		$s = strip_tags($s);
		$s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$s = strtolower((string)preg_replace('/[^a-zA-Z0-9]+/', '', $s));
		return substr($s, 0, 80);
	}
}

if (!class_exists('qotd_manager', false)) {
	class_alias('e107_qotd_manager', 'qotd_manager');
}
