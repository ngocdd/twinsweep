<?php

declare(strict_types=1);

return [
	'routes' => [
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
		['name' => 'page#preview', 'url' => '/preview/{fileId}', 'verb' => 'GET', 'requirements' => ['fileId' => '\d+']],

		['name' => 'api#stats', 'url' => '/api/stats', 'verb' => 'GET'],
		['name' => 'api#groups', 'url' => '/api/groups', 'verb' => 'GET'],
		['name' => 'api#group', 'url' => '/api/groups/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\d+']],
		['name' => 'api#ignore', 'url' => '/api/groups/{id}/ignore', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
		['name' => 'api#keep', 'url' => '/api/groups/{id}/keep', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
		['name' => 'api#dedupe', 'url' => '/api/groups/{id}/dedupe', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
		['name' => 'api#dedupeBulk', 'url' => '/api/groups/dedupe', 'verb' => 'POST'],
		['name' => 'api#ignoreBulk', 'url' => '/api/groups/ignore', 'verb' => 'POST'],
		['name' => 'api#audit', 'url' => '/api/audit', 'verb' => 'GET'],
		['name' => 'api#users', 'url' => '/api/users', 'verb' => 'GET'],

		['name' => 'scan#start', 'url' => '/api/scan', 'verb' => 'POST'],
		['name' => 'scan#status', 'url' => '/api/scan/status', 'verb' => 'GET'],
		['name' => 'scan#cancel', 'url' => '/api/scan/cancel', 'verb' => 'POST'],
		['name' => 'scan#history', 'url' => '/api/scans', 'verb' => 'GET'],
		['name' => 'scan#clear', 'url' => '/api/index/clear', 'verb' => 'POST'],

		['name' => 'settings#get', 'url' => '/api/settings', 'verb' => 'GET'],
		['name' => 'settings#save', 'url' => '/api/settings', 'verb' => 'POST'],
	],
];
