<?php
declare(strict_types=1);

use Chestnov\YaDiskBackup\Journal;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true || !$GLOBALS['USER']->IsAdmin()) {
    return;
}
$page = Journal::page($request->getPost('journal_page'), $request->getPost('journal_size'));
?>
<input type="hidden" name="journal_page" value="<?= $page['number'] ?>">
<p>
    <label for="chestnov-journal-size">Записей на странице</label>
    <select id="chestnov-journal-size" name="journal_size">
        <?php foreach (Journal::PAGE_SIZES as $size): ?>
            <option value="<?= $size ?>"<?= $size === $page['size'] ? ' selected' : '' ?>><?= $size ?></option>
        <?php endforeach ?>
    </select>
    · Всего записей: <?= $page['total'] ?>
</p>
<?php if (!$config['logging']): ?>
    <p>Ведение журнала выключено. Чтобы записывать новые события, отметьте «Вести журнал» в настройках и нажмите «Сохранить».</p>
<?php endif ?>
<?php if ($page['entries']): ?>
    <table class="adm-list-table" aria-label="События модуля">
        <thead><tr class="adm-list-table-header">
            <?php foreach (['Дата и время', 'Операция', 'Уровень', 'Сообщение'] as $heading): ?>
                <th scope="col" class="adm-list-table-cell"><div class="adm-list-table-cell-inner"><?= $heading ?></div></th>
            <?php endforeach ?>
        </tr></thead>
        <tbody>
        <?php foreach ($page['entries'] as $entry): ?>
            <tr class="adm-list-table-row">
                <td class="adm-list-table-cell"><?= $escape($entry['TIMESTAMP_X']) ?></td>
                <td class="adm-list-table-cell"><?= $escape($entry['ITEM_ID']) ?></td>
                <td class="adm-list-table-cell"><?= $entry['SEVERITY'] === 'ERROR' ? 'Ошибка' : 'Информация' ?></td>
                <td class="adm-list-table-cell"><?= $escape($entry['DESCRIPTION']) ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
<?php elseif ($config['logging']): ?>
    <p>Записей пока нет.</p>
<?php endif ?>
<?php if ($page['pages'] > 1): ?>
    <nav aria-label="Страницы журнала">
        <button type="button" class="adm-btn" data-journal-page="<?= $page['number'] - 1 ?>" <?= $page['number'] === 1 ? 'disabled' : '' ?>>Назад</button>
        <span>Страница <?= $page['number'] ?> из <?= $page['pages'] ?></span>
        <button type="button" class="adm-btn" data-journal-page="<?= $page['number'] + 1 ?>" <?= $page['number'] === $page['pages'] ? 'disabled' : '' ?>>Вперёд</button>
    </nav>
<?php endif ?>
