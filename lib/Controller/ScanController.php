<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Controller;

use OCA\DupFinderPlus\Db\ScanMapper;
use OCA\DupFinderPlus\Service\AuditService;
use OCA\DupFinderPlus\Service\ScanRunner;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

class ScanController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private ScanMapper $scanMapper,
		private ScanRunner $scanRunner,
		private AuditService $auditService,
		private IUserSession $userSession,
	) {
		parent::__construct($appName, $request);
	}

	public function start(): JSONResponse {
		$scope = (string)$this->request->getParam('scope', 'all');
		$userId = $this->request->getParam('userId');
		$userId = is_string($userId) && $userId !== '' ? $userId : null;
		$force = in_array(strtolower((string)$this->request->getParam('force', '0')), ['1', 'true', 'yes'], true);

		$active = $this->scanMapper->findActive();
		if ($active !== []) {
			if (!$force) {
				return new JSONResponse([
					'scan' => $this->scanRunner->serializeScan($active[0]),
					'alreadyRunning' => true,
				]);
			}
			$this->scanMapper->cancelActive();
		}

		try {
			$scan = $this->scanRunner->createScan($scope, $userId, ['force' => $force]);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		$this->auditService->log('scan-started', null, null, null, $this->actor(), [
			'scan' => (int)$scan->getId(),
			'scope' => $scope,
			'user' => $userId,
			'force' => $force,
		]);

		return new JSONResponse(['scan' => $this->scanRunner->serializeScan($scan)]);
	}

	public function status(): JSONResponse {
		$active = array_map(
			fn ($scan) => $this->scanRunner->serializeScan($scan),
			$this->scanMapper->findActive()
		);
		$history = array_map(
			fn ($scan) => $this->scanRunner->serializeScan($scan),
			$this->scanMapper->findLatest(10)
		);
		$current = $active[0] ?? ($history[0] ?? null);

		return new JSONResponse([
			'activeScans' => $active,
			'current' => $current,
			'history' => $history,
			'stats' => $this->scanRunner->stats(),
			'serverTime' => time(),
		]);
	}

	public function cancel(): JSONResponse {
		$id = (int)$this->request->getParam('id', 0);
		if ($id > 0) {
			$this->scanMapper->cancel($id);
		} else {
			$this->scanMapper->cancelActive();
		}
		$this->auditService->log('scan-cancelled', null, null, null, $this->actor(), ['scan' => $id]);
		return new JSONResponse(['cancelled' => true]);
	}

	public function history(): JSONResponse {
		$history = array_map(
			fn ($scan) => $this->scanRunner->serializeScan($scan),
			$this->scanMapper->findLatest(50)
		);
		return new JSONResponse(['history' => $history]);
	}

	public function clear(): JSONResponse {
		$confirm = (string)$this->request->getParam('confirm', '');
		if ($confirm !== 'CLEAR') {
			return new JSONResponse(['error' => 'Type CLEAR to confirm'], Http::STATUS_BAD_REQUEST);
		}
		$this->scanMapper->cancelActive();
		$this->scanRunner->clearIndex();
		$this->auditService->log('index-cleared', null, null, null, $this->actor());
		return new JSONResponse(['cleared' => true, 'stats' => $this->scanRunner->stats()]);
	}

	private function actor(): string {
		$user = $this->userSession->getUser();
		return $user !== null ? $user->getUID() : 'system';
	}
}
