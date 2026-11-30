<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

interface MutableCatalog extends DiskCatalog
{
    public function remove(string $path): void;
}
