<?php
declare(strict_types=1);

use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    return;
}
$page = htmlspecialchars($GLOBALS['APPLICATION']->GetCurPage(), ENT_QUOTES, 'UTF-8');
$lang = htmlspecialchars(LANGUAGE_ID, ENT_QUOTES, 'UTF-8');
?>
<form method="post" action="<?= $page ?>">
    <?= bitrix_sessid_post() ?>
    <input type="hidden" name="lang" value="<?= $lang ?>">
    <input type="hidden" name="id" value="chestnov.yadiskbackup">
    <input type="hidden" name="uninstall" value="Y">
    <input type="hidden" name="step" value="2">
    <input type="hidden" name="chestnov_uninstall" value="Y">
    <p><?= Loc::getMessage('CHESTNOV_YADISK_UNINSTALL_HINT') ?></p>
    <p><label><input type="checkbox" name="delete_settings" value="Y" checked> <?= Loc::getMessage('CHESTNOV_YADISK_DELETE_SETTINGS') ?></label></p>
    <p><label><input type="checkbox" name="delete_journal" value="Y" checked> <?= Loc::getMessage('CHESTNOV_YADISK_DELETE_JOURNAL') ?></label></p>
    <input class="adm-btn-save" type="submit" value="<?= Loc::getMessage('CHESTNOV_YADISK_CONFIRM_UNINSTALL') ?>">
    <a class="adm-btn" href="<?= $page ?>?lang=<?= $lang ?>"><?= Loc::getMessage('CHESTNOV_YADISK_CANCEL_UNINSTALL') ?></a>
</form>
