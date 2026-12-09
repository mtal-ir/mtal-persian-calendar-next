(function () {
	'use strict';
	var root, dialog, form, title, titleField, content, contentLabel, action, commentId, decision, nonce, previousFocus;
	function closeModal() {
		if (!root || root.hidden) return;
		root.hidden = true;
		root.setAttribute('aria-hidden', 'true');
		document.body.classList.remove('mtal-review-modal-open');
		if (previousFocus && typeof previousFocus.focus === 'function') previousFocus.focus();
	}
	function openModal(trigger) {
		root = document.querySelector('[data-mtal-review-modal-root]');
		if (!root) return;
		dialog = root.querySelector('.mtal-review-modal__dialog');
		form = root.querySelector('[data-mtal-review-modal-form]');
		title = root.querySelector('[data-modal-title]');
		titleField = root.querySelector('[data-modal-title-field]');
		content = root.querySelector('[data-modal-content-input]');
		contentLabel = root.querySelector('[data-modal-content-label]');
		action = root.querySelector('[data-modal-action]');
		commentId = root.querySelector('[data-modal-comment-id]');
		decision = root.querySelector('[data-modal-decision]');
		nonce = root.querySelector('[data-modal-nonce]');
		var mode = trigger.getAttribute('data-mode') || 'response';
		var titles = { response: 'پاسخ مدیر اقامتگاه', reject: 'ثبت دلیل رد نظر', edit_reason: 'ویرایش دلیل رد نظر' };
		title.textContent = titles[mode] || titles.response;
		action.value = trigger.getAttribute('data-action') || '';
		commentId.value = trigger.getAttribute('data-comment-id') || '';
		decision.value = 'reject' === mode ? 'reject' : '';
		nonce.value = trigger.getAttribute('data-nonce') || '';
		nonce.name = trigger.getAttribute('data-nonce-field') || 'mtal_review_modal_nonce';
		titleField.hidden = 'response' !== mode;
		contentLabel.textContent = 'response' === mode ? 'متن پاسخ' : 'دلیل رد';
		content.name = 'response' === mode ? 'response_content' : 'rejection_reason';
		content.minLength = 10;
		content.maxLength = 'response' === mode ? 5000 : 3000;
		content.value = trigger.getAttribute('data-content-value') || '';
		var titleInput = root.querySelector('[data-modal-title-input]');
		titleInput.value = trigger.getAttribute('data-title-value') || '';
		root.hidden = false;
		root.setAttribute('aria-hidden', 'false');
		document.body.classList.add('mtal-review-modal-open');
		previousFocus = document.activeElement;
		window.setTimeout(function () { if ('response' === mode) titleInput.focus(); else content.focus(); }, 0);
	}
	document.addEventListener('click', function (event) {
		var trigger = event.target.closest && event.target.closest('[data-mtal-review-modal]');
		if (trigger) { event.preventDefault(); openModal(trigger); return; }
		if (event.target.closest && event.target.closest('[data-mtal-review-modal-close]')) closeModal();
	});
	document.addEventListener('keydown', function (event) {
		if (!root || root.hidden) return;
		if ('Escape' === event.key) { event.preventDefault(); closeModal(); }
	});
	document.addEventListener('DOMContentLoaded', function () {
		root = document.querySelector('[data-mtal-review-modal-root]');
	});
})();