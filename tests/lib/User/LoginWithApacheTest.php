<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\User;

use OC\Authentication\Token\IProvider;
use OC\User\Session;
use OCP\Authentication\IApacheBackend;
use OCP\Authentication\Token\IToken;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\User\Events\BeforeUserLoggedInEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class LoginWithApacheTest extends TestCase {
	private ISession&MockObject $session;
	private IUserManager&MockObject $userManager;
	private Session&MockObject $userSession;
	private IEventDispatcher&MockObject $eventDispatcher;
	private IRequest&MockObject $request;
	private IProvider&MockObject $tokenProvider;
	private IApacheBackend&MockObject $backend;

	protected function setUp(): void {
		parent::setUp();

		$this->session = $this->createMock(ISession::class);
		$this->session->method('get')->willReturn(null);

		$this->userManager = $this->createMock(IUserManager::class);
		$this->userSession = $this->createMock(Session::class);
		$this->userSession->method('isIncognitoMode')->willReturn(false);
		$this->userSession->method('getSession')->willReturn($this->session);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->request = $this->createMock(IRequest::class);
		$this->tokenProvider = $this->createMock(IProvider::class);
		$this->backend = $this->createMock(IApacheBackend::class);

		$this->overwriteService(ISession::class, $this->session);
		$this->overwriteService(IUserManager::class, $this->userManager);
		$this->overwriteService(IUserSession::class, $this->userSession);
		$this->overwriteService(IEventDispatcher::class, $this->eventDispatcher);
		$this->overwriteService(IRequest::class, $this->request);
		$this->overwriteService(IProvider::class, $this->tokenProvider);
	}

	public function testSessionTokenOwnerIsTheCanonicalUid(): void {
		// An external backend (e.g. SAML) may report a differently cased uid
		// than the canonical account uid; the session token must be owned by
		// the account uid or the strict uid check fails on later requests.
		$account = $this->createMock(IUser::class);
		$account->method('getUID')->willReturn('john.doe');
		$account->method('isEnabled')->willReturn(true);

		$this->backend->method('getCurrentUserId')->willReturn('John.Doe');
		$this->userManager->method('get')->with('John.Doe')->willReturn($account);

		$this->userSession->expects($this->once())
			->method('setUser')
			->with($account);
		$this->userSession->expects($this->once())
			->method('getUser')
			->willReturn($account);

		$this->userSession->expects($this->once())
			->method('createSessionToken')
			->with(
				$this->request,
				'john.doe',
				'John.Doe',
				null,
				IToken::REMEMBER,
			);
		$this->userSession->expects($this->once())
			->method('completeLogin')
			->with($account, ['loginName' => 'John.Doe', 'password' => ''], false);
		$this->userSession->expects($this->once())
			->method('createRememberMeToken')
			->with($account);
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->isInstanceOf(BeforeUserLoggedInEvent::class));

		$token = $this->createMock(IToken::class);
		$this->session->method('getId')->willReturn('session-id');
		$this->tokenProvider->method('getToken')->with('session-id')->willReturn($token);
		$token->expects($this->once())->method('setScope')->with([
			IToken::SCOPE_SKIP_PASSWORD_VALIDATION => true,
			IToken::SCOPE_FILESYSTEM => true,
		]);
		$this->tokenProvider->expects($this->once())->method('updateToken')->with($token);

		$this->assertTrue(\OC_User::loginWithApache($this->backend));
	}

	public function testReturnsFalseWithoutBackendUser(): void {
		$this->backend->method('getCurrentUserId')->willReturn('');
		$this->userSession->expects($this->never())->method('createSessionToken');

		$this->assertFalse(\OC_User::loginWithApache($this->backend));
	}
}
