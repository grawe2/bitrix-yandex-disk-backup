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
    let job = '';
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
        refresh.disabled = value;
        copies.querySelectorAll('button').forEach(button => { button.disabled = value || button.dataset.unavailable === '1'; });
    }

    function draw(state) {
        const percent = state.done ? 100 : Math.min(99, Math.floor(state.bytes / state.total * 100));
        progress.hidden = false;
        find('progress').value = percent;
        find('[data-progress] span').textContent = percent + '% · ' + (state.bytes / 1048576).toFixed(1)
            + ' из ' + (state.total / 1048576).toFixed(1) + ' МиБ';
    }

    async function download(folder, button) {
        if (running) return;
        busy(true);
        restore.hidden = true;
        progress.hidden = true;
        status.textContent = 'Подготовка копии ' + folder + '…';
        try {
            let state = await request('start', {folder});
            job = state.id;
            cancel.hidden = state.done;
            draw(state);
            while (!state.done) {
                if (!job) return;
                status.textContent = state.bytes === state.total ? 'Проверяем тома и готовим копию к восстановлению…' : 'Скачиваем ' + folder + ' на сайт…';
                state = await request('step', {job});
                draw(state);
            }
            job = '';
            cancel.hidden = true;
            restore.hidden = false;
            status.textContent = 'Копия готова. В списке Битрикса выберите архив ' + state.base + ' и действие «Восстановить».';
        } catch (error) {
            status.textContent = error.message;
            if (job) button.textContent = 'Продолжить скачивание';
        } finally {
            busy(false);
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
        busy(true);
        status.textContent = 'Читаем список с Яндекс Диска…';
        try {
            const {copies: folders, ids, pending} = await request('list');
            copies.replaceChildren();
            job = pending?.id || '';
            cancel.hidden = !job;
            const summary = pending ? 'Приостановлено скачивание ' + pending.folder + '.'
                : (folders.length ? '' : 'В выбранной папке пока нет завершённых копий модуля.');
            status.textContent = [notice, summary].filter(Boolean).join(' ');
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
                button.textContent = pending?.folder === folder ? 'Продолжить скачивание' : 'Скачать на сайт';
                button.addEventListener('click', () => download(folder, button));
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
        } finally {
            busy(false);
        }
    }

    cancel.addEventListener('click', async () => {
        if (!job || !window.confirm('Отменить скачивание и удалить временные тома этой копии?')) return;
        // Между шагами завершаем цикл и освобождаем серверную блокировку.
        const previous = job;
        job = '';
        cancel.disabled = true;
        try {
            while (running) await new Promise(resolve => setTimeout(resolve, 100));
            await request('cancel', {job: previous});
            progress.hidden = true;
            await list();
        } catch (error) {
            job = previous;
            status.textContent = error.message;
        } finally {
            cancel.disabled = false;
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
