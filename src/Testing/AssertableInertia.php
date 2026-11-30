<?php

declare(strict_types=1);

namespace Totoglu\Inertia\Testing;

use AssertionError;
use Closure;
use JsonException;
use Totoglu\Inertia\PageResponse;

/**
 * Fluent assertion helper for inspecting Inertia.js v3 Page Objects, JSON payloads,
 * and hydrated Root View HTML in Pest and PHPUnit test suites.
 */
final class AssertableInertia
{
	/**
	 * @param array<string, mixed> $pageObject
	 * @param array<int|string, mixed> $scope
	 */
	private function __construct(
		private readonly array $pageObject,
		private readonly array $scope,
		private readonly string $scopePath = ''
	) {
	}

	/**
	 * Create an `AssertableInertia` instance from a `PageResponse`.
	 */
	public static function fromResponse(PageResponse $response): self
	{
		return self::fromPageObject($response->toPageObject());
	}

	/**
	 * Create an `AssertableInertia` instance from an assembled Inertia Page Object array.
	 *
	 * @param array<string, mixed> $pageObject
	 */
	public static function fromPageObject(array $pageObject): self
	{
		$props = isset($pageObject['props']) && is_array($pageObject['props'])
			? $pageObject['props']
			: [];

		return new self($pageObject, $props);
	}

	/**
	 * Decode a JSON Inertia response string into an `AssertableInertia` instance.
	 */
	public static function fromJson(string $json): self
	{
		try {
			$decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw new AssertionError('Failed to decode Inertia JSON payload: ' . $e->getMessage(), 0, $e);
		}

		if (!is_array($decoded)) {
			throw new AssertionError('Expected Inertia JSON payload to decode to an object.');
		}

		/** @var array<string, mixed> $decoded */
		return self::fromPageObject($decoded);
	}

	/**
	 * Extract the `<script type="application/json" data-page="...">` hydration payload
	 * from an initial full-page Inertia HTML response.
	 */
	public static function fromHtml(string $html): self
	{
		$openPattern = '/<script\b(?=[^>]*\btype=(["\'])application\/json\1)(?=[^>]*\bdata-page=(["\'])[^"\']*\2)[^>]*>/i';
		if (preg_match($openPattern, $html, $match, PREG_OFFSET_CAPTURE) !== 1) {
			throw new AssertionError('Inertia Root View HTML does not contain a <script type="application/json" data-page="..."> element.');
		}

		$contentStart = $match[0][1] + strlen($match[0][0]);
		$searchPos = $contentStart;
		while (($closePos = stripos($html, '</script>', $searchPos)) !== false) {
			$candidateJson = trim(substr($html, $contentStart, $closePos - $contentStart));
			if ($candidateJson !== '' && json_validate($candidateJson, 64)) {
				return self::fromJson($candidateJson);
			}
			$searchPos = $closePos + 9;
		}

		throw new AssertionError('Failed to locate a valid closing </script> tag for the Inertia data-page payload.');
	}

	public function component(string $expected): self
	{
		$actual = (string) ($this->pageObject['component'] ?? '');
		if ($actual !== $expected) {
			throw new AssertionError("Expected Inertia component '{$expected}', got '{$actual}'.");
		}

		return $this;
	}

	public function url(string $expected): self
	{
		$actual = (string) ($this->pageObject['url'] ?? '');
		if ($actual !== $expected) {
			throw new AssertionError("Expected Inertia url '{$expected}', got '{$actual}'.");
		}

		return $this;
	}

	public function version(string $expected): self
	{
		$actual = (string) ($this->pageObject['version'] ?? '');
		if ($actual !== $expected) {
			throw new AssertionError("Expected Inertia version '{$expected}', got '{$actual}'.");
		}

		return $this;
	}

	/**
	 * Assert that a prop exists at `$key` (supports dot-notation).
	 * Optionally assert an array item count (`int`) or run nested scoped assertions (`callable`).
	 *
	 * @param int|callable(self): void|null $lengthOrCallback
	 */
	public function has(string $key, int|callable|null $lengthOrCallback = null): self
	{
		[$found, $value] = $this->resolvePath($this->scope, $key);
		$displayPath = $this->qualifyPath($key);
		if (!$found) {
			throw new AssertionError("Inertia prop '{$displayPath}' does not exist.");
		}

		if (is_int($lengthOrCallback)) {
			if (!is_array($value)) {
				throw new AssertionError("Inertia prop '{$displayPath}' is not an array and cannot match count {$lengthOrCallback}.");
			}
			$actualCount = count($value);
			if ($actualCount !== $lengthOrCallback) {
				throw new AssertionError("Expected Inertia prop '{$displayPath}' to have {$lengthOrCallback} items, got {$actualCount}.");
			}
		} elseif (is_callable($lengthOrCallback)) {
			if (!is_array($value)) {
				throw new AssertionError("Inertia prop '{$displayPath}' must be an array to run nested assertions.");
			}
			$scoped = new self($this->pageObject, $value, $displayPath);
			$lengthOrCallback($scoped);
		}

		return $this;
	}

	public function missing(string $key): self
	{
		[$found] = $this->resolvePath($this->scope, $key);
		if ($found) {
			$displayPath = $this->qualifyPath($key);
			throw new AssertionError("Expected Inertia prop '{$displayPath}' to be missing, but it exists.");
		}

		return $this;
	}

	/**
	 * Assert that the prop at `$key` equals `$expected` (strict comparison) or satisfies a predicate `Closure`.
	 */
	public function where(string $key, mixed $expected): self
	{
		[$found, $actual] = $this->resolvePath($this->scope, $key);
		$displayPath = $this->qualifyPath($key);
		if (!$found) {
			throw new AssertionError("Inertia prop '{$displayPath}' does not exist.");
		}

		if ($expected instanceof Closure) {
			if (!(bool) $expected($actual)) {
				throw new AssertionError("Inertia prop '{$displayPath}' did not satisfy the expected predicate.");
			}

			return $this;
		}

		if ($actual !== $expected) {
			$expectedStr = var_export($expected, true);
			$actualStr = var_export($actual, true);
			throw new AssertionError("Expected Inertia prop '{$displayPath}' to equal {$expectedStr}, got {$actualStr}.");
		}

		return $this;
	}

	public function whereType(string $key, string $expectedType): self
	{
		[$found, $actual] = $this->resolvePath($this->scope, $key);
		$displayPath = $this->qualifyPath($key);
		if (!$found) {
			throw new AssertionError("Inertia prop '{$displayPath}' does not exist.");
		}

		$normalizedExpected = match (strtolower(trim($expectedType))) {
			'int', 'integer' => 'integer',
			'float', 'double' => 'double',
			'bool', 'boolean' => 'boolean',
			'null' => 'NULL',
			default => strtolower(trim($expectedType)),
		};

		$actualType = gettype($actual);
		if ($actualType !== $normalizedExpected) {
			throw new AssertionError("Expected Inertia prop '{$displayPath}' to be of type '{$normalizedExpected}', got '{$actualType}'.");
		}

		return $this;
	}

	public function hasFlash(string $key, mixed $expected = null): self
	{
		$flash = $this->normalizeFlash();
		[$found, $actual] = $this->resolvePath($flash, $key);
		if (!$found) {
			throw new AssertionError("Inertia flash key '{$key}' does not exist.");
		}

		if (func_num_args() >= 2) {
			if ($expected instanceof Closure) {
				if (!(bool) $expected($actual)) {
					throw new AssertionError("Inertia flash key '{$key}' did not satisfy the expected predicate.");
				}
			} elseif ($actual !== $expected) {
				$expectedStr = var_export($expected, true);
				$actualStr = var_export($actual, true);
				throw new AssertionError("Expected Inertia flash key '{$key}' to equal {$expectedStr}, got {$actualStr}.");
			}
		}

		return $this;
	}

	/**
	 * @param string|list<string>|null $keys
	 */
	public function hasErrors(string|array|null $keys = null, ?string $bag = null): self
	{
		$errors = $this->resolveErrorMap($bag);
		if ($errors === []) {
			$bagLabel = $bag !== null ? " in bag '{$bag}'" : '';
			throw new AssertionError("Expected Inertia validation errors{$bagLabel}, but none were present.");
		}

		if ($keys !== null) {
			$expectedKeys = is_array($keys) ? $keys : [$keys];
			foreach ($expectedKeys as $errorKey) {
				if (!array_key_exists($errorKey, $errors)) {
					$bagLabel = $bag !== null ? " in bag '{$bag}'" : '';
					throw new AssertionError("Expected Inertia validation error '{$errorKey}'{$bagLabel}, but it was missing.");
				}
			}
		}

		return $this;
	}

	public function hasNoErrors(?string $bag = null): self
	{
		$errors = $this->resolveErrorMap($bag);
		if ($errors !== []) {
			$bagLabel = $bag !== null ? " in bag '{$bag}'" : '';
			$foundKeys = implode(', ', array_map('strval', array_keys($errors)));
			throw new AssertionError("Expected no Inertia validation errors{$bagLabel}, found: {$foundKeys}.");
		}

		return $this;
	}

	public function hasDeferred(string $prop, ?string $group = null): self
	{
		$deferred = isset($this->pageObject['deferredProps']) && is_array($this->pageObject['deferredProps'])
			? $this->pageObject['deferredProps']
			: [];

		if ($group !== null) {
			$groupItems = isset($deferred[$group]) && is_array($deferred[$group]) ? $deferred[$group] : [];
			if (!in_array($prop, $groupItems, true)) {
				throw new AssertionError("Expected deferred prop '{$prop}' in group '{$group}'.");
			}

			return $this;
		}

		foreach ($deferred as $groupItems) {
			if (is_array($groupItems) && in_array($prop, $groupItems, true)) {
				return $this;
			}
		}

		throw new AssertionError("Expected deferred prop '{$prop}' in deferredProps metadata.");
	}

	public function hasOnce(string $key): self
	{
		$once = isset($this->pageObject['onceProps']) && is_array($this->pageObject['onceProps'])
			? $this->pageObject['onceProps']
			: [];

		if (!array_key_exists($key, $once)) {
			throw new AssertionError("Expected once prop '{$key}' in onceProps metadata.");
		}

		return $this;
	}

	public function hasScroll(string $prop): self
	{
		$scroll = isset($this->pageObject['scrollProps']) && is_array($this->pageObject['scrollProps'])
			? $this->pageObject['scrollProps']
			: [];

		if (!array_key_exists($prop, $scroll)) {
			throw new AssertionError("Expected scroll prop '{$prop}' in scrollProps metadata.");
		}

		return $this;
	}

	public function hasShared(string $key): self
	{
		$shared = isset($this->pageObject['sharedProps']) && is_array($this->pageObject['sharedProps'])
			? $this->pageObject['sharedProps']
			: [];

		if (!in_array($key, $shared, true)) {
			throw new AssertionError("Expected shared prop '{$key}' in sharedProps metadata.");
		}

		return $this;
	}

	public function encryptsHistory(bool $expected = true): self
	{
		$actual = (bool) ($this->pageObject['encryptHistory'] ?? false);
		if ($actual !== $expected) {
			throw new AssertionError('Expected encryptHistory to be ' . ($expected ? 'true' : 'false') . '.');
		}

		return $this;
	}

	public function clearsHistory(bool $expected = true): self
	{
		$actual = (bool) ($this->pageObject['clearHistory'] ?? false);
		if ($actual !== $expected) {
			throw new AssertionError('Expected clearHistory to be ' . ($expected ? 'true' : 'false') . '.');
		}

		return $this;
	}

	public function preservesFragment(bool $expected = true): self
	{
		$actual = (bool) ($this->pageObject['preserveFragment'] ?? false);
		if ($actual !== $expected) {
			throw new AssertionError('Expected preserveFragment to be ' . ($expected ? 'true' : 'false') . '.');
		}

		return $this;
	}

	/**
	 * Expressive no-op terminator for scoped prop assertions.
	 */
	public function etc(): self
	{
		return $this;
	}

	/**
	 * Return the full Page Object array (or current scoped array when inside a nested `has()` callback).
	 *
	 * @return array<int|string, mixed>
	 */
	public function toArray(): array
	{
		return $this->scopePath === '' ? $this->pageObject : $this->scope;
	}

	/**
	 * @return array<int|string, mixed>
	 */
	private function normalizeFlash(): array
	{
		$raw = $this->pageObject['flash'] ?? [];
		if (is_array($raw)) {
			return $raw;
		}
		if (is_object($raw)) {
			return get_object_vars($raw);
		}

		return [];
	}

	/**
	 * @return array<int|string, mixed>
	 */
	private function resolveErrorMap(?string $bag): array
	{
		$props = isset($this->pageObject['props']) && is_array($this->pageObject['props'])
			? $this->pageObject['props']
			: [];
		$rawErrors = $props['errors'] ?? [];
		$errors = is_array($rawErrors) ? $rawErrors : (is_object($rawErrors) ? get_object_vars($rawErrors) : []);

		if ($bag !== null && $bag !== '') {
			$scoped = $errors[$bag] ?? [];

			return is_array($scoped) ? $scoped : (is_object($scoped) ? get_object_vars($scoped) : []);
		}

		return $errors;
	}

	/**
	 * @param array<int|string, mixed> $source
	 * @return array{0: bool, 1: mixed}
	 */
	private function resolvePath(array $source, string $key): array
	{
		if (array_key_exists($key, $source)) {
			return [true, $source[$key]];
		}

		if (!str_contains($key, '.')) {
			return [false, null];
		}

		$cursor = $source;
		foreach (explode('.', $key) as $segment) {
			if (is_array($cursor) && array_key_exists($segment, $cursor)) {
				$cursor = $cursor[$segment];
				continue;
			}
			if (is_object($cursor)) {
				$vars = get_object_vars($cursor);
				if (array_key_exists($segment, $vars)) {
					$cursor = $vars[$segment];
					continue;
				}
			}

			return [false, null];
		}

		return [true, $cursor];
	}

	private function qualifyPath(string $key): string
	{
		return $this->scopePath !== '' ? $this->scopePath . '.' . $key : $key;
	}
}
