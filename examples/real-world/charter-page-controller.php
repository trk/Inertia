<?php declare(strict_types=1);

namespace ProcessWire;

/**
 * Aegean Voyages — Fleet Search Template Controller (site/templates/fleet.php).
 *
 * Demonstrates Inertia::render(), deferred props for slow pricing summaries,
 * merge props for infinite-scroll yacht cards, and safe selector sanitization.
 */
$inertia = $modules->get('Inertia');
$region = $sanitizer->selectorValue($input->get->text('region'));
$pageNum = max(1, (int) $input->get->int('page'));

$selector = 'template=yacht, limit=12, sort=title';
if ($region !== '') {
	$selector .= ", home_port.name={$region}";
}

$yachts = $pages->find($selector);

echo $inertia->render('Fleet/Search', [
	'filters' => [
		'region' => $input->get->text('region'),
		'page' => $pageNum,
	],
	'yachts' => $inertia->merge(fn (): array => $yachts->each(static fn (Page $p): array => [
		'id' => $p->id,
		'title' => (string) $p->title,
		'url' => $p->url,
		'cabins' => (int) $p->get('cabins'),
		'weeklyEur' => (string) $p->get('weekly_rate_eur'),
	])),
	'seasonalSummary' => $inertia->defer(fn (): array => [
		'availableCount' => $pages->count('template=yacht, status=published'),
		'basePort' => 'Gocek Marina',
	]),
]);
