<?php
declare(strict_types=1);

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    return;
}

$error = $GLOBALS['APPLICATION']->GetException();
if ($error) {
    CAdminMessage::ShowMessage(['TYPE' => 'ERROR', 'MESSAGE' => $error->GetString(), 'HTML' => false]);
}
