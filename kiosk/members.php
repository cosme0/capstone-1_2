<?php
// Manage the member logins of the kiosk from a terminal.
//   php members.php list
//   php members.php add <user> <password> [user|admin]
//   php members.php set <user> <password>
//   php members.php role <user> <user|admin>
//   php members.php remove <user>
declare(strict_types=1);

require __DIR__ . '/lib/auth.php';

$args = array_slice($argv, 1);
$cmd = $args[0] ?? 'list';

if ($cmd === 'list') {
    $rows = member_rows();
    if ($rows === []) {
        echo "No members yet.\n";
    }
    foreach ($rows as $user => $row) {
        echo str_pad($user, 24) . $row['role'] . "\n";
    }
    exit(0);
}

if ($cmd === 'add') {
    $user = (string)($args[1] ?? '');
    $password = (string)($args[2] ?? '');
    $role = (string)($args[3] ?? 'user');
    if ($user === '' || $password === '') {
        fwrite(STDERR, "Usage: php members.php add <user> <password> [user|admin]\n");
        exit(2);
    }
    if (!in_array($role, ['user', 'admin'], true)) {
        fwrite(STDERR, "The type must be user or admin.\n");
        exit(2);
    }
    if (strlen($password) < 6) {
        fwrite(STDERR, "Use a password of 6 characters or more.\n");
        exit(1);
    }
    if (!add_member($user, $password, $role)) {
        fwrite(STDERR, "That name is taken, or it has bad characters.\n");
        exit(1);
    }
    echo 'Added ' . $user . ' as ' . $role . "\n";
    exit(0);
}

if ($cmd === 'set') {
    $user = (string)($args[1] ?? '');
    $password = (string)($args[2] ?? '');
    if ($user === '' || $password === '') {
        fwrite(STDERR, "Usage: php members.php set <user> <password>\n");
        exit(2);
    }
    if (!isset(member_rows()[$user])) {
        fwrite(STDERR, "No such member. Use add to make one.\n");
        exit(1);
    }
    if (!set_member_password($user, $password)) {
        fwrite(STDERR, "Use a password of 6 characters or more.\n");
        exit(1);
    }
    echo 'Password changed for ' . $user . "\n";
    exit(0);
}

if ($cmd === 'role') {
    $user = (string)($args[1] ?? '');
    $role = (string)($args[2] ?? '');
    if ($user === '' || !in_array($role, ['user', 'admin'], true)) {
        fwrite(STDERR, "Usage: php members.php role <user> <user|admin>\n");
        exit(2);
    }
    if (!isset(member_rows()[$user])) {
        fwrite(STDERR, "No such member.\n");
        exit(1);
    }
    if (!set_member_role($user, $role)) {
        fwrite(STDERR, "Could not change it. The last admin must stay.\n");
        exit(1);
    }
    echo 'Now ' . $user . ' is ' . $role . "\n";
    exit(0);
}

if ($cmd === 'remove') {
    $user = (string)($args[1] ?? '');
    if (!isset(member_rows()[$user])) {
        fwrite(STDERR, "No such member.\n");
        exit(1);
    }
    if (!remove_member($user)) {
        fwrite(STDERR, "Could not remove it. The last admin must stay.\n");
        exit(1);
    }
    echo 'Removed ' . $user . "\n";
    exit(0);
}

fwrite(STDERR, "Usage: php members.php list|add|set|role|remove ...\n");
exit(2);
