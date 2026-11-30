<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

interface DiskReader extends DiskCatalog
{
    /** Записывает ровно $length байт в поток или выбрасывает исключение. */
    public function downloadRange(string $path, int $offset, int $length, int $size, $destination): void;
}
