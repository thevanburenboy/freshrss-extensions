<?php

declare(strict_types=1);

require_once __DIR__ . '/Services/Database.php';
require_once __DIR__ . '/Services/Classifier.php';
require_once __DIR__ . '/Services/Ntfy.php';
require_once __DIR__ . '/Services/Webhook.php';

/** FreshRSS AI Notifications: per-user classification, filtering and feedback. */
final class AINotificationsExtension extends Minz_Extension {
	private const DEFAULT_MODEL = 'gpt-4o-mini';
	private const DEFAULT_TIMEOUT = 45;
	private const DEFAULT_MAX_CONTENT_LENGTH = 6000;
	private const DEFAULT_MAX_ARTICLE_AGE_HOURS = 24;
	private const DEFAULT_BATCH_SIZE = 5;
	private const DEFAULT_MAX_QUEUE_SIZE = 100;
	private const DEFAULT_FEEDBACK_MAX_AGE_DAYS = 365;
	private const DEFAULT_READ_HISTORY_DAYS = 180;
	private const TAG_PREFIX = 'AI: ';
	private bool $processingQueue = false;
	private static int $jobsClaimedThisRequest = 0;
	private bool $schemaReady = false;
	private const DEFAULT_NTFY_SERVER_URL = 'https://ntfy.sh';
	private const DEFAULT_NTFY_TITLE_TEMPLATE = '{source} - {title}';
	private const DEFAULT_NTFY_TEMPLATE = "{content}";
	private const DEFAULT_TREND_TIERS = [
		1 => ['min_publishers' => 2, 'min_percent' => 5, 'boost' => 1],
		2 => ['min_publishers' => 3, 'min_percent' => 10, 'boost' => 2],
		3 => ['min_publishers' => 4, 'min_percent' => 15, 'boost' => 3],
		4 => ['min_publishers' => 5, 'min_percent' => 25, 'boost' => 4],
	];

	private const TREND_TIER_FIELD_BOUNDS = [
		'min_publishers' => [1, 1000],
		'min_percent' => [0, 100],
		'boost' => [0, 10],
	];
	private const DB_SCHEMA_VERSION = 12;

	/** @var array<string,mixed>|null */
	private ?array $settingsCache = null;

	public static function feedbackSignature(
		string $username,
		int $feedId,
		string $guid,
		?string $entryId,
		string $feedback,
		string $secret,
		?array $notification = null
	): string {
		$signaturePayload = [
			'user' => $username,
			'feed_id' => $feedId,
			'guid' => $guid,
			'entry_id' => $entryId ?? '',
			'feedback' => $feedback,
		];
		if ($notification !== null) {
			$signaturePayload['notification'] = $notification;
		}

		$payload = json_encode(
			$signaturePayload,
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
		);

		return hash_hmac('sha256', $payload, $secret);
	}

	#[\Override]
	public function init(): void {
		parent::init();

		$this->schemaReady = $this->ensureSchema();
		if ($this->schemaReady) {
			try {
				$db = new AINotificationsDatabase();
				$db->initializeSettings($this->legacySettingsFromConfig(), self::settingsDefaults());
				$this->settingsCache = $db->getSettings();
			} catch (Throwable $e) {
				$this->schemaReady = false;
				Minz_Log::error('AI Notifications settings initialization failed: ' . $e->getMessage());
			}
		}

		$this->registerHook(Minz_HookType::EntryBeforeAdd, $this->queueArticle(...), 10);
		$this->registerHook(Minz_HookType::EntryBeforeAdd, $this->trackReadHistoryArticle(...), 20);
		$this->registerHook(Minz_HookType::EntryBeforeUpdate, $this->queueUpdatedArticle(...), 10);
		$this->registerHook(Minz_HookType::FreshrssUserMaintenance, $this->pruneReadHistory(...));
		$this->registerHook(Minz_HookType::FreshrssUserMaintenance, $this->processQueue(...));
		$this->registerHook(Minz_HookType::FeedsAfterActualize, $this->afterFeedsActualize(...));
		Minz_View::appendStyle($this->getFileUrl('feed-selection.css'));
		Minz_View::appendScript($this->getFileUrl('feed-selection.js'));
	}

	#[\Override]
	public function install(): string|true {
		try {
			$db = new AINotificationsDatabase();
			$ok = $db->installSchema();
			if ($ok) {
				$db->initializeSettings($this->legacySettingsFromConfig(), self::settingsDefaults());
				$this->settingsCache = $db->getSettings();
				$this->setUserConfigurationValue('db_schema_version', self::DB_SCHEMA_VERSION);
			}
			return $ok ? true : 'Could not create AI Notifications database tables. Check the FreshRSS log.';
		} catch (Throwable $e) {
			Minz_Log::error('AI Notifications install failed: ' . $e->getMessage());
			return 'Could not initialize AI Notifications storage: ' . $e->getMessage();
		}
	}
	#[\Override]
	public function handleConfigureAction(): void {
		$ntfyFeedback = trim(Minz_Request::paramString('ntfy_feedback', plaintext: true));
		if ($ntfyFeedback !== '') {
			try {
				$username = Minz_User::name() ?? '';
				$feedId = Minz_Request::paramInt('ntfy_feedback_feed_id');
				$guid = Minz_Request::paramString('ntfy_feedback_guid', plaintext: true);
				$entryId = Minz_Request::paramString('ntfy_feedback_entry_id', plaintext: true);
				$signature = Minz_Request::paramString('ntfy_feedback_signature', plaintext: true);
				$secret = $this->getSettingString('ntfy_feedback_secret') ?? '';

				if (
					$username === '' ||
					$feedId <= 0 ||
					$guid === '' ||
					$secret === '' ||
					!in_array($ntfyFeedback, ['good', 'bad'], true)
				) {
					throw new InvalidArgumentException('Invalid ntfy feedback request.');
				}

				$expectedSignature = self::feedbackSignature(
					$username,
					$feedId,
					$guid,
					$entryId !== '' ? $entryId : null,
					$ntfyFeedback,
					$secret
				);

				if (!hash_equals($expectedSignature, $signature)) {
					throw new InvalidArgumentException('Invalid ntfy feedback signature.');
				}

				(new AINotificationsDatabase())->saveFeedback(
					$feedId,
					$guid,
					$entryId !== '' ? $entryId : null,
					$ntfyFeedback
				);

				Minz_Request::good('Article feedback saved.', $this->configureRedirect());
			} catch (Throwable $e) {
				Minz_Log::warning('AI Notifications could not save ntfy feedback: ' . $e->getMessage());
				Minz_Request::bad('Could not save article feedback.', $this->configureRedirect());
			}

			return;
		}
		$feedbackValue = trim(Minz_Request::paramString('feedback_value', plaintext: true));
		if ($feedbackValue !== '') {
			try {
				$db = new AINotificationsDatabase();
				$feedId = Minz_Request::paramInt('feedback_feed_id');
				$guid = Minz_Request::paramString('feedback_guid', plaintext: true);

				if ($feedbackValue === 'clear') {
					$db->clearFeedback($feedId, $guid);
					$successMessage = 'Article feedback cleared.';
				} else {
					$db->saveFeedback(
						$feedId,
						$guid,
						Minz_Request::paramString('feedback_entry_id', plaintext: true) ?: null,
						$feedbackValue
					);
					$successMessage = 'Article feedback saved.';
				}

				Minz_Request::good($successMessage, [
					'c' => 'extension', 'a' => 'configure', 'params' => ['e' => urlencode($this->getName())],
				]);
			} catch (Throwable $e) {
				Minz_Log::warning('AI Notifications could not save article feedback: ' . $e->getMessage());
				Minz_Request::bad('Could not save article feedback.', [
					'c' => 'extension', 'a' => 'configure', 'params' => ['e' => urlencode($this->getName())],
				]);
			}
			return;
		}

		if (Minz_Request::isPost()) {
			if (($_POST['reset_settings'] ?? '') === '1') {
				$this->persistSettingsForm(
					self::resettableSettingsDefaults(),
					'Settings restored to defaults. Your AI providers, system prompt, and preferences were kept.'
				);
				return;
			}
			$testProvider = trim(Minz_Request::paramString('test_provider', plaintext: true));

			if ($testProvider !== '') {
				$this->handleProviderTest($testProvider);
				return;
			}

			$apiUrl = $this->normalizeApiUrl(Minz_Request::paramString('api_url', plaintext: true));			$apiKey = trim(Minz_Request::paramString('api_key', plaintext: true));
			$model = trim(Minz_Request::paramString('model', plaintext: true));
			$fallbackEnabled = Minz_Request::paramBoolean('fallback_enabled');
			$fallbackUrl = $this->normalizeApiUrl(Minz_Request::paramString('fallback_api_url', plaintext: true));
			$fallbackKey = trim(Minz_Request::paramString('fallback_api_key', plaintext: true));
			$fallbackModel = trim(Minz_Request::paramString('fallback_model', plaintext: true));
			$interests = trim(Minz_Request::paramString('interests', plaintext: true));
			$avoid = trim(Minz_Request::paramString('avoid', plaintext: true));
			$systemPrompt = trim(Minz_Request::paramString('system_prompt', plaintext: true));
			$threshold = max(0, min(10, Minz_Request::paramInt('threshold')));
			$ignoreAutoRead = Minz_Request::paramBoolean('ignore_auto_read');
			$suppressReadNotifications = Minz_Request::paramBoolean('suppress_read_notifications');
			$suppressDuplicateNotifications = Minz_Request::paramBoolean('suppress_duplicate_notifications');
			$trendBoostEnabled = Minz_Request::paramBoolean('trend_boost_enabled');
			$trendTierSettings = [];
			foreach (self::DEFAULT_TREND_TIERS as $tier => $defaults) {
				foreach (self::TREND_TIER_FIELD_BOUNDS as $field => [$minimum, $maximum]) {
					$setting = 'trend_tier_' . $tier . '_' . $field;
					$submittedValue = Minz_Request::paramIntNull($setting);
					$currentValue = $this->getSettingInt($setting) ?? $defaults[$field];
					$trendTierSettings[$setting] = max(
						$minimum,
						min($maximum, $submittedValue ?? $currentValue)
					);
				}
			}
			$repetitionFilterEnabled = Minz_Request::paramBoolean('repetition_filter_enabled');
			$articleHistoryLimit = max(1, min(50, Minz_Request::paramInt('article_history_limit')));
			$storyLookbackHours = max(1, min(48, Minz_Request::paramInt('story_lookback_hours')));
			$trendCategoryScope = Minz_Request::paramBoolean('trend_category_scope');
			$maxContentLength = max(500, min(30000, Minz_Request::paramInt('max_content_length')));
			$maxArticleAgeHours = max(1, min(8760, Minz_Request::paramInt('max_article_age_hours')));
			$feedbackMaxAgeDays = max(0, min(3650, Minz_Request::paramInt('feedback_max_age_days')));
			$batchSize = max(1, min(20, Minz_Request::paramInt('batch_size')));
			$maxQueueSize = max(1, min(1000, Minz_Request::paramInt('max_queue_size')));
			$timeout = max(5, min(360, Minz_Request::paramInt('timeout')));
			$fallbackTimeout = max(5, min(360, Minz_Request::paramInt('fallback_timeout')));
			$ntfyEnabled = Minz_Request::paramBoolean('ntfy_enabled');
			$ntfyIgnoreUpdated = Minz_Request::paramBoolean('ntfy_ignore_updated');
			$ntfyServerUrl = rtrim(trim(Minz_Request::paramString('ntfy_server_url', plaintext: true)), '/');
			$ntfyServerUrl = $ntfyServerUrl !== '' ? $ntfyServerUrl : self::DEFAULT_NTFY_SERVER_URL;
			$ntfyTopic = trim(Minz_Request::paramString('ntfy_topic', plaintext: true));
			$ntfyToken = trim(Minz_Request::paramString('ntfy_token', plaintext: true));
			$ntfyIncludeIcon = Minz_Request::paramBoolean('ntfy_include_icon');
			$ntfyTitleTemplate = trim(Minz_Request::paramString('ntfy_title_template', plaintext: true));
			$ntfyTitleTemplate = $ntfyTitleTemplate !== '' ? $ntfyTitleTemplate : self::DEFAULT_NTFY_TITLE_TEMPLATE;
			$ntfyTemplate = trim(Minz_Request::paramString('ntfy_template', plaintext: true));
			$ntfyTemplate = $ntfyTemplate !== '' ? $ntfyTemplate : self::DEFAULT_NTFY_TEMPLATE;
			$ntfyClickEnabled = Minz_Request::paramBoolean('ntfy_click_enabled');
			$ntfyClickTargetInput = Minz_Request::paramString('ntfy_click_target', plaintext: true);
			$ntfyClickTarget = in_array($ntfyClickTargetInput, ['original', 'freshrss'], true)
				? $ntfyClickTargetInput
				: 'original';

			$ntfyLeftButtonEnabled = Minz_Request::paramBoolean('ntfy_left_button_enabled');
			$ntfyLeftButtonActionInput = Minz_Request::paramString('ntfy_left_button_action', plaintext: true);
			$ntfyLeftButtonAction = in_array($ntfyLeftButtonActionInput, ['good', 'bad', 'freshrss', 'original'], true)
				? $ntfyLeftButtonActionInput
				: 'good';

			$ntfyRightButtonEnabled = Minz_Request::paramBoolean('ntfy_right_button_enabled');
			$ntfyRightButtonActionInput = Minz_Request::paramString('ntfy_right_button_action', plaintext: true);
			$ntfyRightButtonAction = in_array($ntfyRightButtonActionInput, ['good', 'bad', 'freshrss', 'original'], true)
				? $ntfyRightButtonActionInput
				: 'bad';

			$webhookEnabled = Minz_Request::paramBoolean('webhook_enabled');
			$webhookIgnoreUpdated = Minz_Request::paramBoolean('webhook_ignore_updated');
			$webhookUrl = trim(Minz_Request::paramString('webhook_url', plaintext: true));
			$webhookSecret = trim(Minz_Request::paramString('webhook_secret', plaintext: true));

			if (!$this->validApiUrl($apiUrl) || ($fallbackUrl !== '' && !$this->validApiUrl($fallbackUrl))) {
				Minz_Request::bad('API base URLs must be valid HTTP or HTTPS URLs.', $this->configureRedirect());
				return;
			}
			if ($fallbackEnabled && ($fallbackUrl === '' || $fallbackModel === '')) {
				Minz_Request::bad('Enable fallback only after providing its API URL and model.', $this->configureRedirect());
				return;
			}

			if ($ntfyEnabled && !$this->validNtfyServerUrl($ntfyServerUrl)) {
				Minz_Request::bad(
					'The ntfy server must be a valid HTTP or HTTPS URL without a query string or fragment.',
					$this->configureRedirect()
				);
				return;
			}
			if ($ntfyEnabled && !$this->validNtfyTopic($ntfyTopic)) {
				Minz_Request::bad(
					'Enter an ntfy topic using only letters, numbers, dots, underscores, or hyphens (up to 64 characters).',
					$this->configureRedirect()
				);
				return;
			}
			if ($webhookEnabled && !$this->validWebhookUrl($webhookUrl)) {
				Minz_Request::bad(
					'Webhook URL must be a valid HTTP or HTTPS URL.',
					$this->configureRedirect()
				);
				return;
			}

			$selectionJson = Minz_Request::paramString('feed_selection_json', plaintext: true);
			$selection = json_decode($selectionJson, true);

			$settings = [
				'api_url' => $apiUrl,
				'api_key' => $apiKey,
				'model' => $model !== '' ? $model : self::DEFAULT_MODEL,
				'timeout' => $timeout,
				'fallback_enabled' => $fallbackEnabled,
				'fallback_api_url' => $fallbackUrl,
				'fallback_api_key' => $fallbackKey,
				'fallback_model' => $fallbackModel,
				'fallback_timeout' => $fallbackTimeout,
				'interests' => $interests,
				'system_prompt' => $systemPrompt,
				'avoid' => $avoid,
				'threshold' => $threshold,
				'ignore_auto_read' => $ignoreAutoRead,
				'suppress_read_notifications' => $suppressReadNotifications,
				'suppress_duplicate_notifications' => $suppressDuplicateNotifications,
				'trend_boost_enabled' => $trendBoostEnabled,
				'repetition_filter_enabled' => $repetitionFilterEnabled,
				'article_history_limit' => $articleHistoryLimit,
				'story_lookback_hours' => $storyLookbackHours,
				'trend_category_scope' => $trendCategoryScope,
				'max_content_length' => $maxContentLength,
				'max_article_age_hours' => $maxArticleAgeHours,
				'feedback_max_age_days' => $feedbackMaxAgeDays,
				'read_history_enabled' => Minz_Request::paramBoolean('read_history_enabled'),
				'read_history_days' => max(
					3,
					min(365, Minz_Request::paramIntNull('read_history_days') ?? self::DEFAULT_READ_HISTORY_DAYS)
				),
				'read_history_scope' => Minz_Request::paramString('read_history_scope', plaintext: true) === 'category'
					? 'category'
					: 'all_feeds',
				'read_history_grouping' => Minz_Request::paramString('read_history_grouping', plaintext: true) === 'website'
					? 'website'
					: 'feed',
				'batch_size' => $batchSize,
				'classification_requests_per_minute' => max(
					0,
					Minz_Request::paramIntNull('classification_requests_per_minute')
						?? $this->getSettingInt('classification_requests_per_minute')
						?? 0
				),
				'max_queue_size' => $maxQueueSize,
				'enable_tags' => Minz_Request::paramBoolean('enable_tags'),
				'feed_selection_mode' => Minz_Request::paramString('feed_selection_mode', plaintext: true) === 'include'
					? 'include'
					: 'exclude',
				'ntfy_enabled' => $ntfyEnabled,
				'ntfy_ignore_updated' => $ntfyIgnoreUpdated,
				'ntfy_server_url' => $ntfyServerUrl,
				'ntfy_topic' => $ntfyTopic,
				'ntfy_token' => $ntfyToken,
				'ntfy_include_icon' => $ntfyIncludeIcon,
				'ntfy_title_template' => $ntfyTitleTemplate,
				'ntfy_template' => $ntfyTemplate,
				'ntfy_click_enabled' => $ntfyClickEnabled,
				'ntfy_click_target' => $ntfyClickTarget,
				'ntfy_left_button_enabled' => $ntfyLeftButtonEnabled,
				'ntfy_left_button_action' => $ntfyLeftButtonAction,
				'ntfy_right_button_enabled' => $ntfyRightButtonEnabled,
				'ntfy_right_button_action' => $ntfyRightButtonAction,
				'webhook_enabled' => $webhookEnabled,
				'webhook_ignore_updated' => $webhookIgnoreUpdated,
				'webhook_url' => $webhookUrl,
				'webhook_secret' => $webhookSecret,
				'primary_cooldown_until' => 0,
				'queue_pause_until' => 0,
			];

			$settings = array_merge($settings, $trendTierSettings);

			if (is_array($selection)) {
				$settings['feed_selection'] = json_encode(
					$this->sanitizeFeedSelection($selection),
					JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
				);
			}

			$this->persistSettingsForm($settings, 'AI Notifications settings saved.');
		}
	}

	/** @param array<string,mixed> $settings */
	private function persistSettingsForm(array $settings, string $successMessage): void {
		try {
			$revision = $this->saveSettings($settings, Minz_Request::paramInt('settings_revision'));
			if ($revision === null) {
				Minz_Request::bad(
					'These settings changed in another open page. Reload this page and try again.',
					$this->configureRedirect()
				);
				return;
			}

			Minz_Request::good($successMessage, $this->configureRedirect());
		} catch (Throwable $e) {
			Minz_Log::error('AI Notifications could not save settings: ' . $e->getMessage());
			Minz_Request::bad(
				'Could not save AI Notifications settings to the database. Check the FreshRSS log.',
				$this->configureRedirect()
			);
		}
	}

	private function handleProviderTest(string $which): void {
		if (!in_array($which, ['primary', 'fallback'], true)) {
			Minz_Request::bad('Unknown provider test requested.', $this->configureRedirect());
			return;
		}

		$isFallback = $which === 'fallback';

		$urlField = $isFallback ? 'fallback_api_url' : 'api_url';
		$keyField = $isFallback ? 'fallback_api_key' : 'api_key';
		$modelField = $isFallback ? 'fallback_model' : 'model';
		$timeoutField = $isFallback ? 'fallback_timeout' : 'timeout';

		$url = $this->normalizeApiUrl(
			Minz_Request::paramString($urlField, plaintext: true)
		);
		$key = trim(Minz_Request::paramString($keyField, plaintext: true));
		$model = trim(Minz_Request::paramString($modelField, plaintext: true));
		$timeout = max(5, min(360, Minz_Request::paramInt($timeoutField)));

		if ($model === '' && !$isFallback) {
			$model = self::DEFAULT_MODEL;
		}

		$label = $isFallback ? 'Fallback' : 'Primary';

		if ($url === '' || $model === '') {
			Minz_Request::bad(
				$label . ' provider requires an API URL and model.',
				$this->configureRedirect()
			);
			return;
		}

		if (!$this->validApiUrl($url)) {
			Minz_Request::bad(
				$label . ' provider has an invalid API URL.',
				$this->configureRedirect()
			);
			return;
		}

		$provider = [
			'enabled' => true,
			'url' => $url,
			'key' => $key,
			'model' => $model,
			'timeout' => $timeout,
		];

		try {
			$result = (new AINotificationsClassifier($this))->testProvider($provider, $which);
		} catch (Throwable $e) {
			Minz_Log::warning(
				'AI Notifications ' . strtolower($label) . ' provider test failed: ' . $e->getMessage()
			);

			Minz_Request::bad(
				$label . ' provider test encountered an unexpected error. Check the FreshRSS logs.',
				$this->configureRedirect()
			);
			return;
		}

		if ($result['success']) {
			Minz_Request::good(
				sprintf(
					'%s provider connection successful! Model "%s" returned a response (HTTP %d).',
					$label,
					$model,
					$result['status']
				),
				$this->configureRedirect()
			);
			return;
		}

		$status = $result['status'];

		$message = match ($status) {
			-429 => 'FreshRSS is temporarily suppressing requests because of an existing rate-limit timer.',
			0 => 'No HTTP response. Check network connectivity, address, and timeout.',
			200 => 'The provider returned HTTP 200 but no usable assistant response.',
			401, 403 => 'Authentication failed. Check the API key and permissions.',
			404 => 'Endpoint or model not found. Check the API URL and model identifier.',
			429 => 'The provider reports a rate limit or exhausted quota.',
			default => 'The provider returned HTTP status ' . $status . '.',
		};

		Minz_Request::bad(
			$label . ' provider test failed: ' . $message,
			$this->configureRedirect()
		);
	}

	private function configureRedirect(): array {
		return ['c' => 'extension', 'a' => 'configure', 'params' => ['e' => urlencode($this->getName())]];
	}

	private function normalizeApiUrl(string $url): string {
		$url = rtrim(trim($url), '/');
		return preg_replace('#/chat/completions$#i', '', $url) ?? $url;
	}

	private function validApiUrl(string $url): bool {
		if ($url === '') {
			return true;
		}
		return filter_var($url, FILTER_VALIDATE_URL) !== false &&
			in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
	}

	private function validNtfyServerUrl(string $url): bool {
		$parts = parse_url($url);
		return filter_var($url, FILTER_VALIDATE_URL) !== false &&
			is_array($parts) &&
			in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true) &&
			isset($parts['host']) &&
			!isset($parts['user']) && !isset($parts['pass']) &&
			!isset($parts['query']) && !isset($parts['fragment']);
	}

	private function validWebhookUrl(string $url): bool {
		$parts = parse_url($url);
		return filter_var($url, FILTER_VALIDATE_URL) !== false &&
			is_array($parts) &&
			in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true) &&
			isset($parts['host']) &&
			!isset($parts['user']) && !isset($parts['pass']) &&
			!isset($parts['fragment']);
	}
	private function validNtfyTopic(string $topic): bool {
		return strlen($topic) <= 64 && preg_match('/^[A-Za-z0-9._-]+$/D', $topic) === 1;
	}

	private function ensureSchema(): bool {
		if (($this->getUserConfigurationInt('db_schema_version') ?? 0) >= self::DB_SCHEMA_VERSION) {
			return true;
		}

		try {
			$ok = (new AINotificationsDatabase())->installSchema();
			if ($ok) {
				$this->setUserConfigurationValue('db_schema_version', self::DB_SCHEMA_VERSION);
			}
			return $ok;
		} catch (Throwable $e) {
			Minz_Log::error('AI Notifications schema migration failed: ' . $e->getMessage());
			return false;
		}
	}

	/** @return array<string,mixed> */
	public static function settingsDefaults(): array {
		return self::configurableSettingsDefaults() + [
			'primary_cooldown_until' => 0,
			'queue_pause_until' => 0,
			'ntfy_feedback_secret' => bin2hex(random_bytes(32)),
		];
	}

	/** @return array<string,mixed> */
	public static function configurableSettingsDefaults(): array {
		return [
			'api_url' => '',
			'api_key' => '',
			'model' => self::DEFAULT_MODEL,
			'timeout' => self::DEFAULT_TIMEOUT,
			'fallback_enabled' => false,
			'fallback_api_url' => '',
			'fallback_api_key' => '',
			'fallback_model' => '',
			'fallback_timeout' => self::DEFAULT_TIMEOUT,
			'interests' => '',
			'avoid' => '',
			'system_prompt' => '',
		] + self::resettableSettingsDefaults();
	}

	/** @return array<string,mixed> */
	private static function resettableSettingsDefaults(): array {
		return [
			'threshold' => 8,
			'ignore_auto_read' => true,
			'suppress_read_notifications' => true,
			'suppress_duplicate_notifications' => true,
			'trend_boost_enabled' => true,
			'trend_tier_1_min_publishers' => self::DEFAULT_TREND_TIERS[1]['min_publishers'],
			'trend_tier_1_min_percent' => self::DEFAULT_TREND_TIERS[1]['min_percent'],
			'trend_tier_1_boost' => self::DEFAULT_TREND_TIERS[1]['boost'],
			'trend_tier_2_min_publishers' => self::DEFAULT_TREND_TIERS[2]['min_publishers'],
			'trend_tier_2_min_percent' => self::DEFAULT_TREND_TIERS[2]['min_percent'],
			'trend_tier_2_boost' => self::DEFAULT_TREND_TIERS[2]['boost'],
			'trend_tier_3_min_publishers' => self::DEFAULT_TREND_TIERS[3]['min_publishers'],
			'trend_tier_3_min_percent' => self::DEFAULT_TREND_TIERS[3]['min_percent'],
			'trend_tier_3_boost' => self::DEFAULT_TREND_TIERS[3]['boost'],
			'trend_tier_4_min_publishers' => self::DEFAULT_TREND_TIERS[4]['min_publishers'],
			'trend_tier_4_min_percent' => self::DEFAULT_TREND_TIERS[4]['min_percent'],
			'trend_tier_4_boost' => self::DEFAULT_TREND_TIERS[4]['boost'],
			'repetition_filter_enabled' => true,
			'article_history_limit' => 10,
			'story_lookback_hours' => 4,
			'trend_category_scope' => false,
			'max_content_length' => self::DEFAULT_MAX_CONTENT_LENGTH,
			'max_article_age_hours' => self::DEFAULT_MAX_ARTICLE_AGE_HOURS,
			'feedback_max_age_days' => self::DEFAULT_FEEDBACK_MAX_AGE_DAYS,
			'read_history_enabled' => false,
			'read_history_days' => self::DEFAULT_READ_HISTORY_DAYS,
			'read_history_scope' => 'all_feeds',
			'read_history_grouping' => 'feed',
			'batch_size' => self::DEFAULT_BATCH_SIZE,
			'classification_requests_per_minute' => 0,
			'max_queue_size' => self::DEFAULT_MAX_QUEUE_SIZE,
			'enable_tags' => true,
			'feed_selection_mode' => 'exclude',
			'feed_selection' => '{"categories":{},"feeds":{},"always_notify":{}}',
			'ntfy_enabled' => false,
			'ntfy_server_url' => self::DEFAULT_NTFY_SERVER_URL,
			'ntfy_ignore_updated' => false,
			'ntfy_topic' => '',
			'ntfy_token' => '',
			'ntfy_template' => self::DEFAULT_NTFY_TEMPLATE,
			'ntfy_include_icon' => true,
			'ntfy_title_template' => self::DEFAULT_NTFY_TITLE_TEMPLATE,
			'ntfy_click_enabled' => true,
			'ntfy_click_target' => 'original',
			'ntfy_left_button_enabled' => false,
			'ntfy_left_button_action' => 'good',
			'ntfy_right_button_enabled' => false,
			'ntfy_right_button_action' => 'bad',
			'webhook_enabled' => false,
			'webhook_ignore_updated' => true,
			'webhook_url' => '',
			'webhook_secret' => '',
		];
	}

	/** @return array<string,mixed> */
	private function legacySettingsFromConfig(): array {
		$extensions = FreshRSS_Context::userConf()->extensions;
		$legacy = is_array($extensions) ? ($extensions[$this->getName()] ?? null) : null;
		return is_array($legacy) ? $legacy : [];
	}

	public function setClassifierConfigValue(string $key, mixed $value): void {
		if (!$this->schemaReady) {
			throw new RuntimeException('The AI Notifications settings database is unavailable.');
		}

		$db = new AINotificationsDatabase();
		$db->setSetting($key, $value);

		$this->settingsCache ??= $db->getSettings();
		$this->settingsCache[$key] = $value;
	}

	public function getSettingValue(string $key, mixed $default = null): mixed {
		if (!$this->schemaReady) {
			return $this->getUserConfigurationValue($key, $default);
		}

		$this->settingsCache ??= (new AINotificationsDatabase())->getSettings();
		return array_key_exists($key, $this->settingsCache)
			? $this->settingsCache[$key]
			: $default;
	}

	public function getSettingString(string $key): ?string {
		$value = $this->getSettingValue($key);
		return is_string($value) ? $value : null;
	}

	public function getSettingInt(string $key): ?int {
		$value = $this->getSettingValue($key);
		return is_numeric($value) ? (int)$value : null;
	}

	public function getSettingBool(string $key): ?bool {
		$value = $this->getSettingValue($key);
		return is_bool($value) ? $value : null;
	}

	public function getSettingsRevision(): int {
		return $this->getSettingInt('__meta_settings_revision') ?? 0;
	}

	/** @param array<string,mixed> $settings */
	private function saveSettings(array $settings, int $expectedRevision): ?int {
		if (!$this->schemaReady) {
			throw new RuntimeException('The AI Notifications settings database is unavailable.');
		}

		$revision = (new AINotificationsDatabase())->saveSettings($settings, $expectedRevision);
		if ($revision !== null) {
			$this->settingsCache ??= [];
			$this->settingsCache = array_merge($this->settingsCache, $settings);
			$this->settingsCache['__meta_settings_revision'] = $revision;
		}
		return $revision;
	}
	/** @return list<array{id:int,name:string,feeds:list<array{id:int,name:string}>}> */
	public function getFeedSelectionGroups(): array {
		$groups = [];
		$categories = FreshRSS_Factory::createCategoryDao()->listSortedCategories(prePopulateFeeds: true);
		foreach ($categories as $category) {
			$feeds = [];
			foreach ($category->feeds() as $feed) {
				$feeds[] = ['id' => $feed->id(), 'name' => html_entity_decode($feed->name(), ENT_QUOTES | ENT_HTML5, 'UTF-8')];
			}
			$groups[] = [
				'id' => $category->id(),
				'name' => html_entity_decode($category->name(), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
				'feeds' => $feeds,
			];
		}
		return $groups;
	}

	/** @return array{categories:array<int,bool>,feeds:array<int,bool>,always_notify:array<int,bool>} */
	public function getFeedSelectionRules(): array {
		$raw = $this->getSettingString('feed_selection') ?? '';
		$decoded = json_decode($raw, true);
		return $this->sanitizeFeedSelection(is_array($decoded) ? $decoded : []);
	}

	/**
	 * @param array<string,mixed> $selection
	 * @return array{categories:array<int,bool>,feeds:array<int,bool>,always_notify:array<int,bool>}
	 */
	private function sanitizeFeedSelection(array $selection): array {
		$clean = ['categories' => [], 'feeds' => [], 'always_notify' => []];

		foreach (['categories', 'feeds', 'always_notify'] as $kind) {
			$values = is_array($selection[$kind] ?? null) ? $selection[$kind] : [];
			foreach ($values as $id => $selected) {
				if (ctype_digit((string)$id) && (int)$id > 0 &&
					($kind !== 'always_notify' || $selected === true)
				) {
					$clean[$kind][(int)$id] = (bool)$selected;
				}
			}
		}

		return $clean;
	}

	public function isFeedSelectedForDisplay(int $feedId, int $categoryId): bool {
		return $this->feedIsSelected($feedId, $categoryId);
	}

	private function feedIsSelected(int $feedId, int $categoryId): bool {
		$rules = $this->getFeedSelectionRules();
		$feedKey = (string)$feedId;
		$categoryKey = (string)$categoryId;
		if (array_key_exists($feedKey, $rules['feeds'])) {
			return $rules['feeds'][$feedKey];
		}
		return $rules['categories'][$categoryKey] ?? false;
	}

	private function shouldProcessFeed(int $feedId, int $categoryId): bool {
		$selected = $this->feedIsSelected($feedId, $categoryId);
		$mode = $this->getSettingString('feed_selection_mode') ?? 'exclude';
		return $mode === 'include' ? $selected : !$selected;
	}

	private function readHistoryLookbackDays(): int {
		return max(3, min(365, $this->getSettingInt('read_history_days') ?? self::DEFAULT_READ_HISTORY_DAYS));
	}

	public function trackReadHistoryArticle(FreshRSS_Entry $entry): FreshRSS_Entry {
		if (!$this->schemaReady || !($this->getSettingBool('read_history_enabled') ?? false)) {
			return $entry;
		}

		try {
			$feed = $entry->feed();
			if ($feed !== null && $this->shouldProcessFeed($feed->id(), $feed->categoryId())) {
				(new AINotificationsDatabase())->recordReadHistoryArticle($entry);
			}
		} catch (Throwable $e) {
			Minz_Log::warning('AI Notifications could not track read history: ' . $e->getMessage());
		}

		return $entry;
	}

	public function pruneReadHistory(): void {
		if (!$this->schemaReady) {
			return;
		}

		try {
			(new AINotificationsDatabase())->pruneReadHistory(time() - $this->readHistoryLookbackDays() * 86400);
		} catch (Throwable $e) {
			Minz_Log::warning('AI Notifications could not prune read history: ' . $e->getMessage());
		}
	}

	private function readHistoryWebsiteHost(FreshRSS_Feed $feed): ?string {
		foreach ([$feed->website(), $feed->url(includeCredentials: false)] as $url) {
			$host = parse_url(htmlspecialchars_decode($url, ENT_QUOTES), PHP_URL_HOST);
			if (!is_string($host) || $host === '') {
				continue;
			}

			$host = strtolower(rtrim($host, '.'));
			if (str_starts_with($host, 'www.')) {
				$host = substr($host, 4);
			}
			if ($host !== '') {
				return $host;
			}
		}

		return null;
	}

	private static function readHistoryPercent(int $read, int $total): float {
		return $total > 0 ? 100.0 * $read / $total : 0.0;
	}

	/** @return array<string,mixed>|null */
	public function getReadHistorySnapshot(): ?array {
		if (!$this->schemaReady || !($this->getSettingBool('read_history_enabled') ?? false)) {
			return null;
		}

		try {
			$lookbackDays = $this->readHistoryLookbackDays();
			$groupByWebsite = $this->getSettingString('read_history_grouping') === 'website';
			$comparisonScope = $this->getSettingString('read_history_scope') === 'category'
				? 'category'
				: 'all_feeds';
			$emptyScope = ['marked_read' => 0, 'eligible_articles' => 0, 'sources' => []];
			$scopes = ['all' => $emptyScope];
			$feeds = [];

			foreach (FreshRSS_Factory::createCategoryDao()->listSortedCategories(prePopulateFeeds: true) as $category) {
				$categoryId = $category->id();
				foreach ($category->feeds() as $feed) {
					$feedId = $feed->id();
					if (!$this->shouldProcessFeed($feedId, $categoryId)) {
						continue;
					}

					$websiteHost = $groupByWebsite ? $this->readHistoryWebsiteHost($feed) : null;
					$feeds[$feedId] = [
						'feed_id' => $feedId,
						'category_id' => $categoryId,
						'source_key' => $websiteHost === null ? 'feed:' . $feedId : 'website:' . $websiteHost,
						'website_host' => $websiteHost,
					];
					$scopes[$categoryId] ??= $emptyScope;
				}
			}

			$now = time();
			$rows = (new AINotificationsDatabase())->readHistoryCounts(
				array_values($feeds),
				$now - $lookbackDays * 86400,
				$now - 48 * 3600,
			);
			foreach ($rows as $row) {
				$scopeKey = $row['category_id'] === null ? 'all' : (int)$row['category_id'];
				$read = (int)$row['marked_read'];
				$total = (int)$row['eligible_articles'];
				$scopes[$scopeKey]['sources'][$row['source_key']] = [
					'marked_read' => $read,
					'eligible_articles' => $total,
					'percent' => self::readHistoryPercent($read, $total),
				];
				$scopes[$scopeKey]['marked_read'] += $read;
				$scopes[$scopeKey]['eligible_articles'] += $total;
			}

			foreach ($scopes as &$scope) {
				$scope['percent'] = self::readHistoryPercent($scope['marked_read'], $scope['eligible_articles']);
			}
			unset($scope);

			return [
				'lookback_days' => $lookbackDays,
				'comparison_scope' => $comparisonScope,
				'feeds' => $feeds,
				'scopes' => $scopes,
			];
		} catch (Throwable $e) {
			Minz_Log::warning('AI Notifications could not load read history: ' . $e->getMessage());
			return null;
		}
	}

	/** @return array<string,mixed>|null */
	public function readHistoryForFeed(array $history, int $feedId): ?array {
		$feed = $history['feeds'][$feedId] ?? null;
		if ($feed === null) {
			return null;
		}

		$comparisonScope = $history['comparison_scope'];
		$scopeKey = $comparisonScope === 'category' ? $feed['category_id'] : 'all';
		$scope = $history['scopes'][$scopeKey];
		$source = $scope['sources'][$feed['source_key']] ?? [
			'marked_read' => 0,
			'eligible_articles' => 0,
			'percent' => 0.0,
		];
		$source['scope'] = $feed['website_host'] === null ? 'feed' : 'website_group';

		$comparison = [
			'scope' => $comparisonScope,
			'marked_read' => $scope['marked_read'],
			'eligible_articles' => $scope['eligible_articles'],
			'percent' => $scope['percent'],
		];
		$gap = round(abs($source['percent'] - $comparison['percent']), 8);
		$status = match (true) {
			$source['eligible_articles'] < 20 || $comparison['eligible_articles'] < 50 => 'collecting',
			count($scope['sources']) < 2 => 'no_peer',
			$gap < 10.0 => 'similar',
			default => 'ready',
		};

		return [
			'website_host' => $feed['website_host'],
			'status' => $status,
			'context' => [
				'lookback_days' => $history['lookback_days'],
				'source' => $source,
				'comparison' => $comparison,
			],
		];
	}

	private function trendPublisherPoolSize(int $categoryId, bool $categoryScoped): int {
		$publishers = [];

		foreach (FreshRSS_Factory::createCategoryDao()->listSortedCategories(prePopulateFeeds: true) as $category) {
			if ($categoryScoped && $category->id() !== $categoryId) {
				continue;
			}

			foreach ($category->feeds() as $feed) {
				if (!$this->shouldProcessFeed($feed->id(), $category->id())) {
					continue;
				}
				$publishers[AINotificationsDatabase::publisherKey($feed)] = true;
			}
		}

		return count($publishers);
	}

	private function calculateTrendBonus(int $sourceCount, int $publisherPoolSize): int {
		if ($sourceCount <= 0 || $publisherPoolSize <= 0) {
			return 0;
		}

		$tiers = [];
		foreach (self::DEFAULT_TREND_TIERS as $tier => $defaults) {
			$tiers[] = [
				'min_publishers' => max(
					1,
					min(
						1000,
						$this->getSettingInt('trend_tier_' . $tier . '_min_publishers')
							?? $defaults['min_publishers']
					)
				),
				'min_percent' => max(
					0,
					min(
						100,
						$this->getSettingInt('trend_tier_' . $tier . '_min_percent')
							?? $defaults['min_percent']
					)
				),
				'boost' => max(
					0,
					min(
						10,
						$this->getSettingInt('trend_tier_' . $tier . '_boost')
							?? $defaults['boost']
					)
				),
			];
		}

		$bonus = 0;
		foreach ($tiers as $tier) {
			$requiredSources = max(
				$tier['min_publishers'],
				(int)ceil($publisherPoolSize * $tier['min_percent'] / 100)
			);
			if ($sourceCount >= $requiredSources) {
				$bonus = $tier['boost'];
			}
		}

		return $bonus;
	}
	private function isArticleRecentEnough(FreshRSS_Entry $entry): bool {
		$maxAgeHours = max(
			1,
			min(
				8760,
				$this->getSettingInt('max_article_age_hours') ?? self::DEFAULT_MAX_ARTICLE_AGE_HOURS
			)
		);

		$cutoff = time() - ($maxAgeHours * 3600);
		return $entry->date(true) > $cutoff;
	}

	private function shouldIgnoreAutoRead(FreshRSS_Entry $entry): bool {
		return ($this->getSettingBool('ignore_auto_read') ?? true) &&
			$entry->isRead() === true;
	}

	private function readDeliverySuppressionReason(
		FreshRSS_EntryDAO $entryDao,
		FreshRSS_Entry $entry
	): ?string {
		if (!($this->getSettingBool('suppress_read_notifications') ?? true)) {
			return null;
		}

		$currentEntry = $entryDao->searchById($entry->id());
		if ($currentEntry === null) {
			return 'article_unavailable';
		}

		$isRead = $currentEntry->isRead();
		$entry->_isRead($isRead);

		return $isRead === true ? 'already_read' : null;
	}

	private function storyLookbackHours(): int {
		return max(1, min(48, $this->getSettingInt('story_lookback_hours') ?? 4));
	}

	/** Queue only identifiers; AI calls are made after FreshRSS commits imported entries. */
	public function queueArticle(FreshRSS_Entry $entry): FreshRSS_Entry {
		if (
			!$this->schemaReady ||
			!$this->isReadyForClassification() ||
			!$this->isArticleRecentEnough($entry) ||
			$this->shouldIgnoreAutoRead($entry)
		) {
			return $entry;
		}
		$feedId = $entry->feedId();
		$guid = trim($entry->guid());
		if ($feedId <= 0 || $guid === '') {
			return $entry;
		}
		try {
			$feed = FreshRSS_Factory::createFeedDao()->searchById($feedId);
			if ($feed === null || !$this->shouldProcessFeed($feedId, $feed->categoryId())) {
				return $entry;
			}
			(new AINotificationsDatabase())->enqueue($feedId, $guid, false, $entry->date(true));
		} catch (Throwable $e) {
			Minz_Log::warning('AI Notifications could not queue article: ' . $e->getMessage());
		}
		return $entry;
	}

	/** Queue changed feed content only when a configured notification service wants updates. */
	public function queueUpdatedArticle(FreshRSS_Entry $entry): FreshRSS_Entry {
		if (!$this->schemaReady || !$this->isReadyForClassification() || !$this->isArticleRecentEnough($entry)) {
			return $entry;
		}

		$feedId = $entry->feedId();
		$guid = trim($entry->guid());
		if ($feedId <= 0 || $guid === '') {
			return $entry;
		}

		try {
			$feed = FreshRSS_Factory::createFeedDao()->searchById($feedId);
			if ($feed === null || !$this->shouldProcessFeed($feedId, $feed->categoryId())) {
				return $entry;
			}

			$db = new AINotificationsDatabase();
			$storedHash = $db->getResultContentHash($feedId, $guid);
			$currentHash = AINotificationsDatabase::contentHash($entry);

			if ($storedHash !== null && hash_equals($storedHash, $currentHash)) {
				return $entry;
			}

			$isUpdate = $storedHash !== null;
			if ($this->shouldIgnoreAutoRead($entry)) {
				return $entry;
			}
			if ($isUpdate && !$this->shouldReprocessUpdatedArticle()) {
				return $entry;
			}

			$db->enqueue($feedId, $guid, $isUpdate, $entry->date(true));
		} catch (Throwable $e) {
			Minz_Log::warning('AI Notifications could not queue updated article: ' . $e->getMessage());
		}

		return $entry;
	}

	private function shouldReprocessUpdatedArticle(): bool {
		$ntfyWantsUpdates =
			($this->getSettingBool('ntfy_enabled') ?? false) &&
			trim($this->getSettingString('ntfy_topic') ?? '') !== '' &&
			!($this->getSettingBool('ntfy_ignore_updated') ?? false);

		$webhookWantsUpdates =
			($this->getSettingBool('webhook_enabled') ?? false) &&
			trim($this->getSettingString('webhook_url') ?? '') !== '' &&
			!($this->getSettingBool('webhook_ignore_updated') ?? true);

		return $ntfyWantsUpdates || $webhookWantsUpdates;
	}

	/** Run once before refresh to recover old work and again after refresh for newly committed articles. */
	public function afterFeedsActualize(array $feeds, int $nbNewArticles): void {
		$this->processQueue();
	}

	/** Process one claimed batch within the per-request article budget. */
	public function processQueue(): void {
		if ($this->processingQueue || !$this->schemaReady) {
			return;
		}
		$this->processingQueue = true;
		try {
			$db = new AINotificationsDatabase();
			$storyLookbackHours = $this->storyLookbackHours();
			$db->cleanupStoryClusters($storyLookbackHours * 2);
			$maxAgeHours = max(
				1,
				min(
					8760,
					$this->getSettingInt('max_article_age_hours') ?? self::DEFAULT_MAX_ARTICLE_AGE_HOURS
				)
			);
			$db->expireAgedJobs(time() - ($maxAgeHours * 3600));

			$maxQueueSize = max(
				1,
				min(
					1000,
					$this->getSettingInt('max_queue_size') ?? self::DEFAULT_MAX_QUEUE_SIZE
				)
			);
			$trimmedJobs = $db->trimPendingQueue($maxQueueSize);
			if ($trimmedJobs > 0) {
				Minz_Log::warning(sprintf(
					'AI Notifications queue cap skipped %d oldest pending jobs; maximum is %d.',
					$trimmedJobs,
					$maxQueueSize
				));
			}

			$queuePauseUntil = $this->getSettingInt('queue_pause_until') ?? 0;
			if ($queuePauseUntil > time()) {
				return;
			}
			if ($queuePauseUntil !== 0) {
				$this->setClassifierConfigValue('queue_pause_until', 0);
			}

			if (!$this->isReadyForClassification()) {
				return;
			}

			$maxJobsPerRun = max(
				1,
				min(20, $this->getSettingInt('batch_size') ?? self::DEFAULT_BATCH_SIZE)
			);
			$remainingJobs = $maxJobsPerRun - self::$jobsClaimedThisRequest;
			if ($remainingJobs <= 0) {
				return;
			}
			$entryDao = FreshRSS_Factory::createEntryDao();
			$feedDao = FreshRSS_Factory::createFeedDao();
			$classifier = new AINotificationsClassifier($this);
			$trendBoostEnabled = $this->getSettingBool('trend_boost_enabled') ?? true;
			$repetitionFilterEnabled = $this->getSettingBool('repetition_filter_enabled') ?? true;
			$storyAwarenessEnabled = $trendBoostEnabled || $repetitionFilterEnabled;
			$articleHistoryLimit = max(
				1,
				min(50, $this->getSettingInt('article_history_limit') ?? 10)
			);

				$jobs = $db->claimBatch($remainingJobs);
				if ($jobs === []) {
					return;
				}
				self::$jobsClaimedThisRequest += count($jobs);
				$readHistory = $this->getReadHistorySnapshot();
				$alwaysNotifyFeeds = $this->getFeedSelectionRules()['always_notify'];

				foreach ($jobs as $jobIndex => $job) {
					try {
						$feedId = (int)$job['feed_id'];
						$isUpdate = (int)($job['is_update'] ?? 0) === 1;
						$previousDecision = $isUpdate
							? $db->getResultDecision($feedId, (string)$job['guid'])
							: null;
						$entry = $entryDao->searchByGuid($feedId, (string)$job['guid']);
						if (!$entry instanceof FreshRSS_Entry) {
							$db->retry((int)$job['id'], (int)$job['attempts'], 'Article is not yet present in the main FreshRSS entry table.');
							continue;
						}

						$feed = $feedDao->searchById($feedId);
						if ($feed === null || !$this->shouldProcessFeed($feedId, $feed->categoryId())) {
							$db->skip((int)$job['id'], 'Feed is excluded by the current AI Notifications feed-selection rules.');
							continue;
						}

						$existingDuplicate = $db->getResultIsDuplicate($feedId, (string)$job['guid']);
						$isDuplicate = $existingDuplicate ?? $db->hasPriorArticleUrlKey(
							AINotificationsDatabase::articleUrlKey($entry),
							$feedId,
							(string)$job['guid']
						);
						$suppressDuplicateNotifications =
							$isDuplicate && ($this->getSettingBool('suppress_duplicate_notifications') ?? true);

						$storyCandidates = $storyAwarenessEnabled
							? $db->listActiveStoryClusters(
								$storyLookbackHours,
								$feedId,
								(string)$job['guid'],
								$repetitionFilterEnabled ? $articleHistoryLimit : 0
							)
							: [];

						$feedReadHistory = $readHistory === null ? null : $this->readHistoryForFeed($readHistory, $feedId);
						$readHistoryContext = ($feedReadHistory['status'] ?? null) === 'ready'
							? $feedReadHistory['context']
							: null;
						$result = $classifier->classify($entry, $storyCandidates, $readHistoryContext);
						if ($result === null) {
							$failure = $classifier->getLastFailure();

							if ($failure !== null) {
								$attemptNumber = (int)$job['attempts'] + ($failure['request_sent'] ? 1 : 0);
								$delaySeconds = min(3600, 60 * (2 ** min(max($attemptNumber - 1, 0), 5)));
								$jitterSeconds = random_int(0, max(1, intdiv($delaySeconds, 5)));
								$backoffUntil = time() + $delaySeconds + $jitterSeconds;
								$retryAt = max((int)$failure['retry_at'], $backoffUntil);

								$remainingJobIds = array_map(
									static fn(array $remainingJob): int => (int)$remainingJob['id'],
									array_slice($jobs, $jobIndex)
								);

								$this->setClassifierConfigValue('queue_pause_until', $retryAt);
								$db->deferClaimedJobs(
									$remainingJobIds,
									$failure['request_sent'] ? (int)$job['id'] : null,
									$retryAt,
									$failure['message']
								);

								Minz_Log::warning(sprintf(
									'AI Notifications %s provider (%s on %s) failed (%s, HTTP %d); deferred %d jobs until %s.',
									$failure['provider'],
									$failure['model'],
									$failure['host'],
									$failure['failure_kind'],
									$failure['status'],
									count($remainingJobIds),
									date(DATE_ATOM, $retryAt)
								));

								break;
							}

							$db->retry((int)$job['id'], (int)$job['attempts'], 'Classifier could not produce a classification.');
							continue;
						}

						$storyCandidateById = [];
						foreach ($storyCandidates as $candidate) {
							$storyCandidateById[(int)$candidate['id']] = $candidate;
						}

						$requestedStoryId = $storyAwarenessEnabled
							? $result['story_match_id']
							: null;
						$matchedStory = is_int($requestedStoryId)
							? ($storyCandidateById[$requestedStoryId] ?? null)
							: null;

						if ($matchedStory !== null) {
							$storyId = (int)$matchedStory['id'];
							$coverageType = in_array($result['coverage_type'], [
								'repeat',
								'analysis',
								'substantive_update',
							], true) ? $result['coverage_type'] : 'repeat';
						} else {
							$storyId = $db->createStoryCluster(
								(string)$result['story_label'],
								(string)$result['story_summary']
							);
							$coverageType = 'new_story';
						}

						$storyLabel = trim((string)$result['story_label']);
						if ($storyLabel === '') {
							$storyLabel = $entry->title();
						}
						$storySummary = trim((string)$result['story_summary']);

						$result['story_id'] = $storyId;
						$result['story_label'] = $storyLabel;
						$result['story_summary'] = $storySummary;
						$result['coverage_type'] = $coverageType;

						$feedCategoryId = $feed->categoryId();
						$publisherKey = AINotificationsDatabase::publisherKey($feed);
						$trendEligible = !$suppressDuplicateNotifications;

						$categoryScoped = $this->getSettingBool('trend_category_scope') ?? false;

						$publisherPoolSize = $trendBoostEnabled && $trendEligible
							? $this->trendPublisherPoolSize($feedCategoryId, $categoryScoped)
							: 0;

						$sourceCount = $trendBoostEnabled && $trendEligible
							? $db->countStoryPublishers(
								$storyId,
								$storyLookbackHours,
								$categoryScoped ? $feedCategoryId : null,
								$feedId,
								(string)$job['guid'],
								$publisherKey
							)
							: 0;

						$baseScore = (int)$result['score'];
						$requestedTrendBonus = $trendBoostEnabled
							? $this->calculateTrendBonus($sourceCount, $publisherPoolSize)
							: 0;
						$trendBonus = min($requestedTrendBonus, 10 - $baseScore);

						$result['base_score'] = $baseScore;
						$result['trend_bonus'] = $trendBonus;
						$result['trend_source_count'] = $sourceCount;
						$result['trend_pool_size'] = $publisherPoolSize;
						$result['score'] = $baseScore + $trendBonus;

						if ($trendBonus > 0) {
							$result['reason'] .= sprintf(
								' Trend adjustment: +%d from %d distinct publishers among %d eligible publishers.',
								$trendBonus,
								$sourceCount,
								$publisherPoolSize
							);
						}

						$threshold = $this->getSettingInt('threshold') ?? 8;
						$alwaysNotify = $alwaysNotifyFeeds[$feedId] ?? false;
						$decision = match (true) {
							$alwaysNotify => 'always_notify',
							$result['score'] >= $threshold => 'notify',
							default => 'skip',
						};
						$qualifiesForNotification = $decision !== 'skip';

						$urlSuppressed = $suppressDuplicateNotifications;
						$filterableRepeat = !$alwaysNotify &&
							!$isUpdate &&
							$result['coverage_type'] === 'repeat';
						$semanticSuppressed = $repetitionFilterEnabled &&
							$filterableRepeat &&
							$db->hasRecentStoryAlert($storyId, $storyLookbackHours);

						$suppressionReason = $urlSuppressed
							? 'duplicate_url'
							: ($semanticSuppressed ? 'repetitive_story' : '');

						$this->applyClassification($entry, $result, $qualifiesForNotification);
						$entryValues = $entry->toArray();

						// Preserve user changes made while the classifier was running.
						$entryValues['is_read'] = null;
						$entryValues['is_favorite'] = null;
						$entryValues['lastUserModified'] = null;

						if (!$entryDao->updateEntry($entryValues)) {
							$db->retry((int)$job['id'], (int)$job['attempts'], 'FreshRSS could not save the article classification.');
							continue;
						}

						$db->saveResult(
							$entry,
							$result,
							$decision,
							$isDuplicate,
							$storyId,
							$trendEligible,
							$feedCategoryId,
							$publisherKey,
							$suppressionReason
						);

						if ($trendEligible) {
							$db->updateStoryClusterActivity(
								$storyId,
								$storyLabel,
								$storySummary,
								$entry->title()
							);
						}

						$ntfyIgnoresUpdates = $this->getSettingBool('ntfy_ignore_updated') ?? false;
						$webhookIgnoresUpdates = $this->getSettingBool('webhook_ignore_updated') ?? true;

						$ntfyHandlesArticle = ($this->getSettingBool('ntfy_enabled') ?? false) &&
							(!$isUpdate || !$ntfyIgnoresUpdates);
						$sendNtfy = $ntfyHandlesArticle && $qualifiesForNotification;
						$deleteNtfy = $ntfyHandlesArticle && $isUpdate && !$qualifiesForNotification &&
							in_array($previousDecision, ['notify', 'always_notify'], true);
						$sendWebhook = ($this->getSettingBool('webhook_enabled') ?? false) &&
							($isUpdate ? !$webhookIgnoresUpdates : $qualifiesForNotification);

						$readSuppressionReason = null;
						if (!$urlSuppressed && !$semanticSuppressed && ($sendNtfy || $sendWebhook)) {
							$readSuppressionReason = $this->readDeliverySuppressionReason($entryDao, $entry);
						}

						$storyAlertClaimed = false;
						if (
							!$urlSuppressed &&
							!$semanticSuppressed &&
							$readSuppressionReason === null &&
							$qualifiesForNotification &&
							$filterableRepeat
						) {
							$storyAlertClaimed = $db->claimStoryAlert($storyId, $storyLookbackHours);
							if (!$storyAlertClaimed) {
								$semanticSuppressed = true;
								$suppressionReason = 'repetitive_story';
								$db->setResultSuppressionReason($feedId, (string)$job['guid'], $suppressionReason);
							}
						}

						$deliverySuppressed = $urlSuppressed || $semanticSuppressed;
						$db->complete((int)$job['id']);

						$ntfyDelivered = false;
						$webhookDelivered = false;

						if (!$deliverySuppressed && $sendNtfy && $readSuppressionReason === null) {
							$ntfyDelivered = (new AINotificationsNtfy($this))->send($entry);
						} elseif (!$deliverySuppressed && $deleteNtfy) {
							(new AINotificationsNtfy($this))->delete($entry);
						}

						if (!$deliverySuppressed && $sendWebhook && $readSuppressionReason === null) {
							// The article may have been marked read during the ntfy request.
							if ($sendNtfy || $deleteNtfy) {
								$readSuppressionReason = $this->readDeliverySuppressionReason($entryDao, $entry);
							}

							if ($readSuppressionReason === null) {
								$webhookDelivered = (new AINotificationsWebhook($this))->send(
									$entry,
									$result,
									$threshold,
									$decision,
									$isUpdate
								);
							}
						}

						$alertDelivered = $qualifiesForNotification && ($ntfyDelivered || $webhookDelivered);
						if ($alertDelivered) {
							$db->markResultNotified($feedId, (string)$job['guid']);
							$db->completeStoryAlert($storyId, true, clearClaim: !$alwaysNotify);
						} elseif ($storyAlertClaimed) {
							$db->completeStoryAlert($storyId, false);
						}

						if ($readSuppressionReason !== null && !$ntfyDelivered) {
							$db->setResultSuppressionReason($feedId, (string)$job['guid'], $readSuppressionReason);
						}

					} catch (Throwable $e) {
						$db->retry((int)$job['id'], (int)$job['attempts'], $e->getMessage());
					}
				}
			}

		  catch (Throwable $e) {
			Minz_Log::error('AI Notifications queue worker failed: ' . $e->getMessage());
		} finally {
			$this->processingQueue = false;
		}
	}

	/** @return list<array<string,mixed>>|null */
	public function getUnfinishedQueueJobs(): ?array {
		if (!$this->schemaReady) {
			return null;
		}

		try {
			$jobs = (new AINotificationsDatabase())->listUnfinishedQueueJobs();
			$entryDao = FreshRSS_Factory::createEntryDao();
			$feedDao = FreshRSS_Factory::createFeedDao();
			$feedNames = [];

			foreach ($jobs as &$job) {
				$feedId = (int)$job['feed_id'];
				$guid = (string)$job['guid'];
				$entry = $entryDao->searchByGuid($feedId, $guid);

				$job['title'] = $entry instanceof FreshRSS_Entry
					? $entry->title()
					: $guid;

				if (empty($job['published_at']) && $entry instanceof FreshRSS_Entry) {
					$job['published_at'] = gmdate('Y-m-d\TH:i:s\Z', $entry->date(true));
				}

				if (!array_key_exists($feedId, $feedNames)) {
					$feed = $feedDao->searchById($feedId);
					$feedNames[$feedId] = $feed === null ? 'Unknown feed' : $feed->name();
				}

				$job['feed_name'] = $feedNames[$feedId];
			}
			unset($job);

			return $jobs;
		} catch (Throwable $e) {
			Minz_Log::warning('AI Notifications could not load queue details: ' . $e->getMessage());
			return null;
		}
	}

	/** @return list<array<string,mixed>> */
	public function getRecentResults(): array {
		if (!$this->schemaReady) {
			return [];
		}
		try {
			return (new AINotificationsDatabase())->listRecentResults(30);
		} catch (Throwable $e) {
			Minz_Log::warning('AI Notifications could not load classification history: ' . $e->getMessage());
			return [];
		}
	}

	private function isReadyForClassification(): bool {
		return trim($this->getSettingString('api_url') ?? '') !== '' &&
			trim($this->getSettingString('interests') ?? '') !== '';
	}

	/** @param array{score:int,topics:list<string>,reason:string,interest_matches:list<string>,provider:string,model:string} $result */
	private function applyClassification(
		FreshRSS_Entry $entry,
		array $result,
		bool $qualifiesForNotification
	): void {
		$entry->_attribute($this->getEntrypoint(), [
			'score' => $result['score'], 'topics' => $result['topics'],
			'reason' => $result['reason'], 'classified_at' => date(DATE_ATOM),
		]);
		if (!($this->getSettingBool('enable_tags') ?? true)) {
			return;
		}
		$tags = array_values(array_filter(
			$entry->tags(),
			static fn(string $tag): bool => !str_starts_with(htmlspecialchars_decode($tag, ENT_QUOTES), self::TAG_PREFIX)
		));
		foreach ($result['topics'] as $topic) {
			$topic = trim($topic);
			if ($topic !== '') {
				$tags[] = htmlspecialchars(self::TAG_PREFIX . $topic, ENT_COMPAT, 'UTF-8');
			}
		}
		if ($qualifiesForNotification) {
			$tags[] = self::TAG_PREFIX . 'Notify';
		}
		$entry->_tags(array_values(array_unique($tags)));
	}
}
