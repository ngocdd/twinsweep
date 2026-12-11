<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 TwinSweep contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwinSweep\Controller;

use OCA\TwinSweep\Db\FileEntryMapper;
use OCA\TwinSweep\Service\NodeResolver;
use OCA\TwinSweep\Service\SettingsService;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\FileDisplayResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Files\File;
use OCP\IGroupManager;
use OCP\IPreview;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Util;

class PageController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private IGroupManager $groupManager,
		private IUserSession $userSession,
		private SettingsService $settings,
		private FileEntryMapper $fileMapper,
		private NodeResolver $nodeResolver,
		private IPreview $previewManager,
		private IURLGenerator $urlGenerator,
		private IAppManager $appManager,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * @NoCSRFRequired
	 */
	public function index(): Response {
		$user = $this->userSession->getUser();
		if ($user === null || !$this->groupManager->isAdmin($user->getUID())) {
			$response = new TemplateResponse('twinsweep', 'forbidden', [
				'homeUrl' => $this->urlGenerator->linkToDefaultPageUrl(),
			], 'guest');
			$response->setStatus(Http::STATUS_FORBIDDEN);
			return $response;
		}

		Util::addScript('twinsweep', 'twinsweep');
		Util::addStyle('twinsweep', 'twinsweep');

		return new TemplateResponse('twinsweep', 'index', [
			'clientConfig' => array_merge($this->settings->getClientConfig(), [
				'baseUrl' => rtrim($this->urlGenerator->linkToRoute('twinsweep.page.index'), '/'),
				'previewUrl' => $this->urlGenerator->linkToRoute('twinsweep.page.preview', ['fileId' => 0]),
				'userId' => $user->getUID(),
				'version' => $this->appManager->getAppInfo('twinsweep')['version'] ?? '1.0.1',
			]),
			'initialStats' => [],
		], 'user');
	}

	/**
	 * @NoCSRFRequired
	 */
	public function preview(int $fileId): Response {
		$user = $this->userSession->getUser();
		if ($user === null || !$this->groupManager->isAdmin($user->getUID())) {
			return new Response(Http::STATUS_FORBIDDEN);
		}

		$entry = $this->fileMapper->findByFileId($fileId);
		if ($entry === null) {
			return new Response(Http::STATUS_NOT_FOUND);
		}
		$node = $this->nodeResolver->resolve($entry);
		if (!$node instanceof File) {
			return new Response(Http::STATUS_NOT_FOUND);
		}

		try {
			$preview = $this->previewManager->getPreview($node, 240, 240, false, IPreview::MODE_FILL, 'image/png', false);
		} catch (\Throwable) {
			return new Response(Http::STATUS_NOT_FOUND);
		}

		return new FileDisplayResponse(
			$preview,
			Http::STATUS_OK,
			['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=3600']
		);
	}
}
