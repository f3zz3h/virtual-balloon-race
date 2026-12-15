/**
 * Race screen: "Copy embed code" button.
 */
(function () {
	'use strict';

	document.addEventListener('click', function (e) {
		var button = e.target.closest ? e.target.closest('[data-lvbr-copy]') : null;
		if (!button) {
			return;
		}

		var field = document.getElementById(button.getAttribute('data-lvbr-copy'));
		if (!field) {
			return;
		}

		var label = button.textContent;
		var done = function () {
			button.textContent = button.getAttribute('data-lvbr-copied') || label;
			setTimeout(function () {
				button.textContent = label;
			}, 2000);
		};

		field.focus();
		field.select();

		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(field.value).then(done, function () {
				document.execCommand('copy');
				done();
			});
		} else {
			document.execCommand('copy');
			done();
		}
	});
})();
