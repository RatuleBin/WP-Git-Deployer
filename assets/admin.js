document.addEventListener('DOMContentLoaded', function () {
	var tokenButtons = document.querySelectorAll('[data-wpgd-toggle-token]');
	tokenButtons.forEach(function (button) {
		var inputId = button.getAttribute('data-wpgd-toggle-token');
		var input = document.getElementById(inputId);
		if (!input) {
			return;
		}
		button.addEventListener('click', function () {
			var showing = 'password' === input.type;
			input.type = showing ? 'text' : 'password';
			button.textContent = showing ? 'Hide' : 'Show';
			button.setAttribute('aria-pressed', showing ? 'true' : 'false');
		});
	});

	var requiredInputs = document.querySelectorAll('[data-wpgd-required]');
	function updateRequiredFields() {
		requiredInputs.forEach(function (input) {
			var target = input.getAttribute('data-wpgd-required');
			var checkboxId = 'theme' === target ? 'wpgd_theme_enabled' : 'wpgd_plugin_enabled';
			var checkbox = document.getElementById(checkboxId);
			input.required = !!(checkbox && checkbox.checked);
		});
	}

	document.querySelectorAll('#wpgd_theme_enabled, #wpgd_plugin_enabled').forEach(function (checkbox) {
		checkbox.addEventListener('change', updateRequiredFields);
	});
	updateRequiredFields();
});
