<?php
declare(strict_types=1);

use Chestnov\YaDiskBackup\Journal;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true || !$GLOBALS['USER']->IsAdmin()) {
    return;
}
$page = Journal::page($request->getPost('journal_page'), $request->getPost('journal_size'));
$current = $page['number'];
$last = $page['pages'];
$numbers = array_unique([1, ...range(max(1, $current - 2), min($last, $current + 2)), $last]);
?>
<input type="hidden" name="journal_page" value="<?= $page['number'] ?>">
<p class="chestnov-journal-toolbar">
    <span>Всего записей: <?= $page['total'] ?></span>
    <button type="button" class="adm-btn" data-journal-clear <?= $page['total'] ? '' : 'disabled' ?>>Очистить журнал</button>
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
<nav class="chestnov-journal-pager" aria-label="Страницы журнала">
    <div class="chestnov-journal-pages">
        <span>Страницы:</span>
        <?php $previous = 0; foreach ($numbers as $number): ?>
            <?php if ($number > $previous + 1): ?><span aria-hidden="true">…</span><?php endif ?>
            <?php if ($number === $current): ?>
                <strong aria-current="page" aria-label="Страница <?= $current ?> из <?= $last ?>"><?= $current ?></strong>
            <?php else: ?>
                <button type="button" data-journal-page="<?= $number ?>" aria-label="Страница <?= $number ?>"><?= $number ?></button>
            <?php endif ?>
        <?php $previous = $number; endforeach ?>
    </div>
    <div class="chestnov-journal-directions">
        <button type="button" class="chestnov-journal-prev" data-journal-page="<?= $current - 1 ?>" <?= $current === 1 ? 'disabled' : '' ?>>Предыдущая</button>
        <button type="button" class="chestnov-journal-next" data-journal-page="<?= $current + 1 ?>" <?= $current === $last ? 'disabled' : '' ?>>Следующая</button>
    </div>
    <label class="chestnov-journal-limit" for="chestnov-journal-size">На странице:
        <select id="chestnov-journal-size" name="journal_size">
            <?php foreach (Journal::PAGE_SIZES as $size): ?>
                <option value="<?= $size ?>"<?= $size === $page['size'] ? ' selected' : '' ?>><?= $size ?></option>
            <?php endforeach ?>
        </select>
    </label>
</nav>
