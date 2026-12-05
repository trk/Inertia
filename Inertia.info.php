<?php

declare(strict_types=1);

namespace ProcessWire;

return [
	'title' => __('Inertia', __FILE__),
	'version' => 16,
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
