<?php
declare(strict_types=1);

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Context;
use Bitrix\Main\EventManager;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;
use Chestnov\YaDiskBackup\Agent;
use Chestnov\YaDiskBackup\Backups;
use Chestnov\YaDiskBackup\DownloadFiles;
use Chestnov\YaDiskBackup\DownloadState;
use Chestnov\YaDiskBackup\Journal;
use Chestnov\YaDiskBackup\Settings;

Loc::loadMessages(__FILE__);

// Штатная точка установки локального модуля в административном разделе.
class chestnov_yadiskbackup extends CModule
{
    public $MODULE_ID = 'chestnov.yadiskbackup';

    public function __construct()
    {
        require __DIR__ . '/version.php';
        $this->MODULE_VERSION = $arModuleVersion['VERSION'];
        $this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'];
        $this->MODULE_NAME = Loc::getMessage('CHESTNOV_YADISK_NAME');
        $this->MODULE_DESCRIPTION = Loc::getMessage('CHESTNOV_YADISK_DESCRIPTION');
        $this->PARTNER_NAME = Loc::getMessage('CHESTNOV_YADISK_PARTNER');
        $this->PARTNER_URI = 'https://github.com/grawe2';
    }

    public function DoInstall(): void
    {
        if (!$GLOBALS['USER']->IsAdmin()) {
            return;
        }
        if (PHP_VERSION_ID < 80200) {
            $this->showError(Loc::getMessage('CHESTNOV_YADISK_PHP_VERSION', ['#VERSION#' => PHP_VERSION]));
            return;
        }
        if (PHP_INT_SIZE < 8 || !extension_loaded('curl') || !extension_loaded('openssl')) {
            $this->showError(Loc::getMessage('CHESTNOV_YADISK_PHP_RUNTIME'));
            return;
        }
        ModuleManager::registerModule($this->MODULE_ID);
        try {
            Loader::includeModule($this->MODULE_ID);
            Agent::schedule((int)Settings::read()['interval'] * 60, active: false);
            foreach ($this->events() as $event => $method) {
                EventManager::getInstance()->registerEventHandlerCompatible('main', $event, $this->MODULE_ID, Backups::class, $method);
            }
        } catch (Throwable $e) {
            $this->unregister();
            $this->showError(Loc::getMessage('CHESTNOV_YADISK_REGISTRATION_ERROR'));
        }
    }

    private function showError(string $message): void
    {
        $application = $GLOBALS['APPLICATION'];
        $application->ThrowException($message);
        // IncludeAdminFile завершает запрос до редиректа Marketplace с result=OK.
        $application->IncludeAdminFile($this->MODULE_NAME, __DIR__ . '/warning.php');
    }

    public function DoUninstall(): void
    {
        if (!$GLOBALS['USER']->IsAdmin()) {
            return;
        }
        $request = Context::getCurrent()->getRequest();
        if (!$request->isPost() || $request->getPost('step') !== '2' || $request->getPost('chestnov_uninstall') !== 'Y' || !check_bitrix_sessid()) {
            $GLOBALS['APPLICATION']->IncludeAdminFile(
                Loc::getMessage('CHESTNOV_YADISK_UNINSTALL_TITLE'),
                __DIR__ . '/uninstall.php'
            );
            return;
        }
        try {
            Loader::includeModule($this->MODULE_ID);
            $removed = $this->removeModule($request->getPost('delete_settings') === 'Y', $request->getPost('delete_journal') === 'Y');
        } catch (Throwable $e) {
            $this->showError(Loc::getMessage('CHESTNOV_YADISK_UNINSTALL_ERROR'));
            return;
        }
        if (!$removed) {
            $this->showError(Loc::getMessage('CHESTNOV_YADISK_UNINSTALL_BUSY'));
        }
    }

    private function removeModule(bool $deleteSettings, bool $deleteJournal): bool
    {
        $db = Application::getConnection();
        $locked = [];
        try {
            foreach ([DownloadState::LOCK, $this->MODULE_ID] as $lock) {
                if (!$db->lock($lock, 0)) {
                    return false;
                }
                $locked[] = $lock;
            }
            $keep = [];
            if (!$deleteSettings) {
                foreach (['settings', 'owner'] as $key) {
                    $keep[$key] = Option::get($this->MODULE_ID, $key, '');
                }
            }
            $pending = DownloadState::pending();
            if ($pending) {
                (new DownloadFiles(Backups::directory()))->cancel($pending['id']);
            }
            $db->startTransaction();
            try {
                if ($deleteJournal) {
                    Journal::clear();
                }
                $this->unregister();
                Option::delete($this->MODULE_ID);
                foreach ($keep as $key => $value) {
                    if ($value !== '') {
                        Option::set($this->MODULE_ID, $key, $value);
                    }
                }
                $db->commitTransaction();
            } catch (Throwable $e) {
                $db->rollbackTransaction();
                throw $e;
            }
            return true;
        } finally {
            foreach (array_reverse($locked) as $lock) {
                $db->unlock($lock);
            }
        }
    }

    private function unregister(): void
    {
        foreach ($this->events() as $event => $method) {
            EventManager::getInstance()->unRegisterEventHandler('main', $event, $this->MODULE_ID, Backups::class, $method);
        }
        CAgent::RemoveModuleAgents($this->MODULE_ID);
        ModuleManager::unRegisterModule($this->MODULE_ID);
    }

    private function events(): array
    {
        return ['OnAutoBackupSuccess' => 'recordSuccess', 'OnPageStart' => 'watchManualBackup'];
    }
}
