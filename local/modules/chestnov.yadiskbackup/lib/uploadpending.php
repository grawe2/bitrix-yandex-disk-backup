<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

final class UploadPending extends \RuntimeException
{
    public function __construct(string $message, public readonly ?string $sha256 = null)
    {
        parent::__construct($message);
    }
}
