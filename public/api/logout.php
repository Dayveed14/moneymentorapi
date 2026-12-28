<?php
// POST /api/logout.php                 log out this device (the token stops working at once)
// POST /api/logout.php {"all": true}   log out every device on this account
declare(strict_types=1);
require_once __DIR__ . '/../../src/bootstrap.php';

require_method('POST');
$user = require_user();
$body = input_json();
if (!empty($body['all'])) {
    db()->prepare('UPDATE users SET token_version = token_version + 1 WHERE id = ?')->execute([$user['id']]);
} else {
    revoke_current_token();
}
json_out(['success' => true]);
