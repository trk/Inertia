<?php

declare(strict_types=1);

namespace Totoglu\Inertia\Support;

use Closure;
use ProcessWire\Breadcrumb;
use ProcessWire\Breadcrumbs;
use ProcessWire\HookEvent;
use ProcessWire\Inertia;
use ProcessWire\Page;
use ProcessWire\Process;
use ProcessWire\ProcessController;
use ProcessWire\ProcessWire;
use ProcessWire\Wire;
use ProcessWire\Wire404Exception;
use ProcessWire\WireCSRFException;
use ProcessWire\WirePermissionException;
use Totoglu\Inertia\PageResponse;
use Totoglu\Inertia\Response;

/**
 * Executes Inertia-enabled Admin `Process` modules during `Page::render` (`template=admin`),
 * bypassing classic `wire/core/admin.php` while enforcing ProcessWire RBAC, CSRF validation,
 * and clean `WireCSRFException` / `WirePermissionException` / `Wire404Exception` recovery.
 */
final class AdminProcessExecutor extends Wire
{
	public function __construct(private readonly Inertia $module)
	{
		parent::__construct();
	}

	/**
	 * @param Closure(): bool $checkVersionConflict
	 * @param Closure(string): bool $isSafeBackTarget
	 * @param Closure(?PageResponse): string $resolveOutput
	 */
	public function execute(
		HookEvent $event,
		Page $page,
		Closure $checkVersionConflict,
		Closure $isSafeBackTarget,
		Closure $resolveOutput,
		string $defaultCsrfErrorMessage
	): void {
		$wire = $event->wire();
		$request = $this->module->request;
		$response = $this->module->response;

		$response->setHeader('X-Frame-Options', 'SAMEORIGIN');
		$request->syncInboundInput((bool) $this->module->syncJsonToPost);
		$demoBlocked = $this->module->enforceDemoModeGuard();

		// Allow classic AdminThemeUikit flyout navigation requests (`navJSON`) to run through standard admin.php
		if (strtolower((string) $wire->input->urlSegment1) === 'navjson') {
			return;
		}

		if ($checkVersionConflict()) {
			$response->applyHeaders();
			$event->replace = true;
			$event->return = '';

			return;
		}

		if ($wire->user->isGuest()) {
			if ($request->isInertia()) {
				$adminUrl = Inertia::resolveAdminUrl($wire->config);
				$this->module->location(rtrim($adminUrl, '/') . '/login/');
				$response->applyHeaders();
				$event->replace = true;
				$event->return = '';
			}

			return;
		}

		if ($page->isTrash() || ($page->isUnpublished() && !$page->editable())) {
			return;
		}

		$prevOutputFormatting = $wire->pages->of();
		$prevPage = $wire->page;
		$didRebindPage = !$prevPage instanceof Page || $prevPage !== $page;
		$wire->pages->of(false);
		if ($didRebindPage) {
			$wire->wire('page', $page);
		}

		try {
			if (!$wire->breadcrumbs instanceof Breadcrumbs) {
				$breadcrumbs = new Breadcrumbs();
				$wire->wire($breadcrumbs);
				$wire->wire('breadcrumbs', $breadcrumbs);
				foreach ($page->parents() as $parent) {
					if ($parent instanceof Page && $parent->id > 1) {
						$breadcrumbs->add(new Breadcrumb($parent->url, (string) $parent->get('title|name')));
					}
				}
			}

			$rawProcess = $page->getUnformatted('process') ?: $page->process;
			$controller = new ProcessController();
			$wire->wire($controller);
			if ($rawProcess instanceof Process) {
				$controller->setProcess($rawProcess);
			} else {
				$controller->setProcessName((string) $rawProcess);
			}

			try {
				$process = $controller->getProcess();
				if (!$process instanceof Process) {
					return;
				}

				if (
					method_exists($process, 'inertiaFullPageAdmin')
					&& !$process->inertiaFullPageAdmin()
				) {
					if ($request->isInertia()) {
						$this->module->location($wire->input->url(true));
						$response->applyHeaders();
						$event->replace = true;
						$event->return = '';
					}

					return;
				}

				if ($demoBlocked && !$request->isInertia()) {
					$acceptHeader = strtolower((string) ($request->header('Accept') ?? ''));
					if ((bool) $wire->config->ajax || $request->isJson() || str_contains($acceptHeader, 'application/json')) {
						$response->setStatusCode(403);
						$response->setHeader('Content-Type', 'application/json; charset=utf-8');
						$response->setHeader('Cache-Control', 'no-store, private');
						$response->applyHeaders();
						$encoded = json_encode(
							[
								'ok' => false,
								'error' => 'Changes cannot be saved in demo mode.',
							],
							JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
						);
						$event->replace = true;
						$event->return = is_string($encoded) ? $encoded : '{"ok":false,"error":"Changes cannot be saved in demo mode."}';

						return;
					}
				}

				if (
					!$request->isDemoMode()
					&& $request->isMutatingMethod()
					&& (bool) $wire->config->protectCSRF
					&& method_exists($process, 'shouldValidateCsrf')
					&& $process->shouldValidateCsrf()
				) {
					try {
						$request->validateCsrf(true);
					} catch (WirePermissionException $csrfEx) {
						throw new WireCSRFException($csrfEx->getMessage(), $csrfEx->getCode(), $csrfEx);
					}
				}

				$content = Inertia::withoutEntityEncoding(static fn(): mixed => $controller->execute());
			} catch (WireCSRFException $csrfEx) {
				$adminUrl = Inertia::resolveAdminUrl($wire->config);
				if ($this->isActiveUserGuest($wire)) {
					if ($request->isInertia()) {
						$this->module->location(rtrim($adminUrl, '/') . '/login/');
						$response->applyHeaders();
						$event->replace = true;
						$event->return = '';
					}

					return;
				}

				$csrfMessage = $csrfEx->getMessage() !== ''
					? $csrfEx->getMessage()
					: $defaultCsrfErrorMessage;
				$wire->error($csrfMessage);
				$wire->session->error($csrfMessage);

				$referer = $request->header('Referer');
				$fallbackTarget = (string) ($wire->input->url(true) ?: ($page->url ?: $adminUrl));
				$backTarget = ($referer !== null && $isSafeBackTarget($referer)) ? $referer : $fallbackTarget;

				if ($request->isInertia()) {
					$this->module->location($backTarget);
				} else {
					$this->module->ensureXsrfCookie();
					$response->setStatusCode(303);
					$response->setHeader('Location', $response->sanitizeNavigationUrl($backTarget));
				}
				$response->applyHeaders();
				$event->replace = true;
				$event->return = '';

				return;
			} catch (WirePermissionException $permEx) {
				if ($request->isInertia()) {
					$adminUrl = Inertia::resolveAdminUrl($wire->config);
					if ($this->isActiveUserGuest($wire)) {
						$this->module->location(rtrim($adminUrl, '/') . '/login/');
					} else {
						if ($permEx->getMessage() !== '') {
							$wire->error($permEx->getMessage());
							$wire->session->error($permEx->getMessage());
						}
						$this->module->location($adminUrl);
					}
					$response->applyHeaders();
					$event->replace = true;
					$event->return = '';
				}

				return;
			} catch (Wire404Exception) {
				if ($request->isInertia()) {
					$response->setStatusCode(404);
					$response->applyHeaders();
					$event->replace = true;
					$event->return = '';
				}

				return;
			}

			if ($content instanceof PageResponse) {
				$event->replace = true;
				$event->return = $resolveOutput($content);

				return;
			}

			if ($this->module->getActiveResponse() !== null) {
				$event->replace = true;
				$event->return = $resolveOutput(null);

				return;
			}

			if ($content instanceof Response) {
				$content->applyHeaders();
				$event->replace = true;
				$event->return = '';

				return;
			}

			if (is_string($content)) {
				if ($this->isJsonString($content) && $response->getHeader('Content-Type') === null) {
					$response->setHeader('Content-Type', 'application/json; charset=utf-8');
				}
				$response->applyHeaders();
				$event->replace = true;
				$event->return = $content;
			}
		} finally {
			if ($didRebindPage && $prevPage instanceof Page) {
				$wire->wire('page', $prevPage);
			}
			$wire->pages->of($prevOutputFormatting);
		}
	}

	private function isJsonString(string $value): bool
	{
		$trimmed = ltrim($value);
		if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) {
			return false;
		}

		return json_validate($trimmed);
	}

	private function isActiveUserGuest(ProcessWire $wire): bool
	{
		return $wire->user->isGuest();
	}
}
