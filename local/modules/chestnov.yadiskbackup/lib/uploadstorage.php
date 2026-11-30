<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

interface UploadStorage extends MutableCatalog
{
    public function freeBytes(): int;
    public function ensureRoot(string $path): void;
    public function mkdir(string $path): void;
    public function tag(string $path, array $properties): void;
    public function upload(string $path, $stream, int $size, ?\Closure $progress = null): void;
}
