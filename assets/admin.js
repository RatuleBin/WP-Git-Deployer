document.addEventListener('DOMContentLoaded', function () {
	var tokenButtons = document.querySelectorAll('[data-ghad-toggle-token]');
	tokenButtons.forEach(function (button) {
		var inputId = button.getAttribute('data-ghad-toggle-token');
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

	var requiredInputs = document.querySelectorAll('[data-ghad-required]');
	function updateRequiredFields() {
		requiredInputs.forEach(function (input) {
			var target = input.getAttribute('data-ghad-required');
			var checkboxId = 'theme' === target ? 'ghad_theme_enabled' : 'ghad_plugin_enabled';
			var checkbox = document.getElementById(checkboxId);
			input.required = !!(checkbox && checkbox.checked);
		});
	}

	document.querySelectorAll('#ghad_theme_enabled, #ghad_plugin_enabled').forEach(function (checkbox) {
		checkbox.addEventListener('change', updateRequiredFields);
	});
	updateRequiredFields();
});
