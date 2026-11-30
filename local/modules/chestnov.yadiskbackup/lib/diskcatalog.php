<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

interface DiskCatalog
{
    public function info(string $path): array;
    public function children(string $path): iterable;
}
