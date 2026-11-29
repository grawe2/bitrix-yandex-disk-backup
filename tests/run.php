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
        public function __construct(private array $rows) {}
        public static function getList(array $query) {
            $rows = array_filter(\Bitrix\Main\Diag\EventLogger::$rows, static fn($r) =>
                $r['MODULE_ID'] === $query['filter']['=MODULE_ID'] && $r['AUDIT_TYPE_ID'] === $query['filter']['=AUDIT_TYPE_ID']);
            return new self(array_slice(array_reverse($rows), 0, $query['limit']));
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
    use Chestnov\YaDiskBackup\{Agent, Backups, CloudCopies, Disk, Download, Settings, Transfer};
    use Bitrix\Main\{Application, EventManager, ModuleManager};

    class CModule {
        public $MODULE_VERSION, $MODULE_VERSION_DATE, $MODULE_NAME, $MODULE_DESCRIPTION, $PARTNER_NAME, $PARTNER_URI;
    }
    class CAgent {
        public static array $rows = [];
        public static function GetList($order, $filter) { return new self; }
        public function Fetch() { return self::$rows[1] ?? false; }
        public static function AddAgent($name, $module, $period, $interval, $dateCheck, $active, $next) {
            self::$rows[1] = ['ID' => 1, 'NAME' => $name, 'AGENT_INTERVAL' => $interval, 'ACTIVE' => $active];
            return 1;
        }
        public static function Update($id, $fields) { self::$rows[$id] = $fields + self::$rows[$id]; return $id; }
        public static function RemoveModuleAgents($module) { self::$rows = []; }
    }
    const B_PROLOG_INCLUDED = true;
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
    function optionsPage(string $moduleDir, array $post): string {
        \Bitrix\Main\Context::$post = $post;
        ob_start();
        include "$moduleDir/options.php";
        return ob_get_clean();
    }
    function ConvertTimeStamp($time, $format) { return date('Y-m-d H:i:s', $time); }
    function check(bool $ok, string $label): void {
        if (!$ok) { throw new RuntimeException($label); }
        echo "OK $label\n";
    }

    $moduleDir = dirname(__DIR__) . '/local/modules/chestnov.yadiskbackup';
    foreach (['disk', 'backups', 'cloudcopies', 'download', 'settings', 'transfer', 'journal', 'agent'] as $name) { require "$moduleDir/lib/$name.php"; }

    class MemoryDisk extends Disk {
        public array $nodes = [];
        public array $sent = [];
        public bool $interrupt = false;
        public array $contents = [];
        public function __construct() {}
        public function mkdir(string $path): void {
            $this->nodes[$path] = ['type' => 'dir', 'resource_id' => uniqid(), 'name' => basename($path)];
        }
        public function info(string $path): array { return $this->nodes[$path] ?? []; }
        public function tag(string $path, array $properties): void {
            $this->nodes[$path]['custom_properties'] = $properties + ($this->nodes[$path]['custom_properties'] ?? []);
        }
        public function upload(string $path, $stream, int $size): void {
            if ($this->interrupt) { throw new RuntimeException('simulated interruption'); }
            $hash = hash_init('sha256');
            $bytes = hash_update_stream($hash, $stream);
            if ($bytes !== $size) { throw new RuntimeException('stream size mismatch'); }
            $this->nodes[$path] = ['type' => 'file', 'name' => basename($path), 'size' => $bytes, 'sha256' => hash_final($hash)];
            $this->sent[] = $path;
        }
        public function downloadRange(string $path, int $offset, int $length, int $size, $destination): void {
            fwrite($destination, substr($this->contents[$path], $offset, $length));
            if ($this->interrupt) { throw new RuntimeException('interrupted'); }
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
        check(ModuleManager::$installed && count(EventManager::$events) === 2 && count(CAgent::$rows) === 1, 'installation registers agent and completion observers');
        check(!Agent::isActive() && str_contains(Agent::execute([])[1], 'Модуль выключен'), 'fresh install starts with transfers disabled');
        Agent::schedule(900, active: true);
        check(CAgent::$rows[1]['AGENT_INTERVAL'] === 900 && count(CAgent::$rows) === 1, 'interval updates existing agent');
        Application::$connection = new class {
            public function lock($name, $seconds) { return false; }
            public function startTransaction() {}
            public function commitTransaction() {}
            public function rollbackTransaction() {}
        };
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
        $probe = ['chestnov_action' => 'probe', 'folder' => '..', 'valid_session' => true];
        optionsPage($moduleDir, $probe + ['logging' => 'Y']);
        check(!Settings::read()['logging'] && !$journal::recent(), 'an unsaved checkbox cannot enable logging');
        optionsPage($moduleDir, $form + ['logging' => 'Y', 'valid_session' => true]);
        optionsPage($moduleDir, $probe);
        $rows = $journal::recent();
        check(count($rows) === 2 && $rows[0]['ITEM_ID'] === 'Проверка подключения' && $rows[0]['SEVERITY'] === 'ERROR'
            && !str_contains(serialize($rows), $token), 'enabled journal records failed probes without credentials');
        Agent::run();
        optionsPage($moduleDir, ['chestnov_action' => 'send', 'valid_session' => true]);
        $rows = $journal::recent();
        check($rows[0]['ITEM_ID'] === 'Ручная выгрузка' && $rows[1]['ITEM_ID'] === 'Агент', 'journal distinguishes agent and manual operations');
        optionsPage($moduleDir, $form + ['valid_session' => true]);
        $html = optionsPage($moduleDir, $probe);
        check(!Settings::read()['logging'] && $journal::recent() === $rows && str_contains($html, 'Ведение журнала выключено'),
            'disabling the journal stops new entries and preserves history');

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
        [$done] = $transfer->step($root, $dir, $copy, 3);
        check(!$done && count($disk->sent) === 2, '500 MiB streamed in one step');
        $disk->interrupt = true;
        try { $transfer->step($root, $dir, $copy, 3); throw new LogicException('missing simulated failure'); }
        catch (RuntimeException $e) { check($e->getMessage() === 'simulated interruption', 'interrupted transfer'); }
        check((bool)$disk->info("$root/2026-11-02_02-00-00"), 'interruption preserves previous copies');
        $disk->interrupt = false;
        [$done] = $transfer->step($root, $dir, $copy, null);
        check($done && count($disk->sent) === 3 && (bool)$disk->info("$root/2026-11-02_02-00-00"), 'retry skips confirmed volume and unlimited retention preserves copies');
        $transfer->step($root, $dir, $copy, 3);
        check(count($disk->sent) === 3 && !$disk->info("$root/2026-11-02_02-00-00") && (bool)$disk->info("$root/2026-11-01_02-00-00"), 'no duplicate upload; only oldest owned copy rotated');
        $small = 'site_20261130_040000_full_test.tar';
        file_put_contents("$dir/$small", str_repeat('A', 4 * 1048576 + 7));
        file_put_contents("$dir/$small.1", 'second');
        $source = Backups::scan($dir)[$small];
        $transfer->step($root, $dir, $source, null);
        $transfer->step($root, $dir, $source, null);
        $folder = $source['date'];
        $path = "$root/$folder";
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
        $id = $job['id'];
        $disk->interrupt = true;
        try { $down->step($id); throw new LogicException('expected interruption'); } catch (RuntimeException $e) {}
        check($down->start($folder)['bytes'] === 0, 'failed range does not advance confirmed bytes');
        $disk->interrupt = false;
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
        file_put_contents("$dir/$small.1", 'change');
        touch("$dir/$small.1", $source['parts'][1]['mtime']);
        $changed = Backups::scan($dir)[$small];
        $transfer->step($root, $dir, $changed, null);
        $transfer->step($root, $dir, $changed, null);
        check($source['fingerprint'] === $changed['fingerprint']
            && $disk->nodes["$path/$small.1"]['sha256'] === hash('sha256', 'second')
            && count($cloud->copies()) === 3, 'changed content with identical names, sizes and timestamps preserves both backups');
        $installer->DoUninstall();
        check(!ModuleManager::$installed && !EventManager::$events && !CAgent::$rows, 'uninstallation cleans registration');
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
