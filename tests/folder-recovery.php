<?php
declare(strict_types=1);

use Chestnov\YaDiskBackup\Backups;
use Chestnov\YaDiskBackup\Disk;
use Chestnov\YaDiskBackup\FolderNotReady;
use Chestnov\YaDiskBackup\Transfer;

if (PHP_SAPI !== 'cli') { exit; }
require __DIR__ . '/bootstrap.php';

final class FolderTestDisk extends Disk
{
    public array $nodes = [];
    public int $patchFailures = 0;
    public int $mkdirConflicts = 0;
    public array $racedPaths = [];
    public array $putPaths = [];
    public ?Closure $duringQuota = null;
    public ?string $deniedInfoPath = null;
    public bool $interruptUpload = false;
    public bool $suppliesId = true;
    public int $lookupStatusAfterCreate = 0;
    private ?string $justCreated = null;
    private int $sequence = 0;

    public function __construct() { $this->mkdir('/root'); }
    public function info(string $path): array
    {
        if ($path === $this->deniedInfoPath) { throw new RuntimeException('Mock denied metadata lookup', 403); }
        if ($path === $this->justCreated && $path !== '/root') {
            $this->justCreated = null;
            $status = $this->lookupStatusAfterCreate;
            $this->lookupStatusAfterCreate = 0;
            if ($status === 404) { return []; }
            if ($status) { throw new RuntimeException('Mock metadata request failed', $status); }
        }
        return $this->nodes[$path] ?? [];
    }
    public function freeBytes(): int
    {
        $action = $this->duringQuota;
        $this->duringQuota = null;
        $action?->__invoke();
        return 1000000;
    }
    public function children(string $path): iterable
    {
        foreach ($this->nodes as $child => $node) {
            if (dirname($child) === $path) { yield $node; }
        }
    }
    public function mkdir(string $path): void
    {
        if (isset($this->nodes[$path])) { throw new LogicException('Existing folder'); }
        $this->nodes[$path] = ['name' => basename($path), 'type' => 'dir'];
        if ($this->suppliesId) { $this->nodes[$path]['resource_id'] = 'id-' . ++$this->sequence; }
        $this->justCreated = $path;
        if ($this->mkdirConflicts > 0) {
            --$this->mkdirConflicts;
            $this->racedPaths[] = $path;
            throw new RuntimeException('Mock concurrent creation', 409);
        }
    }
    public function tag(string $path, array $properties): void
    {
        if (isset($properties['chestnov_owner']) && $this->patchFailures > 0) {
            --$this->patchFailures;
            throw new RuntimeException('Mock transient PATCH failure', 503);
        }
        $this->nodes[$path]['custom_properties'] = $properties + ($this->nodes[$path]['custom_properties'] ?? []);
    }
    public function upload(string $path, $stream, int $size, ?Closure $progress = null): void
    {
        $this->putPaths[] = $path;
        if ($this->interruptUpload) { throw new RuntimeException('Mock interrupted PUT', 503); }
        $this->nodes[$path] = ['type' => 'file', 'name' => basename($path), 'size' => $size, 'sha256' => hash('sha256', stream_get_contents($stream))];
    }
}

function expectFolder(bool $ok, string $message): void
{
    if (!$ok) { throw new LogicException($message); }
}

$directory = sys_get_temp_dir() . '/yadisk-folder-' . bin2hex(random_bytes(6));
mkdir($directory);
$name = 'site_20261201_010203.tar';
try {
    file_put_contents($directory . '/' . $name, 'local fixture');
    $copy = Backups::scan($directory)[$name];
    $primary = '/root/' . $copy['date'];
    $alternate = $primary . '_' . substr($copy['fingerprint'], 0, 16);
    $owner = str_repeat('a', 32);
    $receipt = [];
    $run = static function (FolderTestDisk $disk) use ($directory, $copy, $owner, &$receipt): array {
        $remember = static function (array $created) use (&$receipt): void { $receipt = $created; };
        return (new Transfer($disk, $owner, createdFolder: $receipt, rememberFolder: $remember))->step('/root', $directory, $copy, null);
    };
    $failedPatch = static function (FolderTestDisk $disk) use ($run): void {
        try {
            $run($disk);
        } catch (RuntimeException $error) {
            if ($error->getCode() === 503) { return; }
            throw $error;
        }
        throw new LogicException('Expected a retryable PATCH failure');
    };

    $disk = new FolderTestDisk();
    $disk->mkdir($primary);
    $disk->patchFailures = 3;
    for ($i = 0; $i < 3; ++$i) {
        $failedPatch($disk);
        expectFolder($receipt['path'] === $alternate && $receipt['resource_id'] === $disk->nodes[$alternate]['resource_id'], 'Checkpoint before PATCH');
        expectFolder(count($disk->nodes) === 3 && !isset($disk->nodes[$primary]['custom_properties']), 'Retry consumed another name or claimed an existing folder');
    }
    unset($disk->nodes[$primary]); // The first choice becomes free between agent runs.
    expectFolder($run($disk)[0] && isset($disk->nodes[$alternate . '/' . $name]) && !isset($disk->nodes[$primary]), 'Retry must finish in the checkpointed folder');

    $receipt = [];
    $disk = new FolderTestDisk();
    $legacy = [$primary, $alternate, $primary . '_' . substr(hash('sha256', hash_file('sha256', $directory . '/' . $name)), 0, 16)];
    foreach ($legacy as $path) {
        $disk->mkdir($path);
        $disk->nodes[$path . '/keep.txt'] = ['name' => 'keep.txt', 'type' => 'file'];
    }
    $before = $disk->nodes;
    $disk->mkdirConflicts = 1;
    $disk->patchFailures = 1;
    $failedPatch($disk);
    $fallback = $receipt['path'];
    expectFolder(!in_array($fallback, $legacy, true) && preg_match('~^' . preg_quote($primary, '~') . '_[a-f0-9]{16}$~D', $fallback)
        && count($disk->racedPaths) === 1 && $disk->racedPaths[0] !== $fallback, 'No separate usable fallback after mkdir conflict');
    $disk->interruptUpload = true;
    try { $run($disk); throw new LogicException('Expected an interrupted PUT'); }
    catch (RuntimeException $error) { expectFolder($error->getMessage() === 'Mock interrupted PUT', 'Unexpected fallback retry failure'); }
    expectFolder($receipt['path'] === $fallback && $disk->nodes[$fallback]['custom_properties']['chestnov_owner'] === $owner, 'PATCH retry lost its fallback folder');
    $receipt = []; // Older or cancelled job: only the remote ownership tags survive.
    unset($disk->nodes[$disk->racedPaths[0]]);
    $disk->interruptUpload = false;
    expectFolder($run($disk)[0] && $receipt['path'] === $fallback && isset($disk->nodes[$fallback . '/' . $name])
        && !isset($disk->nodes[$disk->racedPaths[0]]), 'Created another fallback instead of continuing the marked folder');
    expectFolder(array_intersect_key($disk->nodes, $before) === $before, 'Changed files or metadata of legacy folders');

    $receipt = [];
    $disk = new FolderTestDisk();
    foreach ($legacy as $path) { $disk->mkdir($path); }
    $disk->mkdirConflicts = 4;
    for ($retry = 0; $retry < 2; ++$retry) {
        try { $run($disk); throw new LogicException('Expected all paths to be occupied'); }
        catch (RuntimeException $error) { expectFolder(str_contains($error->getMessage(), 'заняты'), 'Unexpected conflict result'); }
        expectFolder(count($disk->nodes) === 8 && !$receipt, 'Collision retries must not claim or create unbounded folders');
    }

    $disk = new FolderTestDisk();
    $disk->patchFailures = 1;
    $direct = new Transfer($disk, $owner);
    try { $direct->step('/root', $directory, $copy, null); }
    catch (RuntimeException $error) { expectFolder($error->getCode() === 503, 'Unexpected direct retry error'); }
    expectFolder($direct->step('/root', $directory, $copy, null)[0] && isset($disk->nodes[$primary . '/' . $name])
        && !isset($disk->nodes[$alternate]), 'Direct step calls lost the created resource ID');

    foreach ([404, 503] as $status) {
        $receipt = [];
        $disk = new FolderTestDisk();
        $disk->lookupStatusAfterCreate = $status;
        try {
            $run($disk);
            throw new LogicException('Expected an unavailable creation identity');
        } catch (RuntimeException $error) {
            expectFolder($status === 404 ? $error instanceof FolderNotReady : $error->getCode() === $status, 'Lost metadata lookup status');
        }
        expectFolder(!$receipt && !$disk->putPaths && !isset($disk->nodes[$primary]['custom_properties']), 'Sent to a folder without confirming metadata');
        unset($disk->nodes[$primary]);
        $disk->mkdir($primary);
        $original = $disk->nodes[$primary];
        expectFolder($run($disk)[0] && $disk->nodes[$primary] === $original
            && isset($disk->nodes[$alternate . '/' . $name]), 'An unavailable initial lookup allowed adoption of a replacement');
    }

    foreach (['replacement', 'foreign-file', 'foreign-owner', 'missing-id'] as $change) {
        $receipt = [];
        $disk = new FolderTestDisk();
        $disk->suppliesId = $change !== 'missing-id';
        $disk->patchFailures = 1;
        $failedPatch($disk);
        if ($change === 'replacement') {
            unset($disk->nodes[$primary]);
            $disk->mkdir($primary);
        } elseif ($change === 'foreign-file') {
            $disk->nodes[$primary . '/' . $name] = ['type' => 'file', 'name' => $name, 'size' => 1, 'sha256' => 'foreign'];
        } elseif ($change === 'foreign-owner') {
            $disk->tag($primary, ['chestnov_owner' => 'different-owner']);
        } else {
            expectFolder(!$receipt, 'Cannot checkpoint an unknown resource ID');
        }
        $original = $disk->nodes[$primary];
        expectFolder($run($disk)[0] && isset($disk->nodes[$alternate . '/' . $name]), "No safe alternative in $change case");
        expectFolder($disk->nodes[$primary] === $original, "Claimed an unverified folder: $change");
        if ($change === 'foreign-file') {
            expectFolder($disk->nodes[$primary . '/' . $name]['sha256'] === 'foreign', 'Overwrote a file in a previously untagged folder');
        }
    }

    foreach (['deleted', 'replaced', 'access-denied'] as $change) {
        $receipt = [];
        $disk = new FolderTestDisk();
        $disk->duringQuota = static function () use ($change, $primary, $disk): void {
            if ($change === 'access-denied') {
                $disk->deniedInfoPath = $primary;
                return;
            }
            $tags = $disk->nodes[$primary]['custom_properties'];
            unset($disk->nodes[$primary]);
            if ($change === 'replaced') {
                $disk->mkdir($primary);
                $disk->tag($primary, $tags); // Even a full metadata copy has a different resource ID.
            }
        };
        try { $run($disk); throw new LogicException('Expected changed target detection before PUT'); }
        catch (RuntimeException $error) {
            expectFolder($change === 'access-denied' ? $error->getCode() === 403 : $error instanceof FolderNotReady, 'Incorrect folder diagnostic');
        }
        expectFolder(!$disk->putPaths, 'Sent to a target that changed after listing: ' . $change);
        $disk->deniedInfoPath = null;
        $target = $change === 'replaced' ? $alternate : $primary;
        expectFolder($run($disk)[0] && $disk->putPaths === [$target . '/' . $name], 'Recheck did not select a safe folder after ' . $change);
    }

    file_put_contents($directory . '/' . $name . '.1', 'second volume');
    $multi = Backups::scan($directory)[$name];
    $disk = new FolderTestDisk();
    $transfer = new Transfer($disk, $owner);
    $first = $primary . '/' . $name;
    expectFolder(!$transfer->step('/root', $directory, $multi, null)[0] && $disk->putPaths === [$first], 'Missing first volume');
    $initialId = $disk->nodes[$primary]['resource_id'];
    unset($disk->nodes[$primary], $disk->nodes[$first]);
    expectFolder(!$transfer->step('/root', $directory, $multi, null)[0] && $disk->nodes[$primary]['resource_id'] !== $initialId
        && $disk->putPaths === [$first, $first], 'Did not recreate the missing folder and restore its missing first volume');
    expectFolder($transfer->step('/root', $directory, $multi, null)[0] && $disk->putPaths === [$first, $first, $first . '.1'],
        'Archive completed without confirming the second volume in the new folder');
    echo "OK folder preparation before each PUT, repair between volumes, PATCH recovery, legacy collisions and replacement\n";
} finally {
    if (is_file($directory . '/' . $name . '.1')) { unlink($directory . '/' . $name . '.1'); }
    unlink($directory . '/' . $name);
    rmdir($directory);
}
