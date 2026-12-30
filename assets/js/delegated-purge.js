(function () {
	const script = document.currentScript;
	let toolbar = script?.previousElementSibling;
	while (toolbar && toolbar.id !== 'wpadminbar') {
		toolbar = toolbar.previousElementSibling;
	}
	const menu = toolbar?.querySelector('#wp-toolbar #wp-admin-bar-litespeed-delegated-purge');
	if (!menu) {
		return;
	}
	const config = script.dataset;

	let edited = false;
	function markEdited(event) {
		if (event.target.closest?.('input:not([type=hidden]), textarea, select, [contenteditable=true]')) {
			edited = true;
		}
	}
	document.addEventListener('input', markEdited, true);
	document.addEventListener('change', markEdited, true);

	let pending;
	function release(submission) {
		if (submission && pending === submission) {
			submission.link.removeAttribute('aria-disabled');
			submission.form.remove();
			window.navigation?.removeEventListener('navigateerror', releaseAfterNavigationError);
			window.removeEventListener('beforeunload', releaseIfCanceled);
			pending = null;
		}
	}
	window.addEventListener('pageshow', function () {
		release(pending);
	});
	function releaseAfterNavigationError() {
		release(pending);
	}
	function releaseIfCanceled(event) {
		const submission = pending;
		if (submission) {
			// A browser dialog can cancel navigation after the editor's own check.
			window.setTimeout(function () {
				if (event.defaultPrevented || event.returnValue) {
					release(submission);
				}
			}, 500);
		}
	}

	menu.addEventListener('click', function (event) {
		const link = event.target.closest('a.ab-item');
		const item = link?.querySelector('[data-litespeed-delegated-purge]');
		if (!item) {
			return;
		}

		event.preventDefault();
		if (pending) {
			return;
		}

		const editor = config.editorConfirm;
		const isDirty = edited || window.tinymce?.editors?.some(instance => instance.isDirty())
			|| window.wp?.data?.select('core/editor')?.isEditedPostDirty?.();
		if ((editor || isDirty) && !window.confirm(editor || config.confirm)) {
			return;
		}

		const form = document.createElement('form');
		form.hidden = true;
		form.method = 'post';
		form.action = config.endpoint;
		const returnTo = new URL(config.returnTo);
		if (editor) {
			form.target = '_blank';
			form.rel = 'noopener';
		} else if (returnTo.origin === location.origin && returnTo.pathname === location.pathname) {
			// A redirect without its own fragment inherits this fragment.
			form.action += location.hash;
		}

		for (const [name, value] of Object.entries({
			action: config.action,
			[config.typeField]: item.dataset.operation,
			target: item.dataset.target,
			[config.nonceField]: item.dataset.nonce,
			return_to: config.returnTo,
		})) {
			const field = document.createElement('input');
			field.type = 'hidden';
			field.name = name;
			field.value = value;
			form.append(field);
		}
		document.body.append(form);
		const submission = {link, form};
		pending = submission;
		link.setAttribute('aria-disabled', 'true');
		if (!editor && window.navigation) {
			window.navigation.addEventListener('navigateerror', releaseAfterNavigationError, {once: true});
		} else if (!editor) {
			window.addEventListener('beforeunload', releaseIfCanceled, {once: true});
		}
		form.submit();

		if (editor) {
			// The original editor stays active when the result opens in another tab.
			window.setTimeout(() => release(submission), 500);
		}
	});
})();
