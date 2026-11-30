<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

interface RetentionPolicy
{
    public function rotate(string $root, int $limit, string $current): void;
}
