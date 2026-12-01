<?php
declare(strict_types=1);

use Bitrix\Main\Config\Option;
use Bitrix\Main\Application;
use Bitrix\Main\Context;
use Bitrix\Main\Engine\Response\Json;
use Bitrix\Main\Loader;
use Chestnov\YaDiskBackup\Agent;
use Chestnov\YaDiskBackup\Backups;
use Chestnov\YaDiskBackup\Disk;
use Chestnov\YaDiskBackup\CloudActions;
use Chestnov\YaDiskBackup\Journal;
use Chestnov\YaDiskBackup\Settings;
use Chestnov\YaDiskBackup\UploadEnvironment;
use Chestnov\YaDiskBackup\UploadJob;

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
if ($request->isPost() && $request->getPost('chestnov_upload') !== null) {
    $GLOBALS['APPLICATION']->RestartBuffer();
    try {
        if (!check_bitrix_sessid()) {
            throw new RuntimeException('Сессия истекла. Обновите страницу.');
        }
        $command = $request->getPost('chestnov_upload');
        $notice = '';
        if ($command === 'start') {
            $notice = Agent::enqueue($config);
        } elseif ($command === 'cancel') {
            $notice = Agent::cancel((string)$request->getPost('upload_id'));
        } elseif ($command !== 'status') {
            throw new RuntimeException('Неизвестная операция.');
        }
        $payload = ['upload' => UploadJob::view(UploadJob::read(), $active), 'health' => UploadJob::health($config), 'notice' => $notice];
    } catch (Throwable $e) {
        $payload = ['error' => $e instanceof RuntimeException ? $e->getMessage() : 'Не удалось получить состояние выгрузки.'];
    }
    $response = new Json($payload);
    $response->addHeader('Cache-Control', 'no-store');
    Application::getInstance()->end(0, $response);
}
if ($request->isPost() && $request->getPost('chestnov_cloud') !== null) {
    $GLOBALS['APPLICATION']->RestartBuffer();
    try {
        if (!check_bitrix_sessid()) {
            throw new RuntimeException('Сессия истекла. Обновите страницу.');
        }
        $result = CloudActions::execute(
            (string)$request->getPost('chestnov_cloud'),
            $config,
            (string)$request->getPost('folder'),
            (string)$request->getPost('job'),
            (string)$request->getPost('resource_id')
        );
        $payload = ['result' => $result];
    } catch (Throwable $e) {
        $message = $e instanceof RuntimeException || $e instanceof InvalidArgumentException ? $e->getMessage() : 'Не удалось выполнить запрос. Проверьте журнал сервера.';
        $payload = ['error' => $message];
    }
    $response = new Json($payload);
    $response->addHeader('Cache-Control', 'no-store');
    Application::getInstance()->end(0, $response);
}
$displayActive = $active;
$notice = '';
$noticeIsError = false;
$action = null;
$stage = '';
$environment = '';
$escape = static fn(mixed $s): string => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$journalAction = $request->getPost('chestnov_journal');
if ($request->isPost() && in_array($journalAction, ['page', 'clear'], true)) {
    $GLOBALS['APPLICATION']->RestartBuffer();
    if (!check_bitrix_sessid()) {
        $payload = ['error' => 'Сессия истекла. Обновите страницу.'];
    } else {
        ob_start();
        try {
            if ($journalAction === 'clear') {
                Journal::clear();
            }
            require __DIR__ . '/journaltab.php';
            $payload = ['html' => ob_get_contents()];
        } catch (Throwable $e) {
            $payload = ['error' => 'Не удалось обновить журнал. Обновите страницу и проверьте список записей.'];
        } finally {
            ob_end_clean();
        }
    }
    $response = new Json($payload);
    $response->addHeader('Cache-Control', 'no-store');
    Application::getInstance()->end(0, $response);
}
if ($request->isPost() && $request->getPost('chestnov_action') !== null) {
    try {
        if (!check_bitrix_sessid()) {
            throw new RuntimeException('Сессия истекла. Обновите страницу.');
        }
        $action = $request->getPost('chestnov_action');
        if ($action === 'probe' || $action === 'check_archive') {
            $stage = 'Чтение параметров PHP админки';
            $environment = ' ' . UploadEnvironment::summary();
        }
        if ($action === 'send') {
            $notice = Agent::enqueue($config);
            $noticeIsError = str_starts_with($notice, 'Ошибка.');
        } elseif ($action === 'cancel_upload') {
            $notice = Agent::cancel((string)$request->getPost('upload_id'));
        } elseif ($action === 'check_archive') {
            $stage = 'Выбор подтверждённого локального архива';
            $copy = Backups::latest();
            $stage = 'Проверка чтения локальных томов';
            Backups::checkReadable($copy, Backups::directory());
            $notice = Backups::summary($copy) . ' Все тома доступны для чтения из админки.';
            Journal::record('Проверка архива', $notice);
        } elseif (in_array($action, ['save', 'probe'], true)) {
            $stage = 'Проверка параметров подключения';
            $displayActive = $request->getPost('active') === 'Y';
            $display['logging'] = $request->getPost('logging') === 'Y';
            $display['folder'] = Settings::folder((string)$request->getPost('folder'));
            $newToken = trim((string)$request->getPost('token'));
            if ($newToken !== '') {
                $display['secret'] = Settings::seal($newToken);
            }
            $display['interval'] = $request->getPost('interval');
            $display['freshHours'] = $request->getPost('fresh_hours') ?? $config['freshHours'];
            $display['keep'] = $request->getPost('keep');
            $display['unlimited'] = $request->getPost('unlimited') === 'Y';
            if ($action === 'probe') {
                $stage = 'Проверка подключения из админки';
                (new Disk(Settings::token($display)))->probe('/' . $display['folder']);
                $notice = 'Папка на Диске доступна. Тестовый файл записан, его служебная метка проверена. Тестовый файл удалён.' . $environment;
                Journal::record('Проверка подключения', $notice);
                $notice .= ' Данные формы ещё не сохранены.';
            } else {
                $display['interval'] = filter_var($display['interval'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 35791394]]);
                $display['freshHours'] = filter_var($display['freshHours'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 87600]]);
                if (!$display['freshHours']) {
                    throw new RuntimeException('Порог свежести должен быть от 1 до 87600 часов.');
                }
                $display['keep'] = $display['unlimited'] ? $config['keep'] : filter_var($display['keep'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!$display['interval'] || !$display['keep']) {
                    throw new RuntimeException('Введите положительные целые значения интервала и количества копий.');
                }
                $db = Application::getConnection();
                $display['active'] = $displayActive;
                $db->startTransaction();
                try {
                    Agent::schedule($display['interval'] * 60, soon: $displayActive && UploadJob::pending(UploadJob::read()), active: $displayActive);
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
        if ($action === 'probe' || $action === 'check_archive') {
            $notice = Journal::failure($stage, $e) . $environment;
            Journal::record($action === 'probe' ? 'Проверка подключения' : 'Проверка архива', $notice, true);
        }
    }
}
$tabs = new CAdminTabControl('chestnovBackupTabs', [
    ['DIV' => 'chestnov_backup_options', 'TAB' => 'Настройки', 'TITLE' => 'Резервные копии на Яндекс Диске'],
    ['DIV' => 'chestnov_backup_journal', 'TAB' => 'Журнал', 'TITLE' => 'Журнал операций'],
    ['DIV' => 'chestnov_backup_cloud', 'TAB' => 'Копии на Диске', 'TITLE' => 'Скачивание и восстановление резервных копий'],
]);
$upload = UploadJob::view(UploadJob::read(), $active);
$health = UploadJob::health($config);
?>
<style>
.chestnov-journal-toolbar {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
}
.chestnov-journal-toolbar [data-journal-clear] { margin-inline-start: auto; }
.chestnov-journal-pager {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px 28px;
    padding: 6px 12px 6px 24px;
    border-block: 1px solid #e4e9ed;
    background: #fff;
    color: #535c69;
    font: 11px/1.4 Arial, sans-serif;
    text-transform: uppercase;
}
.chestnov-journal-pages, .chestnov-journal-directions, .chestnov-journal-limit {
    display: inline-flex;
    align-items: center;
    gap: 8px;
}
.chestnov-journal-directions { gap: 20px; }
.chestnov-journal-limit { margin-inline-start: auto; }
.chestnov-journal-pager button {
    padding: 4px 0;
    border: 0;
    background: transparent;
    box-shadow: none;
    color: #0069b8;
    font: inherit;
    text-decoration: underline;
    text-transform: inherit;
    cursor: pointer;
}
.chestnov-journal-pager button:disabled { color: #535c69; text-decoration: none; cursor: default; }
.chestnov-journal-prev::before, .chestnov-journal-next::after {
    content: "";
    display: inline-block;
    width: 6px;
    height: 6px;
    border: solid currentColor;
    border-width: 0 2px 2px 0;
}
.chestnov-journal-prev::before { margin-right: 5px; transform: rotate(135deg); }
.chestnov-journal-next::after { margin-left: 5px; transform: rotate(-45deg); }
#chestnov-journal-size {
    min-width: 64px;
    height: 40px;
    padding-inline: 10px;
    border: 1px solid #c6cdd3;
    border-radius: 3px;
    background-color: #fff;
    box-shadow: none;
    color: #535c69;
    font: inherit;
}
</style>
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
            <button class="adm-btn" type="submit" name="chestnov_action" value="check_archive" formnovalidate>Проверить архив</button>
            <div id="chestnov-backup-feedback" class="adm-info-message-wrap" role="status" <?= $notice === '' ? 'hidden' : '' ?>>
                <div id="chestnov-backup-notice" class="adm-info-message<?= $noticeIsError ? ' adm-info-message-red' : '' ?>"><?= $escape($notice) ?></div>
            </div>
        </td>
    </tr>
    <tr>
        <td>Место на Яндекс Диске</td>
        <td>
            <span id="chestnov-disk-quota" role="status"><?= $config['secret'] === '' ? 'Сохраните токен, чтобы узнать объём Диска.' : 'Загружаем данные…' ?></span>
            <button id="chestnov-refresh-quota" class="adm-btn" type="button" aria-label="Обновить данные о месте на Яндекс Диске" <?= $config['secret'] === '' ? 'hidden' : '' ?>>Обновить</button>
        </td>
    </tr>
    <tr class="heading"><td colspan="2">Расписание и хранение</td></tr>
    <tr>
        <td><label for="chestnov-interval">Интервал проверки, минут</label></td>
        <td><input id="chestnov-interval" type="number" name="interval" min="1" value="<?= $escape($display['interval']) ?>" style="width: 7em"></td>
    </tr>
    <tr>
        <td><label for="chestnov-fresh-hours">Предупреждать, если копия старше, часов</label></td>
        <td><input id="chestnov-fresh-hours" type="number" name="fresh_hours" min="1" max="87600" value="<?= $escape($display['freshHours']) ?>" style="width: 7em"></td>
    </tr>
    <tr><td>Последняя проверенная копия на Диске</td>
        <td><span id="chestnov-copy-health" class="<?= $health['stale'] ? 'adm-info-message adm-info-message-red' : '' ?>"><?= $escape($health['copy']) ?></span></td></tr>
    <tr><td>Последний запуск агента выгрузки</td><td id="chestnov-agent-seen"><?= $escape($health['agent']) ?></td></tr>
    <tr>
        <td><label for="chestnov-keep">Количество копий на Диске</label></td>
        <td>
            <input id="chestnov-keep" type="number" name="keep" min="1" value="<?= $escape($display['keep']) ?>" style="width: 7em">
            <input id="chestnov-unlimited" type="checkbox" name="unlimited" value="Y" <?= $display['unlimited'] ? 'checked' : '' ?>>
            <label for="chestnov-unlimited">Без ограничений</label>
        </td>
    </tr>
    <tr class="heading"><td colspan="2">Выгрузка на Яндекс Диск</td></tr>
    <tr>
        <td>Состояние выгрузки</td>
        <td>
            <div id="chestnov-upload-message" role="status"><?= $escape($upload['message']) ?></div>
            <div id="chestnov-upload-copy"><?= $escape($upload['archive']) ?></div>
            <div id="chestnov-upload-details"><?= $escape($upload['telemetry']) ?></div>
            <div id="chestnov-upload-meter" <?= $upload['total'] ? '' : 'style="display:none"' ?>>
                <progress aria-label="Передано на Яндекс Диск" max="100" value="<?= $upload['percent'] ?>"></progress>
                <span><?= $upload['percent'] ?>%</span>
            </div>
        </td>
    </tr>
    <tr>
        <td></td>
        <td><input type="hidden" name="upload_id" value="<?= $escape($upload['id']) ?>">
            <button id="chestnov-upload-action" class="adm-btn" type="submit" name="chestnov_action" value="<?= $upload['busy'] ? 'cancel_upload' : 'send' ?>" formnovalidate <?= ($upload['busy'] ? $upload['canCancel'] : $active) ? '' : 'disabled' ?>><?= $upload['busy'] ? ($upload['canCancel'] ? 'Отменить' : 'Останавливаем…') : 'Выгрузить последнюю копию' ?></button>
            <div id="chestnov-upload-notice" role="status"></div>
        </td>
    </tr>
    <?php $tabs->BeginNextTab(); ?>
    <tr><td colspan="2"><div id="chestnov-journal-entries">
        <?php require __DIR__ . '/journaltab.php'; ?>
    </div><div id="chestnov-journal-status" role="status"></div></td></tr>
    <?php $tabs->BeginNextTab(); ?>
    <tr><td colspan="2"><?php require __DIR__ . '/cloudtab.php'; ?></td></tr>
    <?php $tabs->Buttons(); ?>
    <button type="submit" name="chestnov_action" value="save" class="adm-btn adm-btn-save">Сохранить</button>
    <?php $tabs->End(); ?>
</form>
<script>
(() => {
    const backupForm = document.getElementById('chestnov-backup-settings');
    const refreshQuota = document.getElementById('chestnov-refresh-quota');
    const quotaStatus = document.getElementById('chestnov-disk-quota');
    async function loadQuota() {
        refreshQuota.disabled = true;
        quotaStatus.textContent = 'Загружаем данные…';
        try {
            const body = new URLSearchParams({chestnov_cloud: 'quota', sessid: BX.bitrix_sessid()});
            const response = await fetch(location.href, {method: 'POST', body, cache: 'no-store'});
            const data = await response.json();
            if (!response.ok || data.error) throw new Error(data.error || 'Не удалось получить данные о месте на Диске.');
            const {total, used, free} = data.result;
            const format = bytes => {
                const size = bytes >= 1073741824 ? bytes / 1073741824 : bytes / 1048576;
                return size.toLocaleString('ru', {maximumFractionDigits: 2}) + (bytes >= 1073741824 ? ' ГиБ' : ' МиБ');
            };
            quotaStatus.textContent = 'Всего ' + format(total) + ' · Занято ' + format(used) + ' · Свободно ' + format(free);
        } catch (error) {
            quotaStatus.textContent = error instanceof SyntaxError ? 'Обновите страницу и проверьте авторизацию.' : error.message;
        } finally {
            refreshQuota.disabled = false;
        }
    }
    if (!refreshQuota.hidden) {
        refreshQuota.addEventListener('click', loadQuota);
        loadQuota();
    }
    const journal = document.getElementById('chestnov-journal-entries');
    const journalStatus = document.getElementById('chestnov-journal-status');
    let journalRevision = 0;
    async function loadJournal(page, action = 'page') {
        const revision = ++journalRevision;
        const size = backupForm.elements.journal_size;
        const clearing = action === 'clear';
        const body = new URLSearchParams({chestnov_journal: action, journal_page: page, journal_size: size.value, sessid: BX.bitrix_sessid()});
        if (clearing) journal.inert = true;
        journalStatus.textContent = clearing ? 'Очищаем журнал…' : 'Загружаем записи…';
        try {
            const response = await fetch(location.href, {method: 'POST', body, cache: 'no-store'});
            const result = await response.json();
            if (revision !== journalRevision) return;
            if (!response.ok || typeof result.html !== 'string') throw new Error(result.error || 'Не удалось обновить журнал.');
            journal.innerHTML = result.html;
            journalStatus.textContent = clearing ? 'Журнал очищен.' : '';
        } catch (error) {
            if (revision !== journalRevision) return;
            size.value = size.querySelector('option[selected]').value;
            journalStatus.textContent = error instanceof SyntaxError ? 'Обновите страницу и проверьте авторизацию.' : error.message;
        } finally {
            if (clearing) {
                journal.inert = false;
                ++journalRevision;
            }
        }
    }
    journal.addEventListener('change', event => {
        if (event.target.name === 'journal_size') loadJournal(1);
    });
    journal.addEventListener('click', event => {
        if (event.target.closest('[data-journal-clear]')) {
            if (window.confirm('Удалить все записи журнала этого модуля со всех страниц? Восстановить записи будет невозможно.')) {
                loadJournal(1, 'clear');
            }
            return;
        }
        const button = event.target.closest('[data-journal-page]');
        if (button) loadJournal(button.dataset.journalPage);
    });
    const send = document.getElementById('chestnov-upload-action');
    const meter = document.getElementById('chestnov-upload-meter');
    const uploadNotice = document.getElementById('chestnov-upload-notice');
    let poll;
    let sequence = 0;
    let changing = false;
    async function updateUpload(command = 'status') {
        if (changing) return;
        changing = command !== 'status';
        const current = ++sequence;
        clearTimeout(poll);
        if (changing) {
            send.disabled = true;
            send.textContent = command === 'start' ? 'Отменить' : 'Останавливаем…';
        }
        let delay = 5000;
        try {
            const body = new URLSearchParams({chestnov_upload: command, upload_id: backupForm.elements.upload_id.value, sessid: BX.bitrix_sessid()});
            const response = await fetch(location.href, {method: 'POST', body, cache: 'no-store'});
            const result = await response.json();
            if (current !== sequence) return;
            if (!response.ok || result.error) throw new Error(result.error || 'Ошибка связи с сайтом.');
            const state = result.upload;
            const health = document.getElementById('chestnov-copy-health');
            health.textContent = result.health.copy;
            health.className = result.health.stale ? 'adm-info-message adm-info-message-red' : '';
            document.getElementById('chestnov-agent-seen').textContent = result.health.agent;
            document.getElementById('chestnov-upload-details').textContent = state.telemetry;
            const mib = bytes => (bytes / 1048576).toLocaleString('ru', {maximumFractionDigits: 1});
            document.getElementById('chestnov-upload-message').textContent = state.message;
            document.getElementById('chestnov-upload-copy').textContent = state.archive;
            meter.style.display = state.total ? '' : 'none';
            meter.querySelector('progress').value = state.percent;
            meter.querySelector('span').textContent = state.percent + '% · ' + mib(state.bytes) + ' из ' + mib(state.total) + ' МиБ'
                + (state.volume ? ' · том ' + state.volume + ' из ' + state.volumes : '');
            backupForm.elements.upload_id.value = state.id;
            send.value = state.busy ? 'cancel_upload' : 'send';
            send.textContent = state.busy ? (state.canCancel ? 'Отменить' : 'Останавливаем…') : 'Выгрузить последнюю копию';
            send.disabled = state.busy ? !state.canCancel : !state.active;
            if (changing || uploadNotice.dataset.failed || !state.busy) {
                uploadNotice.textContent = result.notice === state.message ? '' : result.notice;
                delete uploadNotice.dataset.failed;
            }
            delay = state.busy && state.active ? 3000 : 15000;
        } catch (error) {
            if (current !== sequence) return;
            uploadNotice.textContent = error instanceof SyntaxError ? 'Обновите страницу и проверьте авторизацию.' : error.message;
            uploadNotice.dataset.failed = '1';
        } finally {
            if (current === sequence) {
                changing = false;
                if (!document.hidden) poll = setTimeout(updateUpload, delay);
            }
        }
    }
    document.addEventListener('visibilitychange', () => {
        clearTimeout(poll);
        if (!document.hidden) updateUpload();
    });
    poll = setTimeout(updateUpload, 3000);
    const retentionLimit = backupForm.elements.keep;
    const unlimitedRetention = backupForm.elements.unlimited;
    function updateRetentionField() {
        retentionLimit.disabled = unlimitedRetention.checked;
    }
    unlimitedRetention.addEventListener('change', updateRetentionField);
    updateRetentionField();
    backupForm.addEventListener('submit', async function (event) {
        const button = event.submitter;
        if (button === send) {
            event.preventDefault();
            updateUpload(send.value === 'send' ? 'start' : 'cancel');
            return;
        }
        if (!['probe', 'check_archive'].includes(button?.value)) return;
        event.preventDefault();
        const checkingArchive = button.value === 'check_archive';
        const body = checkingArchive ? new URLSearchParams({
            sessid: BX.bitrix_sessid(),
            journal_page: this.elements.journal_page.value,
            journal_size: this.elements.journal_size.value
        }) : new FormData(this);
        const probeRevision = journalRevision;
        body.set(button.name, button.value);
        const notice = document.getElementById('chestnov-backup-notice');
        document.getElementById('chestnov-backup-feedback').hidden = false;
        notice.classList.remove('adm-info-message-red');
        const checks = this.querySelectorAll('button[value="probe"], button[value="check_archive"]');
        checks.forEach(check => { check.disabled = true; });
        notice.textContent = checkingArchive ? 'Проверяем локальные тома…' : 'Проверяем запись на Диск…';
        try {
            const response = await fetch(this.action || location.href, {method: 'POST', body});
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const result = page.getElementById('chestnov-backup-notice');
            const updatedJournal = page.getElementById('chestnov-journal-entries');
            if (response.ok && updatedJournal && probeRevision === journalRevision) {
                journal.replaceChildren(...updatedJournal.childNodes);
            }
            notice.classList.toggle('adm-info-message-red', !response.ok || !result || result.classList.contains('adm-info-message-red'));
            notice.textContent = response.ok && result ? result.textContent : 'Проверка не завершена. Обновите страницу и проверьте авторизацию.';
        } catch {
            notice.classList.add('adm-info-message-red');
            notice.textContent = 'Нет связи с сервером сайта.';
        } finally {
            checks.forEach(check => { check.disabled = false; });
        }
    });
})();
</script>
