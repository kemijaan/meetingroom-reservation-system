<?php
// Edit $email and $password below, run once, then DELETE this file.
// Requires config.php in the same folder that defines $mysqli.

require_once 'config.php';

// === EDIT THESE ===
$email = 'email@email.com';
$password = 'Password';
// ==================

if (empty($email) || empty($password)) {
    exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT);

// check if account exists
if ($stmt = $mysqli->prepare("SELECT accountID FROM account WHERE accountEmail = ?")) {
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $stmt->store_result();

    if ($stmt->num_rows > 0) {
        $stmt->close();
        if ($upd = $mysqli->prepare("UPDATE account SET accountPassword = ?, userRole = 'admin' WHERE accountEmail = ?")) {
            $upd->bind_param('ss', $hash, $email);
            $upd->execute();
            $upd->close();
        }
    } else {
        $stmt->close();
        $username = 'Admin';
        if ($ins = $mysqli->prepare("INSERT INTO account (accountEmail, accountPassword, userName, userRole) VALUES (?, ?, ?, 'admin')")) {
            $ins->bind_param('sss', $email, $hash, $username);
            $ins->execute();
            $ins->close();
        }
    }
}

$mysqli->close();
exit(0);
