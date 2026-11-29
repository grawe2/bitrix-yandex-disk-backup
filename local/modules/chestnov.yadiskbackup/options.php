<?php
declare(strict_types=1);

use Bitrix\Main\Config\Option;
use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Chestnov\YaDiskBackup\Agent;
use Chestnov\YaDiskBackup\Disk;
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
$notice = '';
$escape = static fn(mixed $s): string => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
if ($request->isPost() && $request->getPost('chestnov_action') !== null) {
    try {
        if (!check_bitrix_sessid()) {
            throw new RuntimeException('Сессия истекла. Обновите страницу.');
        }
        $action = $request->getPost('chestnov_action');
        if ($action === 'send') {
            [$done, $notice] = Agent::execute($config);
            if (!$done) {
                Agent::schedule($config['interval'] * 60, true);
            }
        } elseif (in_array($action, ['save', 'probe'], true)) {
            $display['folder'] = Settings::folder((string)$request->getPost('folder'));
            $newToken = trim((string)$request->getPost('token'));
            if ($newToken !== '') {
                $display['secret'] = Settings::seal($newToken);
            }
            $token = Settings::token($display);
            $display['interval'] = $request->getPost('interval');
            $display['keep'] = $request->getPost('keep');
            $display['unlimited'] = $request->getPost('unlimited') === 'Y';
            if ($action === 'probe') {
                (new Disk($token))->probe('/' . $display['folder']);
                $notice = 'Подключение работает. Запись в папку разрешена. Данные формы ещё не сохранены.';
            } else {
                $display['interval'] = filter_var($display['interval'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 35791394]]);
                $display['keep'] = $display['unlimited'] ? $config['keep'] : filter_var($display['keep'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!$display['interval'] || !$display['keep']) {
                    throw new RuntimeException('Введите положительные целые значения интервала и количества копий.');
                }
                Agent::schedule($display['interval'] * 60);
                Option::set(Settings::ID, 'settings', json_encode($display, JSON_THROW_ON_ERROR));
                $config = $display;
                $notice = 'Настройки сохранены.';
            }
        }
    } catch (Throwable $e) {
        $notice = $e instanceof RuntimeException || $e instanceof InvalidArgumentException ? $e->getMessage() : 'Не удалось выполнить операцию.';
    }
}
?>
<form method="post" id="chestnov-backup-settings">
    <?= bitrix_sessid_post() ?>
    <p><label>Токен Яндекс Диска<br><input type="password" name="token" size="55" autocomplete="new-password" placeholder="<?= $config['secret'] ? 'Токен сохранён. Введите новый для замены' : 'OAuth-токен' ?>"></label></p>
    <p><label>Папка на Диске<br><input type="text" name="folder" value="<?= $escape($display['folder']) ?>" size="55"></label>
        <button type="submit" name="chestnov_action" value="probe" formnovalidate>Проверить подключение</button></p>
    <p id="chestnov-backup-notice" role="status"><?= $escape($notice) ?></p>
    <p><label>Интервал проверки, минут<br><input type="number" min="1" name="interval" value="<?= $escape($display['interval']) ?>"></label></p>
    <p><label>Сколько копий хранить<br><input type="number" min="1" name="keep" value="<?= $escape($display['keep']) ?>"></label>
        <label><input type="checkbox" name="unlimited" value="Y" <?= $display['unlimited'] ? 'checked' : '' ?>> Без ограничений</label></p>
    <button type="submit" name="chestnov_action" value="save" class="adm-btn-save">Сохранить</button>
    <button type="submit" name="chestnov_action" value="send" formnovalidate>Выгрузить последнюю копию</button>
    <p>Последняя операция: <?= $escape(Option::get(Settings::ID, 'status', 'Выгрузка ещё не запускалась.')) ?></p>
</form>
<script>
document.getElementById('chestnov-backup-settings').addEventListener('submit', async function (event) {
    const button = event.submitter;
    if (button?.value !== 'probe') return;
    event.preventDefault();
    const body = new FormData(this);
    body.set(button.name, button.value);
    const notice = document.getElementById('chestnov-backup-notice');
    button.disabled = true;
    notice.textContent = 'Проверяем запись на Диск…';
    try {
        const response = await fetch(this.action || location.href, {method: 'POST', body});
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const result = page.getElementById('chestnov-backup-notice');
        notice.textContent = response.ok && result ? result.textContent : 'Проверка не завершена. Обновите страницу и проверьте авторизацию.';
    } catch {
        notice.textContent = 'Нет связи с сервером сайта.';
    } finally {
        button.disabled = false;
    }
});
</script>
