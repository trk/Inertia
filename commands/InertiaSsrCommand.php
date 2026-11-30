<?php

declare(strict_types=1);

namespace Totoglu\Inertia\Commands;

use Laravel\Prompts\Prompt;
use ProcessWire\Inertia;
use ProcessWire\ProcessWire;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Totoglu\Console\Traits\InteractWithProcessWire;
use Totoglu\Inertia\Ssr\HttpGateway;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;
use function Laravel\Prompts\warning;

final class InertiaSsrCommand extends Command
{
	use InteractWithProcessWire;

	private const array ALLOWED_ACTIONS = ['status', 'start', 'stop'];

	private const array ALLOWED_RUNTIMES = ['node', 'bun'];

	private const array ALLOWED_BUNDLE_EXTENSIONS = ['js', 'mjs', 'cjs'];

	private function wire(): ProcessWire
	{
		return \ProcessWire\wire();
	}

	protected function configure(): void
	{
		$this
			->setName('inertia:ssr')
			->setDescription('Check health, start, or stop the Inertia.js v3 Server-Side Rendering (SSR) server.')
			->addArgument('action', InputArgument::OPTIONAL, 'Action to perform: status, start, or stop', 'status')
			->addOption('runtime', 'r', InputOption::VALUE_REQUIRED, 'JavaScript runtime binary: node or bun', 'node')
			->addOption('bundle', 'b', InputOption::VALUE_REQUIRED, 'Path to the compiled SSR bundle inside site/ (.js, .mjs, or .cjs)')
			->addOption('url', 'u', InputOption::VALUE_REQUIRED, 'Override SSR server URL (must pass loopback/allowlist policy)')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview planned SSR action without spawning or stopping processes')
			->addOption('force', 'f', InputOption::VALUE_NONE, 'Skip confirmation prompt for stop in non-interactive or --json mode')
			->addOption('json', null, InputOption::VALUE_NONE, 'Output results as structured JSON');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		Prompt::setOutput($output);

		$asJson = (bool) $input->getOption('json');
		$dryRun = (bool) $input->getOption('dry-run');
		$force = (bool) $input->getOption('force');
		$action = strtolower(trim((string) ($input->getArgument('action') ?? 'status')));

		if (!in_array($action, self::ALLOWED_ACTIONS, true)) {
			return $this->failCommand(
				$output,
				$asJson,
				'INVALID_ACTION',
				"Unsupported action '{$action}'. Allowed actions: status, start, stop."
			);
		}

		$wire = $this->wire();
		$inertia = Inertia::instance($wire);

		$rawUrlOpt = $input->getOption('url');
		$configuredUrl = is_string($rawUrlOpt) && trim($rawUrlOpt) !== ''
			? trim($rawUrlOpt)
			: (string) $inertia->ssrUrl;
		$ssrUrl = HttpGateway::normalizeUrl($configuredUrl);

		$gateway = new HttpGateway($ssrUrl, (float) $inertia->ssrTimeout, true);
		$wire->wire($gateway);

		if (!$gateway->isSafeSsrUrl($ssrUrl)) {
			return $this->failCommand(
				$output,
				$asJson,
				'INVALID_SSR_URL',
				'SSR server URL violates loopback/allowlist policy.'
			);
		}

		$bundleOpt = $input->getOption('bundle');
		$explicitBundle = is_string($bundleOpt) && trim($bundleOpt) !== '' ? trim($bundleOpt) : null;

		if ($action === 'status') {
			return $this->handleStatus($output, $wire, $inertia, $gateway, $explicitBundle, $asJson);
		}

		if ((bool) $wire->config->demo) {
			return $this->failCommand($output, $asJson, 'DEMO_MODE', 'SSR process management is disabled in demo mode.');
		}

		if ($action === 'start') {
			$runtime = strtolower(trim((string) ($input->getOption('runtime') ?? 'node')));

			return $this->handleStart($output, $wire, $gateway, $runtime, $explicitBundle, $dryRun, $asJson);
		}

		return $this->handleStop($input, $output, $wire, $gateway, $dryRun, $force, $asJson);
	}

	private function handleStatus(
		OutputInterface $output,
		ProcessWire $wire,
		Inertia $inertia,
		HttpGateway $gateway,
		?string $explicitBundle,
		bool $asJson
	): int {
		$health = $gateway->checkHealth();
		$bundle = $explicitBundle !== null
			? $this->resolveValidatedBundlePath($wire, $explicitBundle)
			: $this->detectDefaultBundlePath($wire);

		$payload = [
			'action' => 'status',
			'running' => $health['ok'],
			'ssrEnabled' => (bool) $inertia->ssrEnabled,
			'url' => $gateway->getUrl(),
			'healthUrl' => $health['url'],
			'httpStatus' => $health['status'],
			'bundle' => $bundle,
			'error' => $health['error'],
		];

		if ($asJson) {
			return $this->outputJsonSuccess($output, $payload);
		}

		if ($health['ok']) {
			info("Inertia SSR server is running at {$health['url']} (HTTP {$health['status']}).");
		} else {
			warning("Inertia SSR server is not reachable at {$health['url']} (" . ($health['error'] ?? 'offline') . ').');
		}

		return Command::SUCCESS;
	}

	private function handleStart(
		OutputInterface $output,
		ProcessWire $wire,
		HttpGateway $gateway,
		string $runtime,
		?string $explicitBundle,
		bool $dryRun,
		bool $asJson
	): int {
		if (!in_array($runtime, self::ALLOWED_RUNTIMES, true)) {
			return $this->failCommand(
				$output,
				$asJson,
				'INVALID_RUNTIME',
				"Unsupported runtime '{$runtime}'. Allowed runtimes: node, bun."
			);
		}

		$bundle = $explicitBundle !== null
			? $this->resolveValidatedBundlePath($wire, $explicitBundle)
			: $this->detectDefaultBundlePath($wire);

		if ($bundle === null) {
			return $this->failCommand(
				$output,
				$asJson,
				'INVALID_BUNDLE',
				'SSR bundle not found or outside site/ confinement. Pass a non-symlinked .js, .mjs, or .cjs path inside site/.'
			);
		}

		if ($dryRun) {
			$payload = [
				'action' => 'start',
				'status' => 'would_start',
				'dryRun' => true,
				'runtime' => $runtime,
				'bundle' => $bundle,
				'url' => $gateway->getUrl(),
			];

			if ($asJson) {
				return $this->outputJsonSuccess($output, $payload);
			}

			info("Dry-run preview: would start Inertia SSR server via '{$runtime}' with bundle {$bundle}.");

			return Command::SUCCESS;
		}

		$descriptors = [
			0 => ['file', '/dev/null', 'r'],
			1 => ['file', '/dev/null', 'w'],
			2 => ['file', '/dev/null', 'w'],
		];

		$proc = @proc_open([$runtime, $bundle], $descriptors, $pipes, dirname($bundle));
		if (!is_resource($proc)) {
			return $this->failCommand(
				$output,
				$asJson,
				'SSR_START_FAILED',
				"Failed to spawn '{$runtime}' for SSR bundle {$bundle}."
			);
		}

		$status = proc_get_status($proc);
		$pid = $status['pid'];
		$cacheDir = rtrim((string) $wire->config->paths->cache, '/\\');
		if ($pid > 1 && $cacheDir !== '' && is_dir($cacheDir)) {
			$wire->files->filePutContents($cacheDir . '/inertia-ssr.pid', (string) $pid, LOCK_EX);
		}

		$payload = [
			'action' => 'start',
			'status' => 'started',
			'dryRun' => false,
			'runtime' => $runtime,
			'bundle' => $bundle,
			'pid' => $pid,
			'url' => $gateway->getUrl(),
		];

		if ($asJson) {
			return $this->outputJsonSuccess($output, $payload);
		}

		info("Started Inertia SSR server (PID {$pid}) using {$runtime} {$bundle}.");

		return Command::SUCCESS;
	}

	private function handleStop(
		InputInterface $input,
		OutputInterface $output,
		ProcessWire $wire,
		HttpGateway $gateway,
		bool $dryRun,
		bool $force,
		bool $asJson
	): int {
		if (!$dryRun && !$force) {
			if (!$this->canPrompt($input, $asJson, $force)) {
				return $this->failCommand(
					$output,
					$asJson,
					'CONFIRMATION_REQUIRED',
					'Use --force when stopping the SSR server non-interactively or with --json.'
				);
			}
			if (!confirm("Stop the Inertia SSR server at {$gateway->getUrl()}?", default: false)) {
				return Command::SUCCESS;
			}
		}

		$shutdownUrl = HttpGateway::endpointUrl($gateway->getUrl(), 'shutdown');
		if ($dryRun) {
			$payload = [
				'action' => 'stop',
				'status' => 'would_stop',
				'dryRun' => true,
				'url' => $shutdownUrl,
			];

			if ($asJson) {
				return $this->outputJsonSuccess($output, $payload);
			}

			info("Dry-run preview: would request SSR shutdown at {$shutdownUrl}.");

			return Command::SUCCESS;
		}

		$result = $gateway->shutdown();
		$cacheDir = rtrim((string) $wire->config->paths->cache, '/\\');
		$pidFile = $cacheDir !== '' ? $cacheDir . '/inertia-ssr.pid' : '';
		if ($pidFile !== '' && !is_link($pidFile) && is_file($pidFile)) {
			$wire->files->unlink($pidFile, $cacheDir);
		}

		$payload = [
			'action' => 'stop',
			'stopped' => $result['ok'],
			'dryRun' => false,
			'url' => $result['url'],
			'httpStatus' => $result['status'],
			'error' => $result['error'],
		];

		if ($asJson) {
			return $this->outputJsonSuccess($output, $payload);
		}

		if ($result['ok']) {
			info("Inertia SSR server stopped cleanly via {$result['url']}.");
		} else {
			warning("Inertia SSR shutdown request did not succeed (" . ($result['error'] ?? 'offline') . ').');
		}

		return Command::SUCCESS;
	}

	private function detectDefaultBundlePath(ProcessWire $wire): ?string
	{
		$templatesPath = rtrim((string) $wire->config->paths->templates, '/\\');
		if ($templatesPath === '') {
			return null;
		}

		$candidates = [
			$templatesPath . '/build/ssr/ssr.mjs',
			$templatesPath . '/build/ssr/ssr.js',
			$templatesPath . '/build/ssr/ssr.cjs',
			$templatesPath . '/ssr/ssr.mjs',
			$templatesPath . '/ssr/ssr.js',
			$templatesPath . '/ssr/ssr.cjs',
		];

		foreach ($candidates as $candidate) {
			$validated = $this->resolveValidatedBundlePath($wire, $candidate);
			if ($validated !== null) {
				return $validated;
			}
		}

		return null;
	}

	private function resolveValidatedBundlePath(ProcessWire $wire, string $rawPath): ?string
	{
		$trimmed = trim($rawPath);
		if ($trimmed === '' || str_contains($trimmed, "\0")) {
			return null;
		}

		$sitePath = rtrim((string) $wire->config->paths->site, '/\\');
		$realSite = $sitePath !== '' && is_dir($sitePath) ? realpath($sitePath) : false;
		if (!is_string($realSite)) {
			return null;
		}

		$candidate = str_starts_with($trimmed, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $trimmed) === 1
			? $trimmed
			: $sitePath . '/' . ltrim($trimmed, '/\\');

		if (is_link($candidate) || !is_file($candidate)) {
			return null;
		}

		$realCandidate = realpath($candidate);
		if (!is_string($realCandidate) || !str_starts_with($realCandidate, rtrim($realSite, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
			return null;
		}

		$ext = strtolower(pathinfo($realCandidate, PATHINFO_EXTENSION));
		if (!in_array($ext, self::ALLOWED_BUNDLE_EXTENSIONS, true)) {
			return null;
		}

		return $realCandidate;
	}
}
