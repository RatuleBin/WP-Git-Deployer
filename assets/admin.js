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

	var extraContainer = document.getElementById('wpgd-extra-plugins');
	var addPluginBtn = document.getElementById('wpgd-add-plugin-btn');
	if (extraContainer && addPluginBtn) {
		addPluginBtn.addEventListener('click', function () {
			var id = 'p_' + Date.now();
			var prefix = 'wpgd_extra_plugins[' + id + ']';
			var card = document.createElement('section');
			card.className = 'wpgd-card wpgd-extra-plugin-card';
			card.setAttribute('data-extra-id', id);
			card.innerHTML =
				'<div class="wpgd-section-heading">' +
					'<span class="wpgd-step-number">+</span>' +
					'<div class="wpgd-target-heading-copy">' +
						'<h2>Additional plugin</h2>' +
						'<p>Deploy another WordPress plugin from its own GitHub repository.</p>' +
					'</div>' +
					'<button type="button" class="button-link-delete wpgd-remove-plugin-btn">Remove</button>' +
				'</div>' +
				'<label class="wpgd-auto-row">' +
					'<input type="checkbox" name="' + prefix + '[enabled]" value="1" checked>' +
					'<span><strong>Enable automatic deployment for this plugin</strong><span>When enabled, new commits on this repository branch deploy automatically.</span></span>' +
				'</label>' +
				'<div class="wpgd-field-grid">' +
					'<div class="wpgd-field"><label class="wpgd-label">GitHub repository URL <span class="wpgd-required">Required</span></label><input type="url" class="wpgd-control" name="' + prefix + '[repo_url]" placeholder="https://github.com/owner/plugin-repo" required></div>' +
					'<div class="wpgd-field"><label class="wpgd-label">Branch <span class="wpgd-required">Required</span></label><input type="text" class="wpgd-control" name="' + prefix + '[branch]" value="main" placeholder="main" required></div>' +
					'<div class="wpgd-field"><label class="wpgd-label">Plugin folder name <span class="wpgd-optional">Optional</span></label><input type="text" class="wpgd-control" name="' + prefix + '[slug]" placeholder="my-plugin"></div>' +
					'<div class="wpgd-field"><label class="wpgd-label">Subfolder inside repository <span class="wpgd-optional">Optional</span></label><input type="text" class="wpgd-control" name="' + prefix + '[repo_subdir]" placeholder="src/plugin"></div>' +
				'</div>' +
				'<div class="wpgd-field wpgd-field-full"><label class="wpgd-label">GitHub token (for private repos) <span class="wpgd-optional">Optional</span></label><input type="password" class="wpgd-control" name="' + prefix + '[github_token]" placeholder="ghp_... or github_pat_..." autocomplete="new-password"></div>' +
				'<label class="wpgd-checkbox" style="margin-top:10px;"><input type="checkbox" name="' + prefix + '[auto_activate]" value="1"><span>Automatically activate after deployment</span></label>';
			extraContainer.appendChild(card);
		});

		extraContainer.addEventListener('click', function (e) {
			if (e.target && e.target.classList.contains('wpgd-remove-plugin-btn')) {
				var card = e.target.closest('.wpgd-extra-plugin-card');
				if (card) {
					card.remove();
				}
			}
		});
	}
});
