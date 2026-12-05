<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Inertia\Support\TemplateMode;

/**
 * Module configuration for `Inertia` (`Modules > Configure > Inertia`).
 */
class InertiaConfig extends ModuleConfig
{
	/**
	 * @return array<string, mixed>
	 */
	public function getDefaults(): array
	{
		return [
			'mode' => 'selected',
			'enabledTemplates' => [],
			'disableAppendTemplateFile' => true,
			'disablePrependTemplateFile' => false,
			'rootView' => '_inertia.php',
			'rootElementId' => 'app',
			'syncJsonToPost' => true,
			'autoShareFlash' => true,
			'autoShareCsrf' => true,
			'encryptHistory' => false,
			'ssrEnabled' => false,
			'ssrUrl' => 'http://127.0.0.1:13714/render',
			'ssrTimeout' => 1.5,
			'tracySupport' => true,
			'autoGenerateTypes' => true,
			'autoScaffoldPageClasses' => true,
			'typeScriptOutputPath' => 'assets/js/types/inertia.d.ts',
		];
	}

	public function getInputfields(): InputfieldWrapper
	{
		$wire = $this->wire();
		$wire->classLoader->addNamespace('Totoglu\\Inertia', __DIR__ . '/src/');
		$modules = $wire->modules;
		$templates = $wire->templates;
		$values = array_merge($this->getDefaults(), $this->getArray());

		/** @var InputfieldWrapper $wrapper */
		$wrapper = $this->wire(new InputfieldWrapper());

		/** @var InputfieldRadios $modeField */
		$modeField = $modules->get('InputfieldRadios');
		$modeField->attr('name', 'mode');
		$modeField->label = $this->_('Template Activation Mode');
		$modeField->description = $this->_('Choose whether Inertia handles only selected ProcessWire templates (Hybrid mode) or all frontend templates (Full SPA mode).');
		$modeField->addOption(TemplateMode::Selected->value, $this->_('Selected Templates Only (Hybrid Mode — coexist with classic ProcessWire templates)'));
		$modeField->addOption(TemplateMode::All->value, $this->_('All Frontend Templates (Full SPA Mode)'));
		$modeField->attr('value', (string) $values['mode']);
		$wrapper->add($modeField);

		/** @var InputfieldAsmSelect $tplSelect */
		$tplSelect = $modules->get('InputfieldAsmSelect');
		$tplSelect->attr('name', 'enabledTemplates');
		$tplSelect->label = $this->_('Inertia Templates');
		$tplSelect->description = $this->_('Select the templates that should be rendered through Inertia. You can also configure this in site/init.php or site/ready.php via $inertia->forTemplates([...]).');
		foreach ($templates as $tpl) {
			if (!$tpl instanceof Template || $tpl->name === 'admin' || ((int) ($tpl->flags & Template::flagSystem) !== 0)) {
				continue;
			}
			$label = $tpl->getLabel() !== '' && $tpl->getLabel() !== $tpl->name
				? "{$tpl->name} ({$tpl->getLabel()})"
				: $tpl->name;
			if (!$tpl->filenameExists()) {
				$label .= ' — ' . $this->_('no template file yet');
			}
			$tplSelect->addOption($tpl->name, $label);
		}
		$tplSelect->value = $this->normalizeTemplateList($values['enabledTemplates']);
		$tplSelect->showIf = 'mode=' . TemplateMode::Selected->value;
		$wrapper->add($tplSelect);

		$wrapper->add($this->buildConfigInputfield(
			'InputfieldCheckbox',
			'disableAppendTemplateFile',
			$this->_('Disable $config->appendTemplateFile (_main.php) on Inertia Templates'),
			(bool) $values['disableAppendTemplateFile'],
			$this->_('Automatically sets $template->noAppendTemplateFile = true on Inertia templates so ProcessWire does not append _main.php before rendering _inertia.php.'),
			50
		));

		$wrapper->add($this->buildConfigInputfield(
			'InputfieldCheckbox',
			'disablePrependTemplateFile',
			$this->_('Disable $config->prependTemplateFile (_init.php) on Inertia Templates'),
			(bool) $values['disablePrependTemplateFile'],
			$this->_('Leave unchecked if your Inertia templates rely on shared variables initialized in _init.php.'),
			50
		));

		$wrapper->add($this->buildConfigInputfield(
			'InputfieldText',
			'rootView',
			$this->_('Root View Template'),
			(string) $values['rootView'],
			$this->_('Filename of the Root View template in site/templates/ used on initial full-page Inertia loads.'),
			50
		));

		$wrapper->add($this->buildConfigInputfield(
			'InputfieldText',
			'rootElementId',
			$this->_('Root Mount Element ID'),
			(string) $values['rootElementId'],
			$this->_('DOM element ID where the Inertia client application mounts (default: app).'),
			50
		));

		$wrapper->add($this->buildConfigInputfield(
			'InputfieldCheckbox',
			'syncJsonToPost',
			$this->_('Synchronize JSON Request Body to $input->post'),
			(bool) $values['syncJsonToPost'],
			$this->_('Automatically populate ProcessWire $input->post from application/json payloads sent by Inertia useForm().'),
			50
		));

		$wrapper->add($this->buildConfigInputfield(
			'InputfieldCheckbox',
			'autoShareCsrf',
			$this->_('Auto-Share CSRF Token & XSRF-TOKEN Cookie'),
			(bool) $values['autoShareCsrf'],
			$this->_('Expose ProcessWire CSRF token in props.csrf and emit XSRF-TOKEN cookie for automatic X-XSRF-TOKEN header injection.'),
			50
		));

		$wrapper->add($this->buildConfigInputfield(
			'InputfieldCheckbox',
			'autoShareFlash',
			$this->_('Auto-Share ProcessWire Flash Notices'),
			(bool) $values['autoShareFlash'],
			$this->_('Share ProcessWire $notices (messages, warnings, errors) under props.flash.'),
			50
		));

		$wrapper->add($this->buildConfigInputfield(
			'InputfieldCheckbox',
			'encryptHistory',
			$this->_('Encrypt Browser History by Default (Inertia v3)'),
			(bool) $values['encryptHistory'],
			$this->_('Mandate browser history encryption across all Inertia responses unless overridden per page.'),
			50
		));

		$wrapper->add($this->buildConfigInputfield(
			'InputfieldCheckbox',
			'ssrEnabled',
			$this->_('Enable Server-Side Rendering (SSR Gateway)'),
			(bool) $values['ssrEnabled'],
			$this->_('Dispatch initial Page Objects to a local Node/Bun SSR server, falling back to CSR if unreachable.'),
			25
		));

		$wrapper->add($this->buildConfigInputfield(
			'InputfieldText',
			'ssrUrl',
			$this->_('SSR Server URL'),
			(string) $values['ssrUrl'],
			null,
			50
		));

		$wrapper->add($this->buildConfigInputfield(
			'InputfieldFloat',
			'ssrTimeout',
			$this->_('SSR Timeout (Seconds)'),
			(float) $values['ssrTimeout'],
			null,
			25
		));

		$wrapper->add($this->buildConfigInputfield(
			'InputfieldCheckbox',
			'tracySupport',
			$this->_('Enable TracyDebugger Panel'),
			(bool) $values['tracySupport'],
			$this->_('Register the Inertia v3 protocol panel in TracyDebugger when $config->debug is true.'),
			33
		));

		$wrapper->add($this->buildConfigInputfield(
			'InputfieldCheckbox',
			'autoGenerateTypes',
			$this->_('Auto-Generate TypeScript Definitions (inertia.d.ts)'),
			(bool) $values['autoGenerateTypes'],
			$this->_('Automatically regenerate TypeScript interfaces when saving module settings or (in debug mode) when saving templates/fields.'),
			33
		));

		$wrapper->add($this->buildConfigInputfield(
			'InputfieldCheckbox',
			'autoScaffoldPageClasses',
			$this->_('Auto-Scaffold Missing Custom Page Classes'),
			(bool) $values['autoScaffoldPageClasses'],
			$this->_('Create missing site/classes/[PascalCase]Page.php classes with @property PHPDoc annotations (never overwrites existing files).'),
			34
		));

		$wrapper->add($this->buildConfigInputfield(
			'InputfieldText',
			'typeScriptOutputPath',
			$this->_('TypeScript Definitions Output Path'),
			(string) $values['typeScriptOutputPath'],
			$this->_('Path relative to site/templates/ (or absolute path) where inertia.d.ts is written (default: assets/js/types/inertia.d.ts).')
		));

		return $wrapper;
	}

	/**
	 * @return list<string>
	 */
	private function normalizeTemplateList(mixed $raw): array
	{
		if (is_string($raw)) {
			$raw = preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
		}
		if (!is_array($raw)) {
			return [];
		}
		$clean = [];
		foreach ($raw as $item) {
			if (!is_scalar($item)) {
				continue;
			}
			$name = trim((string) $item);
			if ($name !== '' && !in_array($name, $clean, true)) {
				$clean[] = $name;
			}
		}

		return $clean;
	}

	private function buildConfigInputfield(
		string $type,
		string $name,
		string $label,
		bool|string|float $value,
		?string $description = null,
		int $columnWidth = 100
	): Inputfield {
		/** @var Inputfield $field */
		$field = $this->wire()->modules->get($type);
		$field->attr('name', $name);
		$field->label = $label;
		if ($description !== null && $description !== '') {
			$field->description = $description;
		}
		if (is_bool($value)) {
			$field->attr('checked', $value ? 'checked' : '');
		} else {
			$field->attr('value', (string) $value);
		}
		if ($columnWidth < 100) {
			$field->columnWidth = $columnWidth;
		}

		return $field;
	}
}
