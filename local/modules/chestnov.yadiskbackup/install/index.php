<?php
declare(strict_types=1);

use Bitrix\Main\Config\Option;
use Bitrix\Main\EventManager;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;
use Chestnov\YaDiskBackup\Agent;
use Chestnov\YaDiskBackup\Backups;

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
            $this->showInstallError(Loc::getMessage('CHESTNOV_YADISK_PHP_VERSION', ['#VERSION#' => PHP_VERSION]));
            return;
        }
        if (PHP_INT_SIZE < 8 || !extension_loaded('curl') || !extension_loaded('openssl')) {
            $this->showInstallError(Loc::getMessage('CHESTNOV_YADISK_PHP_RUNTIME'));
            return;
        }
        ModuleManager::registerModule($this->MODULE_ID);
        try {
            Loader::includeModule($this->MODULE_ID);
            Agent::schedule(3600, active: false);
            foreach ($this->events() as $event => $method) {
                EventManager::getInstance()->registerEventHandlerCompatible('main', $event, $this->MODULE_ID, Backups::class, $method);
            }
        } catch (Throwable $e) {
            $this->DoUninstall();
            $this->showInstallError(Loc::getMessage('CHESTNOV_YADISK_REGISTRATION_ERROR'));
        }
    }

    private function showInstallError(string $message): void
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
        foreach ($this->events() as $event => $method) {
            EventManager::getInstance()->unRegisterEventHandler('main', $event, $this->MODULE_ID, Backups::class, $method);
        }
        CAgent::RemoveModuleAgents($this->MODULE_ID);
        Option::delete($this->MODULE_ID);
        ModuleManager::unRegisterModule($this->MODULE_ID);
    }

    private function events(): array
    {
        return ['OnAutoBackupSuccess' => 'recordSuccess', 'OnPageStart' => 'watchManualBackup'];
    }
}
