<?php
declare(strict_types=1);

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true || !$GLOBALS['USER']->IsAdmin()) {
    return;
}
?>
<style>#chestnov-cloud [hidden] { display: none !important; }</style>
<div id="chestnov-cloud">
    <button type="button" class="adm-btn" data-refresh>Обновить список</button>
    <p data-status role="status"></p>
    <div data-copies></div>
    <p data-progress hidden><progress max="100" value="0"></progress> <span></span></p>
    <button data-cancel hidden type="button" class="adm-btn">Отменить скачивание</button>
    <p data-restore hidden><a class="adm-btn" href="/bitrix/admin/dump_list.php?lang=ru">Перейти к восстановлению</a></p>
</div>
<script>
(() => {
    const panel = document.getElementById('chestnov-cloud');
    const find = selector => panel.querySelector(selector);
    const status = find('[data-status]');
    const copies = find('[data-copies]');
    const refresh = find('[data-refresh]');
    const cancel = find('[data-cancel]');
    const progress = find('[data-progress]');
    const restore = find('[data-restore]');
    let state = null;
    let timer;
    let revision = 0;
    let running = false;

    async function request(action, fields = {}) {
        const body = new URLSearchParams({sessid: BX.bitrix_sessid(), chestnov_cloud: action, ...fields});
        const response = await fetch(location.href, {method: 'POST', body, credentials: 'same-origin'});
        const data = await response.json().catch(() => { throw new Error('Обновите страницу и проверьте авторизацию.'); });
        if (data.error || !response.ok) throw new Error(data.error || 'Ошибка связи с сайтом.');
        return data.result;
    }

    function busy(value) {
        running = value;
        refresh.disabled = cancel.disabled = value;
        for (const button of copies.querySelectorAll('button')) {
            const resume = state?.paused && button.dataset.resume === state.folder;
            button.disabled = value || button.dataset.unavailable === '1' || (!!state && !state.done && !resume);
        }
    }

    function draw(current) {
        state = current;
        cancel.hidden = !state || state.done || state.stopping;
        restore.hidden = !state?.done;
        progress.hidden = !state?.total;
        for (const button of copies.querySelectorAll('[data-resume]')) {
            button.textContent = state?.paused && button.dataset.resume === state.folder ? 'Продолжить скачивание' : 'Скачать на сайт';
        }
        if (!state) return;
        const percent = state.done ? 100 : (state.total ? Math.min(99, Math.floor(state.bytes * 100 / state.total)) : 0);
        find('progress').value = percent;
        find('[data-progress] span').textContent = percent + '% · ' + (state.bytes / 1048576).toFixed(1)
            + ' из ' + (state.total / 1048576).toFixed(1) + ' МиБ';
        if (state.done) {
            status.textContent = 'Копия готова. В списке Битрикса выберите архив ' + state.base + ' и действие «Восстановить».';
        } else if (state.stopping) {
            status.textContent = 'Агент останавливает скачивание…';
        } else if (state.paused) {
            status.textContent = state.error || 'Скачивание приостановлено. Нажмите «Продолжить скачивание».';
        } else {
            status.textContent = state.retry ? 'Следующая попытка скачивания в ' + state.retry
                : (state.total ? 'Агент скачивает ' + state.folder + ' на сайт.' : 'Скачивание в очереди. Ожидание запуска агента.');
        }
    }

    function schedulePoll() {
        clearTimeout(timer);
        if (state && !state.done && !state.paused && !document.hidden) timer = setTimeout(pollStatus, 3000);
    }

    async function pollStatus() {
        const ticket = revision;
        try {
            const current = await request('status');
            if (ticket !== revision) return;
            draw(current);
            if (!current) status.textContent = 'Скачивание отменено.';
            busy(running);
        } catch (error) {
            if (ticket === revision) status.textContent = error.message;
        } finally {
            if (ticket === revision) schedulePoll();
        }
    }
    document.addEventListener('visibilitychange', schedulePoll);

    async function download(folder) {
        if (running) return;
        ++revision;
        busy(true);
        try {
            draw(await request('start', {folder}));
        } catch (error) {
            status.textContent = error.message;
        } finally {
            busy(false);
            schedulePoll();
        }
    }

    async function moveToTrash(folder, resourceId) {
        if (running || !window.confirm('Переместить копию «' + folder + '» со всеми томами в корзину Яндекс Диска?')) return;
        busy(true);
        status.textContent = 'Удаляем копию ' + folder + '…';
        try {
            await request('trash', {folder, resource_id: resourceId});
            await list('Копия «' + folder + '» перемещена в корзину Яндекс Диска.');
        } catch (error) {
            status.textContent = error.message;
        } finally {
            busy(false);
        }
    }

    async function list(notice = '') {
        ++revision;
        clearTimeout(timer);
        busy(true);
        status.textContent = 'Читаем список с Яндекс Диска…';
        try {
            const {copies: folders, ids, state: current} = await request('list');
            copies.replaceChildren();
            status.textContent = notice || (folders.length ? '' : 'В выбранной папке пока нет завершённых копий модуля.');
            draw(current);
            if (!folders.length) return;
            const table = document.createElement('table');
            table.className = 'adm-list-table';
            table.setAttribute('aria-label', 'Резервные копии на Диске');
            const header = table.createTHead().insertRow();
            header.className = 'adm-list-table-header';
            for (const title of ['Папка копии', 'Действие']) {
                const cell = document.createElement('th');
                cell.className = 'adm-list-table-cell';
                cell.textContent = title;
                header.append(cell);
            }
            const rows = table.createTBody();
            for (const folder of folders) {
                const row = rows.insertRow();
                row.className = 'adm-list-table-row';
                const name = row.insertCell();
                name.className = 'adm-list-table-cell';
                name.textContent = folder;
                const cell = row.insertCell();
                cell.className = 'adm-list-table-cell';
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'adm-btn';
                button.dataset.resume = folder;
                button.textContent = state?.paused && state.folder === folder ? 'Продолжить скачивание' : 'Скачать на сайт';
                button.addEventListener('click', () => download(folder));
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'adm-btn';
                remove.textContent = 'Удалить';
                remove.setAttribute('aria-label', 'Удалить копию ' + folder);
                if (!ids?.[folder]) remove.dataset.unavailable = '1';
                remove.addEventListener('click', () => moveToTrash(folder, ids[folder]));
                cell.append(button, ' ', remove);
            }
            copies.append(table);
        } catch (error) {
            status.textContent = [notice, error.message].filter(Boolean).join(' ');
            try {
                const current = await request('status');
                if (current) draw(current);
            } catch {}
        } finally {
            busy(false);
            schedulePoll();
        }
    }

    cancel.addEventListener('click', async () => {
        if (!state || running || !window.confirm('Отменить скачивание и удалить временные тома этой копии?')) return;
        ++revision;
        clearTimeout(timer);
        busy(true);
        try {
            const response = await request('cancel', {job: state.id});
            if (response?.stopping) {
                draw({...state, stopping: true});
            } else {
                draw(null);
                await list('Скачивание отменено.');
            }
        } catch (error) {
            status.textContent = error.message;
        } finally {
            busy(false);
            schedulePoll();
        }
    });
    refresh.addEventListener('click', () => list());
    const observer = new IntersectionObserver(entries => {
        if (entries.some(entry => entry.isIntersecting)) {
            observer.disconnect();
            if (!running) list();
        }
    });
    observer.observe(refresh);
})();
</script>
