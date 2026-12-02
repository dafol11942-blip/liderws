<?php

use Bitrix\Main\Config\Option;
use Bitrix\Main\ModuleManager;

class lider_sectionimages extends CModule
{
    public function __construct()
    {
        include __DIR__ . '/version.php';

        $this->MODULE_ID = 'lider.sectionimages';
        $this->MODULE_VERSION = $arModuleVersion['VERSION'];
        $this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'];
        $this->MODULE_NAME = 'Изображения разделов каталога';
        $this->MODULE_DESCRIPTION = 'Поиск универсальных изображений разделов через Brave Image Search с предпросмотром и сохранением в инфоблоки.';
        $this->PARTNER_NAME = 'ЛИДЕР';
        $this->PARTNER_URI = 'https://liderws.ru';
    }

    public function DoInstall()
    {
        $this->InstallFiles();
        ModuleManager::registerModule($this->MODULE_ID);
    }

    public function DoUninstall()
    {
        $this->UnInstallFiles();
        Option::delete($this->MODULE_ID);
        ModuleManager::unRegisterModule($this->MODULE_ID);
    }

    public function InstallFiles()
    {
        CopyDirFiles(
            $_SERVER['DOCUMENT_ROOT'] . '/local/modules/' . $this->MODULE_ID . '/install/admin',
            $_SERVER['DOCUMENT_ROOT'] . '/bitrix/admin',
            true,
            true
        );

        return true;
    }

    public function UnInstallFiles()
    {
        $file = $_SERVER['DOCUMENT_ROOT'] . '/bitrix/admin/lider_sectionimages.php';
        if (is_file($file)) {
            unlink($file);
        }

        return true;
    }
}
