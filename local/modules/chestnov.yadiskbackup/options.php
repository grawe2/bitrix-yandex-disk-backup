<?php
declare(strict_types=1);

use Bitrix\Main\Config\Option;
use Bitrix\Main\Application;
use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Chestnov\YaDiskBackup\Agent;
use Chestnov\YaDiskBackup\Disk;
use Chestnov\YaDiskBackup\Download;
use Chestnov\YaDiskBackup\CloudCopies;
use Chestnov\YaDiskBackup\Backups;
use Chestnov\YaDiskBackup\Journal;
use Chestnov\YaDiskBackup\Settings;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true || !$GLOBALS['USER']->IsAdmin()) {
    return;
}
Loader::includeModule('chestnov.yadiskbackup');
$request = Context::getCurrent()->getRequest();
$config = Settings::read();
if ($config['folder'] === '') {
    $config['folder'] = (string)parse_url('https://' . $request->getHttpHost(), PHP_URL_HOST);
}
$display = $config;
$active = Agent::isActive();
if ($request->isPost() && $request->getPost('chestnov_cloud') !== null) {
    $GLOBALS['APPLICATION']->RestartBuffer();
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    try {
        if (!check_bitrix_sessid()) {
            throw new RuntimeException('Сессия истекла. Обновите страницу.');
        }
        $cmd = $request->getPost('chestnov_cloud');
        $root = '/' . Settings::folder($config['folder']);
        $disk = new Disk($cmd === 'cancel' ? '' : Settings::token($config));
        if ($cmd === 'list') {
            $result = ['copies' => (new CloudCopies($disk, $root))->copies(), 'pending' => Download::pending()];
        } else {
            $service = new Download($disk, $root, Backups::directory());
            $db = Application::getConnection();
            $lock = Settings::ID . '.download';
            if (!$db->lock($lock, 0)) {
                throw new RuntimeException('Идёт другой шаг скачивания. Повторите через несколько секунд.');
            }
            try {
                $id = (string)$request->getPost('job');
                $result = match ($cmd) {
                    'start' => $service->start((string)$request->getPost('folder')),
                    'step' => $service->step($id),
                    'cancel' => $service->cancel($id),
                    default => throw new RuntimeException('Неизвестная операция.'),
                };
            } finally {
                $db->unlock($lock);
            }
        }
        echo json_encode(['result' => $result], JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        $message = $e instanceof RuntimeException || $e instanceof InvalidArgumentException ? $e->getMessage() : 'Не удалось выполнить запрос. Проверьте журнал сервера.';
        echo json_encode(['error' => $message], JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}
$displayActive = $active;
$notice = '';
$noticeIsError = false;
$action = null;
$escape = static fn(mixed $s): string => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
if ($request->isPost() && $request->getPost('chestnov_action') !== null) {
    try {
        if (!check_bitrix_sessid()) {
            throw new RuntimeException('Сессия истекла. Обновите страницу.');
        }
        $action = $request->getPost('chestnov_action');
        if ($action === 'send') {
            [$done, $notice] = Agent::execute($config);
            $noticeIsError = str_starts_with($notice, 'Ошибка.');
            if (!$done) {
                Agent::schedule($config['interval'] * 60, true);
            }
        } elseif (in_array($action, ['save', 'probe'], true)) {
            $displayActive = $request->getPost('active') === 'Y';
            $display['logging'] = $request->getPost('logging') === 'Y';
            $display['folder'] = Settings::folder((string)$request->getPost('folder'));
            $newToken = trim((string)$request->getPost('token'));
            if ($newToken !== '') {
                $display['secret'] = Settings::seal($newToken);
            }
            $display['interval'] = $request->getPost('interval');
            $display['keep'] = $request->getPost('keep');
            $display['unlimited'] = $request->getPost('unlimited') === 'Y';
            if ($action === 'probe') {
                (new Disk(Settings::token($display)))->probe('/' . $display['folder']);
                Journal::record('Проверка подключения', 'Диск подтвердил запись и удаление тестового файла.');
                $notice = 'Подключение работает. Запись в папку разрешена. Данные формы ещё не сохранены.';
            } else {
                $display['interval'] = filter_var($display['interval'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 35791394]]);
                $display['keep'] = $display['unlimited'] ? $config['keep'] : filter_var($display['keep'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!$display['interval'] || !$display['keep']) {
                    throw new RuntimeException('Введите положительные целые значения интервала и количества копий.');
                }
                $db = Application::getConnection();
                $display['active'] = $displayActive;
                $db->startTransaction();
                try {
                    Agent::schedule($display['interval'] * 60, active: $displayActive);
                    Option::set(Settings::ID, 'settings', json_encode($display, JSON_THROW_ON_ERROR));
                    $db->commitTransaction();
                } catch (Throwable $e) {
                    $db->rollbackTransaction();
                    throw $e;
                }
                $active = $displayActive;
                $config = $display;
                Journal::record('Настройки', 'Настройки модуля сохранены.');
                $notice = 'Настройки сохранены.';
                if ($active && $display['secret'] === '') {
                    $notice .= ' Для выгрузки укажите токен Яндекс Диска.';
                }
            }
        }
    } catch (Throwable $e) {
        $noticeIsError = true;
        $notice = $e instanceof RuntimeException || $e instanceof InvalidArgumentException ? $e->getMessage() : 'Не удалось выполнить операцию.';
        if ($action === 'probe') {
            Journal::record('Проверка подключения', $notice, true);
        }
    }
}
$tabs = new CAdminTabControl('chestnovBackupTabs', [
    ['DIV' => 'chestnov_backup_options', 'TAB' => 'Настройки', 'TITLE' => 'Резервные копии на Яндекс Диске'],
    ['DIV' => 'chestnov_backup_journal', 'TAB' => 'Журнал', 'TITLE' => 'Журнал операций'],
    ['DIV' => 'chestnov_backup_cloud', 'TAB' => 'Копии на Диске', 'TITLE' => 'Скачивание и восстановление резервных копий'],
]);
?>
<form method="post" id="chestnov-backup-settings">
    <?= bitrix_sessid_post() ?>
    <?php $tabs->Begin(); $tabs->BeginNextTab(); ?>
    <tr>
        <td width="40%"><label for="chestnov-active">Активировать модуль</label></td>
        <td width="60%"><input id="chestnov-active" type="checkbox" name="active" value="Y" <?= $displayActive ? 'checked' : '' ?>></td>
    </tr>
    <tr>
        <td><label for="chestnov-logging">Вести журнал</label></td>
        <td><input id="chestnov-logging" type="checkbox" name="logging" value="Y" <?= $display['logging'] ? 'checked' : '' ?>></td>
    </tr>
    <tr class="heading"><td colspan="2">Подключение к Яндекс Диску</td></tr>
    <tr>
        <td width="40%"><label for="chestnov-token">OAuth-токен</label></td>
        <td width="60%"><input id="chestnov-token" type="password" name="token" size="36" autocomplete="new-password" placeholder="<?= $config['secret'] ? 'Токен сохранён' : '' ?>"></td>
    </tr>
    <tr>
        <td><label for="chestnov-folder">Папка на Диске</label></td>
        <td><input id="chestnov-folder" type="text" name="folder" size="36" value="<?= $escape($display['folder']) ?>"></td>
    </tr>
    <tr>
        <td></td>
        <td><button class="adm-btn" type="submit" name="chestnov_action" value="probe" formnovalidate>Проверить подключение</button>
            <div id="chestnov-backup-feedback" class="adm-info-message-wrap" role="status" <?= $notice === '' ? 'hidden' : '' ?>>
                <div id="chestnov-backup-notice" class="adm-info-message<?= $noticeIsError ? ' adm-info-message-red' : '' ?>"><?= $escape($notice) ?></div>
            </div>
        </td>
    </tr>
    <tr class="heading"><td colspan="2">Расписание и хранение</td></tr>
    <tr>
        <td><label for="chestnov-interval">Интервал проверки, минут</label></td>
        <td><input id="chestnov-interval" type="number" name="interval" min="1" value="<?= $escape($display['interval']) ?>" style="width: 7em"></td>
    </tr>
    <tr>
        <td><label for="chestnov-keep">Количество копий на Диске</label></td>
        <td>
            <input id="chestnov-keep" type="number" name="keep" min="1" value="<?= $escape($display['keep']) ?>" style="width: 7em">
            <input id="chestnov-unlimited" type="checkbox" name="unlimited" value="Y" <?= $display['unlimited'] ? 'checked' : '' ?>>
            <label for="chestnov-unlimited">Без ограничений</label>
        </td>
    </tr>
    <tr class="heading"><td colspan="2">Ручная выгрузка</td></tr>
    <tr>
        <td>Последняя операция</td>
        <td><?= $escape(Option::get(Settings::ID, 'status', 'Выгрузка ещё не запускалась.')) ?></td>
    </tr>
    <tr>
        <td></td>
        <td><button class="adm-btn" type="submit" name="chestnov_action" value="send" formnovalidate <?= $active ? '' : 'disabled' ?>>Выгрузить последнюю копию</button></td>
    </tr>
    <?php $tabs->BeginNextTab(); ?>
    <tr><td colspan="2"><div id="chestnov-journal-entries">
        <?php $entries = Journal::recent(); ?>
        <?php if (!$config['logging']): ?>
            <p>Ведение журнала выключено. Чтобы записывать новые события, отметьте «Вести журнал» в настройках и нажмите «Сохранить».</p>
        <?php endif ?>
        <?php if ($entries): ?>
            <table class="adm-list-table" aria-label="Последние 100 событий модуля">
                <thead><tr class="adm-list-table-header">
                    <?php foreach (['Дата и время', 'Операция', 'Уровень', 'Сообщение'] as $heading): ?>
                        <th scope="col" class="adm-list-table-cell"><div class="adm-list-table-cell-inner"><?= $heading ?></div></th>
                    <?php endforeach ?>
                </tr></thead>
                <tbody>
                <?php foreach ($entries as $entry): ?>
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
    </div></td></tr>
    <?php $tabs->BeginNextTab(); ?>
    <tr><td colspan="2"><?php require __DIR__ . '/cloudtab.php'; ?></td></tr>
    <?php $tabs->Buttons(); ?>
    <button type="submit" name="chestnov_action" value="save" class="adm-btn adm-btn-save">Сохранить</button>
    <?php $tabs->End(); ?>
</form>
<script>
(() => {
    const backupForm = document.getElementById('chestnov-backup-settings');
    const retentionLimit = backupForm.elements.keep;
    const unlimitedRetention = backupForm.elements.unlimited;
    function updateRetentionField() {
        retentionLimit.disabled = unlimitedRetention.checked;
    }
    unlimitedRetention.addEventListener('change', updateRetentionField);
    updateRetentionField();
    backupForm.addEventListener('submit', async function (event) {
        const button = event.submitter;
        if (button?.value !== 'probe') return;
        event.preventDefault();
        const body = new FormData(this);
        body.set(button.name, button.value);
        const notice = document.getElementById('chestnov-backup-notice');
        document.getElementById('chestnov-backup-feedback').hidden = false;
        notice.classList.remove('adm-info-message-red');
        button.disabled = true;
        notice.textContent = 'Проверяем запись на Диск…';
        try {
            const response = await fetch(this.action || location.href, {method: 'POST', body});
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const result = page.getElementById('chestnov-backup-notice');
            const updatedJournal = page.getElementById('chestnov-journal-entries');
            if (response.ok && updatedJournal) {
                document.getElementById('chestnov-journal-entries').replaceChildren(...updatedJournal.childNodes);
            }
            notice.classList.toggle('adm-info-message-red', !response.ok || !result || result.classList.contains('adm-info-message-red'));
            notice.textContent = response.ok && result ? result.textContent : 'Проверка не завершена. Обновите страницу и проверьте авторизацию.';
        } catch {
            notice.classList.add('adm-info-message-red');
            notice.textContent = 'Нет связи с сервером сайта.';
        } finally {
            button.disabled = false;
        }
    });
})();
</script>
