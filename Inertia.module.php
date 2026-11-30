<?php

declare(strict_types=1);

namespace ProcessWire;

use BackedEnum;
use Closure;
use Totoglu\Inertia\Contracts\SsrGatewayInterface;
use Totoglu\Inertia\Debug\InertiaTracyPanel;
use Totoglu\Inertia\PageResponse;
use Totoglu\Inertia\Props\AlwaysProp;
use Totoglu\Inertia\Props\DeferredProp;
use Totoglu\Inertia\Props\MergeProp;
use Totoglu\Inertia\Props\MergeStrategy;
use Totoglu\Inertia\Props\OnceProp;
use Totoglu\Inertia\Props\OptionalProp;
use Totoglu\Inertia\Props\ScrollProp;
use Totoglu\Inertia\Provider\FieldDataProvider;
use Totoglu\Inertia\Provider\ProviderRegistry;
use Totoglu\Inertia\Provider\TemplateDataProvider;
use Totoglu\Inertia\Provider\UserDataProvider;
use Totoglu\Inertia\Request;
use Totoglu\Inertia\Response;
use Totoglu\Inertia\Ssr\HttpGateway;
use Totoglu\Inertia\Ssr\SsrResponse;
use Totoglu\Inertia\Support\AdminProcessExecutor;
use Totoglu\Inertia\Support\ErrorBag;
use Totoglu\Inertia\Support\PropResolver;
use Totoglu\Inertia\Support\RootViewRenderer;
use Totoglu\Inertia\Support\TemplateMode;
use Totoglu\Inertia\Support\TypeGenerator;
use Throwable;
use Tracy\Debugger;
use UnitEnum;

/**
 * Server-side Inertia.js v3 protocol adapter for ProcessWire.
 *
 * Manages page object assembly, prop resolution, template targeting (`mode` / `enabledTemplates`),
 * asset versioning, redirect status codes, SSR gateway dispatch, and TypeScript/Page class generation.
 *
 * @property string       $mode                       Template activation mode (`'selected'` or `'all'`)
 * @property list<string> $enabledTemplates           Template names enabled when `$mode === 'selected'`
 * @property bool         $disableAppendTemplateFile  Set `$template->noAppendTemplateFile = true` on Inertia templates
 * @property bool         $disablePrependTemplateFile Set `$template->noPrependTemplateFile = true` on Inertia templates
 * @property string       $rootView                   Root View template filename (default: `_inertia.php`)
 * @property string       $rootElementId              DOM ID of the root mount container (default: `app`)
 * @property bool         $syncJsonToPost             Populate `$input->post` from `application/json` request bodies
 * @property bool         $autoShareFlash             Share ProcessWire `$notices` under `props.flash`
 * @property bool         $autoShareCsrf              Share CSRF token under `props.csrf` and emit `XSRF-TOKEN` cookie
 * @property bool         $encryptHistory             Encrypt browser history state by default
 * @property bool         $ssrEnabled                 Enable Server-Side Rendering via the SSR HTTP Gateway
 * @property string       $ssrUrl                     SSR server endpoint URL (default: `http://127.0.0.1:13714/render`)
 * @property float        $ssrTimeout                 SSR HTTP timeout in seconds (default: `1.5`)
 * @property bool         $tracySupport               Register the Inertia panel in TracyDebugger when `$config->debug` is true
 * @property bool         $autoGenerateTypes          Regenerate `inertia.d.ts` on module config or schema save
 * @property bool         $autoScaffoldPageClasses    Scaffold missing `site/classes/[PascalCase]Page.php` classes
 * @property string       $typeScriptOutputPath       Output path for `inertia.d.ts` (default: `assets/js/types/inertia.d.ts`)
 *
 * @method void registerProviders()
 * @method array<string, mixed> buildPageObject(PageResponse $pageResponse)
 * @method string renderPageResponse(PageResponse $pageResponse)
 * @method void uninstall()
 */
class Inertia extends WireData implements Module, ConfigurableModule
{
	public const string SESSION_NAMESPACE = 'inertia';
	public const string SESSION_CLEAR_HISTORY_KEY = 'clear_history';
	public const string SESSION_PRESERVE_FRAGMENT_KEY = 'preserve_fragment';
	public const string SESSION_FLASH_KEY = 'flash';

	public const int JSON_HTML_SAFE_FLAGS = JSON_UNESCAPED_SLASHES
		| JSON_UNESCAPED_UNICODE
		| JSON_HEX_TAG
		| JSON_HEX_AMP
		| JSON_HEX_APOS
		| JSON_HEX_QUOT
		| JSON_INVALID_UTF8_SUBSTITUTE
		| JSON_PARTIAL_OUTPUT_ON_ERROR;

	public Request $request;

	public Response $response;

	public ErrorBag $errors;

	public PropResolver $resolver;

	protected ProviderRegistry $providers;

	private bool $providersBooted = false;

	/** @var list<FieldDataProvider|TemplateDataProvider|UserDataProvider> */
	private array $earlyProviders = [];

	protected SsrGatewayInterface $ssrGateway;

	private ?RootViewRenderer $rootViewRenderer = null;

	private ?AdminProcessExecutor $adminProcessExecutor = null;

	/** @var array<string, mixed> Shared props registered across the request */
	protected array $sharedProps = [];

	/** @var array<string, mixed> Shared root view data (`_inertia.php` variables) */
	protected array $sharedViewData = [];

	/** @var array<string, mixed> Custom flashed data for top-level `page.flash` */
	protected array $flashedData = [];

	/** @var string|Closure|null Custom asset version resolver */
	protected string|Closure|null $versionResolver = null;

	/** @var PageResponse|null Active PageResponse registered during template or hook execution */
	protected ?PageResponse $activePageResponse = null;

	/** @var list<TemplateFile> Stack of currently rendering TemplateFile instances */
	private array $activeTemplateFiles = [];

	/** @var PageResponse|null PageResponse that has already been rendered via renderPageResponse() in the current cycle */
	private ?PageResponse $renderedPageResponse = null;

	/** @var string|null Cached output from the last renderPageResponse() call in the current cycle */
	private ?string $renderedOutput = null;

	/** @var bool Force 303 See Other on the next `Session::redirect` call */
	private bool $forceNextRedirect303 = false;

	/** @var SsrResponse|null Cached SSR response for the current initial page render */
	protected ?SsrResponse $activeSsrResponse = null;

	private bool $ssrDispatchedForCurrentRender = false;

	/** @var list<string> URL/component patterns excluded from SSR via `withoutSsr()` */
	protected array $withoutSsrPatterns = [];

	private bool $withoutSsrGlobal = false;

	private bool $demoWarningEmitted = false;

	private bool $initHooksRegistered = false;

	private bool $readyHooksRegistered = false;

	/** @var array<string, mixed>|null Last applied `setting('inertia')` array so fluent runtime overrides are preserved */
	private ?array $lastAppliedGlobalSettings = null;

	/** @var array<string, array{template: Template, noAppend: mixed, noPrepend: mixed}> Templates mutated during the request */
	private array $modifiedTemplates = [];

	/** @var array<string, mixed> Diagnostics for InertiaTracyPanel */
	protected array $tracyDebug = [];

	/**
	 * @return array<string, mixed>
	 */
	public static function getModuleInfo(): array
	{
		return [
			'title' => __('Inertia', __FILE__),
			'version' => 15,
			'summary' => __('Standalone Inertia.js v3 server-side protocol adapter for ProcessWire with Deferred/Merge/Once/Scroll props, Vite versioning, and fault-tolerant SSR.', __FILE__),
			'href' => 'https://github.com/trk/Inertia',
			'author' => 'Iskender TOTOGLU @trk @ukyo',
			'requires' => [
				'PHP>=8.4',
				'ProcessWire>=3.0.271',
				'Vite',
			],
			'installs' => [],
			'permissions' => [],
			'icon' => 'bolt',
			'autoload' => true,
			'singular' => true,
		];
	}

	public function __construct()
	{
		parent::__construct();

		$classLoader = $this->wire()->classLoader;
		$classLoader->addNamespace('Totoglu\\Inertia', __DIR__ . '/src/');
		$classLoader->addNamespace('Totoglu\\Inertia\\Commands', __DIR__ . '/commands/');

		require_once __DIR__ . '/functions.php';

		$this->request = new Request();
		$this->response = new Response();
		$this->errors = new ErrorBag();
		$this->providers = new ProviderRegistry();
		$this->resolver = new PropResolver($this->providers);
		$this->ssrGateway = new HttpGateway();

		$this->applyConfigMap($this->getDefaultConfig());
	}

	/**
	 * Return the active `ProviderRegistry` instance, booting integrations and project providers if not yet booted.
	 */
	public function providers(): ProviderRegistry
	{
		if (!$this->providersBooted) {
			$this->bootProviders();
		}

		return $this->providers;
	}

	/**
	 * Register a custom `FieldDataProvider`, `TemplateDataProvider`, or `UserDataProvider` instance.
	 */
	public function registerProvider(
		FieldDataProvider|TemplateDataProvider|UserDataProvider $provider
	): self {
		if (!$this->providersBooted) {
			$this->earlyProviders[] = $provider;

			return $this;
		}

		$this->providers->register($provider);

		return $this;
	}

	/**
	 * Hookable lifecycle method invoked when `ProviderRegistry` boots.
	 *
	 * Hook `Inertia::registerProviders` to register custom `FieldDataProvider`,
	 * `TemplateDataProvider`, or `UserDataProvider` instances.
	 */
	public function ___registerProviders(): void
	{
	}

	/**
	 * Boot the 3-tier `ProviderRegistry` pipeline (built-in defaults -> module hooks -> `site/inertia/*Provider.php`).
	 */
	protected function bootProviders(): void
	{
		$this->providersBooted = true;
		$this->providers->resetToDefaults();
		foreach ($this->earlyProviders as $earlyProvider) {
			$this->providers->register($earlyProvider);
		}
		$this->registerProviders();

		$siteInertiaDir = rtrim((string) $this->wire()->config->paths->site, '/\\') . '/inertia';
		$this->providers->discoverFromDirectory($siteInertiaDir);
	}

	public function typeGenerator(): TypeGenerator
	{
		return new TypeGenerator($this);
	}

	/**
	 * Resolve the shared `Inertia` module instance from ProcessWire context.
	 */
	public static function instance(?Wire $context = null): self
	{
		$wire = $context !== null ? $context->wire() : wire();
		$existing = $wire->inertia;
		if ($existing instanceof self) {
			return $existing;
		}

		$modules = $wire->modules;
		if ($modules->isInstalled('Inertia')) {
			$mod = $modules->get('Inertia');
			if ($mod instanceof self) {
				return $mod;
			}
		}

		$fallback = new self();
		$wire->wire($fallback);
		$wire->wire('inertia', $fallback);

		return $fallback;
	}

	public function wired(): void
	{
		parent::wired();
		$this->wire($this->request);
		$this->wire($this->errors);
		$this->wire($this->providers);
		$this->wire($this->resolver);
		if ($this->rootViewRenderer !== null) {
			$this->wire($this->rootViewRenderer);
		}
		if ($this->adminProcessExecutor !== null) {
			$this->wire($this->adminProcessExecutor);
		}
		if ($this->ssrGateway instanceof Wire) {
			$this->wire($this->ssrGateway);
		}
		$this->wire('inertia', $this);
	}

	private function rootViewRenderer(): RootViewRenderer
	{
		if ($this->rootViewRenderer === null) {
			$renderer = new RootViewRenderer($this, __DIR__ . '/commands/stubs/templates');
			$this->wire($renderer);
			$this->rootViewRenderer = $renderer;
		}

		return $this->rootViewRenderer;
	}

	private function adminProcessExecutor(): AdminProcessExecutor
	{
		if ($this->adminProcessExecutor === null) {
			$executor = new AdminProcessExecutor($this);
			$this->wire($executor);
			$this->adminProcessExecutor = $executor;
		}

		return $this->adminProcessExecutor;
	}

	/**
	 * Purge Inertia's `WireCache` (`inertia-once`) and `Session` (`inertia`) namespaces on module uninstall.
	 */
	public function ___uninstall(): void
	{
		$wire = $this->wire();

		try {
			$wire->cache->deleteFor(PropResolver::ONCE_CACHE_NAMESPACE);
		} catch (Throwable $e) {
			$wire->log->error('Inertia uninstall cache cleanup failed: ' . $e->getMessage());
		}

		try {
			$wire->session->removeAllFor(self::SESSION_NAMESPACE);
		} catch (Throwable $e) {
			$wire->log->error('Inertia uninstall session cleanup failed: ' . $e->getMessage());
		}
	}

	/**
	 * @return array{
	 *     mode: string,
	 *     enabledTemplates: list<string>,
	 *     disableAppendTemplateFile: bool,
	 *     disablePrependTemplateFile: bool,
	 *     rootView: string,
	 *     rootElementId: string,
	 *     syncJsonToPost: bool,
	 *     autoShareFlash: bool,
	 *     autoShareCsrf: bool,
	 *     encryptHistory: bool,
	 *     ssrEnabled: bool,
	 *     ssrUrl: string,
	 *     ssrTimeout: float,
	 *     tracySupport: bool,
	 *     autoGenerateTypes: bool,
	 *     autoScaffoldPageClasses: bool,
	 *     typeScriptOutputPath: string
	 * }
	 */
	public function getDefaultConfig(): array
	{
		return [
			'mode' => TemplateMode::Selected->value,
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

	/**
	 * @param array<string, mixed> $data
	 */
	public function setConfigData(array $data): void
	{
		$this->applyConfigMap(array_merge($this->getDefaultConfig(), $data));
	}

	public function init(): void
	{
		$this->applyGlobalSettingOverrides();

		$wire = $this->wire();
		$config = $wire->config;
		$config->inertia = $this->request->isInertia();

		if ($this->request->isInertia()) {
			if (!$this->inAdmin()) {
				$this->enforceDemoModeGuard();
			}
			$this->request->syncInboundInput((bool) $this->syncJsonToPost);
		}

		if (!$this->initHooksRegistered) {
			$this->initHooksRegistered = true;
			$wire->addHookBefore('Session::redirect', $this, 'hookSessionRedirect');
			$wire->addHookAfter('Session::logout', $this, 'hookSessionLogout');
			$wire->addHookAfter('Session::loginSuccess', $this, 'hookSessionLoginSuccess');
			$wire->addHookBefore('Modules::saveConfig', $this, 'hookBeforeSaveModuleConfig');
			$wire->addHookAfter('Modules::saveConfig', $this, 'hookAfterSaveModuleConfig');
			$wire->addHookAfter('Pages::saved', $this, 'hookAfterPageSavedOrDeleted');
			$wire->addHookAfter('Pages::deleted', $this, 'hookAfterPageSavedOrDeleted');
			$wire->addHookAfter('Pages::trashed', $this, 'hookAfterPageSavedOrDeleted');
			$wire->addHookAfter('Templates::saved', $this, 'hookAfterSchemaSaved');
			$wire->addHookAfter('Fields::saved', $this, 'hookAfterSchemaSaved');
		}
	}

	public function ready(): void
	{
		$this->applyGlobalSettingOverrides();

		$wire = $this->wire();
		/** @var Page|null $page */
		$page = $wire->page;

		if ($this->inAdmin() && !$this->shouldHandleAdminPage($page)) {
			if ($this->request->isInertia()) {
				$this->registerReadyHooks($wire);
			}

			return;
		}

		$isRelevantInertiaRequest = $this->request->isInertia()
			|| ($page instanceof Page && ($this->shouldHandlePage($page) || $this->shouldHandleAdminPage($page)));

		if ($isRelevantInertiaRequest) {
			$this->enforceDemoModeGuard();
			$this->request->syncInboundInput((bool) $this->syncJsonToPost);
			if ($this->autoShareCsrf) {
				$this->emitXsrfCookie();
			}
		}

		if ($this->isTracySupportEnabled()) {
			$this->registerTracyPanel();
		}

		// Configure native ProcessWire template append/prepend settings for the resolved $page
		if ($page instanceof Page && $this->shouldHandlePage($page)) {
			$this->configurePageTemplateFiles($page);
		}

		$this->registerReadyHooks($wire);
	}

	private function registerReadyHooks(ProcessWire $wire): void
	{
		if ($this->readyHooksRegistered) {
			return;
		}

		$this->readyHooksRegistered = true;
		$wire->addHookBefore('Page::render', $this, 'hookBeforePageRender', ['priority' => 1]);
		$wire->addHookBefore('TemplateFile::render', $this, 'hookBeforeTemplateFileRender');
		$wire->addHookAfter('TemplateFile::render', $this, 'hookAfterTemplateFileRender');
		$wire->addHookAfter('Page::render', $this, 'hookAfterPageRender', ['priority' => 99]);
	}

	/**
	 * Enable Inertia for specific templates (`mode = 'selected'`).
	 *
	 * @param string|list<string> $templates
	 */
	public function forTemplates(string|array $templates, bool $append = true): self
	{
		$incoming = $this->normalizeTemplateList($templates);
		$existing = $append ? $this->normalizeTemplateList($this->enabledTemplates) : [];

		$this->set('mode', TemplateMode::Selected->value);
		$this->set('enabledTemplates', array_values(array_unique(array_merge($existing, $incoming))));
		$this->syncCurrentPageTemplateFlags();

		return $this;
	}

	/**
	 * Enable Inertia across all non-admin frontend templates.
	 */
	public function forAllTemplates(bool $enabled = true): self
	{
		$this->set('mode', $enabled ? TemplateMode::All->value : TemplateMode::Selected->value);
		$this->syncCurrentPageTemplateFlags();

		return $this;
	}

	protected function syncCurrentPageTemplateFlags(): void
	{
		/** @var Page|null $page */
		$page = $this->wire()->page;
		if ($page instanceof Page && $page->id > 0 && $this->shouldHandlePage($page)) {
			$this->configurePageTemplateFiles($page);
			$this->enforceDemoModeGuard();
		}
	}

	/**
	 * Determine whether the given ProcessWire `Page` or template name is configured to use Inertia.
	 */
	public function isTemplateEnabled(string|Template $template): bool
	{
		$this->applyGlobalSettingOverrides();

		if ($template instanceof Template) {
			if ((int) ($template->flags & Template::flagSystem) !== 0) {
				return false;
			}
			$name = trim((string) $template->name);
		} else {
			$name = trim($template);
		}

		if ($name === '' || $name === 'admin' || ctype_digit($name)) {
			return false;
		}

		if (is_string($template)) {
			$tplObj = $this->wire()->templates->get($name);
			if ($tplObj instanceof Template && (int) ($tplObj->flags & Template::flagSystem) !== 0) {
				return false;
			}
		}

		if ((string) $this->mode === TemplateMode::All->value) {
			return true;
		}

		$enabled = $this->normalizeTemplateList($this->enabledTemplates);

		return in_array($name, $enabled, true);
	}

	/**
	 * Determine whether Inertia is configured to handle the given `Page`.
	 */
	public function shouldHandlePage(Page $page): bool
	{
		if ($page->id === 0 || !$page->template instanceof Template) {
			return false;
		}

		return $this->isTemplateEnabled($page->template);
	}

	/**
	 * Determine whether the given `Process` module instance or class name uses `InteractWithInertia`
	 * (exposes `inertiaRender()`), inspecting only site modules or already-loaded classes without
	 * instantiating non-Inertia core admin Process modules.
	 */
	public function isProcessInertiaEnabled(Process|string|null $process): bool
	{
		if ($process instanceof Process) {
			return method_exists($process, 'inertiaRender');
		}

		$processName = is_string($process) ? trim($process) : '';
		if (
			$processName === ''
			|| $processName === 'ProcessPageView'
			|| preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $processName) !== 1
		) {
			return false;
		}

		$namespacedClass = "ProcessWire\\{$processName}";
		if (class_exists($namespacedClass, false)) {
			return self::isConcreteInertiaProcessClass($namespacedClass);
		}
		if (class_exists($processName, false)) {
			return self::isConcreteInertiaProcessClass($processName);
		}

		$wire = $this->wire();
		$modules = $wire->modules;
		$siteModulesPath = rtrim((string) $wire->config->paths->siteModules, '/\\');
		$realSiteModules = $siteModulesPath !== '' && is_dir($siteModulesPath) ? realpath($siteModulesPath) : false;
		$moduleFile = (string) $modules->getModuleFile($processName);
		if ($moduleFile === '' || is_link($moduleFile) || !is_file($moduleFile)) {
			return false;
		}

		$realModuleFile = realpath($moduleFile);
		if (
			!is_string($realModuleFile)
			|| !is_string($realSiteModules)
			|| !str_starts_with($realModuleFile, $realSiteModules . DIRECTORY_SEPARATOR)
		) {
			return false;
		}

		if (class_exists($namespacedClass)) {
			return self::isConcreteInertiaProcessClass($namespacedClass);
		}
		if (class_exists($processName)) {
			return self::isConcreteInertiaProcessClass($processName);
		}

		return false;
	}

	/**
	 * Verify that `$className` is a loaded, concrete `Process` subclass exposing `inertiaRender()`.
	 */
	private static function isConcreteInertiaProcessClass(string $className): bool
	{
		if (!class_exists($className, false)) {
			return false;
		}

		$reflection = new \ReflectionClass($className);

		return !$reflection->isAbstract()
			&& !$reflection->isInterface()
			&& !$reflection->isTrait()
			&& $reflection->isSubclassOf(Process::class)
			&& $reflection->hasMethod('inertiaRender');
	}

	/**
	 * Determine whether the given Admin `Page` (`template=admin`) is assigned to a `Process` module
	 * that uses `InteractWithInertia`.
	 */
	public function shouldHandleAdminPage(?Page $page): bool
	{
		if (!$page instanceof Page || $page->id === 0 || !$page->template instanceof Template || $page->template->name !== 'admin') {
			return false;
		}

		$rawProcess = $page->getUnformatted('process') ?: $page->process;
		if ($rawProcess instanceof Process) {
			return $this->isProcessInertiaEnabled($rawProcess);
		}

		return is_scalar($rawProcess) && $this->isProcessInertiaEnabled((string) $rawProcess);
	}

	/**
	 * Apply ProcessWire's native `$template->noAppendTemplateFile` / `$template->noPrependTemplateFile`
	 * flags on the active page's template when Inertia handles the page.
	 */
	public function configurePageTemplateFiles(Page $page): void
	{
		$template = $page->template;
		if (!$template instanceof Template || $template->name === 'admin') {
			return;
		}

		$name = (string) $template->name;
		if (!array_key_exists($name, $this->modifiedTemplates)) {
			$this->modifiedTemplates[$name] = [
				'template' => $template,
				'noAppend' => $template->get('noAppendTemplateFile'),
				'noPrepend' => $template->get('noPrependTemplateFile'),
			];
		}

		if ((bool) $this->disableAppendTemplateFile) {
			$template->noAppendTemplateFile = true;
		}

		if ((bool) $this->disablePrependTemplateFile) {
			$template->noPrependTemplateFile = true;
		}
	}

	/**
	 * Create and register a `PageResponse` for the given frontend component.
	 *
	 * @param array<string, mixed> $props
	 */
	public function render(string|UnitEnum $component, array $props = []): PageResponse
	{
		if ($component instanceof BackedEnum) {
			$componentName = (string) $component->value;
		} elseif ($component instanceof UnitEnum) {
			$componentName = $component->name;
		} else {
			$componentName = $component;
		}

		$pageResponse = new PageResponse($this, $componentName, $props);
		$this->activePageResponse = $pageResponse;
		$this->renderedPageResponse = null;
		$this->renderedOutput = null;
		$this->activeSsrResponse = null;
		$this->ssrDispatchedForCurrentRender = false;

		/** @var Page|null $page */
		$page = $this->wire()->page;
		if ($page instanceof Page && $page->id > 0) {
			$this->configurePageTemplateFiles($page);

			// If called inside an actively rendering TemplateFile that already queued appendFilename,
			// invoke ProcessWire's native TemplateFile::halt() across active frames so _main.php is skipped after the template file returns.
			if ((bool) $this->disableAppendTemplateFile && $this->activeTemplateFiles !== []) {
				foreach ($this->activeTemplateFiles as $activeTemplateFile) {
					$activeTemplateFile->halt(true);
				}
			}
		}

		return $pageResponse;
	}

	public function getActiveResponse(): ?PageResponse
	{
		return $this->activePageResponse;
	}

	private function clearActivePageResponse(): void
	{
		$this->activePageResponse = null;
		$this->renderedPageResponse = null;
		$this->renderedOutput = null;
	}

	/**
	 * Reset request state, shared props, session flags, and template overrides (primarily for testing).
	 */
	public function resetState(): self
	{
		$this->clearActivePageResponse();
		$this->activeTemplateFiles = [];
		$this->forceNextRedirect303 = false;
		$this->activeSsrResponse = null;
		$this->ssrDispatchedForCurrentRender = false;
		$this->withoutSsrPatterns = [];
		$this->withoutSsrGlobal = false;
		$this->demoWarningEmitted = false;
		$this->lastAppliedGlobalSettings = null;
		$this->sharedProps = [];
		$this->sharedViewData = [];
		$this->flashedData = [];
		$this->consumeSessionFlash();
		$this->wire()->session->removeNotices();
		$this->writeSessionFlag(self::SESSION_CLEAR_HISTORY_KEY, false);
		$this->writeSessionFlag(self::SESSION_PRESERVE_FRAGMENT_KEY, false);
		$this->versionResolver = null;
		$this->set('ssrEnabled', false);
		$this->ssrGateway = new HttpGateway();
		$this->wire($this->ssrGateway);
		$this->syncSsrGatewayConfig();
		$this->request->resetFake();
		$this->response->reset();
		$this->errors->clear();
		$this->resolver->clearTransformers();
		$this->earlyProviders = [];
		$this->providersBooted = false;
		$this->providers->resetToDefaults();
		foreach ($this->modifiedTemplates as $entry) {
			$entry['template']->set('noAppendTemplateFile', $entry['noAppend']);
			$entry['template']->set('noPrependTemplateFile', $entry['noPrepend']);
		}
		$this->modifiedTemplates = [];

		return $this;
	}

	/**
	 * Share data across all Inertia responses in the current request.
	 *
	 * @param string|array<string, mixed> $key
	 */
	public function share(string|array $key, mixed $value = null): self
	{
		$this->sharedProps = array_merge($this->sharedProps, is_array($key) ? $key : [$key => $value]);

		return $this;
	}

	public function getShared(?string $key = null, mixed $default = null): mixed
	{
		if ($key === null) {
			return $this->sharedProps;
		}

		return $this->sharedProps[$key] ?? $default;
	}

	public function flushShared(): self
	{
		$this->sharedProps = [];

		return $this;
	}

	/**
	 * Share server-only PHP variables with the Root View (`_inertia.php`).
	 *
	 * @param string|array<string, mixed> $key
	 */
	public function viewData(string|array $key, mixed $value = null): self
	{
		$this->sharedViewData = array_merge($this->sharedViewData, is_array($key) ? $key : [$key => $value]);

		return $this;
	}

	public function getViewData(?string $key = null, mixed $default = null): mixed
	{
		if ($key === null) {
			return $this->sharedViewData;
		}

		return $this->sharedViewData[$key] ?? $default;
	}

	public function flushViewData(): self
	{
		$this->sharedViewData = [];

		return $this;
	}

	/**
	 * Create an `OptionalProp` evaluated only when explicitly requested via `X-Inertia-Partial-Data`.
	 */
	public function optional(callable $callback): OptionalProp
	{
		return new OptionalProp($callback);
	}

	/**
	 * Create a `DeferredProp` loaded asynchronously by the client after initial page render.
	 */
	public function defer(callable $callback, string $group = 'default'): DeferredProp
	{
		return new DeferredProp($callback, $group);
	}

	/**
	 * Create a `MergeProp` (`append` strategy) for client-side state merging.
	 */
	public function merge(mixed $value): MergeProp
	{
		return new MergeProp($value, MergeStrategy::Append);
	}

	/**
	 * Create a `MergeProp` with `prepend` strategy.
	 */
	public function prepend(mixed $value): MergeProp
	{
		return new MergeProp($value, MergeStrategy::Prepend);
	}

	/**
	 * Create a `MergeProp` with `deepMerge` strategy.
	 */
	public function deepMerge(mixed $value): MergeProp
	{
		return new MergeProp($value, MergeStrategy::Deep);
	}

	/**
	 * Create a `OnceProp` resolved once and cached across client navigations.
	 */
	public function once(callable $callback): OnceProp
	{
		return new OnceProp($callback);
	}

	/**
	 * Register a shared `OnceProp` and return it for fluent `->as()`, `->until()`, or `->fresh()` configuration.
	 */
	public function shareOnce(string $key, callable $callback): OnceProp
	{
		$prop = $this->once($callback);
		$this->share($key, $prop);

		return $prop;
	}

	/**
	 * Create a `ScrollProp` for `<InfiniteScroll>` pagination (supports ProcessWire `PaginatedArray` / `PageArray`).
	 */
	public function scroll(mixed $value, string $wrapper = 'data', string $pageName = 'page'): ScrollProp
	{
		return new ScrollProp($value, $wrapper, $pageName);
	}

	/**
	 * Create an `AlwaysProp` that is always evaluated and included even during partial reloads.
	 */
	public function always(mixed $value): AlwaysProp
	{
		return new AlwaysProp($value);
	}

	/**
	 * Register a custom class-targeted object transformer with the prop resolver.
	 *
	 * @param class-string $className
	 */
	public function addTransformer(string $className, callable $callback): self
	{
		$this->resolver->addTransformer($className, $callback);

		return $this;
	}

	/**
	 * Set a custom asset version string or Closure resolver.
	 */
	public function version(string|Closure|null $version): self
	{
		$this->versionResolver = $version;

		return $this;
	}

	/**
	 * Resolve the current asset version string.
	 * Defaults to an `md5_file` hash of the active Vite `manifest.json` when available.
	 */
	public function getVersion(): string
	{
		if ($this->versionResolver !== null) {
			$resolved = $this->versionResolver instanceof Closure
				? ($this->versionResolver)()
				: $this->versionResolver;

			return is_scalar($resolved) ? (string) $resolved : '';
		}

		return $this->resolveViteManifestVersion();
	}

	public function setRootView(string $view): self
	{
		$this->set('rootView', trim($view));

		return $this;
	}

	public function encryptHistory(bool $encrypt = true): self
	{
		$this->set('encryptHistory', $encrypt);

		return $this;
	}

	/**
	 * Instruct the client router to clear encrypted history state on the current or next response.
	 */
	public function clearHistory(bool $clear = true): self
	{
		if ($this->activePageResponse !== null) {
			$this->activePageResponse->clearHistory($clear);
		}

		$this->writeSessionFlag(self::SESSION_CLEAR_HISTORY_KEY, $clear);

		return $this;
	}

	/**
	 * Instruct the client router to preserve the URL hash fragment across a redirect.
	 */
	public function preserveFragment(bool $preserve = true): self
	{
		if ($this->activePageResponse !== null) {
			$this->activePageResponse->preserveFragment($preserve);
		}

		$this->writeSessionFlag(self::SESSION_PRESERVE_FRAGMENT_KEY, $preserve);

		return $this;
	}

	/**
	 * Disable SSR globally for the current request or for matching URL/component wildcard patterns.
	 *
	 * @param bool|string|list<string> $patterns
	 */
	public function withoutSsr(bool|string|array $patterns = true): self
	{
		if (is_bool($patterns)) {
			$this->withoutSsrGlobal = $patterns;

			return $this;
		}

		$list = is_array($patterns) ? $patterns : [$patterns];
		foreach ($list as $pattern) {
			$trimmed = trim((string) $pattern);
			if ($trimmed !== '' && !in_array($trimmed, $this->withoutSsrPatterns, true)) {
				$this->withoutSsrPatterns[] = $trimmed;
			}
		}

		return $this;
	}

	/**
	 * Flash validation errors into the session `ErrorBag` so they are exposed under `props.errors`.
	 *
	 * @param array<string, mixed>|InputfieldWrapper $errors
	 */
	public function withErrors(array|InputfieldWrapper $errors, ?string $bag = null): self
	{
		$effectiveBag = $bag ?? $this->request->errorBag();
		$this->errors->flash($errors, $effectiveBag);

		return $this;
	}

	/**
	 * Flash custom key-value data into top-level `page.flash` (persisted in session across redirects).
	 *
	 * @param string|array<string, mixed> $key
	 */
	public function flash(string|array $key, mixed $value = null): self
	{
		$incoming = is_array($key) ? $key : [$key => $value];
		$this->flashedData = array_merge($this->flashedData, $incoming);
		$this->writeSessionFlash($incoming);

		return $this;
	}

	/**
	 * Trigger an internal SPA redirect (`409 Conflict` + `X-Inertia-Redirect` on XHR visits, or `303 See Other` on normal visits).
	 */
	public function redirect(string $url, bool $terminate = false): Response
	{
		$this->clearActivePageResponse();
		$rootFallback = (string) ($this->wire()->config->urls->get('root') ?: '/');
		$safeTarget = $this->isSafeBackTarget($url) ? $url : $rootFallback;

		if ($this->request->isInertia()) {
			$this->persistNoticesForRedirect();
			$this->ensureXsrfCookie();
			$this->response->conflictRedirect($safeTarget);
			if ($terminate) {
				$this->response->applyHeaders();
				exit;
			}

			return $this->response;
		}

		return $this->prepareSeeOtherRedirect($safeTarget, $terminate);
	}

	/**
	 * Trigger an external / full-page redirect (`409 Conflict` + `X-Inertia-Location` when called during an XHR Inertia visit,
	 * or standard `302` redirect on normal visits).
	 */
	public function location(string $url, bool $terminate = false): Response
	{
		$this->clearActivePageResponse();
		$safeUrl = $this->response->sanitizeNavigationUrl($url);
		$isLocalTarget = $this->isSafeBackTarget($safeUrl);

		if ($this->request->isInertia()) {
			if ($isLocalTarget) {
				$this->persistNoticesForRedirect();
				$this->ensureXsrfCookie();
			}
			$this->response->conflictLocation($safeUrl);
			if ($terminate) {
				$this->response->applyHeaders();
				exit;
			}

			return $this->response;
		}

		if ($terminate) {
			$this->wire()->session->location($safeUrl);
		}

		if ($isLocalTarget) {
			$this->persistNoticesForRedirect();
			$this->ensureXsrfCookie();
		}
		$this->response->setStatusCode(302)->setHeader('Location', $safeUrl);

		return $this->response;
	}

	/**
	 * Redirect back to the referring page (or `$fallbackUrl`) with `303 See Other` semantics.
	 * Validates that `Referer` belongs to a trusted local path or configured `httpHost`/`httpHosts` to prevent Open Redirects.
	 */
	public function back(string $fallbackUrl = '/', bool $terminate = false): Response
	{
		$this->clearActivePageResponse();
		$rootFallback = (string) ($this->wire()->config->urls->get('root') ?: '/');
		$safeFallback = $this->isSafeBackTarget($fallbackUrl) ? $fallbackUrl : $rootFallback;
		$referer = trim((string) ($this->request->header('Referer') ?? ''));
		$target = ($referer !== '' && $this->isSafeBackTarget($referer)) ? $referer : $safeFallback;

		return $this->prepareSeeOtherRedirect($target, $terminate);
	}

	private function prepareSeeOtherRedirect(string $url, bool $terminate): Response
	{
		$safeUrl = $this->response->sanitizeNavigationUrl($url);
		$this->response->setStatusCode(303)->setHeader('Location', $safeUrl);

		if ($terminate) {
			$this->forceNextRedirect303 = true;
			$this->wire()->session->redirect($safeUrl, 303);
		}

		$this->persistNoticesForRedirect();
		$this->ensureXsrfCookie();

		return $this->response;
	}

	/**
	 * Ensure a `Referer` URL is either a relative path (`/path`) or points to a trusted host (`$config->httpHost` / `$config->httpHosts`).
	 */
	protected function isSafeBackTarget(string $url): bool
	{
		if ($url === '' || preg_match('/[\x00-\x20\x7F]/', $url) === 1 || str_contains($url, '\\')) {
			return false;
		}

		$config = $this->wire()->config;
		$rootUrl = trim((string) ($config->urls->get('root') ?: '/'), '/');
		$rootPrefix = $rootUrl !== '' ? '/' . $rootUrl . '/' : '/';

		if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
			$relPath = (string) (parse_url($url, PHP_URL_PATH) ?? '/');
			if (preg_match('#(^|/)(?:\.\.|%2e%2e|%2e\.|\.%2e)(/|$)#i', $relPath) === 1) {
				return false;
			}
			if ($rootPrefix !== '/') {
				$trimmedRoot = rtrim($rootPrefix, '/');
				return $relPath === $trimmedRoot || str_starts_with($relPath, $rootPrefix);
			}

			return true;
		}

		$parts = parse_url($url);
		if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
			return false;
		}

		$scheme = strtolower((string) ($parts['scheme'] ?? ''));
		if ($scheme !== 'http' && $scheme !== 'https') {
			return false;
		}

		$host = strtolower(trim((string) ($parts['host'] ?? '')));
		if ($host === '') {
			return false;
		}

		$absPath = (string) ($parts['path'] ?? '/');
		if (preg_match('#(^|/)(?:\.\.|%2e%2e|%2e\.|\.%2e)(/|$)#i', $absPath) === 1) {
			return false;
		}

		if ($rootPrefix !== '/') {
			$trimmedRoot = rtrim($rootPrefix, '/');
			if ($absPath !== $trimmedRoot && !str_starts_with($absPath, $rootPrefix)) {
				return false;
			}
		}

		$port = isset($parts['port']) ? (int) $parts['port'] : null;

		return self::isTrustedAuthority($config, $host, $port);
	}

	/**
	 * Validate that `$host` (and optional `$port`) matches `$config->httpHost` or `$config->httpHosts`,
	 * falling back to loopback authorities when no host allowlist is configured.
	 */
	public static function isTrustedAuthority(Config $config, string $host, ?int $port = null): bool
	{
		$parsedInput = self::parseAuthorityHostAndPort($host, $port);
		if ($parsedInput === null) {
			return false;
		}
		[$normalizedHost, $hostWithPort, $hasPort] = $parsedInput;

		$allowedHosts = [];
		$candidateHosts = [$config->httpHost];
		if (is_iterable($config->httpHosts)) {
			foreach ($config->httpHosts as $configuredHost) {
				$candidateHosts[] = $configuredHost;
			}
		}

		foreach ($candidateHosts as $candidateHost) {
			$parsedCandidate = self::parseAuthorityHostAndPort((string) $candidateHost);
			if ($parsedCandidate !== null) {
				$allowedHosts[] = $parsedCandidate[1];
			}
		}

		if ($allowedHosts === []) {
			$allowedHosts = ['localhost', '127.0.0.1', '[::1]'];
		}

		return in_array($hostWithPort, $allowedHosts, true)
			|| (!$hasPort && in_array($normalizedHost, $allowedHosts, true));
	}

	/**
	 * Normalize a host or `host:port` / `[ipv6]:port` / bare IPv6 authority into `[hostOnly, hostWithOptionalPort, hasPort]`.
	 *
	 * @return array{0: string, 1: string, 2: bool}|null
	 */
	private static function parseAuthorityHostAndPort(string $authority, ?int $explicitPort = null): ?array
	{
		$raw = strtolower(trim($authority));
		if ($raw === '' || preg_match('/[\x00-\x20\x7F\\\\@]/', $raw) === 1) {
			return null;
		}

		$hostPart = '';
		$portPart = $explicitPort;

		if (preg_match('/^(\[[0-9a-f:.]+\])(?::([0-9]{1,5}))?$/i', $raw, $m) === 1) {
			$innerIpv6 = substr($m[1], 1, -1);
			if (filter_var($innerIpv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
				return null;
			}
			$hostPart = $m[1];
			if ($portPart === null && isset($m[2])) {
				$portPart = (int) $m[2];
			}
		} elseif (filter_var($raw, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
			$hostPart = '[' . $raw . ']';
		} elseif (preg_match('/^([^:\[\]\/?#\s]+)(?::([0-9]{1,5}))?$/', $raw, $m) === 1) {
			$hostPart = $m[1];
			if ($portPart === null && isset($m[2])) {
				$portPart = (int) $m[2];
			}
		} else {
			return null;
		}

		if ($portPart !== null && ($portPart < 1 || $portPart > 65535)) {
			return null;
		}

		$withPort = $portPart !== null ? $hostPart . ':' . $portPart : $hostPart;

		return [$hostPart, $withPort, $portPart !== null];
	}

	/**
	 * Flash validation errors and immediately prepare a `303 See Other` redirect back.
	 *
	 * @param array<string, mixed>|InputfieldWrapper $errors
	 */
	public function backWithErrors(
		array|InputfieldWrapper $errors,
		?string $bag = null,
		string $fallbackUrl = '/',
		bool $terminate = false
	): Response {
		$this->withErrors($errors, $bag);

		return $this->back($fallbackUrl, $terminate);
	}

	/**
	 * Encode a ProcessWire-safe JSON response for `useHttp()` and non-navigation XHR endpoints,
	 * resolving `Page`, `User`, and media objects through `PropResolver` while blocking sensitive core objects.
	 *
	 * @param array<string, string> $headers
	 */
	public function json(mixed $data, int $status = 200, array $headers = []): string
	{
		$this->clearActivePageResponse();
		$effectiveStatus = max(100, min(599, $status));
		$resolved = self::withoutEntityEncoding(fn(): mixed => $this->resolver->resolveValue($data));

		$this->response->setStatusCode($effectiveStatus);
		$this->response->setHeader('Content-Type', 'application/json; charset=utf-8');

		$hasExplicitCacheControl = false;
		foreach ($headers as $headerName => $headerVal) {
			if (strcasecmp(trim($headerName), 'Cache-Control') === 0) {
				$hasExplicitCacheControl = true;
			}
			$this->response->setHeader($headerName, $headerVal);
		}

		if (!$hasExplicitCacheControl && ($effectiveStatus >= 400 || $this->wire()->user->isLoggedin())) {
			$this->response->setHeader('Cache-Control', 'no-store, private');
		}

		$this->ensureXsrfCookie();
		$this->response->applyHeaders();

		$encoded = json_encode(
			$resolved,
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR
		);

		return is_string($encoded) ? $encoded : '{}';
	}

	/**
	 * Return a structured `422 Unprocessable Entity` JSON validation error response compatible with
	 * Inertia v3 `useHttp()` and Precognition live-validation requests.
	 *
	 * @param array<string, mixed>|InputfieldWrapper $errors
	 */
	public function validationErrors(array|InputfieldWrapper $errors, ?string $message = null, int $status = 422): string
	{
		$normalized = ErrorBag::normalizeErrors($errors);
		$effectiveStatus = max(400, min(499, $status));

		$summaryMessage = ($message !== null && trim($message) !== '') ? trim($message) : '';
		if ($summaryMessage === '') {
			foreach ($normalized as $messages) {
				if ($messages !== []) {
					$summaryMessage = $messages[0];
					break;
				}
			}
		}
		if ($summaryMessage === '') {
			$summaryMessage = 'The given data was invalid.';
		}

		$headers = [
			'Cache-Control' => 'no-store, private',
		];
		if ($this->request->isPrecognitive()) {
			$this->response->vary('Precognition');
			$headers['Precognition'] = 'true';
		}

		return $this->json(
			[
				'message' => $summaryMessage,
				'errors' => $normalized === [] ? (object) [] : $normalized,
			],
			$effectiveStatus,
			$headers
		);
	}

	/**
	 * Handle an inbound Precognition live-validation request (`Precognition: true`).
	 *
	 * Returns `null` on normal (non-precognitive) requests so the caller continues executing side effects.
	 * On precognitive requests, enforces demo-mode and CSRF guards, evaluates `$validator`, filters errors by
	 * `Precognition-Validate-Only`, and returns either `''` (`204 No Content` + `Precognition-Success: true`)
	 * or a `422` JSON validation error payload.
	 *
	 * @param callable(Request, list<string>): (array<string, mixed>|InputfieldWrapper)|array<string, mixed>|InputfieldWrapper $validator
	 */
	public function precognition(callable|array|InputfieldWrapper $validator): ?string
	{
		if (!$this->request->isPrecognitive()) {
			return null;
		}

		if ($this->request->isDemoModeBlocked()) {
			$this->enforceDemoModeGuard();
			$this->response->vary('Precognition');

			return $this->json(
				['message' => 'Write operations are disabled in demo mode.'],
				403,
				[
					'Precognition' => 'true',
					'Cache-Control' => 'no-store, private',
				]
			);
		}

		$this->request->syncInboundInput((bool) $this->syncJsonToPost);

		if (
			$this->request->isMutatingMethod()
			&& (bool) $this->wire()->config->protectCSRF
			&& !$this->request->validateCsrf(false)
		) {
			$this->response->vary('Precognition');

			return $this->json(
				['message' => 'Request security validation failed.'],
				403,
				[
					'Precognition' => 'true',
					'Cache-Control' => 'no-store, private',
				]
			);
		}

		$only = $this->request->precognitiveOnly();
		$rawErrors = is_callable($validator)
			? $validator($this->request, $only)
			: $validator;

		$normalized = (is_array($rawErrors) || $rawErrors instanceof InputfieldWrapper)
			? ErrorBag::normalizeErrors($rawErrors)
			: [];

		if ($only !== []) {
			$allowed = array_flip($only);
			$normalized = array_intersect_key($normalized, $allowed);
		}

		if ($normalized === []) {
			$this->clearActivePageResponse();
			$this->ensureXsrfCookie();
			$this->response->precognitionSuccess();
			$this->response->applyHeaders();

			return '';
		}

		return $this->validationErrors($normalized);
	}

	public function setSsrGateway(SsrGatewayInterface $gateway): self
	{
		if ($gateway instanceof Wire) {
			$this->wire($gateway);
		}
		$this->ssrGateway = $gateway;

		return $this;
	}

	/**
	 * Render the root mount container and `<script type="application/json" data-page="app">` payload
	 * (or the pre-rendered SSR body) inside `_inertia.php`.
	 *
	 * @param array<string, mixed>|PageResponse|null $page
	 * @param array<string, string> $attributes Additional HTML attributes for the root container
	 */
	public function app(array|PageResponse|null $page = null, ?string $id = null, array $attributes = []): string
	{
		$pageResponse = $page instanceof PageResponse ? $page : $this->activePageResponse;
		$pageObject = $this->resolvePageObjectArgument($page);

		$configuredId = trim((string) $this->rootElementId);
		$rootId = $id !== null && trim($id) !== ''
			? trim($id)
			: ($configuredId !== '' ? $configuredId : 'app');

		$sanitizer = $this->wire()->sanitizer;
		$json = json_encode($pageObject, self::JSON_HTML_SAFE_FLAGS);
		$safeJson = is_string($json) ? $json : '{}';
		$safeId = $sanitizer->entities($rootId);
		$scriptTag = sprintf(
			'<script type="application/json" data-page="%s">%s</script>',
			$safeId,
			$safeJson
		);

		$ssr = $this->resolveSsrForPageObject($pageObject, $pageResponse);
		if ($ssr !== null && $ssr->body !== '') {
			return $this->replaceSsrDataPageScript($ssr->body, $scriptTag);
		}

		$extraAttrs = '';
		foreach ($attributes as $attrName => $attrVal) {
			if (
				!is_string($attrName)
				|| $attrName === ''
				|| $attrName === 'id'
				|| $attrName === 'data-page'
				|| preg_match('/^[a-zA-Z_:][a-zA-Z0-9_.:-]*$/', $attrName) !== 1
				|| str_starts_with(strtolower($attrName), 'on')
			) {
				continue;
			}
			$extraAttrs .= sprintf(
				' %s="%s"',
				$sanitizer->entities($attrName),
				$sanitizer->entities((string) $attrVal)
			);
		}

		return sprintf(
			"<div id=\"%s\"%s></div>\n\t%s",
			$safeId,
			$extraAttrs,
			$scriptTag
		);
	}

	/**
	 * Replace an SSR server's `<script type="application/json" data-page="...">` hydration tag
	 * with a `JSON_HEX_TAG`-hardened script block, using `json_validate()` boundary detection
	 * so unescaped `</script>` sequences inside raw SSR JSON cannot break out into live HTML.
	 */
	protected function replaceSsrDataPageScript(string $ssrBody, string $scriptTag): string
	{
		$openPattern = '/<script\b(?=[^>]*\btype=(["\'])application\/json\1)(?=[^>]*\bdata-page=(["\'])[^"\']*\2)[^>]*>/i';
		if (preg_match($openPattern, $ssrBody, $match, PREG_OFFSET_CAPTURE) !== 1) {
			return $ssrBody . "\n\t" . $scriptTag;
		}

		$tagStart = $match[0][1];
		$contentStart = $tagStart + strlen($match[0][0]);
		$searchPos = $contentStart;
		$lastCloseEnd = null;
		$matchedCloseEnd = null;

		while (($closePos = stripos($ssrBody, '</script>', $searchPos)) !== false) {
			$closeEnd = $closePos + 9;
			$lastCloseEnd = $closeEnd;
			$candidateJson = trim(substr($ssrBody, $contentStart, $closePos - $contentStart));
			if ($candidateJson === '' || json_validate($candidateJson, 512, JSON_INVALID_UTF8_IGNORE)) {
				$matchedCloseEnd = $closeEnd;
				break;
			}
			$searchPos = $closeEnd;
		}

		$endPos = $matchedCloseEnd ?? $lastCloseEnd;
		if ($endPos === null) {
			return substr($ssrBody, 0, $tagStart) . $scriptTag;
		}

		return substr($ssrBody, 0, $tagStart) . $scriptTag . substr($ssrBody, $endPos);
	}

	/**
	 * Execute `$callback` with ProcessWire `LanguageFunctions` entity encoding temporarily disabled,
	 * restoring the previous `entityEncode` setting even if `$callback` throws.
	 *
	 * @template TReturn
	 * @param callable(): TReturn $callback
	 * @return TReturn
	 */
	public static function withoutEntityEncoding(callable $callback): mixed
	{
		$prevEntityEncode = function_exists('ProcessWire\\__') ? __(true, 'entityEncode', false) : null;

		try {
			return $callback();
		} finally {
			if (function_exists('ProcessWire\\__')) {
				$restoreVal = is_bool($prevEntityEncode) || is_int($prevEntityEncode) || is_string($prevEntityEncode) || is_array($prevEntityEncode)
					? $prevEntityEncode
					: true;
				__(true, 'entityEncode', $restoreVal);
			}
		}
	}

	/**
	 * Assemble and resolve the Inertia Page Object for a `PageResponse`.
	 *
	 * @return array<string, mixed>
	 */
	public function ___buildPageObject(PageResponse $pageResponse): array
	{
		$this->enforceDemoModeGuard();

		return self::withoutEntityEncoding(fn(): array => $this->doBuildPageObject($pageResponse));
	}

	/**
	 * Build the Page Object with `LanguageFunctions` entity encoding disabled so `$this->_()`
	 * and `__()` return raw UTF-8 strings (`&` instead of `&amp;`) for JSON serialization.
	 *
	 * @return array<string, mixed>
	 */
	protected function doBuildPageObject(PageResponse $pageResponse): array
	{
		$this->providers();
		$component = $pageResponse->component();
		$isPrefetch = $this->request->isPrefetch();

		$flashConsumed = false;
		$customFlash = [];
		$noticesFlash = null;

		$consumeFlashOnce = function () use ($pageResponse, $isPrefetch, &$flashConsumed, &$customFlash, &$noticesFlash): void {
			if ($flashConsumed) {
				return;
			}
			$flashConsumed = true;
			if ($isPrefetch) {
				$customFlash = $pageResponse->getFlashedData();
				$noticesFlash = null;

				return;
			}
			$sessionFlash = $this->consumeSessionFlash();
			$customFlash = array_merge($sessionFlash, $this->flashedData, $pageResponse->getFlashedData());
			$this->flashedData = [];
			$noticesFlash = $this->autoShareFlash ? $this->collectFlashNotices() : null;
		};

		// 1. Automatic baseline props (`errors`, optional `flash`, `csrf`)
		$baselineProps = [
			'errors' => $this->always(fn(): object|array => $isPrefetch
				? (object) []
				: $this->errors->resolve($this->request->isInertia() ? $this->request->errorBag() : null)),
		];

		if ($this->autoShareFlash) {
			$baselineProps['flash'] = static function () use ($consumeFlashOnce, &$noticesFlash, &$customFlash): array {
				$consumeFlashOnce();

				return array_merge($noticesFlash ?? [
					'messages' => [],
					'warnings' => [],
					'errors' => [],
				], $customFlash);
			};
		}

		if ($this->autoShareCsrf) {
			$baselineProps['csrf'] = fn(): array => $this->resolveCsrfProp();
		}

		$wire = $this->wire();
		/** @var Page|null $currentPage */
		$currentPage = $pageResponse->getPage() ?? $wire->page;
		$pageShared = ($currentPage instanceof Page && method_exists($currentPage, 'inertiaShared'))
			? (array) $currentPage->inertiaShared()
			: [];
		$pageWithData = ($currentPage instanceof Page && method_exists($currentPage, 'inertiaWithData'))
			? (array) $currentPage->inertiaWithData()
			: [];

		$wireProcess = $wire->process;
		$currentProcess = $pageResponse->getProcess() ?? ($wireProcess instanceof Process ? $wireProcess : null);
		$processShared = ($currentProcess instanceof Process && method_exists($currentProcess, 'inertiaShared'))
			? (array) $currentProcess->inertiaShared()
			: [];
		$processWithData = ($currentProcess instanceof Process && method_exists($currentProcess, 'inertiaWithData'))
			? (array) $currentProcess->inertiaWithData()
			: [];

		$componentShared = $this->collectNestedInertiaShared($pageResponse->rawProps());
		$effectiveSharedProps = array_merge($this->sharedProps, $pageShared, $processShared, $componentShared);

		$mergedInputProps = array_merge(
			$baselineProps,
			$effectiveSharedProps,
			$pageWithData,
			$processWithData,
			$pageResponse->rawProps()
		);

		$sessionClearHistory = $isPrefetch ? false : $this->consumeSessionFlag(self::SESSION_CLEAR_HISTORY_KEY);
		$clearHistory = (bool) ($pageResponse->getClearHistoryOverride() ?? $sessionClearHistory);

		$resolvedPayload = $this->resolver->resolve(
			$component,
			$mergedInputProps,
			$this->request,
			$clearHistory,
			$currentPage instanceof Page ? $currentPage : null
		);

		if (isset($resolvedPayload['componentViewData']) && is_array($resolvedPayload['componentViewData']) && $resolvedPayload['componentViewData'] !== []) {
			$pageResponse->withViewData($resolvedPayload['componentViewData']);
		}

		if (!$flashConsumed) {
			$consumeFlashOnce();
		}

		$pageObject = [
			'component' => $component,
			'props' => $resolvedPayload['props'],
			'url' => $pageResponse->getUrlOverride() ?? $this->resolveCurrentUrl($pageResponse->getPage()),
			'version' => $this->getVersion(),
		];

		$topLevelFlash = $this->buildTopLevelFlash($noticesFlash, $customFlash);
		$pageObject['flash'] = (object) $topLevelFlash;

		$sharedTopKeys = $this->resolveSharedTopKeys($baselineProps, $effectiveSharedProps, $resolvedPayload['props']);
		if ($sharedTopKeys !== []) {
			$pageObject['sharedProps'] = $sharedTopKeys;
		}

		foreach (['deferredProps', 'mergeProps', 'deepMergeProps', 'prependProps', 'matchPropsOn', 'onceProps', 'scrollProps'] as $metaKey) {
			if (isset($resolvedPayload[$metaKey]) && $resolvedPayload[$metaKey] !== []) {
				$pageObject[$metaKey] = $resolvedPayload[$metaKey];
			}
		}

		$encryptOverride = $pageResponse->getEncryptHistoryOverride();
		$encryptHistory = $encryptOverride ?? (bool) $this->encryptHistory;
		if ($encryptHistory) {
			$pageObject['encryptHistory'] = true;
		} elseif ($encryptOverride === false) {
			$pageObject['encryptHistory'] = false;
		}

		if ($clearHistory) {
			$pageObject['clearHistory'] = true;
		}

		$sessionPreserveFragment = $isPrefetch ? false : $this->consumeSessionFlag(self::SESSION_PRESERVE_FRAGMENT_KEY);
		$preserveFragment = $pageResponse->getPreserveFragmentOverride() ?? $sessionPreserveFragment;
		if ($preserveFragment) {
			$pageObject['preserveFragment'] = true;
		}

		$this->recordTracyDiagnostics($pageObject);

		return $pageObject;
	}

	/**
	 * Recursively extract `inertiaShared()` maps from any `MarkupInertia`, `InputfieldInertia`,
	 * or `InputfieldWrapper` objects passed in `PageResponse` props.
	 *
	 * @param array<int|string, mixed> $items
	 * @param array<int, true> $seen
	 * @return array<string, mixed>
	 */
	private function collectNestedInertiaShared(array $items, array &$seen = [], int $depth = 0): array
	{
		if ($depth >= 64) {
			return [];
		}

		$shared = [];
		foreach ($items as $item) {
			if (is_array($item)) {
				$shared = array_merge($shared, $this->collectNestedInertiaShared($item, $seen, $depth + 1));
				continue;
			}

			if (!is_object($item)) {
				continue;
			}

			$objId = spl_object_id($item);
			if (isset($seen[$objId])) {
				continue;
			}
			$seen[$objId] = true;

			if (method_exists($item, 'inertiaShared')) {
				$objShared = $item->inertiaShared();
				if (is_array($objShared) && $objShared !== []) {
					$shared = array_merge($shared, $objShared);
				}
			}

			if ($item instanceof InputfieldWrapper) {
				$children = [];
				foreach ($item->children() as $child) {
					$children[] = $child;
				}
				if ($children !== []) {
					$shared = array_merge($shared, $this->collectNestedInertiaShared($children, $seen, $depth + 1));
				}
			}
		}

		return $shared;
	}

	/**
	 * Render a `PageResponse` into either an `X-Inertia: true` JSON payload or the Root View HTML shell.
	 */
	public function ___renderPageResponse(PageResponse $pageResponse): string
	{
		$this->applyGlobalSettingOverrides();
		$this->activePageResponse = $pageResponse;
		$this->activeSsrResponse = null;
		$this->ssrDispatchedForCurrentRender = false;

		if ($this->checkVersionConflict()) {
			$this->response->applyHeaders();
			$this->renderedPageResponse = $pageResponse;
			$this->renderedOutput = '';

			return '';
		}

		$pageObject = $pageResponse->toPageObject();

		if ($this->autoShareCsrf) {
			$this->emitXsrfCookie();
		}

		$hasTopLevelFlash = ((array) ($pageObject['flash'] ?? [])) !== [];
		$hasResolvedErrors = is_array($pageObject['props'] ?? null) && ((array) ($pageObject['props']['errors'] ?? [])) !== [];
		$hasScrollIntent = $this->request->hasHeader('X-Inertia-Infinite-Scroll-Merge-Intent');
		if ($this->response->getHeader('Cache-Control') === null) {
			if ((bool) ($pageObject['encryptHistory'] ?? false)) {
				$this->response->setHeader('Cache-Control', 'no-store, private');
			} elseif ($this->request->isPrefetch()) {
				if (
					(bool) $this->autoShareCsrf
					|| (bool) $this->wire()->user->isLoggedin()
					|| $this->request->isPartial()
					|| $this->request->exceptOnceProps() !== []
					|| $this->request->resetProps() !== []
					|| $hasScrollIntent
					|| (bool) ($pageObject['clearHistory'] ?? false)
					|| $hasTopLevelFlash
					|| $hasResolvedErrors
				) {
					$this->response->setHeader('Cache-Control', 'private, max-age=0, must-revalidate');
				}
			} elseif (
				(bool) $this->autoShareCsrf
				|| (bool) $this->wire()->user->isLoggedin()
				|| $this->request->isPartial()
				|| $this->request->exceptOnceProps() !== []
				|| $this->request->resetProps() !== []
				|| $hasScrollIntent
				|| (bool) ($pageObject['clearHistory'] ?? false)
				|| $hasTopLevelFlash
				|| $hasResolvedErrors
			) {
				$this->response->setHeader('Cache-Control', 'no-cache, private');
			}
		}

		if ($this->request->isInertia()) {
			$this->response->markAsInertiaJson();
			$cacheControlLower = strtolower((string) ($this->response->getHeader('Cache-Control') ?? ''));
			$isPubliclyCacheable = !str_contains($cacheControlLower, 'private') && !str_contains($cacheControlLower, 'no-store');
			if ($isPubliclyCacheable) {
				$this->response->vary(
					'Purpose, Sec-Purpose, X-Inertia-Partial-Component, X-Inertia-Partial-Data, X-Inertia-Partial-Except, X-Inertia-Except-Once-Props, X-Inertia-Reset, X-Inertia-Infinite-Scroll-Merge-Intent, X-Inertia-Error-Bag'
				);
			} else {
				if ($this->request->isPrefetch()) {
					$this->response->vary('Purpose, Sec-Purpose');
				}
				if ($this->request->isPartial()) {
					$this->response->vary('X-Inertia-Partial-Component, X-Inertia-Partial-Data, X-Inertia-Partial-Except');
				}
				if ($this->request->exceptOnceProps() !== []) {
					$this->response->vary('X-Inertia-Except-Once-Props');
				}
				if ($this->request->resetProps() !== []) {
					$this->response->vary('X-Inertia-Reset');
				}
				if ($hasScrollIntent) {
					$this->response->vary('X-Inertia-Infinite-Scroll-Merge-Intent');
				}
				if ($this->request->errorBag() !== null) {
					$this->response->vary('X-Inertia-Error-Bag');
				}
			}
			if ($this->tracyDebug !== []) {
				$this->tracyDebug['outgoingHeaders'] = self::redactDiagnosticHeaders($this->response->getHeaders());
			}
			$this->response->applyHeaders();
			$json = $pageResponse->toJson();
			$this->renderedPageResponse = $pageResponse;
			$this->renderedOutput = $json;

			return $json;
		}

		// Initial full-page load: render Root View (`_inertia.php`)
		$this->response->vary('X-Inertia');
		if ($this->tracyDebug !== []) {
			$this->tracyDebug['outgoingHeaders'] = self::redactDiagnosticHeaders($this->response->getHeaders());
		}
		$this->response->applyHeaders();

		$html = $this->renderRootView($pageResponse, $pageObject);
		$this->renderedPageResponse = $pageResponse;
		$this->renderedOutput = $html;

		return $html;
	}

	/**
	 * Return the rendered output for the active `PageResponse`, reusing the already-rendered output
	 * when the response was coerced to `(string)` during template or `Process` execution.
	 */
	protected function resolveActiveResponseOutput(): string
	{
		if ($this->activePageResponse === null) {
			return '';
		}

		if ($this->renderedPageResponse === $this->activePageResponse && $this->renderedOutput !== null) {
			return $this->renderedOutput;
		}

		return $this->renderPageResponse($this->activePageResponse);
	}

	/**
	 * Check whether the inbound request carries a stale `X-Inertia-Version` on a GET visit.
	 * When stale, configures a `409 Conflict` + `X-Inertia-Location` response.
	 */
	public function checkVersionConflict(): bool
	{
		if (!$this->request->isInertia() || $this->request->rawMethod() !== 'GET') {
			return false;
		}

		if ($this->response->getStatusCode() === 409) {
			return true;
		}

		$serverVersion = $this->getVersion();
		if ($serverVersion === '') {
			return false;
		}

		$clientVersion = $this->request->version();
		if ($clientVersion === null) {
			if ($this->request->hasHeader('X-Inertia-Version')) {
				$this->response->conflictLocation($this->resolveCurrentUrl());

				return true;
			}

			return false;
		}

		if (!hash_equals($serverVersion, $clientVersion)) {
			$this->response->conflictLocation($this->resolveCurrentUrl());

			return true;
		}

		return false;
	}

	/**
	 * Runs before `PageRender::renderPage()` inspects `$template->noAppendTemplateFile`
	 * (and after `site/ready.php`), ensuring `setting('inertia', [...])` or `$inertia->forTemplates(...)` takes effect.
	 */
	protected function hookBeforePageRender(HookEvent $event): void
	{
		$wire = $event->wire();
		$arg0 = $event->arguments(0);
		if (is_string($arg0) && $arg0 !== '' && $wire->sanitizer->fieldName($arg0) === $arg0) {
			return;
		}

		$this->applyGlobalSettingOverrides();

		$page = $event->object;
		if (!$page instanceof Page) {
			return;
		}

		if ($this->shouldHandleAdminPage($page)) {
			$this->disablePageRenderCache($event);
			$this->executeAdminProcess($event, $page);

			return;
		}

		if ($page->template instanceof Template && $page->template->name === 'admin' && $this->request->isInertia()) {
			$adminUrl = self::resolveAdminUrl($wire->config);
			if ($wire->user->isGuest()) {
				$targetUrl = rtrim($adminUrl, '/') . '/login/';
			} else {
				$currentInputUrl = (string) $wire->input->url(true);
				$targetUrl = $currentInputUrl !== '' ? $currentInputUrl : (string) $page->url;
			}
			$this->location($targetUrl);
			$this->response->applyHeaders();
			$event->replace = true;
			$event->return = '';

			return;
		}

		if ($this->shouldHandlePage($page)) {
			$this->configurePageTemplateFiles($page);
			$this->enforceDemoModeGuard();
			$this->disablePageRenderCache($event);
		} elseif ($this->request->isInertia()) {
			$this->enforceDemoModeGuard();
			$this->disablePageRenderCache($event);
		}
	}

	/**
	 * Disable ProcessWire's file page cache on Inertia-rendered `Page::render` calls.
	 */
	private function disablePageRenderCache(HookEvent $event): void
	{
		$arg0 = $event->arguments(0);
		if (!is_string($arg0)) {
			$options = is_array($arg0) ? $arg0 : [];
			if (!array_key_exists('allowCache', $options)) {
				$options['allowCache'] = false;
				$event->arguments(0, $options);
			}
		}
	}

	/**
	 * Evict any `PageRender` disk cache file created during an unconfigured Hybrid `$inertia->render()` call
	 * so per-session CSRF/flash props in `_inertia.php` are never persisted to shared disk cache.
	 */
	private function evictPageRenderCacheIfCreated(Page $page, HookEvent $event): void
	{
		$template = $page->template;
		if (!$template instanceof Template || (int) $template->cache_time <= 0) {
			return;
		}

		$arg0 = $event->arguments(0);
		$options = is_array($arg0) ? $arg0 : (is_string($arg0) && $arg0 !== '' ? ['filename' => $arg0] : []);
		if (($options['allowCache'] ?? null) === false) {
			return;
		}

		$wire = $event->wire();
		try {
			$modules = $wire->modules;
			if (!$modules->isInstalled('PageRender')) {
				return;
			}
			$pageRender = $modules->get('PageRender');
			if ($pageRender instanceof PageRender) {
				$cacheFile = $pageRender->getCacheFile($page, $options);
				if ($cacheFile instanceof CacheFile && $cacheFile->exists()) {
					$cacheFile->remove();
				}
			}
		} catch (Throwable $e) {
			$wire->log->error('Inertia PageRender cache cleanup failed: ' . $e->getMessage());
		}
	}

	/**
	 * Execute an Inertia-enabled Admin `Process` module directly during `Page::render`
	 * so full-page Inertia workspaces bypass classic `wire/core/admin.php` (`AdminThemeUikit`, `JqueryCore`, `JqueryUI`)
	 * while preserving ProcessWire's native `ProcessController` RBAC permission checks and URL segment dispatch.
	 */
	protected function executeAdminProcess(HookEvent $event, Page $page): void
	{
		$this->adminProcessExecutor()->execute(
			$event,
			$page,
			fn(): bool => $this->checkVersionConflict(),
			fn(string $url): bool => $this->isSafeBackTarget($url),
			function (?PageResponse $returnedResponse): string {
				if ($returnedResponse instanceof PageResponse) {
					$this->activePageResponse = $returnedResponse;
				}

				return $this->resolveActiveResponseOutput();
			},
			$this->_('Request security validation failed. Please refresh the page and try again.')
		);
	}

	protected function hookBeforeTemplateFileRender(HookEvent $event): void
	{
		if ($event->object instanceof TemplateFile) {
			$this->activeTemplateFiles[] = $event->object;
		}

		$wire = $event->wire();
		/** @var Page|null $page */
		$page = $wire->page;
		if ($page instanceof Page && $this->shouldHandlePage($page) && $this->checkVersionConflict()) {
			$event->replace = true;
			$event->return = '';
		}
	}

	protected function hookAfterTemplateFileRender(HookEvent $event): void
	{
		if ($event->object instanceof TemplateFile && $this->activeTemplateFiles !== []) {
			$idx = array_search($event->object, $this->activeTemplateFiles, true);
			if (is_int($idx)) {
				array_splice($this->activeTemplateFiles, $idx);
			} else {
				array_pop($this->activeTemplateFiles);
			}
		}

		$returnValue = $event->return;
		if ($returnValue instanceof PageResponse) {
			$this->activePageResponse = $returnValue;
			// Return empty string to PageRender so PageRender does not coerce PageResponse::__toString()
			// or run WireMarkupRegions over the Inertia payload before hookAfterPageRender runs.
			$event->return = '';
		} elseif ($returnValue instanceof Response) {
			$returnValue->applyHeaders();
			$event->return = '';
		}
	}

	protected function hookAfterPageRender(HookEvent $event): void
	{
		$wire = $event->wire();
		$arg0 = $event->arguments(0);
		if (is_string($arg0) && $arg0 !== '' && $wire->sanitizer->fieldName($arg0) === $arg0) {
			return;
		}

		$this->activeTemplateFiles = [];
		$page = $event->object;
		if ($this->activePageResponse !== null) {
			if ($page instanceof Page) {
				$this->evictPageRenderCacheIfCreated($page, $event);
			}
			$event->return = $this->resolveActiveResponseOutput();

			return;
		}

		if (in_array($this->response->getStatusCode(), [204, 301, 302, 303, 307, 308, 409], true)) {
			if ($page instanceof Page) {
				$this->evictPageRenderCacheIfCreated($page, $event);
			}
			$this->response->applyHeaders();
			$event->return = '';

			return;
		}

		if ($page instanceof Page && ($this->shouldHandlePage($page) || $this->shouldHandleAdminPage($page)) && $this->checkVersionConflict()) {
			$this->response->applyHeaders();
			$event->return = '';
		}
	}

	/**
	 * Ensure ProcessWire's `$session->redirect($url)` uses `303 See Other` after `POST`, `PUT`, `PATCH`, or `DELETE`
	 * Inertia requests (preventing ProcessWire's default `301 Moved Permanently` on form submissions),
	 * or when explicitly triggered via `$inertia->back()`.
	 */
	protected function hookSessionRedirect(HookEvent $event): void
	{
		$wire = $event->wire();
		/** @var Page|null $currentPage */
		$currentPage = $wire->page;
		$isInertiaWrite = $this->request->isInertia() && $this->request->isMutatingMethod();
		$isInertiaRedirect = $this->forceNextRedirect303
			|| $this->request->isInertia()
			|| $this->activePageResponse !== null
			|| ($currentPage instanceof Page && ($this->shouldHandlePage($currentPage) || $this->shouldHandleAdminPage($currentPage)));

		if ($this->autoShareCsrf && $isInertiaRedirect) {
			$this->emitXsrfCookie($wire);
		}

		if ($this->forceNextRedirect303 || $isInertiaWrite) {
			$this->forceNextRedirect303 = false;
			$event->arguments(1, 303);
			$this->response->setStatusCode(303);
		}
	}

	/**
	 * Automatically clear encrypted history, purge session-flashed Inertia data/errors,
	 * and rotate the XSRF cookie when a user logs out.
	 */
	protected function hookSessionLogout(HookEvent $event): void
	{
		$wire = $event->wire();
		$this->flashedData = [];
		$this->consumeSessionFlash();
		$this->errors->clear();
		$this->preserveFragment(false);
		$this->clearHistory(true);
		$wire->session->CSRF->resetAll();
		if ($this->autoShareCsrf) {
			$this->emitXsrfCookie($wire);
		}
	}

	/**
	 * Automatically clear pre-login history/OnceProp caches, purge stale guest flash/errors,
	 * and refresh the XSRF cookie upon successful authentication.
	 */
	protected function hookSessionLoginSuccess(HookEvent $event): void
	{
		$wire = $event->wire();
		$this->flashedData = [];
		$this->consumeSessionFlash();
		$this->errors->clear();
		$this->preserveFragment(false);
		$this->clearHistory(true);
		$wire->session->CSRF->resetAll();
		if ($this->autoShareCsrf) {
			$this->emitXsrfCookie($wire);
		}
	}

	private static function resolveObjectShortName(mixed $target): string
	{
		if ($target instanceof Wire) {
			return $target->className();
		}
		if (is_object($target)) {
			$fqcn = $target::class;
			$pos = strrpos($fqcn, '\\');

			return $pos !== false ? substr($fqcn, $pos + 1) : $fqcn;
		}

		return is_scalar($target) ? (string) $target : '';
	}

	/**
	 * Validate Inertia module configuration (demo-mode lock and `ssrUrl` SSRF check) before saving.
	 */
	protected function hookBeforeSaveModuleConfig(HookEvent $event): void
	{
		$className = self::resolveObjectShortName($event->arguments(0));
		if ($className !== 'Inertia' && !str_ends_with($className, '\\Inertia')) {
			return;
		}

		if ($this->request->isDemoMode()) {
			$event->replace = true;
			$event->return = false;

			return;
		}

		$data = $event->arguments(1);
		$hasSsrUrl = false;
		$candidateSsrUrl = '';
		if (is_array($data) && array_key_exists('ssrUrl', $data)) {
			$hasSsrUrl = true;
			$candidateSsrUrl = trim((string) $data['ssrUrl']);
		} elseif ($data === 'ssrUrl') {
			$hasSsrUrl = true;
			$candidateSsrUrl = trim((string) $event->arguments(2));
		}

		if ($hasSsrUrl && $candidateSsrUrl !== '') {
			$wire = $event->wire();
			if ($this->ssrGateway instanceof HttpGateway) {
				$gateway = $this->ssrGateway;
			} else {
				$gateway = new HttpGateway();
				$wire->wire($gateway);
			}
			if (!$gateway->isSafeSsrUrl(HttpGateway::normalizeUrl($candidateSsrUrl))) {
				$wire->error($this->_('Invalid or unsafe SSR server URL.'));
				$event->replace = true;
				$event->return = false;
			}
		}
	}

	/**
	 * When the Inertia module configuration is saved in Admin (or programmatically via `$modules->saveConfig('Inertia', ...)`),
	 * automatically regenerate TypeScript definitions (and scaffold missing `Page` classes if enabled).
	 */
	protected function hookAfterSaveModuleConfig(HookEvent $event): void
	{
		if (!(bool) $event->return) {
			return;
		}

		$className = self::resolveObjectShortName($event->arguments(0));
		if ($className !== 'Inertia' && !str_ends_with($className, '\\Inertia')) {
			return;
		}

		$wire = $event->wire();
		$persisted = $wire->modules->getConfig('Inertia');
		$baseConfig = is_array($persisted)
			? array_merge($this->getDefaultConfig(), $persisted)
			: $this->getDefaultConfig();

		$data = $event->arguments(1);
		if (is_array($data)) {
			$this->applyConfigMap(array_merge($baseConfig, $data));
		} elseif (is_string($data) && $data !== '') {
			$this->applyConfigMap(array_merge($baseConfig, [$data => $event->arguments(2)]));
		}

		$this->regenerateTypesSafely($this->_('config save'), $wire);
	}

	/**
	 * When `$config->debug` and `autoGenerateTypes` are enabled, automatically refresh `inertia.d.ts`
	 * (and scaffold missing `Page` classes) when a template or field is saved.
	 */
	protected function hookAfterSchemaSaved(HookEvent $event): void
	{
		$this->resolver->clearOnceCache();

		$wire = $event->wire();
		if (PHP_SAPI === 'cli' || !(bool) $wire->config->debug || !(bool) $this->autoGenerateTypes) {
			return;
		}

		$arg = $event->arguments(0);
		if ($arg instanceof Template && !$this->isTemplateEnabled($arg)) {
			return;
		}

		$this->regenerateTypesSafely($this->_('schema save'), $wire);
	}

	/**
	 * Automatically clear `OnceProp` server-side `WireCache` entries when a `Page` is saved, deleted, or trashed,
	 * honoring ProcessWire's `$page->template->cacheExpire` rules (`PageRender::clearCacheFile()`).
	 */
	protected function hookAfterPageSavedOrDeleted(HookEvent $event): void
	{
		$page = $event->arguments(0);
		if (!$page instanceof Page || $page->id <= 0) {
			return;
		}

		$this->resolver->clearOnceCacheForPage($page, (string) $event->method);
	}

	/**
	 * Run `TypeGenerator` safely when `autoGenerateTypes` is enabled.
	 */
	private function regenerateTypesSafely(string $context, ?ProcessWire $wire = null): void
	{
		if (PHP_SAPI === 'cli' || !(bool) $this->autoGenerateTypes || $this->request->isDemoMode()) {
			return;
		}

		try {
			$this->typeGenerator()->generate(
				templateNames: null,
				force: false,
				generatePhp: (bool) $this->autoScaffoldPageClasses,
				generateTs: true,
				generateControllers: false,
				tsOutputPath: (string) $this->typeScriptOutputPath
			);
		} catch (Throwable $e) {
			($wire ?? $this->wire())->log->error(sprintf($this->_('Inertia type generation after %1$s failed: %2$s'), $context, $e->getMessage()));
		}
	}

	/**
	 * @param array<string, mixed> $options
	 */
	protected function applyConfigMap(array $options): void
	{
		foreach ($this->getDefaultConfig() as $key => $default) {
			if (!array_key_exists($key, $options)) {
				continue;
			}

			if ($key === 'enabledTemplates') {
				$this->set($key, $this->normalizeTemplateList($options[$key]));
			} else {
				$this->set($key, $options[$key]);
			}
		}

		$this->syncSsrGatewayConfig();
	}

	private function syncSsrGatewayConfig(): void
	{
		if ($this->ssrGateway instanceof HttpGateway) {
			$this->ssrGateway
				->setEnabled((bool) $this->ssrEnabled)
				->setUrl((string) $this->ssrUrl)
				->setTimeout((float) $this->ssrTimeout);
		}
	}

	/**
	 * @return list<string>
	 */
	public function normalizeTemplateList(mixed $templates): array
	{
		if (is_string($templates)) {
			$templates = explode(',', $templates);
		}

		if (!is_array($templates)) {
			return [];
		}

		$normalized = [];
		$templatesApi = $this->wire()->templates;
		foreach ($templates as $tpl) {
			if ($tpl instanceof Template) {
				if ((int) ($tpl->flags & Template::flagSystem) !== 0) {
					continue;
				}
				$name = trim((string) $tpl->name);
			} elseif (is_scalar($tpl)) {
				$name = trim((string) $tpl);
			} else {
				continue;
			}

			if ($name === '' || $name === 'admin' || ctype_digit($name) || preg_match('/^[a-zA-Z0-9_-]+$/', $name) !== 1) {
				continue;
			}

			if (!$tpl instanceof Template) {
				$resolvedTpl = $templatesApi->get($name);
				if ($resolvedTpl instanceof Template && (int) ($resolvedTpl->flags & Template::flagSystem) !== 0) {
					continue;
				}
			}

			$normalized[] = $name;
		}

		return array_values(array_unique($normalized));
	}

	/**
	 * Render the configured Root View PHP template (e.g. `site/templates/_inertia.php` or fallback stub).
	 *
	 * @param array<string, mixed> $pageObject
	 */
	protected function renderRootView(PageResponse $pageResponse, array $pageObject): string
	{
		$ssr = $this->resolveSsrForPageObject($pageObject, $pageResponse);

		return $this->rootViewRenderer()->render($pageResponse, $pageObject, $this->sharedViewData, $ssr);
	}

	/**
	 * Compute an MD5 version hash from the active Vite `manifest.json` file if it exists on disk.
	 */
	protected function resolveViteManifestVersion(): string
	{
		$wire = $this->wire();
		$config = $wire->config;
		$viteModule = $wire->vite;

		$rootPath = $viteModule instanceof Vite && trim((string) $viteModule->rootPath) !== ''
			? (string) $viteModule->rootPath
			: (string) $config->paths->templates;

		$buildDir = $viteModule instanceof Vite && trim((string) $viteModule->buildDirectory) !== ''
			? (string) $viteModule->buildDirectory
			: 'build';

		$manifestName = $viteModule instanceof Vite && trim((string) $viteModule->manifest) !== ''
			? (string) $viteModule->manifest
			: 'manifest.json';

		if ($rootPath === '') {
			return '';
		}

		$hotFile = $viteModule instanceof Vite
			? trim((string) ($viteModule->hotFile ?? ''))
			: 'hot';
		if ($hotFile !== '') {
			$hotPath = (str_starts_with($hotFile, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $hotFile) === 1)
				? $hotFile
				: rtrim($rootPath, '/\\') . '/' . ltrim($hotFile, '/\\');
			if (is_file($hotPath)) {
				return 'hot:' . (string) md5_file($hotPath);
			}
		}

		$base = rtrim($rootPath, '/\\') . '/' . trim($buildDir, '/\\') . '/';
		$primary = $base . ltrim($manifestName, '/\\');
		if (is_file($primary)) {
			return (string) md5_file($primary);
		}

		$fallback = $base . '.vite/' . ltrim($manifestName, '/\\');
		if (is_file($fallback)) {
			return (string) md5_file($fallback);
		}

		return '';
	}

	/**
	 * Resolve the current request URL including query string via ProcessWire's native `WireInput::url()`.
	 */
	protected function resolveCurrentUrl(?Page $targetPage = null): string
	{
		$wire = $this->wire();
		/** @var Page|null $page */
		$page = $targetPage ?? $wire->page;

		$url = (string) $wire->input->url([
			'withQueryString' => true,
			'page' => $page,
		]);
		if ($url !== '') {
			return $url;
		}

		if ($page instanceof Page && $page->template instanceof Template && $page->url !== '') {
			return (string) $page->url;
		}

		return '/';
	}

	/**
	 * Queue visible in-memory `$wire->notices` into `$session` so `409` and non-terminating `302`/`303` redirects
	 * preserve ProcessWire notices across the redirect boundary just like `$session->redirect()`.
	 */
	private function persistNoticesForRedirect(): void
	{
		$wire = $this->wire();

		try {
			$notices = $wire->notices;
			$session = $wire->session;

			$visibleNotices = $notices->getVisible();
			if (is_iterable($visibleNotices)) {
				foreach ($visibleNotices as $notice) {
					if (!$notice instanceof Notice) {
						continue;
					}
					$text = trim(Request::scalarString($notice->text));
					if ($text === '') {
						continue;
					}
					$flags = (int) $notice->flags;
					$class = strtolower($notice->className());
					$bucket = str_contains($class, 'error')
						? 'errors'
						: (str_contains($class, 'warning') ? 'warnings' : 'messages');

					$existingQueued = $session->getFor('_notices', $bucket);
					$alreadyQueued = false;
					if (is_array($existingQueued)) {
						foreach ($existingQueued as $queuedItem) {
							if (is_array($queuedItem) && trim(Request::scalarString($queuedItem['text'] ?? '')) === $text) {
								$alreadyQueued = true;
								break;
							}
						}
					}

					if (!$alreadyQueued) {
						$queuedList = is_array($existingQueued) ? $existingQueued : [];
						$queuedList[] = [
							'text' => $text,
							'flags' => $flags,
						];
						$session->setFor('_notices', $bucket, $queuedList);
					}
				}
			}
		} catch (Throwable $e) {
			$wire->log->error('Inertia redirect notice persistence failed: ' . $e->getMessage());
		}
	}

	/**
	 * Format a ProcessWire `Notice` text string safely for JSON output, preserving markup only when
	 * `Notice::allowMarkup` is set and entity-encoding angle-bracket sequences on plain-text notices.
	 */
	public static function formatNoticeText(string $rawText, int $flags, Sanitizer $sanitizer): string
	{
		$text = trim($rawText);
		if ($text === '') {
			return '';
		}

		$allowMarkup = (($flags & Notice::allowMarkup) !== 0);
		if (!$allowMarkup && (str_contains($text, '<') || str_contains($text, '>'))) {
			return $sanitizer->entities($text);
		}

		return $text;
	}

	/**
	 * Resolve the configured ProcessWire admin URL path (`$config->urls->admin`).
	 */
	public static function resolveAdminUrl(Config $config): string
	{
		return (string) ($config->urls->admin ?: ($config->urls->get('admin') ?: '/processwire/'));
	}

	/**
	 * Collect visible ProcessWire notices into a clean flash dictionary (`messages`, `warnings`, `errors`)
	 * and consume queued session notices (`$session->removeNotices()`) so they do not persist across subsequent requests.
	 *
	 * @return array{messages: list<string>, warnings: list<string>, errors: list<string>}
	 */
	protected function collectFlashNotices(): array
	{
		$messages = [];
		$warnings = [];
		$errors = [];

		$wire = $this->wire();
		try {
			$notices = $wire->notices;
			$session = $wire->session;
			$sanitizer = $wire->sanitizer;
			$isDebug = (bool) $wire->config->debug;
			$appendFormatted = static function (string $bucket, string $rawText, int $flags) use (&$messages, &$warnings, &$errors, $sanitizer, $isDebug): void {
				if (!$isDebug && ($flags & Notice::debug) !== 0) {
					return;
				}
				$text = self::formatNoticeText($rawText, $flags, $sanitizer);
				if ($text === '') {
					return;
				}
				if ($bucket === 'errors') {
					if (!in_array($text, $errors, true)) {
						$errors[] = $text;
					}
				} elseif ($bucket === 'warnings') {
					if (!in_array($text, $warnings, true)) {
						$warnings[] = $text;
					}
				} elseif (!in_array($text, $messages, true)) {
					$messages[] = $text;
				}
			};

			$visibleNotices = $notices->getVisible();
			if (is_iterable($visibleNotices)) {
				foreach ($visibleNotices as $notice) {
					if (!$notice instanceof Notice) {
						continue;
					}
					$class = strtolower($notice->className());
					$bucket = str_contains($class, 'error')
						? 'errors'
						: (str_contains($class, 'warning') ? 'warnings' : 'messages');
					$appendFormatted($bucket, Request::scalarString($notice->text), (int) $notice->flags);
				}
			}

			foreach (['messages', 'warnings', 'errors'] as $bucket) {
				$queuedItems = $session->getFor('_notices', $bucket);
				if (is_array($queuedItems)) {
					foreach ($queuedItems as $queuedItem) {
						if (is_array($queuedItem) && isset($queuedItem['text'])) {
							$appendFormatted(
								$bucket,
								Request::scalarString($queuedItem['text']),
								(int) ($queuedItem['flags'] ?? 0)
							);
						}
					}
				}
			}

			$session->removeNotices();
			$notices->removeAll();
		} catch (Throwable $e) {
			$wire->log->error(sprintf($this->_('Inertia flash notice collection failed: %s'), $e->getMessage()));
		}

		return [
			'messages' => $messages,
			'warnings' => $warnings,
			'errors' => $errors,
		];
	}

	/**
	 * Resolve ProcessWire's CSRF token pair for `props.csrf`.
	 *
	 * @return array{name: string, value: string}
	 */
	protected function resolveCsrfProp(?ProcessWire $wire = null): array
	{
		$activeWire = $wire ?? $this->wire();
		$csrf = $activeWire->session->CSRF;

		return [
			'name' => (string) $csrf->getTokenName(),
			'value' => (string) $csrf->getTokenValue(),
		];
	}

	/**
	 * Emit the `XSRF-TOKEN` cookie when `autoShareCsrf` is enabled (invoked automatically on Inertia responses and mounted islands).
	 */
	public function ensureXsrfCookie(): void
	{
		if ($this->autoShareCsrf) {
			$this->emitXsrfCookie();
		}
	}

	/**
	 * Emit the `XSRF-TOKEN` cookie on web responses via ProcessWire's native `WireInputDataCookie`
	 * so the Inertia HTTP client and Fetch requests automatically send `X-XSRF-TOKEN`.
	 */
	protected function emitXsrfCookie(?ProcessWire $wire = null): void
	{
		if (headers_sent() || PHP_SAPI === 'cli') {
			return;
		}

		$activeWire = $wire ?? $this->wire();
		$csrf = $this->resolveCsrfProp($activeWire);
		if ($csrf['value'] === '') {
			return;
		}

		$activeWire->input->cookie->set(
			'XSRF-TOKEN',
			$csrf['value'],
			self::resolveXsrfCookieOptions($activeWire->config)
		);
	}

	/**
	 * Build the normalized `WireInputDataCookie::set()` options array for the `XSRF-TOKEN` cookie.
	 *
	 * @return array{
	 *     expire: int,
	 *     age: int,
	 *     path: string,
	 *     domain: string|bool|null,
	 *     secure: bool,
	 *     httponly: bool,
	 *     samesite: string,
	 *     fallback: bool
	 * }
	 */
	public static function resolveXsrfCookieOptions(Config $config): array
	{
		$cookiePath = (string) ($config->urls->get('root') ?: '/');
		$cookieOpts = is_array($config->cookieOptions)
			? array_change_key_case($config->cookieOptions, CASE_LOWER)
			: [];
		$rawDomain = $cookieOpts['domain'] ?? ($config->sessionCookieDomain ?? null);
		if ($rawDomain === true) {
			$cookieDomain = true;
		} elseif (is_string($rawDomain) && trim($rawDomain) !== '') {
			$cookieDomain = trim($rawDomain);
		} else {
			$cookieDomain = null;
		}
		$rawSameSiteCfg = $cookieOpts['samesite'] ?? ($config->sessionCookieSameSite ?: 'Lax');
		$rawSameSite = ucfirst(strtolower(trim(is_scalar($rawSameSiteCfg) ? (string) $rawSameSiteCfg : 'Lax')));
		$sameSite = in_array($rawSameSite, ['Lax', 'Strict', 'None'], true) ? $rawSameSite : 'Lax';
		if ($sameSite === 'None') {
			$secureOption = true;
		} elseif (array_key_exists('secure', $cookieOpts) && $cookieOpts['secure'] !== null) {
			$secureOption = (bool) $cookieOpts['secure'];
		} else {
			$secureOption = ((bool) ($config->sessionCookieSecure ?? true)) ? (bool) $config->https : false;
		}

		return [
			'expire' => 0,
			'age' => 0,
			'path' => $cookiePath,
			'domain' => $cookieDomain,
			'secure' => $secureOption,
			'httponly' => false,
			'samesite' => $sameSite,
			'fallback' => false,
		];
	}

	/**
	 * @param array<string, list<string>>|null $noticesFlash
	 * @param array<string, mixed> $customFlash
	 * @return array<string, mixed>
	 */
	private function buildTopLevelFlash(?array $noticesFlash, array $customFlash): array
	{
		$nonEmptyNotices = array_filter(
			$noticesFlash ?? [],
			static fn(array $items): bool => $items !== []
		);

		return array_merge($nonEmptyNotices, $customFlash);
	}

	/**
	 * @param array<string, mixed> $baselineProps
	 * @param array<string, mixed> $sharedProps
	 * @param array<int|string, mixed> $resolvedProps
	 * @return list<string>
	 */
	private function resolveSharedTopKeys(array $baselineProps, array $sharedProps, array $resolvedProps): array
	{
		$sharedTopKeys = [];
		foreach (array_merge(array_keys($baselineProps), array_keys($sharedProps)) as $sharedKey) {
			$topKey = str_contains($sharedKey, '.') ? strstr($sharedKey, '.', true) : $sharedKey;
			if (is_string($topKey) && $topKey !== '' && array_key_exists($topKey, $resolvedProps)) {
				$sharedTopKeys[$topKey] = true;
			}
		}

		return array_keys($sharedTopKeys);
	}

	protected function writeSessionFlag(string $key, bool $enabled): void
	{
		$this->errors->setSessionValue($key, $enabled ? true : null);
	}

	protected function consumeSessionFlag(string $key): bool
	{
		return (bool) $this->errors->getSessionValue($key, true);
	}

	/**
	 * @param array<string, mixed> $incoming
	 */
	protected function writeSessionFlash(array $incoming): void
	{
		if ($incoming === []) {
			return;
		}

		$existing = $this->errors->getSessionValue(self::SESSION_FLASH_KEY, false);
		$merged = is_array($existing) ? array_merge($existing, $incoming) : $incoming;
		$this->errors->setSessionValue(self::SESSION_FLASH_KEY, $merged);
	}

	/**
	 * @return array<string, mixed>
	 */
	protected function consumeSessionFlash(): array
	{
		$stored = $this->errors->getSessionValue(self::SESSION_FLASH_KEY, true);

		return is_array($stored) ? $stored : [];
	}

	/**
	 * @param array<string, mixed>|PageResponse|null $page
	 * @return array<string, mixed>
	 */
	private function resolvePageObjectArgument(array|PageResponse|null $page): array
	{
		if ($page instanceof PageResponse) {
			return $page->toPageObject();
		}

		if (is_array($page)) {
			return $page;
		}

		if ($this->activePageResponse !== null) {
			return $this->activePageResponse->toPageObject();
		}

		return [
			'component' => '',
			'props' => ['errors' => (object) []],
			'url' => $this->resolveCurrentUrl(),
			'version' => $this->getVersion(),
		];
	}

	/**
	 * @param array<string, mixed> $pageObject
	 */
	private function resolveSsrForPageObject(array $pageObject, ?PageResponse $pageResponse = null): ?SsrResponse
	{
		if ($this->ssrDispatchedForCurrentRender) {
			return $this->activeSsrResponse;
		}

		$this->applyGlobalSettingOverrides();
		$this->ssrDispatchedForCurrentRender = true;

		if ($this->shouldSkipSsr($pageObject, $pageResponse)) {
			$this->activeSsrResponse = null;

			return null;
		}

		$this->syncSsrGatewayConfig();

		$this->activeSsrResponse = $this->ssrGateway->dispatch($pageObject);

		return $this->activeSsrResponse;
	}

	/**
	 * @param array<string, mixed> $pageObject
	 */
	private function shouldSkipSsr(array $pageObject, ?PageResponse $pageResponse = null): bool
	{
		if ($this->withoutSsrGlobal || ($pageResponse !== null && $pageResponse->isWithoutSsr())) {
			return true;
		}

		if ($this->withoutSsrPatterns === []) {
			return false;
		}

		$rawUrl = (string) ($pageObject['url'] ?? '');
		$urlPath = (string) strtok($rawUrl, '?');
		$url = ltrim($urlPath, '/');
		$trimmedUrl = trim($urlPath, '/');
		$component = (string) ($pageObject['component'] ?? '');

		foreach ($this->withoutSsrPatterns as $pattern) {
			$cleanPattern = ltrim($pattern, '/');
			$trimmedPattern = trim($pattern, '/');
			$baseWildcardPattern = str_ends_with($trimmedPattern, '/*')
				? substr($trimmedPattern, 0, -2)
				: null;
			if (
				fnmatch($pattern, $rawUrl, FNM_CASEFOLD)
				|| fnmatch($pattern, $urlPath, FNM_CASEFOLD)
				|| fnmatch($cleanPattern, $url, FNM_CASEFOLD)
				|| fnmatch($trimmedPattern, $trimmedUrl, FNM_CASEFOLD)
				|| ($baseWildcardPattern !== null && strcasecmp($trimmedUrl, $baseWildcardPattern) === 0)
				|| ($component !== '' && fnmatch($pattern, $component))
			) {
				return true;
			}
		}

		return false;
	}

	protected function applyGlobalSettingOverrides(): void
	{
		$global = setting('inertia');
		if (is_callable($global)) {
			$global = $global();
		}

		if (!is_array($global) || $global === $this->lastAppliedGlobalSettings) {
			return;
		}

		$this->lastAppliedGlobalSettings = $global;
		$this->applyConfigMap($global);
	}

	/**
	 * When ProcessWire demo mode (`$config->demo = true`) is active, purge state-mutating request input
	 * (`$input->post`, `$_FILES`, JSON body) and emit a one-time warning notice.
	 */
	public function enforceDemoModeGuard(): bool
	{
		if (!$this->request->isDemoModeBlocked()) {
			return false;
		}

		$wire = $this->wire();
		$page = $wire->page;
		if ($page instanceof Page && $page->id > 0 && $page->template instanceof Template && $page->template->name === 'admin') {
			$rawProcess = $page->getUnformatted('process') ?: $page->process;
			$processName = $rawProcess instanceof Process ? $rawProcess->className() : (string) $rawProcess;
			if ($processName === 'ProcessLogin') {
				return false;
			}
		}

		$this->request->purgeMutatingGlobals();
		if ($this->inAdmin()) {
			$wire->config->js('demo', true);
		}

		if (!$this->demoWarningEmitted) {
			$this->demoWarningEmitted = true;
			$wire->warning($this->_('Changes cannot be saved in demo mode.'));
		}

		return true;
	}

	protected function inAdmin(): bool
	{
		$wire = $this->wire();
		/** @var Page|null $page */
		$page = $wire->page;
		if ($page instanceof Page && $page->id > 0) {
			return $page->template instanceof Template && $page->template->name === 'admin';
		}

		$requestUrl = (string) $wire->input->url(false);
		$adminUrl = self::resolveAdminUrl($wire->config);
		$adminPrefix = '/' . trim($adminUrl, '/') . '/';
		$trimmedAdmin = rtrim($adminPrefix, '/');

		return $trimmedAdmin !== '' && ($requestUrl === $trimmedAdmin || str_starts_with($requestUrl, $adminPrefix));
	}

	protected function isTracySupportEnabled(): bool
	{
		return (bool) $this->tracySupport
			&& (bool) $this->wire()->config->debug
			&& class_exists(Debugger::class);
	}

	protected function registerTracyPanel(): void
	{
		try {
			$bar = Debugger::getBar();
			$panel = new InertiaTracyPanel(fn(): array => $this->tracyDebug);
			$this->wire($panel);
			$bar->addPanel($panel, 'inertia-panel');
		} catch (Throwable $e) {
			$this->wire()->log->error(sprintf($this->_('Inertia Tracy panel registration failed: %s'), $e->getMessage()));
		}
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, string>
	 */
	private static function redactDiagnosticHeaders(array $headers): array
	{
		$sensitive = [
			'cookie' => true,
			'set-cookie' => true,
			'authorization' => true,
			'proxy-authorization' => true,
			'x-csrf-token' => true,
			'x-xsrf-token' => true,
		];

		$sanitized = [];
		foreach ($headers as $name => $value) {
			$lower = strtolower((string) $name);
			$sanitized[$name] = isset($sensitive[$lower]) ? '[REDACTED]' : $value;
		}

		return $sanitized;
	}

	/**
	 * @param array<string, mixed> $pageObject
	 */
	protected function recordTracyDiagnostics(array $pageObject): void
	{
		$this->tracyDebug = [
			'mode' => (string) $this->mode,
			'enabledTemplates' => $this->normalizeTemplateList($this->enabledTemplates),
			'isInertiaRequest' => $this->request->isInertia(),
			'isPrefetch' => $this->request->isPrefetch(),
			'method' => $this->request->method(),
			'component' => $pageObject['component'] ?? '',
			'url' => $pageObject['url'] ?? '',
			'version' => $pageObject['version'] ?? '',
			'inboundHeaders' => self::redactDiagnosticHeaders($this->request->headers()),
			'outgoingHeaders' => self::redactDiagnosticHeaders($this->response->getHeaders()),
			'flash' => (array) ($pageObject['flash'] ?? []),
			'sharedProps' => $pageObject['sharedProps'] ?? [],
			'deferredProps' => $pageObject['deferredProps'] ?? [],
			'mergeProps' => $pageObject['mergeProps'] ?? [],
			'deepMergeProps' => $pageObject['deepMergeProps'] ?? [],
			'prependProps' => $pageObject['prependProps'] ?? [],
			'matchPropsOn' => $pageObject['matchPropsOn'] ?? [],
			'onceProps' => $pageObject['onceProps'] ?? [],
			'scrollProps' => $pageObject['scrollProps'] ?? [],
			'encryptHistory' => $pageObject['encryptHistory'] ?? false,
			'clearHistory' => $pageObject['clearHistory'] ?? false,
			'preserveFragment' => $pageObject['preserveFragment'] ?? false,
			'ssrEnabled' => (bool) $this->ssrEnabled,
			'propsKeys' => is_array($pageObject['props'] ?? null) ? array_keys($pageObject['props']) : [],
		];
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function getModuleConfigInputfields(array $data): InputfieldWrapper
	{
		$wire = $this->wire();
		$modules = $wire->modules;
		$templates = $wire->templates;
		$defaults = $this->getDefaultConfig();
		$values = array_merge($defaults, $data);

		/** @var InputfieldWrapper $wrapper */
		$wrapper = $modules->get('InputfieldWrapper');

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
