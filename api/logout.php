<?php
declare(strict_types=1);
// POST /api/logout.php -> 200 {}
require __DIR__ . '/lib/bootstrap.php';
endpoint('logout');
require_method('POST');
start_session();
$_SESSION = [];
session_destroy();
ok([]);
