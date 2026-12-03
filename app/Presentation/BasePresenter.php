<?php

declare(strict_types=1);

namespace App\Presentation;

use Nette\Application\UI\Presenter;
use App\Model\SkautisAuthManager;
use Nette\DI\Attributes\Inject;

abstract class BasePresenter extends Presenter
{
	#[Inject]
	public SkautisAuthManager $baseAuthManager;

	protected function startup(): void
	{
		parent::startup();

		$debugParam = $this->getHttpRequest()->getQuery('debug_roles');
		if ($debugParam === '1') {
			$this->getHttpResponse()->setCookie('skautis_debug_roles', '1', '1 day', '/', null, null, true, 'Lax');
		} elseif ($debugParam === '0') {
			$this->getHttpResponse()->deleteCookie('skautis_debug_roles', '/');
			$this->flashMessage('Testovací režim rolí byl vypnut.', 'info');
			$this->redirect('this', ['debug_roles' => null]);
		}

		if ($this->baseAuthManager->isLoggedIn()) {
			$this->baseAuthManager->keepAlive();
			if ($this->baseAuthManager->hasSessionJustExpired()) {
				$this->flashMessage('Vaše přihlášení do SkautISu vypršelo. Přihlaste se prosím znovu.', 'warning');
				if (!$this->isLinkCurrent('Home:default') && !$this->isLinkCurrent('Sign:*')) {
					$this->redirect('Sign:in', ['backlink' => $this->storeRequest()]);
				}
			}
			$this->baseAuthManager->ensureAllowedRole();
		}
	}

	protected function beforeRender(): void
	{
		parent::beforeRender();
		$isLoggedIn = $this->baseAuthManager->isLoggedIn();
		$this->template->isLoggedIn = $isLoggedIn;
		$this->template->userData = $isLoggedIn ? $this->baseAuthManager->getUserData() : null;
		$this->template->userRoles = $isLoggedIn ? $this->baseAuthManager->getAllUserRoles() : [];
		$this->template->isSuperAdmin = $isLoggedIn ? $this->baseAuthManager->isSuperAdmin() : false;
		$this->template->isTest = $this->baseAuthManager->isTest();
	}

	public function handleSwitchRole(int $roleId): void
	{
		if ($this->baseAuthManager->switchRole($roleId)) {
			$userData = $this->baseAuthManager->getUserData();
			$unitInfo = !empty($userData['unitName']) ? " ({$userData['unitName']})" : '';
			$this->flashMessage("Aktivní role byla úspěšně změněna na: {$userData['roleName']}{$unitInfo}", 'success');
		} else {
			$this->flashMessage('Změnu role se nepodařilo provést.', 'danger');
		}

		$this->redirect('this');
	}
}
