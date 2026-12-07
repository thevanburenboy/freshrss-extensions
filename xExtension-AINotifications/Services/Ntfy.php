<?php

declare(strict_types=1);

/** Sends classified articles to a configured ntfy topic. */
final class AINotificationsNtfy {
	private const MAX_MESSAGE_BYTES = 4000;
	private const DEFAULT_SERVER_URL = 'https://ntfy.sh';
    private const DEFAULT_TITLE_TEMPLATE = '{source} - {title}';
	private const DEFAULT_TEMPLATE = "{content}";

	public function __construct(private readonly AINotificationsExtension $extension) {}

	public function send(FreshRSS_Entry $entry): bool {
		try {
			return $this->sendConfigured($entry);
		} catch (Throwable $e) {
			Minz_Log::warning('AI Notifications ntfy request failed unexpectedly.');
			return false;
		}
	}

	public function delete(FreshRSS_Entry $entry): void {
		try {
			if (!($this->extension->getSettingBool('ntfy_enabled') ?? false)) {
				return;
			}

			$topic = trim($this->extension->getSettingString('ntfy_topic') ?? '');
			if ($topic === '') {
				return;
			}

			$serverUrl = rtrim(
				trim($this->extension->getSettingString('ntfy_server_url') ?? self::DEFAULT_SERVER_URL),
				'/'
			);
			$headers = ['Accept: application/json'];
			$token = trim($this->extension->getSettingString('ntfy_token') ?? '');
			if ($token !== '') {
				$headers[] = 'Authorization: Bearer ' . $token;
			}

			$response = FreshRSS_http_Util::httpGet(
				$serverUrl . '/' . rawurlencode($topic) . '/' . $this->sequenceId($entry),
				null,
				'json',
				[],
				[
					CURLOPT_CUSTOMREQUEST => 'DELETE',
					CURLOPT_HTTPHEADER => $headers,
					CURLOPT_CONNECTTIMEOUT => 5,
					CURLOPT_TIMEOUT => 10,
				]
			);

			$status = is_numeric($response['status'] ?? null) ? (int)$response['status'] : 0;
			if (($response['fail'] ?? true) || $status < 200 || $status >= 300) {
				Minz_Log::warning('AI Notifications could not delete the outdated ntfy notification (HTTP ' . $status . ').');
			}
		} catch (Throwable) {
			Minz_Log::warning('AI Notifications could not delete the outdated ntfy notification.');
		}
	}

	private function sequenceId(FreshRSS_Entry $entry): string {
		return substr(
			hash(
				'sha256',
				(Minz_User::name() ?? '') . "\n" . $entry->feedId() . "\n" . $entry->guid()
			),
			0,
			32
		);
	}

	private function sendConfigured(FreshRSS_Entry $entry): bool {
		if (!($this->extension->getSettingBool('ntfy_enabled') ?? false)) {
			return false;
		}

		$topic = trim($this->extension->getSettingString('ntfy_topic') ?? '');
		if ($topic === '') {
			return false;
		}

		$serverUrl = rtrim(
			trim($this->extension->getSettingString('ntfy_server_url') ?? self::DEFAULT_SERVER_URL),
			'/'
		);
		$template = $this->extension->getSettingString('ntfy_template') ?? self::DEFAULT_TEMPLATE;
		$message = $this->renderTemplate($template, $entry);
		if ($message === '') {
			return false;
		}
		if (strlen($message) > self::MAX_MESSAGE_BYTES) {
			$message = mb_strcut($message, 0, self::MAX_MESSAGE_BYTES - 3, 'UTF-8') . '…';
		}

		$titleTemplate = $this->extension->getSettingString('ntfy_title_template')
			?? self::DEFAULT_TITLE_TEMPLATE;
		$notificationTitle = $this->renderTemplate($titleTemplate, $entry);
		$notificationTitle = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $notificationTitle) ?? '';
		$notificationTitle = trim($notificationTitle);

		$clickUrl = '';
		if ($this->extension->getSettingBool('ntfy_click_enabled') ?? true) {
			$clickTarget = $this->extension->getSettingString('ntfy_click_target') ?? 'original';
			$clickUrl = $this->articleUrl($entry, $clickTarget);
		}

		$notification = [
			'server_url' => $serverUrl,
			'topic' => $topic,
			'sequence_id' => $this->sequenceId($entry),
			'message' => $message,
			'title' => mb_substr($notificationTitle, 0, 250),
			'click' => $clickUrl,
			'icon' => '',
		];
		if ($this->extension->getSettingBool('ntfy_include_icon') ?? true) {
			$feed = $entry->feed();
			$iconUrl = $feed?->favicon(absolute: true) ?? '';
			if ($iconUrl !== '' && filter_var($iconUrl, FILTER_VALIDATE_URL) !== false) {
				$notification['icon'] = $iconUrl;
			}
		}

		$actions = $this->configuredActions($entry, $notification);

		$publishPayload = [
			'topic' => $topic,
			'message' => $notification['message'],
			'title' => $notification['title'],
			'sequence_id' => $notification['sequence_id'],
		];

		if ($clickUrl !== '') {
			$publishPayload['click'] = $clickUrl;
		}
		if ($notification['icon'] !== '') {
			$publishPayload['icon'] = $notification['icon'];
		}
		if ($actions !== []) {
			$publishPayload['actions'] = $actions;
		}

		$headers = [
			'Content-Type: application/json',
			'Accept: application/json',
		];
		$token = trim($this->extension->getSettingString('ntfy_token') ?? '');
		if ($token !== '') {
			$headers[] = 'Authorization: Bearer ' . $token;
		}

		$response = FreshRSS_http_Util::httpGet(
			$serverUrl,
			null,
			'json',
			[],
			[
				CURLOPT_POST => true,
				CURLOPT_POSTFIELDS => json_encode(
					$publishPayload,
					JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
				),
				CURLOPT_HTTPHEADER => $headers,
				CURLOPT_CONNECTTIMEOUT => 5,
				CURLOPT_TIMEOUT => 10,
			]
		);

		$status = is_numeric($response['status'] ?? null) ? (int)$response['status'] : 0;
		$delivered = !($response['fail'] ?? true) && $status >= 200 && $status < 300;
		if (!$delivered) {
			Minz_Log::warning('AI Notifications ntfy request failed (HTTP ' . $status . ').');
		}
		return $delivered;
	}

	/** @param array{server_url:string,topic:string,sequence_id:string,message:string,title:string,click:string,icon:string} $notification
	 *  @return list<array<string,mixed>>
	 */
	private function configuredActions(FreshRSS_Entry $entry, array $notification): array {
		$slots = [
			[
				$this->extension->getSettingBool('ntfy_left_button_enabled') ?? false,
				$this->extension->getSettingString('ntfy_left_button_action') ?? 'good',
			],
			[
				$this->extension->getSettingBool('ntfy_right_button_enabled') ?? false,
				$this->extension->getSettingString('ntfy_right_button_action') ?? 'bad',
			],
		];

		$actions = [];
		foreach ($slots as [$enabled, $choice]) {
			if (!$enabled) {
				continue;
			}
			if (in_array($choice, ['good', 'bad'], true)) {
				$action = $this->feedbackAction($entry, $choice, $notification);
				if ($action !== null) {
					$actions[] = $action;
				}
				continue;
			}

			$label = '';
			$url = '';
			switch ($choice) {
				case 'freshrss':
					$label = 'Open in FreshRSS';
					$url = $this->articleUrl($entry, 'freshrss');
					break;
				case 'original':
					$label = 'Open original article';
					$url = $this->articleUrl($entry, 'original');
					break;
			}

			if ($url !== '') {
				$actions[] = [
					'action' => 'view',
					'label' => $label,
					'url' => $url,
					'clear' => true,
				];
			}
		}

		return $actions;
	}

	/** @param array{server_url:string,topic:string,sequence_id:string,message:string,title:string,click:string,icon:string} $notification
	 *  @return array{action:string,label:string,url:string,method:string,headers:array<string,string>,body:string,clear:bool}|null
	 */
	private function feedbackAction(FreshRSS_Entry $entry, string $feedback, array $notification): ?array {
		$username = Minz_User::name() ?? '';
		$secret = $this->extension->getSettingString('ntfy_feedback_secret') ?? '';
		if ($username === '' || $secret === '') {
			return null;
		}

		$feedId = $entry->feedId();
		$guid = $entry->guid();
		$entryId = $entry->id();
		$signature = AINotificationsExtension::feedbackSignature(
			$username,
			$feedId,
			$guid,
			$entryId,
			$feedback,
			$secret,
			$notification
		);

		return [
			'action' => 'http',
			'label' => $feedback === 'good' ? 'More like this' : 'Less like this',
			'url' => Minz_Url::display('/api/misc.php?ext=AINotificationsFeedbackAPI', 'uri', true),
			'method' => 'POST',
			'headers' => ['Content-Type' => 'application/json'],
			'body' => json_encode([
				'user' => $username,
				'feed_id' => $feedId,
				'guid' => $guid,
				'entry_id' => $entryId,
				'feedback' => $feedback,
				'notification' => $notification,
				'signature' => $signature,
			], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
			'clear' => false,
		];
	}

	private function articleUrl(FreshRSS_Entry $entry, string $target): string {
		if ($target === 'freshrss') {
			$entryId = $entry->id();
			if (!ctype_digit($entryId) || $entryId === '0') {
				return '';
			}

			return Minz_Url::display(
				[
					'c' => 'index',
					'a' => 'normal',
					'params' => [
						'search' => 'e:' . $entryId,
						'state' => FreshRSS_Entry::STATE_ALL,
					],
				],
				'uri',
				true
			);
		}

		if ($target !== 'original') {
			return '';
		}

		$url = html_entity_decode($entry->link(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
		return in_array($scheme, ['http', 'https'], true) ? $url : '';
	}


	private function renderTemplate(string $template, FreshRSS_Entry $entry): string {
		$feed = $entry->feed();
		$timestamp = (int)$entry->date(true);
		$feedName = html_entity_decode($feed?->name() ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$title = html_entity_decode($entry->title(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$url = html_entity_decode($entry->link(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$content = $this->plainText($entry->content());

		$values = [
			'{source}' => $feedName,
			'{feed_name}' => $feedName,
			'{title}' => $title,
			'{url}' => $url,
			'{link}' => $url,
			'{content}' => $content,
			'{body}' => $content,
			'{date}' => date(DATE_ATOM, $timestamp),
			'{date_published}' => date(DATE_ATOM, $timestamp),
			'{date_timestamp}' => (string)$timestamp,
			'{author}' => html_entity_decode($entry->authors(true), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
			'{feed_url}' => html_entity_decode($feed?->url() ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'),
			'{tags}' => html_entity_decode($entry->tags(true), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
			'{user}' => Minz_User::name() ?? '',
		];

		return trim(strtr($template, $values));
	}

	private function plainText(string $html): string {
		$html = preg_replace('#<\s*(script|style)\b[^>]*>.*?</\s*\1\s*>#is', ' ', $html) ?? $html;
		$html = preg_replace('#<\s*(br\b|/p\b|/div\b|/li\b|/h[1-6]\b|/blockquote\b|/tr\b)[^>]*>#i', "\n", $html) ?? $html;
		$text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = str_replace("\xc2\xa0", ' ', $text);
		$text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
		$text = preg_replace('/ *\n */u', "\n", $text) ?? $text;
		$text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;
		return trim($text);
	}
}
