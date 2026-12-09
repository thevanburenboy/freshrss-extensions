<?php

declare(strict_types=1);
/** Storage for the current FreshRSS user. */
final class AINotificationsDatabase extends Minz_ModelPdo {
	private const SETTINGS_MIGRATION_KEY = '__meta_settings_migrated_v1';
	private const SETTINGS_REVISION_KEY = '__meta_settings_revision';

	public function installSchema(): bool {
		$sql = [
			<<<'SQL'
			CREATE TABLE IF NOT EXISTS `_ai_notifications_queue` (
				id BIGSERIAL PRIMARY KEY,
				feed_id INTEGER NOT NULL,
				guid TEXT NOT NULL,
				is_update BOOLEAN NOT NULL DEFAULT FALSE,
				published_at TIMESTAMPTZ NULL,
				status VARCHAR(16) NOT NULL DEFAULT 'pending',
				attempts INTEGER NOT NULL DEFAULT 0,
				next_attempt_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
				last_error TEXT NULL,
				created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
				UNIQUE (feed_id, guid)
			)
			SQL,
			<<<'SQL'
			CREATE TABLE IF NOT EXISTS `_ai_notifications_results` (
				id BIGSERIAL PRIMARY KEY,
				entry_id VARCHAR(32) NULL,
				feed_id INTEGER NOT NULL,
				guid TEXT NOT NULL,
				entry_title TEXT NOT NULL DEFAULT '',
				entry_link TEXT NOT NULL DEFAULT '',
				feed_name TEXT NOT NULL DEFAULT '',
				score SMALLINT NOT NULL,
				topics TEXT NOT NULL,
				reason TEXT NOT NULL,
				interest_matches TEXT NOT NULL,
				decision VARCHAR(16) NOT NULL,
				provider VARCHAR(32) NOT NULL DEFAULT 'primary',
				model VARCHAR(255) NOT NULL,
				content_hash CHAR(40) NOT NULL,
				classified_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
				UNIQUE (feed_id, guid)
			)
			SQL,
			<<<'SQL'
			CREATE TABLE IF NOT EXISTS `_ai_notifications_feedback` (
				id BIGSERIAL PRIMARY KEY,
				feed_id INTEGER NOT NULL,
				guid TEXT NOT NULL,
				entry_id VARCHAR(32) NULL,
				feedback VARCHAR(32) NOT NULL,
				score_at_feedback SMALLINT NULL,
				decision_at_feedback VARCHAR(16) NULL,
				created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
				UNIQUE (feed_id, guid)
			)
			SQL,
			<<<'SQL'
			CREATE TABLE IF NOT EXISTS `_ai_notifications_settings` (
				setting_key VARCHAR(191) PRIMARY KEY,
				setting_value TEXT NOT NULL
			)
			SQL,
			<<<'SQL'
			CREATE TABLE IF NOT EXISTS `_ai_notifications_story_clusters` (
				id BIGSERIAL PRIMARY KEY,
				story_label TEXT NOT NULL DEFAULT '',
				story_summary TEXT NOT NULL DEFAULT '',
				last_headline TEXT NOT NULL DEFAULT '',
				created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
				last_activity_at TIMESTAMPTZ NULL,
				last_alert_at TIMESTAMPTZ NULL,
				alert_claimed_until TIMESTAMPTZ NULL
			)
			SQL,
			<<<'SQL'
			CREATE TABLE IF NOT EXISTS `_ai_notifications_read_history` (
				feed_id INTEGER NOT NULL,
				guid TEXT NOT NULL,
				first_seen_at BIGINT NOT NULL,
				auto_read_at_import SMALLINT NOT NULL CHECK (auto_read_at_import IN (0, 1)),
				article_url_key CHAR(64) NOT NULL,
				PRIMARY KEY (feed_id, guid)
			)
			SQL,
			'CREATE INDEX IF NOT EXISTS `_ai_read_history_seen_idx` ON `_ai_notifications_read_history` (first_seen_at)',
		];

		foreach ($sql as $statement) {
			if ($this->pdo->exec($statement) === false) {
				$info = $this->pdo->errorInfo();
				Minz_Log::error('AI Notifications schema error: ' . json_encode($info));
				return false;
			}
		}

		// Additive migrations for installations that already have the 0.1.0 results table.
		$migrations = [
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS entry_title TEXT NOT NULL DEFAULT \'\'',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS entry_link TEXT NOT NULL DEFAULT \'\'',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS feed_name TEXT NOT NULL DEFAULT \'\'',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS provider VARCHAR(32) NOT NULL DEFAULT \'primary\'',
			'ALTER TABLE `_ai_notifications_feedback` ADD COLUMN IF NOT EXISTS score_at_feedback SMALLINT NULL',
			<<<'SQL'
			UPDATE `_ai_notifications_feedback` AS f
			SET score_at_feedback = COALESCE(f.score_at_feedback, r.score)
			FROM `_ai_notifications_results` AS r
			WHERE r.feed_id = f.feed_id
				AND r.guid = f.guid
				AND f.score_at_feedback IS NULL
			SQL,
			<<<'SQL'
			UPDATE `_ai_notifications_feedback`
			SET feedback = CASE
				WHEN feedback IN ('good_notification', 'wish_notified') THEN 'good'
				WHEN feedback IN ('bad_notification', 'glad_skipped') THEN 'bad'
				ELSE feedback
			END
			WHERE feedback IN ('good_notification', 'wish_notified', 'bad_notification', 'glad_skipped')
			SQL,
			'ALTER TABLE `_ai_notifications_queue` ADD COLUMN IF NOT EXISTS is_update BOOLEAN NOT NULL DEFAULT FALSE',
			'ALTER TABLE `_ai_notifications_queue` ADD COLUMN IF NOT EXISTS published_at TIMESTAMPTZ NULL',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS article_url_key CHAR(64) NOT NULL DEFAULT \'\'',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS is_duplicate BOOLEAN NOT NULL DEFAULT FALSE',
			'CREATE INDEX IF NOT EXISTS ai_notifications_results_article_url_key_idx ON `_ai_notifications_results` (article_url_key)',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS story_id BIGINT NULL',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS story_label TEXT NOT NULL DEFAULT \'\'',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS coverage_type VARCHAR(32) NOT NULL DEFAULT \'new_story\'',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS base_score SMALLINT NOT NULL DEFAULT 0',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS trend_bonus SMALLINT NOT NULL DEFAULT 0',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS trend_source_count INTEGER NOT NULL DEFAULT 0',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS trend_pool_size INTEGER NOT NULL DEFAULT 0',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS category_id INTEGER NOT NULL DEFAULT 0',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS publisher_key VARCHAR(255) NOT NULL DEFAULT \'\'',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS trend_eligible BOOLEAN NOT NULL DEFAULT FALSE',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS suppression_reason VARCHAR(64) NOT NULL DEFAULT \'\'',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS was_notified BOOLEAN NOT NULL DEFAULT FALSE',
			'UPDATE `_ai_notifications_results` SET base_score = score WHERE base_score = 0 AND score <> 0',
			'CREATE INDEX IF NOT EXISTS ai_notifications_story_clusters_activity_idx ON `_ai_notifications_story_clusters` (last_activity_at)',
			'CREATE INDEX IF NOT EXISTS ai_notifications_results_story_time_idx ON `_ai_notifications_results` (story_id, classified_at) WHERE trend_eligible = TRUE',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS article_summary TEXT NOT NULL DEFAULT \'\'',
			'ALTER TABLE `_ai_notifications_results` ADD COLUMN IF NOT EXISTS coverage_reason TEXT NOT NULL DEFAULT \'\'',
		];
		foreach ($migrations as $statement) {
			if ($this->pdo->exec($statement) === false) {
				Minz_Log::error('AI Notifications schema migration failed: ' . json_encode($this->pdo->errorInfo()));
				return false;
			}
		}
		$this->backfillArticleUrlKeys();
		$this->backfillMissingStoryIds();

		if ($this->pdo->exec(
			'ALTER TABLE `_ai_notifications_results` ALTER COLUMN story_id SET NOT NULL'
		) === false) {
			Minz_Log::error('AI Notifications could not enforce non-null story IDs: ' . json_encode($this->pdo->errorInfo()));
			return false;
		}
		return true;
	}

/** @return array<string,mixed> */
public function getSettings(): array {
	$statement = $this->pdo->query(<<<'SQL'
		SELECT setting_key, setting_value
		FROM `_ai_notifications_settings`
		SQL);

	if ($statement === false) {
		throw new RuntimeException('Could not read AI Notifications settings.');
	}

	$settings = [];
	foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$key = $row['setting_key'] ?? null;
		$value = $row['setting_value'] ?? null;
		if (!is_string($key) || !is_string($value)) {
			continue;
		}
		$settings[$key] = $this->decodeSetting($value);
	}

	return $settings;
}

public function getSetting(string $key): mixed {
	$statement = $this->pdo->prepare(<<<'SQL'
		SELECT setting_value
		FROM `_ai_notifications_settings`
		WHERE setting_key = :setting_key
		SQL);

	if ($statement === false || !$statement->execute([':setting_key' => $key])) {
		throw new RuntimeException('Could not read an AI Notifications setting.');
	}

	$value = $statement->fetchColumn();
	return is_string($value) ? $this->decodeSetting($value) : null;
}

public function getSettingString(string $key): ?string {
	$value = $this->getSetting($key);
	return is_string($value) ? $value : null;
}

/**
 * Import the previous FreshRSS extension settings once, then add defaults.
 *
 * @param array<string,mixed> $legacySettings
 * @param array<string,mixed> $defaults
 */
public function initializeSettings(array $legacySettings, array $defaults): void {
	if ($this->getSetting(self::SETTINGS_MIGRATION_KEY) === true) {
		return;
	}

	if (!$this->pdo->beginTransaction()) {
		throw new RuntimeException('Could not begin AI Notifications settings migration.');
	}

	try {
		// Another request may have completed the migration while this one waited.
		if ($this->getSetting(self::SETTINGS_MIGRATION_KEY) !== true) {
			foreach ($legacySettings as $key => $value) {
				if (
					!is_string($key) ||
					$key === 'db_schema_version' ||
					str_starts_with($key, '__')
				) {
					continue;
				}
				$this->writeSetting($key, $value, overwrite: false);
			}

			foreach ($defaults as $key => $value) {
				$this->writeSetting($key, $value, overwrite: false);
			}

			$this->writeSetting(self::SETTINGS_REVISION_KEY, 0, overwrite: false);
			$this->writeSetting(self::SETTINGS_MIGRATION_KEY, true, overwrite: false);
		}

		if (!$this->pdo->commit()) {
			throw new RuntimeException('Could not commit AI Notifications settings migration.');
		}
	} catch (Throwable $e) {
		if ($this->pdo->inTransaction()) {
			$this->pdo->rollBack();
		}
		throw $e;
	}
}

/**
 * Save a complete settings form atomically.
 *
 * Returns null when the form revision is stale.
 *
 * @param array<string,mixed> $settings
 */
public function saveSettings(array $settings, int $expectedRevision): ?int {
	if ($expectedRevision < 0) {
		throw new InvalidArgumentException('Invalid AI Notifications settings revision.');
	}
	foreach ($settings as $key => $_value) {
		if (!is_string($key) || $key === '' || str_starts_with($key, '__')) {
			throw new InvalidArgumentException('Invalid AI Notifications setting key.');
		}
	}

	if (!$this->pdo->beginTransaction()) {
		throw new RuntimeException('Could not begin AI Notifications settings save.');
	}

	try {
		$nextRevision = $expectedRevision + 1;
		$statement = $this->pdo->prepare(<<<'SQL'
			UPDATE `_ai_notifications_settings`
			SET setting_value = :next_revision
			WHERE setting_key = :revision_key
				AND setting_value = :expected_revision
			SQL);

		if (
			$statement === false ||
			!$statement->execute([
				':next_revision' => $this->encodeSetting($nextRevision),
				':revision_key' => self::SETTINGS_REVISION_KEY,
				':expected_revision' => $this->encodeSetting($expectedRevision),
			])
		) {
			throw new RuntimeException('Could not update AI Notifications settings revision.');
		}

		if ($statement->rowCount() !== 1) {
			$this->pdo->rollBack();
			return null;
		}

		foreach ($settings as $key => $value) {
			$this->writeSetting($key, $value, overwrite: true);
		}

		if (!$this->pdo->commit()) {
			throw new RuntimeException('Could not commit AI Notifications settings.');
		}

		return $nextRevision;
	} catch (Throwable $e) {
		if ($this->pdo->inTransaction()) {
			$this->pdo->rollBack();
		}
		throw $e;
	}
}

/** Save one runtime value, without rewriting other settings. */
public function setSetting(string $key, mixed $value): void {
	if ($key === '' || str_starts_with($key, '__')) {
		throw new InvalidArgumentException('Invalid AI Notifications setting key.');
	}
	$this->writeSetting($key, $value, overwrite: true);
}

private function writeSetting(string $key, mixed $value, bool $overwrite): void {
	$sql = <<<'SQL'
		INSERT INTO `_ai_notifications_settings` (setting_key, setting_value)
		VALUES (:setting_key, :setting_value)
		SQL;

	if ($this->pdo->dbType() === 'mysql') {
		$sql .= $overwrite
			? ' ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
			: ' ON DUPLICATE KEY UPDATE setting_key = setting_key';
	} else {
		$sql .= $overwrite
			? ' ON CONFLICT (setting_key) DO UPDATE SET setting_value = EXCLUDED.setting_value'
			: ' ON CONFLICT (setting_key) DO NOTHING';
	}

	$statement = $this->pdo->prepare($sql);
	if (
		$statement === false ||
		!$statement->execute([
			':setting_key' => $key,
			':setting_value' => $this->encodeSetting($value),
		])
	) {
		$error = $statement === false ? $this->pdo->errorInfo() : $statement->errorInfo();
		throw new RuntimeException(
			'Could not write an AI Notifications setting: ' . json_encode($error)
		);
	}
}

private function encodeSetting(mixed $value): string {
	return json_encode(
		$value,
		JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
	);
}

private function decodeSetting(string $value): mixed {
	try {
		return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
	} catch (JsonException $e) {
		throw new RuntimeException('Invalid AI Notifications setting data.', 0, $e);
	}
}

	/** Space request starts across refresh workers for the current FreshRSS user. */
	public function waitForClassificationRequestSlot(int $requestsPerMinute): void {
		$intervalMs = (int)ceil(60_000 / $requestsPerMinute);
		$params = [':interval_ms' => $intervalMs];

		$claim = $this->pdo->prepare(<<<'SQL'
			INSERT INTO `_ai_notifications_settings` AS pacing (setting_key, setting_value)
			VALUES ('__meta_last_classification_request_ms',
				CEIL(EXTRACT(EPOCH FROM clock_timestamp()) * 1000)::bigint::text)
			ON CONFLICT (setting_key) DO UPDATE
			SET setting_value = CEIL(EXTRACT(EPOCH FROM clock_timestamp()) * 1000)::bigint::text
			WHERE pacing.setting_value::bigint + CAST(:interval_ms AS BIGINT)
				<= FLOOR(EXTRACT(EPOCH FROM clock_timestamp()) * 1000)::bigint
			RETURNING setting_value
			SQL);

		$wait = $this->pdo->prepare(<<<'SQL'
			SELECT GREATEST(
				1,
				setting_value::bigint + CAST(:interval_ms AS BIGINT)
					- FLOOR(EXTRACT(EPOCH FROM clock_timestamp()) * 1000)::bigint
			)
			FROM `_ai_notifications_settings`
			WHERE setting_key = '__meta_last_classification_request_ms'
			SQL);

		if ($claim === false || $wait === false) {
			throw new RuntimeException('Could not prepare AI Notifications request pacing.');
		}

		while (true) {
			if (!$claim->execute($params)) {
				throw new RuntimeException('Could not claim an AI Notifications request slot.');
			}
			$claimed = $claim->fetchColumn() !== false;
			$claim->closeCursor();

			if ($claimed) {
				return;
			}

			if (!$wait->execute($params)) {
				throw new RuntimeException('Could not read the AI Notifications request interval.');
			}
			$waitMs = $wait->fetchColumn();
			$wait->closeCursor();

			if ($waitMs === false) {
				throw new RuntimeException('Could not find the AI Notifications pacing timestamp.');
			}

			$waitMs = (int)$waitMs;
			time_nanosleep(intdiv($waitMs, 1000), ($waitMs % 1000) * 1_000_000);
		}
	}

	public function enqueue(int $feedId, string $guid, bool $isUpdate = false, ?int $publishedAt = null): void {
		$statement = $this->pdo->prepare(<<<'SQL'
			INSERT INTO `_ai_notifications_queue` AS queue_row (feed_id, guid, is_update, published_at)
			VALUES (:feed_id, :guid, :is_update, :published_at)
			ON CONFLICT (feed_id, guid) DO UPDATE SET
				status = 'pending',
				attempts = 0,
				next_attempt_at = CURRENT_TIMESTAMP,
				last_error = NULL,
				is_update = TRUE,
				published_at = COALESCE(EXCLUDED.published_at, queue_row.published_at),
				updated_at = CURRENT_TIMESTAMP
			WHERE EXCLUDED.is_update
			SQL);
		$statement->bindValue(':feed_id', $feedId, PDO::PARAM_INT);
		$statement->bindValue(':guid', $guid, PDO::PARAM_STR);
		$statement->bindValue(':is_update', $isUpdate, PDO::PARAM_BOOL);
		$statement->bindValue(
			':published_at',
			$publishedAt === null ? null : gmdate('Y-m-d\TH:i:s\Z', $publishedAt),
			$publishedAt === null ? PDO::PARAM_NULL : PDO::PARAM_STR
		);

		if (!$statement->execute()) {
			throw new RuntimeException(
				'AI Notifications queue insert failed: ' . json_encode($statement->errorInfo())
			);
		}
	}

	/** @return list<array{id:int,feed_id:int,guid:string,attempts:int,is_update:int}> */
	public function claimBatch(int $limit): array {
		$limit = max(1, min(100, $limit));
		$this->pdo->exec(<<<'SQL'
			UPDATE `_ai_notifications_queue`
			SET status = 'pending', updated_at = CURRENT_TIMESTAMP,
				last_error = COALESCE(last_error, 'Recovered stale processing lease.')
			WHERE status = 'processing'
				AND updated_at < CURRENT_TIMESTAMP - INTERVAL '2 hours'
			SQL);

		$statement = $this->pdo->prepare(<<<'SQL'
			WITH picked AS (
				SELECT id
				FROM `_ai_notifications_queue`
				WHERE status = 'pending' AND next_attempt_at <= CURRENT_TIMESTAMP
				ORDER BY id
				LIMIT :limit
				FOR UPDATE SKIP LOCKED
			)
			UPDATE `_ai_notifications_queue` AS jobs
			SET status = 'processing', updated_at = CURRENT_TIMESTAMP
			FROM picked
			WHERE jobs.id = picked.id
			RETURNING jobs.id, jobs.feed_id, jobs.guid, jobs.attempts,
				CASE WHEN jobs.is_update THEN 1 ELSE 0 END AS is_update
			SQL);
		$statement->bindValue(':limit', $limit, PDO::PARAM_INT);
		$statement->execute();
		$rows = $statement->fetchAll(PDO::FETCH_ASSOC);
		return is_array($rows) ? $rows : [];
	}

	public function complete(int $jobId): void {
		$statement = $this->pdo->prepare(<<<'SQL'
			UPDATE `_ai_notifications_queue`
			SET status = 'done', last_error = NULL, is_update = FALSE,
				updated_at = CURRENT_TIMESTAMP
			WHERE id = :id
			SQL);
		$statement->execute([':id' => $jobId]);
	}

	public function skip(int $jobId, string $reason): void {
		$statement = $this->pdo->prepare(<<<'SQL'
			UPDATE `_ai_notifications_queue`
			SET status = 'skipped', last_error = :reason, updated_at = CURRENT_TIMESTAMP
			WHERE id = :id
			SQL);
		$statement->execute([':id' => $jobId, ':reason' => mb_substr($reason, 0, 500)]);
	}

	public function retry(int $jobId, int $previousAttempts, string $error): void {
		$attempts = $previousAttempts + 1;
		$failed = $attempts >= 5;
		$delaySeconds = min(3600, 60 * (2 ** min($attempts - 1, 5)));
		$nextAttempt = date(DATE_ATOM, time() + $delaySeconds);
		$statement = $this->pdo->prepare(<<<'SQL'
			UPDATE `_ai_notifications_queue`
			SET status = :status,
				attempts = :attempts,
				next_attempt_at = :next_attempt_at,
				last_error = :last_error,
				updated_at = CURRENT_TIMESTAMP
			WHERE id = :id
			SQL);
		$statement->execute([
			':status' => $failed ? 'failed' : 'pending',
			':attempts' => $attempts,
			':next_attempt_at' => $nextAttempt,
			':last_error' => mb_substr($error, 0, 1000),
			':id' => $jobId,
		]);
		Minz_Log::warning('AI Notifications job ' . $jobId . ' ' . ($failed ? 'failed permanently' : 'will retry') . ': ' . $error);
	}

	public function deferClaimedJobs(
		array $jobIds,
		?int $attemptedJobId,
		int $retryAt,
		string $reason
	): int {
		$jobIds = array_values(array_unique(array_filter(
			array_map('intval', $jobIds),
			static fn(int $id): bool => $id > 0
		)));

		if ($jobIds === []) {
			return 0;
		}

		$placeholders = [];
		$params = [
			':attempted_job_id' => $attemptedJobId,
			':next_attempt_at' => date(DATE_ATOM, $retryAt),
			':last_error' => mb_substr($reason, 0, 1000),
		];

		foreach ($jobIds as $index => $jobId) {
			$placeholder = ':job_' . $index;
			$placeholders[] = $placeholder;
			$params[$placeholder] = $jobId;
		}

		$inClause = implode(', ', $placeholders);
		$statement = $this->pdo->prepare(<<<SQL
			UPDATE `_ai_notifications_queue`
			SET status = 'pending',
				attempts = attempts + CASE
					WHEN id = :attempted_job_id THEN 1
					ELSE 0
				END,
				next_attempt_at = :next_attempt_at,
				last_error = :last_error,
				updated_at = CURRENT_TIMESTAMP
			WHERE status = 'processing'
				AND id IN ({$inClause})
			SQL);
		$statement->execute($params);

		return $statement->rowCount();
	}

	public function recordReadHistoryArticle(FreshRSS_Entry $entry): void {
		// Match the GUID normalization used by FreshRSS_EntryDAO::addEntry().
		$guid = safe_ascii(substr($entry->guid(), 0, 767));
		if ($guid === '') {
			return;
		}

		$sql = <<<'SQL'
			INSERT INTO `_ai_notifications_read_history`
				(feed_id, guid, first_seen_at, auto_read_at_import, article_url_key)
			VALUES (:feed_id, :guid, :first_seen_at, :auto_read, :article_url_key)
			ON CONFLICT (feed_id, guid) DO NOTHING
			SQL;
		$statement = $this->pdo->prepare($sql);
		if ($statement === false || !$statement->execute([
			':feed_id' => $entry->feedId(),
			':guid' => $guid,
			':first_seen_at' => time(),
			':auto_read' => $entry->isRead() === true ? 1 : 0,
			':article_url_key' => self::articleUrlKey($entry),
		])) {
			throw new RuntimeException('Could not record the article for read history.');
		}
	}

	public function pruneReadHistory(int $oldest): void {
		$statement = $this->pdo->prepare(
			'DELETE FROM `_ai_notifications_read_history` WHERE first_seen_at < :oldest'
		);
		if ($statement === false || !$statement->execute([':oldest' => $oldest])) {
			throw new RuntimeException('Could not prune expired read history.');
		}
	}

	/**
	 * A null category_id identifies the all-feeds aggregate for that source.
	 *
	 * @param list<array{feed_id:int,category_id:int,source_key:string,website_host:?string}> $feeds
	 * @return list<array<string,mixed>>
	 */
	public function readHistoryCounts(array $feeds, int $oldest, int $newest, int $maxAgeSeconds): array {
		if ($feeds === []) {
			return [];
		}

		$sql = <<<'SQL'
			WITH samples AS (
				SELECT f.category_id, f.source_key,
					CASE WHEN f.website_host IS NULL THEN h.guid
						ELSE CAST(h.article_url_key AS text) END AS article_key,
					e.is_read
				FROM jsonb_to_recordset(CAST(:feeds AS jsonb))
					AS f(feed_id integer, category_id integer, source_key text, website_host text)
				JOIN `_ai_notifications_read_history` h ON h.feed_id = f.feed_id
				JOIN `_entry` e ON e.id_feed = h.feed_id AND e.guid = h.guid
				WHERE h.auto_read_at_import = 0
				AND e.date > h.first_seen_at - CAST(:max_age_seconds AS bigint)
					AND h.first_seen_at >= :oldest AND h.first_seen_at <= :newest
			), unique_articles AS (
				SELECT category_id, source_key, article_key, MAX(is_read) AS is_read
				FROM samples
				GROUP BY GROUPING SETS (
					(category_id, source_key, article_key),
					(source_key, article_key)
				)
			)
			SELECT category_id, source_key, COUNT(*) AS eligible_articles, SUM(is_read) AS marked_read
			FROM unique_articles
			GROUP BY category_id, source_key
			SQL;
		$statement = $this->pdo->prepare($sql);
		if ($statement === false || !$statement->execute([
			':feeds' => json_encode($feeds, JSON_THROW_ON_ERROR),
			':oldest' => $oldest,
			':newest' => $newest,
			':max_age_seconds' => $maxAgeSeconds,
		])) {
			throw new RuntimeException('Could not calculate read-history counts.');
		}

		return $statement->fetchAll(PDO::FETCH_ASSOC);
	}

	public static function articleUrlKey(FreshRSS_Entry $entry): string {
		return self::articleUrlKeyFromValues(
			$entry->link(),
			$entry->guid(),
			$entry->feedId()
		);
	}

	private static function articleUrlKeyFromValues(string $link, string $guid, int $feedId): string {
		$link = html_entity_decode(trim($link), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$key = self::urlKeyFromString($link);

		if ($key !== '') {
			return $key;
		}

		$key = self::urlKeyFromString(trim($guid));
		if ($key !== '') {
			return $key;
		}

		// Keep entries without an HTTP(S) article URL distinct by feed and GUID.
		return hash('sha256', "non-url\n" . $feedId . "\n" . $guid);
	}

	private static function urlKeyFromString(string $url): string {
		$parts = parse_url($url);
		if (
			!is_array($parts) ||
			!isset($parts['scheme'], $parts['host']) ||
			isset($parts['user']) ||
			isset($parts['pass'])
		) {
			return '';
		}

		$scheme = strtolower((string)$parts['scheme']);
		if (!in_array($scheme, ['http', 'https'], true)) {
			return '';
		}

		$host = strtolower(rtrim((string)$parts['host'], '.'));
		if ($host === '') {
			return '';
		}

		$port = isset($parts['port']) ? (int)$parts['port'] : null;
		$isDefaultPort =
			($scheme === 'http' && $port === 80) ||
			($scheme === 'https' && $port === 443);
		$portPart = $port !== null && !$isDefaultPort ? ':' . $port : '';

		$path = (string)($parts['path'] ?? '/');
		if ($path === '') {
			$path = '/';
		} elseif ($path !== '/') {
			$path = rtrim($path, '/');
			if ($path === '') {
				$path = '/';
			}
		}

		$trackingNames = [
			'fbclid', 'gclid', 'dclid', 'gbraid', 'wbraid', 'msclkid',
			'mc_cid', 'mc_eid', 'igshid', '_ga', '_gl',
		];

		$queryParts = [];
		foreach (explode('&', (string)($parts['query'] ?? '')) as $pair) {
			if ($pair === '') {
				continue;
			}

			[$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
			$decodedName = urldecode($name);
			$lowerName = strtolower($decodedName);

			if (
				str_starts_with($lowerName, 'utm_') ||
				in_array($lowerName, $trackingNames, true)
			) {
				continue;
			}

			$queryParts[] = rawurlencode($decodedName) . '=' . rawurlencode(urldecode($value));
		}

		sort($queryParts, SORT_STRING);

		// Scheme and fragment are omitted; content-identifying query parameters remain.
		$normalizedUrl = $host . $portPart . $path;
		if ($queryParts !== []) {
			$normalizedUrl .= '?' . implode('&', $queryParts);
		}

		return hash('sha256', $normalizedUrl);
	}

	private function backfillArticleUrlKeys(): void {
		$statement = $this->pdo->query(<<<'SQL'
			SELECT id, entry_id, feed_id, guid, entry_link
			FROM `_ai_notifications_results`
			ORDER BY entry_id ASC NULLS LAST, id ASC
			SQL);

		if ($statement === false) {
			throw new RuntimeException('Could not load AI Notifications results for URL-key migration.');
		}

		$update = $this->pdo->prepare(<<<'SQL'
			UPDATE `_ai_notifications_results`
			SET article_url_key = :article_url_key,
				is_duplicate = :is_duplicate
			WHERE id = :id
			SQL);

		if ($update === false) {
			throw new RuntimeException('Could not prepare AI Notifications URL-key migration.');
		}

		$seen = [];
		foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$urlKey = self::articleUrlKeyFromValues(
				(string)($row['entry_link'] ?? ''),
				(string)($row['guid'] ?? ''),
				(int)($row['feed_id'] ?? 0)
			);
			$isDuplicate = isset($seen[$urlKey]);
			$seen[$urlKey] = true;

			$update->execute([
				':article_url_key' => $urlKey,
				':is_duplicate' => $isDuplicate,
				':id' => (int)$row['id'],
			]);
		}
	}

	private function backfillMissingStoryIds(): void {
		$rows = $this->pdo->query(<<<'SQL'
			SELECT id, guid, entry_title, classified_at
			FROM `_ai_notifications_results`
			WHERE story_id IS NULL
			ORDER BY id
			SQL);

		if ($rows === false) {
			throw new RuntimeException('Could not load results needing story IDs.');
		}

		$insert = $this->pdo->prepare(<<<'SQL'
			INSERT INTO `_ai_notifications_story_clusters`
				(story_label, story_summary, last_headline, created_at, last_activity_at)
			VALUES
				(:label, '', :headline, :classified_at, :classified_at)
			RETURNING id
			SQL);

		$update = $this->pdo->prepare(<<<'SQL'
			UPDATE `_ai_notifications_results`
			SET story_id = :story_id, story_label = :story_label
			WHERE id = :result_id AND story_id IS NULL
			SQL);

		if ($insert === false || $update === false) {
			throw new RuntimeException('Could not prepare the story ID backfill.');
		}

		while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
			$label = trim((string)($row['entry_title'] ?? ''));
			if ($label === '') {
				$label = (string)$row['guid'];
			}
			$label = mb_substr($label, 0, 160);

			if (!$insert->execute([
				':label' => $label,
				':headline' => mb_substr($label, 0, 240),
				':classified_at' => $row['classified_at'],
			])) {
				throw new RuntimeException('Could not create a cluster for an existing result.');
			}

			$storyId = (int)$insert->fetchColumn();
			if (!$update->execute([
				':story_id' => $storyId,
				':story_label' => $label,
				':result_id' => (int)$row['id'],
			])) {
				throw new RuntimeException('Could not assign a story ID to an existing result.');
			}
		}
	}

	public function hasPriorArticleUrlKey(string $urlKey, int $feedId, string $guid): bool {
		$statement = $this->pdo->prepare(<<<'SQL'
			SELECT 1
			FROM `_ai_notifications_results`
			WHERE article_url_key = :article_url_key
				AND NOT (feed_id = :feed_id AND guid = :guid)
			LIMIT 1
			SQL);

		$statement->execute([
			':article_url_key' => $urlKey,
			':feed_id' => $feedId,
			':guid' => $guid,
		]);

		return $statement->fetchColumn() !== false;
	}

	public function getResultIsDuplicate(int $feedId, string $guid): ?bool {
		$statement = $this->pdo->prepare(<<<'SQL'
			SELECT CASE WHEN is_duplicate THEN 1 ELSE 0 END
			FROM `_ai_notifications_results`
			WHERE feed_id = :feed_id AND guid = :guid
			SQL);
		$statement->execute([':feed_id' => $feedId, ':guid' => $guid]);

		$value = $statement->fetchColumn();
		return $value === false ? null : (int)$value === 1;
	}

	public static function contentHash(FreshRSS_Entry $entry): string {
		return sha1($entry->title() . "\n" . strip_tags($entry->content()) . "\n" . $entry->link());
	}

	public function getResultContentHash(int $feedId, string $guid): ?string {
		$statement = $this->pdo->prepare(<<<'SQL'
			SELECT content_hash
			FROM `_ai_notifications_results`
			WHERE feed_id = :feed_id AND guid = :guid
			SQL);
		$statement->execute([':feed_id' => $feedId, ':guid' => $guid]);
		$hash = $statement->fetchColumn();
		return is_string($hash) ? rtrim($hash) : null;
	}

	public function getResultDecision(int $feedId, string $guid): ?string {
		$statement = $this->pdo->prepare(<<<'SQL'
			SELECT decision
			FROM `_ai_notifications_results`
			WHERE feed_id = :feed_id AND guid = :guid
			SQL);
		$statement->execute([':feed_id' => $feedId, ':guid' => $guid]);
		$decision = $statement->fetchColumn();
		return is_string($decision) ? $decision : null;
	}

	public static function publisherKey(FreshRSS_Feed $feed): string {
		$host = parse_url($feed->url(), PHP_URL_HOST);
		if (is_string($host) && $host !== '') {
			$host = strtolower(rtrim($host, '.'));
			$host = preg_replace('/^www\./', '', $host) ?? $host;
			return $host;
		}

		return 'feed:' . $feed->id();
	}

	/** @return list<array<string,mixed>> */
	public function listActiveStoryClusters(
		int $lookbackHours,
		?int $excludeFeedId = null,
		?string $excludeGuid = null,
		int $articleHistoryLimit = 10
	): array {
		$lookbackHours = max(1, min(48, $lookbackHours));
		$articleHistoryLimit = max(0, min(50, $articleHistoryLimit));

		$sql = <<<SQL
			SELECT id, story_label, story_summary, last_headline, last_activity_at, last_alert_at
			FROM `_ai_notifications_story_clusters`
			WHERE last_activity_at >= CURRENT_TIMESTAMP - INTERVAL '{$lookbackHours} hours'
			ORDER BY last_activity_at DESC, id DESC
			SQL;

		$statement = $this->pdo->query($sql);
		$clusters = $statement === false ? false : $statement->fetchAll(PDO::FETCH_ASSOC);
		if (!is_array($clusters) || $clusters === []) {
			return [];
		}

		if ($articleHistoryLimit === 0) {
			foreach ($clusters as &$cluster) {
				$cluster['recent_articles'] = [];
			}
			unset($cluster);
			return $clusters;
		}


		$storyIds = array_map(
			static fn(array $cluster): int => (int)$cluster['id'],
			$clusters
		);
		$storyIdList = implode(', ', $storyIds);

		$excludeCurrentSql = '';
		$articleParams = [];
		if ($excludeFeedId !== null && $excludeGuid !== null) {
			$excludeCurrentSql = 'AND NOT (feed_id = :exclude_feed_id AND guid = :exclude_guid)';
			$articleParams = [
				':exclude_feed_id' => $excludeFeedId,
				':exclude_guid' => $excludeGuid,
			];
		}

		$articleSql = <<<SQL
			WITH ranked_articles AS (
				SELECT story_id, entry_title, article_summary, feed_name, classified_at,
					ROW_NUMBER() OVER (
						PARTITION BY story_id
						ORDER BY classified_at DESC, id DESC
					) AS article_rank
				FROM `_ai_notifications_results`
				WHERE story_id IN ({$storyIdList})
					AND trend_eligible = TRUE
					AND article_summary <> ''
					AND classified_at >= CURRENT_TIMESTAMP - INTERVAL '{$lookbackHours} hours'
					{$excludeCurrentSql}
			)
			SELECT story_id, entry_title, article_summary, feed_name, classified_at
			FROM ranked_articles
			WHERE article_rank <= {$articleHistoryLimit}
			ORDER BY story_id, classified_at DESC
			SQL;

		$articleStatement = $this->pdo->prepare($articleSql);
		if ($articleStatement === false || !$articleStatement->execute($articleParams)) {
			throw new RuntimeException('Could not load recent article summaries for story clusters.');
		}

		$articlesByStory = [];
		while ($article = $articleStatement->fetch(PDO::FETCH_ASSOC)) {
			$storyId = (int)$article['story_id'];
			$articlesByStory[$storyId][] = [
				'title' => (string)$article['entry_title'],
				'article_summary' => (string)$article['article_summary'],
				'publisher' => (string)$article['feed_name'],
				'classified_at' => (string)$article['classified_at'],
			];
		}

		foreach ($clusters as &$cluster) {
			$cluster['recent_articles'] = $articlesByStory[(int)$cluster['id']] ?? [];
		}
		unset($cluster);

		return $clusters;
	}

	public function createStoryCluster(string $label, string $summary): int {
		$statement = $this->pdo->prepare(<<<'SQL'
			INSERT INTO `_ai_notifications_story_clusters` (story_label, story_summary)
			VALUES (:story_label, :story_summary)
			RETURNING id
			SQL);

		if ($statement === false || !$statement->execute([
			':story_label' => mb_substr($label, 0, 160),
			':story_summary' => mb_substr($summary, 0, 600),
		])) {
			throw new RuntimeException('Could not create an AI Notifications story cluster.');
		}

		return (int)$statement->fetchColumn();
	}

	public function updateStoryClusterActivity(
		int $storyId,
		string $label,
		string $summary,
		string $headline
	): void {
		$statement = $this->pdo->prepare(<<<'SQL'
			UPDATE `_ai_notifications_story_clusters`
			SET story_label = CASE WHEN :story_label <> '' THEN :story_label ELSE story_label END,
				story_summary = CASE WHEN :story_summary <> '' THEN :story_summary ELSE story_summary END,
				last_headline = :last_headline,
				last_activity_at = CURRENT_TIMESTAMP
			WHERE id = :id
			SQL);

		$statement->execute([
			':story_label' => mb_substr($label, 0, 160),
			':story_summary' => mb_substr($summary, 0, 600),
			':last_headline' => mb_substr(
				trim(preg_replace('/\s+/u', ' ', strip_tags($headline)) ?? ''),
				0,
				240
			),
			':id' => $storyId,
		]);
	}

	public function cleanupStoryClusters(int $inactiveHours): int {
		$inactiveHours = max(2, min(96, $inactiveHours));
		$statement = $this->pdo->prepare(<<<SQL
			DELETE FROM `_ai_notifications_story_clusters`
			WHERE COALESCE(last_activity_at, created_at)
				< CURRENT_TIMESTAMP - INTERVAL '{$inactiveHours} hours'
			SQL);

		if ($statement === false || !$statement->execute()) {
			throw new RuntimeException('Could not clean up expired AI Notifications story clusters.');
		}

		return $statement->rowCount();
	}

	public function countStoryPublishers(
		int $storyId,
		int $lookbackHours,
		?int $categoryId,
		int $feedId,
		string $guid,
		string $publisherKey
	): int {
		$lookbackHours = max(1, min(48, $lookbackHours));
		$categoryFilter = $categoryId === null ? '' : ' AND category_id = :category_id';

		$sql = <<<SQL
			SELECT COUNT(DISTINCT publisher_key)
			FROM (
				SELECT publisher_key
				FROM `_ai_notifications_results`
				WHERE story_id = :story_id
					AND trend_eligible = TRUE
					AND classified_at >= CURRENT_TIMESTAMP - INTERVAL '{$lookbackHours} hours'
					AND NOT (feed_id = :feed_id AND guid = :guid)
					{$categoryFilter}
				UNION
				SELECT :publisher_key
			) AS story_publishers
			SQL;

		$statement = $this->pdo->prepare($sql);
		$params = [
			':story_id' => $storyId,
			':feed_id' => $feedId,
			':guid' => $guid,
			':publisher_key' => $publisherKey,
		];
		if ($categoryId !== null) {
			$params[':category_id'] = $categoryId;
		}

		if ($statement === false || !$statement->execute($params)) {
			throw new RuntimeException('Could not count AI Notifications story publishers.');
		}

		return (int)$statement->fetchColumn();
	}

	/** @param array<string,mixed> $result */
	public function saveResult(
		FreshRSS_Entry $entry,
		array $result,
		string $decision,
		bool $isDuplicate,
		int $storyId,
		bool $trendEligible,
		int $categoryId,
		string $publisherKey,
		string $suppressionReason
	): void {
		$contentHash = self::contentHash($entry);
		$articleUrlKey = self::articleUrlKey($entry);
		$feedName = html_entity_decode($entry->feed()?->name() ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');

		$statement = $this->pdo->prepare(<<<'SQL'
			INSERT INTO `_ai_notifications_results`
				(entry_id, feed_id, guid, entry_title, entry_link, feed_name,
				score, base_score, trend_bonus, trend_source_count, trend_pool_size,
				topics, reason, article_summary, interest_matches, decision, provider, model, content_hash,
				article_url_key, is_duplicate, story_id, story_label, coverage_type, coverage_reason,
				category_id, publisher_key, trend_eligible, suppression_reason,
				was_notified, classified_at)
			VALUES
				(:entry_id, :feed_id, :guid, :entry_title, :entry_link, :feed_name,
				:score, :base_score, :trend_bonus, :trend_source_count, :trend_pool_size,
				:topics, :reason, :article_summary, :interest_matches, :decision, :provider, :model, :content_hash,
				:article_url_key, :is_duplicate, :story_id, :story_label, :coverage_type, :coverage_reason,
				:category_id, :publisher_key, :trend_eligible, :suppression_reason,
				FALSE, CURRENT_TIMESTAMP)
			ON CONFLICT (feed_id, guid) DO UPDATE SET
				entry_id = EXCLUDED.entry_id,
				entry_title = EXCLUDED.entry_title,
				entry_link = EXCLUDED.entry_link,
				feed_name = EXCLUDED.feed_name,
				score = EXCLUDED.score,
				base_score = EXCLUDED.base_score,
				trend_bonus = EXCLUDED.trend_bonus,
				trend_source_count = EXCLUDED.trend_source_count,
				trend_pool_size = EXCLUDED.trend_pool_size,
				topics = EXCLUDED.topics,
				reason = EXCLUDED.reason,
				article_summary = EXCLUDED.article_summary,
				interest_matches = EXCLUDED.interest_matches,
				decision = EXCLUDED.decision,
				provider = EXCLUDED.provider,
				model = EXCLUDED.model,
				content_hash = EXCLUDED.content_hash,
				article_url_key = EXCLUDED.article_url_key,
				is_duplicate = EXCLUDED.is_duplicate,
				story_id = EXCLUDED.story_id,
				story_label = EXCLUDED.story_label,
				coverage_type = EXCLUDED.coverage_type,
				coverage_reason = EXCLUDED.coverage_reason,
				category_id = EXCLUDED.category_id,
				publisher_key = EXCLUDED.publisher_key,
				trend_eligible = EXCLUDED.trend_eligible,
				suppression_reason = EXCLUDED.suppression_reason,
				was_notified = FALSE,
				classified_at = CURRENT_TIMESTAMP
			SQL);

		if ($statement === false || !$statement->execute([
			':entry_id' => $entry->id(),
			':feed_id' => $entry->feedId(),
			':guid' => $entry->guid(),
			':entry_title' => html_entity_decode($entry->title(), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
			':entry_link' => html_entity_decode($entry->link(), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
			':feed_name' => $feedName,
			':score' => $result['score'],
			':base_score' => $result['base_score'],
			':trend_bonus' => $result['trend_bonus'],
			':trend_source_count' => $result['trend_source_count'],
			':trend_pool_size' => $result['trend_pool_size'],
			':topics' => json_encode($result['topics'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
			':reason' => $result['reason'],
			':article_summary' => $result['article_summary'],
			':interest_matches' => json_encode($result['interest_matches'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
			':decision' => $decision,
			':provider' => $result['provider'],
			':model' => $result['model'],
			':content_hash' => $contentHash,
			':article_url_key' => $articleUrlKey,
			':is_duplicate' => $isDuplicate ? '1' : '0',
			':story_id' => $storyId,
			':story_label' => $result['story_label'],
			':coverage_type' => $result['coverage_type'],
			':coverage_reason' => in_array($result['coverage_type'], ['analysis', 'substantive_update'], true)
				? ($result['coverage_reason'] ?? '')
				: '',
			':category_id' => $categoryId,
			':publisher_key' => $publisherKey,
			':trend_eligible' => $trendEligible ? '1' : '0',
			':suppression_reason' => $suppressionReason,
		])) {
			throw new RuntimeException(
				'Could not save AI Notifications classification result: ' .
				json_encode($statement === false ? $this->pdo->errorInfo() : $statement->errorInfo())
			);
		}
	}

	public function hasRecentStoryAlert(int $storyId, int $lookbackHours): bool {
		$lookbackHours = max(1, min(48, $lookbackHours));
		$sql = <<<SQL
			SELECT 1
			FROM `_ai_notifications_story_clusters`
			WHERE id = :id
				AND (
					last_alert_at >= CURRENT_TIMESTAMP - INTERVAL '{$lookbackHours} hours'
					OR alert_claimed_until > CURRENT_TIMESTAMP
				)
			LIMIT 1
			SQL;
		$statement = $this->pdo->prepare($sql);
		$statement->execute([':id' => $storyId]);
		return $statement->fetchColumn() !== false;
	}

	public function claimStoryAlert(int $storyId, int $lookbackHours): bool {
		$lookbackHours = max(1, min(48, $lookbackHours));
		$statement = $this->pdo->prepare(<<<SQL
			UPDATE `_ai_notifications_story_clusters`
			SET alert_claimed_until = CURRENT_TIMESTAMP + INTERVAL '2 minutes'
			WHERE id = :id
				AND (
					last_alert_at IS NULL
					OR last_alert_at < CURRENT_TIMESTAMP - INTERVAL '{$lookbackHours} hours'
				)
				AND (alert_claimed_until IS NULL OR alert_claimed_until < CURRENT_TIMESTAMP)
			SQL);
		$statement->execute([':id' => $storyId]);
		return $statement->rowCount() === 1;
	}

	public function completeStoryAlert(int $storyId, bool $delivered, bool $clearClaim = true): void {
		$statement = $this->pdo->prepare(<<<'SQL'
			UPDATE `_ai_notifications_story_clusters`
			SET last_alert_at = CASE WHEN :delivered THEN CURRENT_TIMESTAMP ELSE last_alert_at END,
				alert_claimed_until = CASE WHEN :clear_claim THEN NULL ELSE alert_claimed_until END
			WHERE id = :id
			SQL);
		$statement->execute([
			':id' => $storyId,
			':delivered' => $delivered ? '1' : '0',
			':clear_claim' => $clearClaim ? '1' : '0',
		]);
	}

	public function markResultNotified(int $feedId, string $guid): void {
		$statement = $this->pdo->prepare(<<<'SQL'
			UPDATE `_ai_notifications_results`
			SET was_notified = TRUE
			WHERE feed_id = :feed_id AND guid = :guid
			SQL);
		$statement->execute([':feed_id' => $feedId, ':guid' => $guid]);
	}

	public function setResultSuppressionReason(int $feedId, string $guid, string $reason): void {
		$statement = $this->pdo->prepare(<<<'SQL'
			UPDATE `_ai_notifications_results`
			SET suppression_reason = :reason
			WHERE feed_id = :feed_id AND guid = :guid
			SQL);
		$statement->execute([
			':reason' => $reason,
			':feed_id' => $feedId,
			':guid' => $guid,
		]);
	}

	/** @return list<array<string,mixed>> */
	public function listRecentResults(int $limit = 30): array {
		$limit = max(1, min(100, $limit));
		$sql = <<<SQL
			SELECT r.entry_id, r.feed_id, r.guid, r.entry_title, r.entry_link, r.feed_name,
				r.score, r.article_summary, r.reason, r.decision, r.provider, r.model, r.classified_at,
				f.feedback, f.created_at AS feedback_at,
				r.base_score, r.trend_bonus, r.trend_source_count, r.trend_pool_size,
				r.story_id, r.story_label, r.coverage_type, r.coverage_reason, r.suppression_reason,
				CASE WHEN r.was_notified THEN 1 ELSE 0 END AS was_notified,
				CASE WHEN r.is_duplicate THEN 1 ELSE 0 END AS is_duplicate
			FROM `_ai_notifications_results` r
			LEFT JOIN `_ai_notifications_feedback` f
				ON f.feed_id = r.feed_id AND f.guid = r.guid
			ORDER BY r.classified_at DESC
			LIMIT {$limit}
			SQL;
		$statement = $this->pdo->query($sql);
		$rows = $statement === false ? false : $statement->fetchAll(PDO::FETCH_ASSOC);
		return is_array($rows) ? $rows : [];
	}

	/** @return list<array<string,mixed>> */
	public function listRecentFeedback(int $maxAgeDays = 365, int $limit = 20): array {
		$maxAgeDays = max(0, min(3650, $maxAgeDays));
		$limit = max(1, min(20, $limit));

		$ageFilter = $maxAgeDays > 0
			? "AND f.created_at >= CURRENT_TIMESTAMP - INTERVAL '{$maxAgeDays} days'"
			: '';

		$sql = <<<SQL
			SELECT f.feedback, f.score_at_feedback, f.decision_at_feedback,
				f.created_at AS feedback_at, r.entry_title, r.feed_name, r.topics
			FROM `_ai_notifications_feedback` f
			JOIN `_ai_notifications_results` r
				ON r.feed_id = f.feed_id AND r.guid = f.guid
			WHERE f.feedback IN ('good', 'bad')
				AND f.score_at_feedback IS NOT NULL
				AND f.decision_at_feedback IN ('notify', 'skip', 'always_notify')
				{$ageFilter}
			ORDER BY f.created_at DESC
			LIMIT {$limit}
			SQL;

		$statement = $this->pdo->query($sql);
		$rows = $statement === false ? false : $statement->fetchAll(PDO::FETCH_ASSOC);
		return is_array($rows) ? $rows : [];
	}

	/** @return list<array<string,mixed>> */
	public function listUnfinishedQueueJobs(): array {
		$sql = <<<'SQL'
			SELECT id, feed_id, guid, published_at, created_at AS received_at
			FROM `_ai_notifications_queue`
			WHERE status IN ('pending', 'processing')
			ORDER BY COALESCE(published_at, created_at) ASC, created_at ASC, id ASC
			SQL;

		$statement = $this->pdo->query($sql);
		if ($statement === false) {
			throw new RuntimeException('Could not load unfinished AI Notifications queue jobs.');
		}

		$rows = $statement->fetchAll(PDO::FETCH_ASSOC);
		return is_array($rows) ? $rows : [];
	}

	public function expireAgedJobs(int $cutoffTimestamp): int {
		$cutoff = gmdate('Y-m-d\TH:i:s\Z', $cutoffTimestamp);
		$statement = $this->pdo->prepare(<<<'SQL'
			UPDATE `_ai_notifications_queue`
			SET status = 'skipped',
				last_error = 'Article exceeded the configured maximum age while waiting in the queue.',
				updated_at = CURRENT_TIMESTAMP
			WHERE status IN ('pending', 'failed')
				AND published_at IS NOT NULL
				AND published_at <= :cutoff
			SQL);
		$statement->execute([':cutoff' => $cutoff]);
		return $statement->rowCount();
	}

	public function trimPendingQueue(int $maxQueueSize): int {
		$maxQueueSize = max(1, min(1000, $maxQueueSize));

		$statement = $this->pdo->prepare(<<<'SQL'
			WITH ranked AS (
				SELECT id,
					ROW_NUMBER() OVER (
						ORDER BY COALESCE(published_at, created_at) DESC, id DESC
					) AS queue_rank
				FROM `_ai_notifications_queue`
				WHERE status = 'pending'
			)
			UPDATE `_ai_notifications_queue` AS jobs
			SET status = 'skipped',
				last_error = 'Article dropped because the pending queue exceeded its configured maximum size.',
				updated_at = CURRENT_TIMESTAMP
			FROM ranked
			WHERE jobs.id = ranked.id
				AND ranked.queue_rank > :max_queue_size
				AND jobs.status = 'pending'
			SQL);

		$statement->bindValue(':max_queue_size', $maxQueueSize, PDO::PARAM_INT);
		$statement->execute();

		return $statement->rowCount();
	}

	public function saveFeedback(int $feedId, string $guid, ?string $entryId, string $feedback): void {
		$allowed = ['good', 'bad'];
		if (!in_array($feedback, $allowed, true)) {
			throw new InvalidArgumentException('Unsupported AI Notifications feedback value.');
		}
		if ($feedId <= 0 || $guid === '') {
			throw new InvalidArgumentException('Invalid AI Notifications feedback target.');
		}

		$snapshotStatement = $this->pdo->prepare(<<<'SQL'
			SELECT score, decision
			FROM `_ai_notifications_results`
			WHERE feed_id = :feed_id AND guid = :guid
			SQL);
		$snapshotStatement->execute([
			':feed_id' => $feedId,
			':guid' => $guid,
		]);
		$snapshot = $snapshotStatement->fetch(PDO::FETCH_ASSOC);

		$scoreAtFeedback = is_array($snapshot) && is_numeric($snapshot['score'] ?? null)
			? (int)$snapshot['score']
			: null;
		$decisionAtFeedback = is_array($snapshot) &&
			in_array($snapshot['decision'] ?? null, ['notify', 'skip', 'always_notify'], true)
				? (string)$snapshot['decision']
				: null;

		$statement = $this->pdo->prepare(<<<'SQL'
			INSERT INTO `_ai_notifications_feedback`
				(feed_id, guid, entry_id, feedback, score_at_feedback, decision_at_feedback, created_at)
			VALUES
				(:feed_id, :guid, :entry_id, :feedback, :score_at_feedback, :decision_at_feedback, CURRENT_TIMESTAMP)
			ON CONFLICT (feed_id, guid) DO UPDATE SET
				entry_id = EXCLUDED.entry_id,
				feedback = EXCLUDED.feedback,
				score_at_feedback = EXCLUDED.score_at_feedback,
				decision_at_feedback = EXCLUDED.decision_at_feedback,
				created_at = CURRENT_TIMESTAMP
			SQL);
		$statement->execute([
			':feed_id' => $feedId,
			':guid' => $guid,
			':entry_id' => $entryId,
			':feedback' => $feedback,
			':score_at_feedback' => $scoreAtFeedback,
			':decision_at_feedback' => $decisionAtFeedback,
		]);
	}

	public function clearFeedback(int $feedId, string $guid): void {
		if ($feedId <= 0 || $guid === '') {
			throw new InvalidArgumentException('Invalid AI Notifications feedback target.');
		}

		$statement = $this->pdo->prepare(<<<'SQL'
			DELETE FROM `_ai_notifications_feedback`
			WHERE feed_id = :feed_id AND guid = :guid
			SQL);
		$statement->execute([
			':feed_id' => $feedId,
			':guid' => $guid,
		]);
	}
}
