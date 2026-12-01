<?php
declare(strict_types=1);

namespace Bitrix\Main\Config {
    if (PHP_SAPI !== 'cli') { exit; }
    class Option {
        public static array $rows = [];
        public static function get($id, $key, $default = '') { return self::$rows[$id][$key] ?? $default; }
        public static function set($id, $key, $value) { self::$rows[$id][$key] = $value; }
        public static function delete($id) { unset(self::$rows[$id]); }
    }
    class Configuration { public static function getValue($name) { return ['crypto_key' => 'test-installation-secret']; } }
}
namespace Bitrix\Main {
    class Context {
        public static array $post = [];
        public static function getCurrent() { return new self; }
        public function getRequest() { return $this; }
        public function getHttpHost() { return 'example.ru'; }
        public function isPost() { return (bool)self::$post; }
        public function getPost($key) { return self::$post[$key] ?? null; }
    }
    class Application {
        public static string $root;
        public static object $connection;
        public static function getDocumentRoot() { return self::$root; }
        public static function getConnection() { return self::$connection; }
        public static function getInstance() { return new self; }
        public function end($status, $response) { throw new \TestJsonSent(json_encode($response->payload, JSON_THROW_ON_ERROR)); }
    }
    class Loader { public static function includeModule($id) { return true; } }
    class ModuleManager {
        public static bool $installed = false;
        public static function registerModule($id) { self::$installed = true; }
        public static function unRegisterModule($id) { self::$installed = false; \CAgent::$rows = []; }
    }
    class EventManager {
        public static array $events = [];
        public static function getInstance() { return new self; }
        public function registerEventHandlerCompatible($from, $event, $id, $class, $method) { self::$events[$event] = $method; }
        public function unRegisterEventHandler($from, $event, $id, $class, $method) { unset(self::$events[$event]); }
    }
}
namespace Bitrix\Main\Engine\Response {
    class Json {
        public function __construct(public array $payload) {}
        public function addHeader($name, $value) {}
    }
}
namespace Bitrix\Main\Diag {
    class EventLogger {
        public static array $rows = [];
        public function __construct(private string $module, private string $event, private \Closure $fields) {}
        public function log($level, $message) {
            self::$rows[] = ($this->fields)([], $message) + ['MODULE_ID' => $this->module, 'AUDIT_TYPE_ID' => $this->event,
                'TIMESTAMP_X' => '30.11.2026 12:00:00', 'SEVERITY' => strtoupper($level)];
        }
    }
}
namespace Bitrix\Main\EventLog\Internal {
    class EventLogTable {
        public static function getTableName(): string { return 'b_event_log'; }
        public function __construct(private array $rows) {}
        private static function matching(array $filter): array {
            return array_filter(\Bitrix\Main\Diag\EventLogger::$rows, static fn($r) =>
                $r['MODULE_ID'] === $filter['=MODULE_ID'] && $r['AUDIT_TYPE_ID'] === $filter['=AUDIT_TYPE_ID']);
        }
        public static function getCount(array $filter): int { return count(self::matching($filter)); }
        public static function getList(array $query) {
            return new self(array_slice(array_reverse(self::matching($query['filter'])), $query['offset'] ?? 0, $query['limit']));
        }
        public function fetchAll() { return $this->rows; }
        public function fetch() { return reset($this->rows); }
    }
}
namespace Bitrix\Main\Localization {
    class Loc {
        private static array $messages = [];
        public static function loadMessages($file) {
            $MESS = [];
            require dirname($file, 2) . '/lang/ru/install/index.php';
            self::$messages = $MESS;
        }
        public static function getMessage($key, $values = []) { return strtr(self::$messages[$key], $values); }
    }
}
namespace {
    use Chestnov\YaDiskBackup\{Agent, Backups, CloudCopies, Disk, Download, Settings, Transfer, UploadJob};
    use Bitrix\Main\{Application, EventManager, ModuleManager};

    class CModule {
        public $MODULE_VERSION, $MODULE_VERSION_DATE, $MODULE_NAME, $MODULE_DESCRIPTION, $PARTNER_NAME, $PARTNER_URI;
    }
    class CAgent {
        public static array $rows = [];
        public static function GetList($order, $filter) { return new self; }
        public function Fetch() { return self::$rows[1] ?? false; }
        public static function AddAgent($name, $module, $period, $interval, $dateCheck, $active, $next) {
            $id = count(self::$rows) + 1;
            self::$rows[$id] = ['ID' => $id, 'NAME' => $name, 'AGENT_INTERVAL' => $interval, 'ACTIVE' => $active];
            return $id;
        }
        public static function Update($id, $fields) { self::$rows[$id] = $fields + self::$rows[$id]; return $id; }
        public static function RemoveModuleAgents($module) { self::$rows = []; }
    }
    const B_PROLOG_INCLUDED = true;
    const LANGUAGE_ID = 'ru';
    class CAdminMessage {
        public static function ShowMessage(array $message) { echo $message['MESSAGE']; }
    }
    class CAdminTabControl {
        public function __construct(string $name, array $tabs) {}
        public function Begin() {}
        public function BeginNextTab() { echo '<table>'; }
        public function Buttons() { echo '</table>'; }
        public function End() {}
    }
    function bitrix_sessid_post() { return ''; }
    function check_bitrix_sessid() { return !empty(\Bitrix\Main\Context::$post['valid_session']); }
    class TestJsonSent extends RuntimeException {}
    function optionsPage(string $moduleDir, array $post): string {
        \Bitrix\Main\Context::$post = $post;
        ob_start();
        try {
            include "$moduleDir/options.php";
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
    function uploadRequest(string $moduleDir, array $post): array {
        try { optionsPage($moduleDir, $post); }
        catch (TestJsonSent $sent) { return json_decode($sent->getMessage(), true, 512, JSON_THROW_ON_ERROR); }
        throw new RuntimeException('missing JSON response');
    }
    function ConvertTimeStamp($time, $format) { return date('Y-m-d H:i:s', $time); }
    function check(bool $ok, string $label): void {
        if (!$ok) { throw new RuntimeException($label); }
        echo "OK $label\n";
    }

    $moduleDir = dirname(__DIR__) . '/local/modules/chestnov.yadiskbackup';
    require __DIR__ . '/bootstrap.php';

    class MemoryDisk extends Disk {
        public array $nodes = [];
        public array $sent = [];
        public int $capacity = PHP_INT_MAX;
        public function freeBytes(): int { return $this->capacity; }
        public bool $interrupt = false;
        public array $contents = [];
        public ?Closure $observeUpload = null;
        public function __construct() {}
        public function mkdir(string $path): void {
            $this->nodes[$path] = ['type' => 'dir', 'resource_id' => uniqid(), 'name' => basename($path)];
        }
        public function info(string $path): array { return $this->nodes[$path] ?? []; }
        public function tag(string $path, array $properties): void {
            $this->nodes[$path]['custom_properties'] = $properties + ($this->nodes[$path]['custom_properties'] ?? []);
        }
        public function upload(string $path, $stream, int $size, ?Closure $progress = null): void {
            if ($this->interrupt) { throw new RuntimeException('simulated interruption', -28); }
            $hash = hash_init('sha256');
            $bytes = hash_update_stream($hash, $stream, intdiv($size, 2));
            if ($progress) { $progress($bytes); }
            if ($this->observeUpload) { ($this->observeUpload)(); }
            $bytes += hash_update_stream($hash, $stream);
            if ($progress) { $progress($bytes); }
            if ($bytes !== $size) { throw new RuntimeException('stream size mismatch'); }
            $this->nodes[$path] = ['type' => 'file', 'name' => basename($path), 'size' => $bytes, 'sha256' => hash_final($hash)];
            $this->sent[] = $path;
        }
        public function downloadRange(string $path, int $offset, int $length, int $size, $destination): void {
            $data = $this->contents[$path] ?? '';
            $chunk = substr($data, $offset, $length);
            if (strlen($data) !== $size || strlen($chunk) !== $length || fwrite($destination, $chunk) !== $length) {
                throw new RuntimeException('Incomplete download range');
            }
            if ($this->interrupt) { throw new RuntimeException('interrupted', -28); }
        }
        public function children(string $path): iterable {
            foreach ($this->nodes as $key => $node) {
                if (dirname($key) === $path) { yield $node; }
            }
        }
        public function remove(string $path): void {
            foreach (array_keys($this->nodes) as $key) {
                if ($key === $path || str_starts_with($key, $path . '/')) { unset($this->nodes[$key]); }
            }
        }
    }

    Application::$root = sys_get_temp_dir() . '/chestnov-test-' . bin2hex(random_bytes(8));
    $dir = Backups::directory();
    mkdir($dir, 0700, true);
    try {
        $GLOBALS['USER'] = new class { public function IsAdmin() { return true; } };
        require "$moduleDir/install/index.php";
        $installer = new chestnov_yadiskbackup();
        if (PHP_VERSION_ID < 80200) {
            $GLOBALS['APPLICATION'] = new class {
                private string $message;
                public function ThrowException($message) { $this->message = $message; }
                public function GetException() { return $this; }
                public function GetString() { return $this->message; }
                public function IncludeAdminFile($title, $path) { include $path; }
            };
            ob_start();
            $installer->DoInstall();
            $warning = ob_get_clean();
            check(str_contains($warning, PHP_VERSION) && str_contains($warning, 'PHP 8.2'), 'installer displays actual and required PHP versions');
            check(!ModuleManager::$installed && !CAgent::$rows && !EventManager::$events, 'old PHP leaves module unregistered');
            return;
        }
        $installer->DoInstall();
        $GLOBALS['APPLICATION'] = new class { public function RestartBuffer() {} };
        check(ModuleManager::$installed && count(EventManager::$events) === 2 && count(CAgent::$rows) === 1, 'installation registers agent and completion observers');
        check(!Agent::isActive() && str_contains(Agent::execute([])[1], 'Модуль выключен'), 'fresh install starts with transfers disabled');
        Agent::schedule(900, active: true);
        check(CAgent::$rows[1]['AGENT_INTERVAL'] === 900 && count(CAgent::$rows) === 1, 'interval updates existing agent');
        Application::$connection = new class {
            public bool $available = false;
            private string $optionName;
            public function lock($name, $seconds) {
                if (in_array($name, [Settings::ID . '.control', Settings::ID . '.download'], true)) { return true; }
                if (!$this->available) { return false; }
                $this->available = false;
                return true;
            }
            public function unlock($name) { if ($name === Settings::ID) { $this->available = true; } }
            public function query($sql) {
                preg_match("/NAME = '([^']+)'/", $sql, $match);
                $this->optionName = $match[1];
                return $this;
            }
            public function queryExecute(string $sql): void {
                if (!preg_match("/^DELETE FROM b_event_log WHERE MODULE_ID = '([^']+)' AND AUDIT_TYPE_ID = '([^']+)'$/D", $sql, $scope)) {
                    throw new LogicException('unexpected journal deletion');
                }
                \Bitrix\Main\Diag\EventLogger::$rows = array_values(array_filter(\Bitrix\Main\Diag\EventLogger::$rows,
                    static fn($row) => $row['MODULE_ID'] !== $scope[1] || $row['AUDIT_TYPE_ID'] !== $scope[2]));
            }
            public function fetch() {
                $value = \Bitrix\Main\Config\Option::get(Settings::ID, $this->optionName, '');
                return $value === '' ? false : ['VALUE' => $value];
            }
            public function startTransaction() {}
            public function commitTransaction() {}
            public function rollbackTransaction() {}
        };
        check(str_contains(optionsPage($moduleDir, []), 'Сохраните токен, чтобы узнать объём Диска.'), 'quota prompts for a saved token');
        $quotaRequest = ['chestnov_cloud' => 'quota', 'token' => 'unsaved-token'];
        check(isset(uploadRequest($moduleDir, $quotaRequest)['error'])
            && str_contains(uploadRequest($moduleDir, $quotaRequest + ['valid_session' => true])['error'], 'Введите токен'),
            'quota requires a valid session and ignores a token sent with the request');
        \Bitrix\Main\Config\Option::set(Settings::ID, 'settings', '{"interval":30}');
        check(!Agent::isActive() && str_contains(Agent::execute([])[1], 'Модуль выключен'), 'legacy active agent requires explicit activation');
        check((bool)preg_match('/id="chestnov-active"[^>]*>/',
            optionsPage($moduleDir, []), $checkbox) && !str_contains($checkbox[0], 'checked'), 'legacy settings render the activation checkbox unchecked');
        $token = 'test-only-token';
        $encrypted = Settings::seal($token);
        check($encrypted !== $token && Settings::token(['secret' => $encrypted]) === $token, 'token encryption roundtrip');
        $form = ['chestnov_action' => 'save', 'active' => 'Y', 'folder' => 'example.ru', 'token' => $token, 'interval' => '30', 'keep' => '4'];
        check(str_contains(optionsPage($moduleDir, $form), 'Сессия истекла') && Settings::read()['secret'] === '', 'settings reject invalid CSRF token');
        $html = optionsPage($moduleDir, $form + ['valid_session' => true]);
        check(str_contains($html, 'Настройки сохранены') && !str_contains($html, $token)
            && Settings::read()['keep'] === 4 && CAgent::$rows[1]['AGENT_INTERVAL'] === 1800, 'settings page saves encrypted token, retention and interval');
        $html = optionsPage($moduleDir, ['chestnov_action' => 'send', 'valid_session' => true]);
        check(Agent::isActive() && Agent::execute([])[1] === 'Выгрузка уже выполняется.', 'explicit activation enables transfers with concurrency protection');
        check(str_contains($html, 'Выгрузка уже выполняется.'), 'manual button uses the shared transfer lock');
        $toggle = $form;
        unset($toggle['active']);
        $toggle['token'] = '';
        $toggle['valid_session'] = true;
        optionsPage($moduleDir, $toggle);
        Agent::schedule(1800, soon: true);
        check(!Agent::isActive() && Settings::token(Settings::read()) === $token, 'disabling preserves token and pending continuation cannot reactivate agent');
        $html = optionsPage($moduleDir, ['chestnov_action' => 'send', 'valid_session' => true]);
        check(str_contains($html, 'Модуль выключен') && str_contains($html, 'formnovalidate disabled'), 'inactive module refuses manual submission');
        optionsPage($moduleDir, $toggle + ['active' => 'Y']);
        check(Agent::isActive() && count(CAgent::$rows) === 1, 'reactivation reuses the registered agent');

        $journal = \Chestnov\YaDiskBackup\Journal::class;
        $checkArchive = ['chestnov_action' => 'check_archive', 'valid_session' => true];
        check(str_contains(optionsPage($moduleDir, array_replace($checkArchive, ['valid_session' => false])), 'Сессия истекла')
            && str_contains(optionsPage($moduleDir, $checkArchive), 'нет локальных файлов'), 'archive check requires a session and explains an empty backup directory');
        $probe = ['chestnov_action' => 'probe', 'folder' => '..', 'valid_session' => true];
        optionsPage($moduleDir, $probe + ['logging' => 'Y']);
        check(!Settings::read()['logging'] && !$journal::recent(), 'an unsaved checkbox cannot enable logging');
        optionsPage($moduleDir, $form + ['logging' => 'Y', 'valid_session' => true]);
        optionsPage($moduleDir, $probe);
        $rows = $journal::recent();
        check(count($rows) === 2 && $rows[0]['ITEM_ID'] === 'Проверка подключения' && $rows[0]['SEVERITY'] === 'ERROR'
            && !str_contains(serialize($rows), $token), 'enabled journal records failed probes without credentials');
        Application::$connection->available = true;
        Agent::run(new MemoryDisk());
        optionsPage($moduleDir, ['chestnov_action' => 'send', 'valid_session' => true]);
        $rows = $journal::recent();
        check($rows[0]['ITEM_ID'] === 'Ручная выгрузка' && $rows[1]['ITEM_ID'] === 'Агент', 'journal distinguishes agent and manual operations');
        check(UploadJob::read()['state'] === 'queued', 'manual request persists a queue entry before any archive exists');
        optionsPage($moduleDir, array_replace($form, ['token' => 'changed-test-token', 'valid_session' => true]));
        $html = optionsPage($moduleDir, $probe);
        check(!Settings::read()['logging'] && $journal::recent() === $rows && str_contains($html, 'Ведение журнала выключено'),
            'disabling the journal stops new entries and preserves history');

        $savedEvents = \Bitrix\Main\Diag\EventLogger::$rows;
        $sample = $savedEvents[0];
        \Bitrix\Main\Diag\EventLogger::$rows = [];
        for ($i = 1; $i <= 503; $i++) {
            \Bitrix\Main\Diag\EventLogger::$rows[] = ['ITEM_ID' => "event-$i"] + $sample;
        }
        \Bitrix\Main\Diag\EventLogger::$rows[] = ['MODULE_ID' => 'other.module'] + $sample;
        \Bitrix\Main\Diag\EventLogger::$rows[] = ['AUDIT_TYPE_ID' => 'OTHER_EVENT'] + $sample;
        foreach ([10, 20, 50, 100, 200, 500] as $size) {
            $page = $journal::page(1, (string)$size);
            check(count($page['entries']) === $size && $page['entries'][0]['ITEM_ID'] === 'event-503'
                && $page['total'] === 503, "journal returns the newest $size matching events");
        }
        $page = $journal::page(-1, ['invalid']);
        check($page['number'] === 1 && $page['size'] === 10, 'invalid journal parameters use the defaults');
        $html = optionsPage($moduleDir, []);
        check(str_contains($html, '<option value="10" selected>10</option>') && str_contains($html, 'Страница 1 из 51'),
            'journal initially displays ten entries per page');
        $middle = uploadRequest($moduleDir, ['chestnov_journal' => 'page', 'journal_page' => '25', 'valid_session' => true])['html'];
        check(str_contains($middle, 'aria-current="page" aria-label="Страница 25 из 51"')
            && str_contains($middle, 'aria-label="Страница 1"') && str_contains($middle, 'aria-label="Страница 51"')
            && substr_count($middle, 'aria-hidden="true">…') === 2 && !str_contains($middle, 'aria-label="Страница 10"'),
            'journal pager provides direct navigation and limits the number of visible pages');
        $nav = ['chestnov_journal' => 'page', 'journal_page' => '9999', 'journal_size' => '500'];
        check(isset(uploadRequest($moduleDir, $nav)['error']), 'journal pagination requires a valid session');
        $html = uploadRequest($moduleDir, $nav + ['valid_session' => true])['html'];
        check(str_contains($html, 'Страница 2 из 2') && str_contains($html, '<option value="500" selected>500</option>')
            && substr_count($html, 'class="adm-list-table-row"') === 3 && str_contains($html, '>event-1<')
            && !str_contains($html, '>event-4<'), 'last journal page contains the three oldest events');
        $clear = ['chestnov_journal' => 'clear', 'journal_size' => '500'];
        check(isset(uploadRequest($moduleDir, $clear)['error']) && $journal::page()['total'] === 503,
            'clear without a valid session preserves every journal entry');
        $admin = $GLOBALS['USER'];
        $GLOBALS['USER'] = new class { public function IsAdmin() { return false; } };
        optionsPage($moduleDir, $clear + ['valid_session' => true]);
        $GLOBALS['USER'] = $admin;
        check($journal::page()['total'] === 503, 'non-admin cannot clear the journal');
        $html = uploadRequest($moduleDir, $clear + ['valid_session' => true])['html'];
        check($journal::page()['total'] === 0 && count(\Bitrix\Main\Diag\EventLogger::$rows) === 2
            && str_contains($html, 'data-journal-clear disabled') && str_contains($html, '<option value="500" selected>')
            && !Settings::read()['logging'], 'clear removes only module operations across all pages, preserving the settings');
        \Bitrix\Main\Diag\EventLogger::$rows = $savedEvents;

        $base = 'example.ru_20261130_020000_full_abc.tar.gz';
        $handle = fopen("$dir/$base", 'w+b');
        fwrite($handle, str_repeat("\0", 12) . 'LN' . pack('v', 1));
        ftruncate($handle, 500 * 1048576);
        fclose($handle);
        check(!isset(Backups::scan($dir)[$base]), 'missing last volume rejected');
        file_put_contents("$dir/$base.1", 'last');
        Backups::recordSuccess(['arc_name' => "$dir/$base.1"]);
        file_put_contents("$dir/example.ru_20261130_030000_full_new.tar", 'still writing');
        $copy = Backups::latest();
        check($copy['parts'][0]['name'] === $base && count($copy['parts']) === 2, 'latest finished copy selected over newer unconfirmed archive');
        $disk = new MemoryDisk();
        $root = '/example.ru';
        $disk->probe($root);
        check(count($disk->nodes) === 1, 'connection probe writes, verifies and removes test file');
        $owner = str_repeat('a', 32);
        $transfer = new Transfer($disk, $owner);
        for ($i = 1; $i <= 4; ++$i) {
            $old = "$root/2026-11-0" . $i . '_02-00-00';
            $disk->mkdir($old);
            $disk->tag($old, ['chestnov_owner' => $i === 1 ? 'someone-else' : $owner, 'chestnov_complete' => 'Y']);
        }
        $disk->capacity = 1;
        try { $transfer->step($root, $dir, $copy, 3); throw new LogicException('expected insufficient quota'); }
        catch (RuntimeException $e) { check($e->getCode() === 507 && count($disk->sent) === 1, 'insufficient quota stops before sending any backup bytes'); }
        $disk->capacity = PHP_INT_MAX;
        [$done] = $transfer->step($root, $dir, $copy, 3);
        check(!$done && count($disk->sent) === 2, '500 MiB streamed in one step');
        $disk->interrupt = true;
        try { $transfer->step($root, $dir, $copy, 3); throw new LogicException('missing simulated failure'); }
        catch (RuntimeException $e) { check($e->getMessage() === 'simulated interruption', 'interrupted transfer'); }
        check((bool)$disk->info("$root/2026-11-02_02-00-00"), 'interruption preserves previous copies');
        $disk->interrupt = false;
        $disk->capacity = strlen('last');
        [$done] = $transfer->step($root, $dir, $copy, null);
        $disk->capacity = PHP_INT_MAX;
        check($done && count($disk->sent) === 3 && (bool)$disk->info("$root/2026-11-02_02-00-00"), 'retry skips confirmed volume and unlimited retention preserves copies');
        $transfer->step($root, $dir, $copy, 3);
        check(count($disk->sent) === 3 && !$disk->info("$root/2026-11-02_02-00-00") && (bool)$disk->info("$root/2026-11-01_02-00-00"), 'no duplicate upload; only oldest owned copy rotated');
        $small = 'site_20261130_040000_full_test.tar';
        file_put_contents("$dir/$small", str_repeat('A', 4 * 1048576 + 7));
        file_put_contents("$dir/$small.1", 'second');
        $source = Backups::scan($dir)[$small];
        $folder = $source['date'];
        $path = "$root/$folder";
        $transfer->step($root, $dir, $source, null);
        $disk->observeUpload = static function () use ($disk, $path, $small): void {
            --$disk->nodes["$path/$small"]['size'];
        };
        try { $transfer->step($root, $dir, $source, 1); throw new LogicException('final size mismatch expected'); }
        catch (RuntimeException $e) {
            check(str_contains($e->getMessage(), "$small не совпал: на сайте 4194311 байт, на Диске 4194310 байт"),
                'final verification reports both sizes when an earlier volume is truncated during the last upload');
        }
        check(($disk->info($path)['custom_properties']['chestnov_complete'] ?? '') !== 'Y' && $disk->info("$root/" . $copy['date']),
            'failed integrity check prevents completion and rotation');
        $disk->observeUpload = null;
        $transfer->step($root, $dir, $source, null);
        check($disk->info($path)['custom_properties']['chestnov_complete'] === 'Y' && end($disk->sent) === "$path/$small",
            'retry repairs the truncated volume and verifies the whole copy');
        $sent = count($disk->sent);
        $renamed = 'site_20261130_050000_full_renamed.tar';
        rename("$dir/$small", "$dir/$renamed");
        rename("$dir/$small.1", "$dir/$renamed.1");
        $other = Backups::scan($dir)[$renamed];
        [$done, $message] = $transfer->step($root, $dir, $other, null);
        check($done && str_contains($message, 'уже есть') && count($disk->sent) === $sent && !$disk->info("$root/" . $other['date']),
            'identical multipart content with new names and dates creates no cloud folder');
        $disk->nodes["$path/$small.1"]['sha256'] = hash('sha256', 'broken');
        rename("$dir/$renamed", "$dir/$small");
        rename("$dir/$renamed.1", "$dir/$small.1");
        $transfer->step($root, $dir, $source, null);
        check(end($disk->sent) === "$path/$small.1" && count($disk->sent) === $sent + 1, 'same-size changed volume is repaired');
        foreach ([$small, "$small.1"] as $name) { $disk->contents["$path/$name"] = file_get_contents("$dir/$name"); }
        $cloud = new CloudCopies($disk, $root);
        check($cloud->copies()[0] === $folder && count($cloud->copies()) === 2, 'cloud catalog lists only complete backup folders');
        $down = new Download($disk, $root, $dir);
        $job = $down->start($folder);
        $resourceId = $cloud->folderIds()[$folder];
        $retentionDisk = clone $disk;
        $newer = "$root/2026-12-01_12-00-00";
        $retentionDisk->mkdir($newer);
        $retentionDisk->tag($newer, ['chestnov_owner' => $owner, 'chestnov_complete' => 'Y']);
        (new \Chestnov\YaDiskBackup\BackupRetention($retentionDisk, $owner))->rotate($root, 1, $newer);
        check((bool)$retentionDisk->info($path) && (bool)$retentionDisk->info($newer),
            'retention preserves the active download even when it exceeds the configured limit');
        try { $cloud->moveToTrash($folder, $resourceId); throw new LogicException('active download deletion expected to fail'); }
        catch (RuntimeException $e) { check(str_contains($e->getMessage(), 'скачивание') && $disk->info($path), 'download in progress protects its cloud folder'); }
        $id = $job['id'];
        $disk->interrupt = true;
        try { $down->step($id); throw new LogicException('expected interruption'); } catch (RuntimeException $e) {}
        check($down->start($folder)['bytes'] === 0, 'failed range does not advance confirmed bytes');
        $disk->interrupt = false;
        $disk->contents["$path/$small"] = 'short';
        try { $down->step($id); throw new LogicException('expected incomplete range'); }
        catch (RuntimeException $e) {
            check($e->getMessage() === 'Incomplete download range' && $down->status()['bytes'] === 0,
                'short range rejected by storage before confirming progress');
        }
        $disk->contents["$path/$small"] = file_get_contents("$dir/$small");
        $partial = $down->step($id);
        check($partial['bytes'] === 4 * 1048576 && $partial['bytes'] < $partial['total']
            && $down->start($folder)['bytes'] === $partial['bytes'], 'range progress resumes after reopening the tab');
        $disk->contents["$path/$small.1"] = 'broken';
        try {
            for ($i = 0; $i < 10; ++$i) { $down->step($id); }
            throw new LogicException('missing checksum error');
        } catch (RuntimeException $e) { check(str_contains($e->getMessage(), 'сумма'), 'corrupt download rejected before publishing'); }
        $disk->contents["$path/$small.1"] = 'second';
        do { $finished = $down->step($id); } while (!$finished['done']);
        check($finished['bytes'] === $finished['total'] && file_get_contents("$dir/" . $finished['base'] . '.1') === 'second'
            && hash_file('sha256', "$dir/" . $finished['base']) === hash_file('sha256', "$dir/$small"), 'all verified local volumes published together');
        check($down->start($folder) === $finished && $down->step($id) === $finished, 'repeat download and lost completion response reuse the verified archive');
        unlink("$dir/" . $finished['base']);
        $cancel = $down->start($folder);
        $down->step($cancel['id']);
        $down->cancel($cancel['id']);
        check(Download::pending() === null && !glob("$dir/.chestnov-*.part"), 'cancellation clears staged files');
        $queuedDownload = $down->enqueue($folder, Settings::read());
        $callback = end(CAgent::$rows)['NAME'];
        preg_match("/run\('([a-f0-9]{24})'\)/", $callback, $worker);
        check($queuedDownload['total'] === 0 && $down->enqueue($folder, Settings::read())['id'] === $queuedDownload['id'],
            'download queues without reading the archive and repeated start reuses the job');
        $disk->interrupt = true;
        check(Download::run($worker[1], $disk) === $callback && $down->status()['retry'] !== '' && !$down->status()['paused'],
            'download agent keeps its job and reports a retry after a network timeout');
        $disk->interrupt = false;
        do { $again = Download::run($worker[1], $disk); } while ($again);
        check($down->status()['done'] && $down->status()['id'] === $queuedDownload['id']
            && is_file("$dir/" . $down->status()['base']), 'download agent publishes the archive with no browser steps');
        $queuedDownload = $down->enqueue($folder, Settings::read());
        $down->cancel($queuedDownload['id']);
        check(Download::pending() === null, 'a queued download can be cancelled before the worker starts');
        $cloudStart = ['chestnov_cloud' => 'start', 'folder' => $folder];
        check(isset(uploadRequest($moduleDir, $cloudStart)['error']), 'cloud queue requires a valid session');
        $enqueued = uploadRequest($moduleDir, $cloudStart + ['valid_session' => true])['result'];
        $read = uploadRequest($moduleDir, ['chestnov_cloud' => 'status', 'valid_session' => true])['result'];
        check($read['id'] === $enqueued['id'] && $read['bytes'] === 0, 'cloud status reads the queue without starting network I/O');
        uploadRequest($moduleDir, ['chestnov_cloud' => 'cancel', 'job' => $read['id'], 'valid_session' => true]);
        check(Download::pending() === null, 'cloud cancel removes a queued task');
        file_put_contents("$dir/$small.1", 'change');
        touch("$dir/$small.1", $source['parts'][1]['mtime']);
        $changed = Backups::scan($dir)[$small];
        $transfer->step($root, $dir, $changed, null);
        $transfer->step($root, $dir, $changed, null);
        check($source['fingerprint'] === $changed['fingerprint']
            && $disk->nodes["$path/$small.1"]['sha256'] === hash('sha256', 'second')
            && count($cloud->copies()) === 3, 'changed content with identical names, sizes and timestamps preserves both backups');
        try { $cloud->moveToTrash($folder, 'previous-id'); throw new LogicException('stale delete expected to fail'); }
        catch (RuntimeException $e) { check(str_contains($e->getMessage(), 'изменилась') && $disk->info($path), 'stale row cannot remove a replacement folder'); }
        $cloud->moveToTrash($folder, $resourceId);
        check(!in_array($folder, $cloud->copies(), true) && !$disk->info("$path/$small.1") && count($cloud->copies()) === 2
            && is_file("$dir/$small"), 'manual deletion affects only the selected cloud backup and its volumes');
        Backups::recordSuccess(['arc_name' => "$dir/$small"]);
        $background = new MemoryDisk();
        Agent::run($background);
        check(UploadJob::read()['state'] === 'error' && !$background->sent, 'changed destination releases pending job without uploading');
        $denied = uploadRequest($moduleDir, ['chestnov_upload' => 'start']);
        check(isset($denied['error']) && UploadJob::read()['state'] === 'error', 'upload endpoint rejects an invalid session');
        $previousJob = UploadJob::read();
        $html = optionsPage($moduleDir, $checkArchive);
        check(str_contains($html, $small) && str_contains($html, 'самый большой том') && str_contains($html, 'доступны для чтения')
            && UploadJob::read() === $previousJob, 'archive check reports readable volumes and leaves the queue untouched');
        $savedSettings = \Bitrix\Main\Config\Option::get(Settings::ID, 'settings');
        \Bitrix\Main\Config\Option::set(Settings::ID, 'settings', json_encode(array_replace(Settings::read(), ['logging' => true])));
        $asyncDisk = new class extends MemoryDisk {
            public bool $visible = false;
            private ?Closure $remember = null;
            public function trackUpload(?array $session, Closure $remember): void {
                parent::trackUpload($session, $remember);
                $this->remember = $remember;
            }
            public function upload(string $path, $stream, int $size, ?Closure $progress = null): void {
                parent::upload($path, $stream, $size, $progress);
                if (count($this->sent) === 1) {
                    ($this->remember)(['path' => $path, 'acceptedAt' => time(), 'size' => $size, 'sha256' => $this->nodes[$path]['sha256']]);
                    throw new \Chestnov\YaDiskBackup\UploadPending('Диск принял первый том (HTTP 202).');
                }
            }
            public function info(string $path): array {
                return !$this->visible && $path === ($this->sent[0] ?? null) ? [] : parent::info($path);
            }
        };
        Agent::enqueue(Settings::read());
        Agent::run($asyncDisk);
        $publishing = UploadJob::read();
        $view = UploadJob::view($publishing, true);
        check($publishing['state'] === 'publishing' && $view['canCancel'] && $view['busy']
            && str_contains($view['telemetry'], 'Проверка публикации') && $journal::recent()[0]['SEVERITY'] !== 'ERROR',
            'HTTP 202 remains active, cancellable, and is logged as a publication wait');
        Agent::run($asyncDisk);
        check(UploadJob::read() === $publishing && str_contains(Agent::enqueue(Settings::read()), 'уже выполняется'),
            'scheduled check and manual start cannot duplicate a pending publication');
        $publishing['nextTry'] = 0;
        UploadJob::save($publishing);
        Agent::run($asyncDisk);
        $publishing = UploadJob::read();
        check($publishing['state'] === 'publishing' && count($asyncDisk->sent) === 1, 'a pending publication polls without a second upload');
        $asyncDisk->visible = true;
        $publishing['nextTry'] = 0;
        UploadJob::save($publishing);
        Agent::run($asyncDisk);
        check(UploadJob::read()['state'] === 'done' && count(array_unique($asyncDisk->sent)) === 2 && count($asyncDisk->sent) === 2,
            'agent continues to next volume and verifies the whole archive once publication is visible');
        $patchDisk = new class extends MemoryDisk {
            public bool $failPatch = true;
            public function tag(string $path, array $properties): void {
                if ($this->failPatch && isset($properties['chestnov_owner'])) {
                    throw new RuntimeException('Temporary metadata failure', 503);
                }
                parent::tag($path, $properties);
            }
        };
        Agent::enqueue(Settings::read());
        Agent::run($patchDisk);
        $failedPatch = UploadJob::read();
        $receipt = $failedPatch['createdFolder'];
        check($failedPatch['state'] === 'retry' && $receipt['resource_id'] === $patchDisk->info($receipt['path'])['resource_id'] && !$patchDisk->sent,
            'folder identity is durable in the job before the first ownership PATCH');
        Agent::cancel(UploadJob::id($failedPatch));
        Agent::enqueue(Settings::read());
        $patchDisk->failPatch = false;
        Agent::run($patchDisk);
        Agent::run($patchDisk);
        check(UploadJob::read()['state'] === 'done' && dirname($patchDisk->sent[0]) === $receipt['path']
            && $patchDisk->info($receipt['path'])['resource_id'] === $receipt['resource_id'],
            'a manual restart restores the exact created folder for the same pinned copy');
        $delayedFolder = new class extends MemoryDisk {
            public bool $delayed = true;
            public function info(string $path): array {
                if ($this->delayed && isset($this->nodes[$path]) && substr_count($path, '/') === 1) {
                    $this->delayed = false;
                    return [];
                }
                return parent::info($path);
            }
        };
        Agent::enqueue(Settings::read());
        Agent::run($delayedFolder);
        $retryFolder = UploadJob::read();
        check($retryFolder['state'] === 'retry' && !$delayedFolder->sent && str_contains($retryFolder['message'], 'основной папки'),
            'no volume PUT until the newly created root becomes visible');
        $retryFolder['nextTry'] = 0;
        UploadJob::save($retryFolder);
        Agent::run($delayedFolder);
        Agent::run($delayedFolder);
        check(UploadJob::read()['state'] === 'done' && count($delayedFolder->sent) === 2,
            'agent resumes normally once Disk confirms the root folder');
        Agent::enqueue(Settings::read());
        Agent::run(new class extends MemoryDisk {
            public function upload(string $path, $stream, int $size, ?Closure $progress = null): void {
                throw new Error('Undefined constant "CURLOPT_TEST_MISSING"');
            }
        });
        $failed = UploadJob::read();
        $entries = $journal::recent();
        check($failed['state'] === 'error' && $failed['bytes'] === 0 && str_contains($failed['message'], 'Выгрузка тома 1 из 2')
            && str_contains($failed['message'], 'CURLOPT_TEST_MISSING') && str_contains($failed['message'], PHP_SAPI)
            && $entries[0]['DESCRIPTION'] === $failed['message'] && str_contains($entries[1]['DESCRIPTION'], 'самый большой том'),
            'zero-byte PHP failure records the archive summary, volume, cause and agent environment');
        $secretError = $journal::failure('Передача', new RuntimeException('https://example.test/secret?token=' . $token));
        check(str_contains($secretError, 'RuntimeException') && !str_contains($secretError, $token) && !str_contains($secretError, 'https://'),
            'unknown third-party exceptions expose their type and source without copying credentials');
        \Bitrix\Main\Config\Option::set(Settings::ID, 'settings', $savedSettings);
        $queued = uploadRequest($moduleDir, ['chestnov_upload' => 'start', 'valid_session' => true]);
        check($queued['upload']['busy'] && $queued['upload']['state'] === 'queued', 'start endpoint returns queued state immediately');
        check(UploadJob::read()['state'] === 'queued' && !$background->sent
            && str_contains(Agent::execute(Settings::read())[1], 'уже выполняется'), 'repeated manual enqueue keeps one waiting job');
        $background->observeUpload = static function () use ($moduleDir): void {
            $view = uploadRequest($moduleDir, ['chestnov_upload' => 'status', 'valid_session' => true])['upload'];
            check($view['busy'] && $view['percent'] > 0 && $view['percent'] < 100
                && str_contains(optionsPage($moduleDir, []), 'value="' . $view['percent'] . '"'),
                'a freshly opened page displays live progress within a volume');
            check(str_contains(Agent::execute(Settings::read())[1], 'уже выполняется'), 'in-flight transfer rejects a second launch');
        };
        Agent::run($background);
        $waiting = UploadJob::read();
        check($waiting['state'] === 'running' && $waiting['source'] === 'Ручная выгрузка' && $waiting['archive'] === $small
            && $waiting['bytes'] === filesize("$dir/$small") && $GLOBALS['pPERIOD'] === 15, 'worker checkpoints progress and schedules continuation');
        check(str_contains(Agent::execute(Settings::read())[1], 'уже выполняется') && UploadJob::read() === $waiting,
            'queued archive stays reserved between worker runs');
        file_put_contents("$dir/site_20261130_080000_new.tar", 'new archive');
        Backups::recordSuccess(['arc_name' => "$dir/site_20261130_080000_new.tar"]);
        $background->observeUpload = null;
        $background->interrupt = true;
        Agent::run($background);
        $retry = UploadJob::read();
        check(str_contains(UploadJob::view($retry, true)['telemetry'], 'Следующая попытка'), 'retry status shows the scheduled retry time');
        check($retry['state'] === 'retry' && $retry['archive'] === $small && $GLOBALS['pPERIOD'] === 30, 'network failure schedules the same archive for retry');
        check(str_contains($retry['message'], 'Выгрузка тома 2 из 2'), 'retry diagnostics identify the affected volume');
        $background->interrupt = false;
        Agent::run($background);
        check(count($background->sent) === 1 && UploadJob::read() === $retry, 'early hit respects retry delay');
        $retry['nextTry'] = time() - 1;
        UploadJob::save($retry);
        Agent::run($background);
        $finishedUpload = UploadJob::view(UploadJob::read(), true);
        $sample = array_replace(UploadJob::read(), ['state' => 'running', 'speed' => 2 * 1048576, 'advancedAt' => time()]);
        check(str_contains(UploadJob::view($sample, true)['telemetry'], '2,00 МиБ/с')
            && !str_contains(UploadJob::view(array_replace($sample, ['advancedAt' => time() - 60]), true)['telemetry'], 'МиБ/с'),
            'speed uses recent progress and disappears when bytes stop moving');
        $health = UploadJob::health(Settings::read());
        check(str_contains($health['copy'], '30.11.2026 04:00:00') && $health['agent'] !== 'Нет данных',
            'verified archive date and agent heartbeat are distinct');
        check(str_contains(UploadJob::health(array_replace(Settings::read(), ['folder' => 'elsewhere']))['copy'], 'Ожидается'),
            'changing the destination hides the old verified archive');
        $saved = \Bitrix\Main\Config\Option::get(Settings::ID, 'verified_copy');
        $oldCopy = json_decode($saved, true);
        $oldCopy['folder'] = date('Y-m-d_H-i-s', time() - 50 * 3600) . '_0123456789abcdef';
        $oldCopy['verified'] = time();
        \Bitrix\Main\Config\Option::set(Settings::ID, 'verified_copy', json_encode($oldCopy));
        check(UploadJob::health(Settings::read())['stale'] && !UploadJob::health(array_replace(Settings::read(), ['freshHours' => 72]))['stale'],
            'verifying an old archive today does not reset its age, and the threshold is independent of the agent interval');
        \Bitrix\Main\Config\Option::set(Settings::ID, 'verified_copy', $saved);
        check(!$finishedUpload['busy'] && $finishedUpload['percent'] === 100 && $finishedUpload['archive'] === $small
            && count($background->sent) === 2, 'agent completes the pinned backup after closing the page despite a newer archive');
        Agent::run($background);
        check(UploadJob::read()['source'] === 'Агент' && count($background->sent) === 3, 'scheduled upload acquires the slot after completion');
        $start = ['chestnov_upload' => 'start', 'valid_session' => true];
        $queued = uploadRequest($moduleDir, $start)['upload'];
        $cancel = ['chestnov_upload' => 'cancel', 'upload_id' => $queued['id'], 'valid_session' => true];
        $html = optionsPage($moduleDir, []);
        check(str_contains($html, 'value="cancel_upload" formnovalidate') && !str_contains($html, 'value="send" formnovalidate'), 'only cancel is rendered while queued');
        $cancelled = uploadRequest($moduleDir, $cancel)['upload'];
        check(!$cancelled['busy'] && $cancelled['state'] === 'cancelled' && str_contains(optionsPage($moduleDir, []), 'value="send" formnovalidate'),
            'cancel before pickup restores the start button');
        Agent::run($background);
        check(UploadJob::read()['state'] === 'cancelled', 'scheduler respects deliberate cancellation');
        $queuedAgain = uploadRequest($moduleDir, $start)['upload'];
        check(uploadRequest($moduleDir, $cancel)['upload']['state'] === 'queued', 'stale cancel cannot stop a new job');
        file_put_contents("$dir/site_20261130_090000_final.tar", 'cancel during an actual transfer');
        Backups::recordSuccess(['arc_name' => "$dir/site_20261130_090000_final.tar"]);
        $background->observeUpload = static function () use ($moduleDir, $queuedAgain): void {
            $response = uploadRequest($moduleDir, ['chestnov_upload' => 'cancel', 'upload_id' => $queuedAgain['id'], 'valid_session' => true]);
            check($response['upload']['busy'] && !$response['upload']['canCancel'], 'cancel during PUT returns immediately and reports stopping');
        };
        Agent::run($background);
        check(UploadJob::read()['state'] === 'cancelled', 'worker acknowledges cancellation during upload');
        $background->observeUpload = null;
        Agent::run($background);
        check(UploadJob::read()['state'] === 'cancelled', 'cancelled archive stays stopped on scheduled run');
        file_put_contents("$dir/site_20261130_100000_final.tar", 'next archive');
        Backups::recordSuccess(['arc_name' => "$dir/site_20261130_100000_final.tar"]);
        Agent::run($background);
        check(UploadJob::read()['archive'] === 'site_20261130_100000_final.tar' && UploadJob::read()['state'] === 'done', 'new automatic backup still runs after cancellation');
        $GLOBALS['APPLICATION'] = new class {
            public string $message = '';
            public function GetCurPage() { return '/bitrix/admin/partner_modules.php'; }
            public function IncludeAdminFile($title, $path) { include $path; }
            public function ThrowException($message) { $this->message = $message; }
            public function GetException() { return $this; }
            public function GetString() { return $this->message; }
        };
        $confirm = ['chestnov_uninstall' => 'Y', 'step' => '2', 'valid_session' => true];
        foreach ([[], ['chestnov_uninstall' => 'Y', 'step' => '2']] as $post) {
            \Bitrix\Main\Context::$post = $post;
            ob_start();
            $installer->DoUninstall();
            $form = ob_get_clean();
            check(ModuleManager::$installed && CAgent::$rows && str_contains($form, 'name="delete_settings" value="Y" checked')
                && str_contains($form, 'name="delete_journal" value="Y" checked'), 'preview and invalid session only show uninstall choices');
        }
        \Bitrix\Main\Context::$post = $confirm + ['delete_settings' => 'Y', 'delete_journal' => 'Y'];
        Application::$connection->available = false;
        ob_start();
        $installer->DoUninstall();
        $busy = ob_get_clean();
        check(ModuleManager::$installed && CAgent::$rows && str_contains($busy, 'повторите удаление'), 'active transfer prevents partial uninstall');
        Application::$connection->available = true;
        $option = \Bitrix\Main\Config\Option::class;
        $settings = $option::get(Settings::ID, 'settings');
        $owner = $option::get(Settings::ID, 'owner');
        foreach ([[false, false], [false, true], [true, false], [true, true]] as [$deleteSettings, $deleteJournal]) {
            $option::set(Settings::ID, 'settings', $settings);
            $option::set(Settings::ID, 'owner', $owner);
            $option::set(Settings::ID, 'upload_job', '{"state":"queued"}');
            $option::set(Settings::ID, 'download', '{"id":"testjob","root":"/test","folder":"test","base":"restore.tar","parts":[{}]}');
            file_put_contents("$dir/.chestnov-testjob-0.part", 'unfinished');
            $other = ['MODULE_ID' => 'main', 'AUDIT_TYPE_ID' => 'OTHER'];
            \Bitrix\Main\Diag\EventLogger::$rows = [$other, ['MODULE_ID' => Settings::ID, 'AUDIT_TYPE_ID' => 'CHESTNOV_BACKUP_OPERATION']];
            \Bitrix\Main\Context::$post = $confirm;
            if ($deleteSettings) { \Bitrix\Main\Context::$post['delete_settings'] = 'Y'; }
            if ($deleteJournal) { \Bitrix\Main\Context::$post['delete_journal'] = 'Y'; }
            $installer->DoUninstall();
            check(!ModuleManager::$installed && !EventManager::$events && !CAgent::$rows
                && $option::get(Settings::ID, 'settings') === ($deleteSettings ? '' : $settings)
                && $option::get(Settings::ID, 'owner') === ($deleteSettings ? '' : $owner)
                && $option::get(Settings::ID, 'upload_job') === '' && $option::get(Settings::ID, 'download') === ''
                && !file_exists("$dir/.chestnov-testjob-0.part") && is_file("$dir/$small")
                && count(\Bitrix\Main\Diag\EventLogger::$rows) === ($deleteJournal ? 1 : 2)
                && \Bitrix\Main\Diag\EventLogger::$rows[0] === $other, 'uninstall respects settings and journal choices and preserves archives');
            $installer->DoInstall();
            check(!Agent::isActive() && ($deleteSettings || Settings::read()['secret'] !== '')
                && CAgent::$rows[1]['AGENT_INTERVAL'] === Settings::read()['interval'] * 60,
                'reinstall starts disabled and honours saved token and interval');
        }
        echo 'Peak memory: ' . memory_get_peak_usage(true) . " bytes\n";
    } finally {
        foreach (new DirectoryIterator($dir) as $file) {
            if ($file->isFile()) { unlink($file->getPathname()); }
        }
        rmdir($dir);
        rmdir(dirname($dir));
        rmdir(Application::$root);
    }
}
