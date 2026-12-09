(function () {
	'use strict';

	function initFeedSelection() {
		const root = document.getElementById('ai-feed-selection');
		const form = document.getElementById('ai-notifications-settings');
		const jsonInput = document.getElementById('feed_selection_json');
		if (!root || !form || !jsonInput) return;

		let rules;
		try {
			rules = JSON.parse(jsonInput.value || '{"categories":{},"feeds":{}}');
		} catch (error) {
			rules = { categories: {}, feeds: {} };
		}
		rules.categories = { ...rules.categories };
		rules.feeds = { ...rules.feeds };
		rules.always_notify = { ...rules.always_notify };

		const categoryBoxes = Array.from(root.querySelectorAll('.ai-category-checkbox'));
		const feedBoxes = Array.from(root.querySelectorAll('.ai-feed-checkbox'));
		const alwaysNotifyBoxes = new Map(Array.from(
			root.querySelectorAll('.ai-always-notify-checkbox'),
			(box) => [String(box.dataset.feedId), box]
		));

		function selectedFor(feedBox) {
			const feedId = String(feedBox.dataset.feedId);
			const categoryId = String(feedBox.dataset.categoryId);
			if (Object.prototype.hasOwnProperty.call(rules.feeds, feedId)) {
				return Boolean(rules.feeds[feedId]);
			}
			return Boolean(rules.categories[categoryId]);
		}

		function syncJson() {
			jsonInput.value = JSON.stringify(rules);
		}

		function updateCategory(categoryId) {
			const children = feedBoxes.filter((box) => String(box.dataset.categoryId) === String(categoryId));
			const selectedCount = children.filter(selectedFor).length;
			const categoryBox = categoryBoxes.find((box) => String(box.dataset.categoryId) === String(categoryId));
			if (categoryBox) {
				categoryBox.checked = children.length > 0 && selectedCount === children.length;
				categoryBox.indeterminate = selectedCount > 0 && selectedCount < children.length;
				const count = categoryBox.closest('summary')?.querySelector('.help');
				if (count) count.textContent = selectedCount + '/' + children.length + ' selected';
			}
			const includeMode = form.querySelector('[name="feed_selection_mode"]:checked')?.value === 'include';
			children.forEach((box) => {
				box.checked = selectedFor(box);
				const alwaysNotifyBox = alwaysNotifyBoxes.get(String(box.dataset.feedId));
				if (alwaysNotifyBox) {
					const processed = includeMode ? box.checked : !box.checked;
					alwaysNotifyBox.disabled = !processed;
				}
			});
		}

		categoryBoxes.forEach((box) => {
			updateCategory(box.dataset.categoryId);
			box.addEventListener('click', (event) => event.stopPropagation());
			box.addEventListener('change', () => {
				const categoryId = String(box.dataset.categoryId);
				rules.categories[categoryId] = box.checked;
				feedBoxes
					.filter((feedBox) => String(feedBox.dataset.categoryId) === categoryId)
					.forEach((feedBox) => {
						delete rules.feeds[String(feedBox.dataset.feedId)];
						feedBox.checked = box.checked;
					});
				updateCategory(categoryId);
				syncJson();
			});
		});

		feedBoxes.forEach((box) => {
			box.addEventListener('change', () => {
				const feedId = String(box.dataset.feedId);
				const categoryId = String(box.dataset.categoryId);
				const categoryDefault = Boolean(rules.categories[categoryId]);
				if (box.checked === categoryDefault) {
					delete rules.feeds[feedId];
				} else {
					rules.feeds[feedId] = box.checked;
				}
				updateCategory(categoryId);
				syncJson();
			});
		});

		for (const [feedId, box] of alwaysNotifyBoxes) {
			box.addEventListener('change', () => {
				if (box.checked) {
					rules.always_notify[feedId] = true;
				} else {
					delete rules.always_notify[feedId];
				}
				syncJson();
			});
		}

		form.querySelectorAll('[name="feed_selection_mode"]').forEach((radio) => {
			radio.addEventListener('change', () => {
				categoryBoxes.forEach((box) => updateCategory(box.dataset.categoryId));
			});
		});
		form.addEventListener('submit', syncJson);
		syncJson();
	}

	function initSettingsPage() {
		const form = document.getElementById('ai-notifications-settings');
		if (!form || form.dataset.aiSettingsReady) return;
		form.dataset.aiSettingsReady = 'true';

		const defaults = JSON.parse(form.dataset.settingDefaults || '{}');
		const controls = form.querySelectorAll(
			'input[name]:not([type="hidden"]):not([type="radio"]), select[name], textarea[name]'
		);

		for (const control of controls) {
			if (!Object.prototype.hasOwnProperty.call(defaults, control.name)) continue;

			const value = defaults[control.name];
			let label = value;
			if (control.tagName === 'SELECT') {
				const option = Array.from(control.options).find((option) => option.value === value);
				label = option?.textContent.trim() ?? value;
			} else if (typeof value === 'boolean') {
				label = value ? 'On' : 'Off';
			} else if (value === '') {
				label = 'Blank';
			}

			const hint = document.createElement('small');
			hint.id = control.id + '-default';
			hint.style.display = 'block';
			hint.style.fontStyle = 'italic';
			hint.textContent = 'Default: ' + label;
			control.insertAdjacentElement('afterend', hint);

			const describedBy = control.getAttribute('aria-describedby');
			control.setAttribute('aria-describedby', describedBy ? describedBy + ' ' + hint.id : hint.id);
		}

		const resetButton = document.getElementById('ai-notifications-reset-button');
		if (resetButton?.form) {
			resetButton.form.addEventListener('submit', (event) => {
				if (!window.confirm(
					'Reset feed, scoring, queue, and notification settings to defaults? '
					+ 'This clears ntfy and webhook destinations and credentials. '
					+ 'Your saved AI providers, system prompt, interests, and avoid preferences are kept.'
				)) {
					event.preventDefault();
				}
			});
			resetButton.disabled = false;
		}

		initFeedSelection();
	}

	function init() {
		initSettingsPage();
		document.getElementById('slider')?.addEventListener('freshrss:slider-load', initSettingsPage);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init, { once: true });
	} else {
		init();
	}
}());