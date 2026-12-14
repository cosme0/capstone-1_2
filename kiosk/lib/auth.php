<?php
declare(strict_types=1);

require_once __DIR__ . '/store.php';

/** All members: user name => ['hash' => ..., 'role' => 'admin'|'user']. */
function member_rows(): array
{
    $rows = db()->query('SELECT username, password_hash, role FROM members ORDER BY username')->fetchAll();

    $list = [];
    foreach ($rows as $row) {
        $list[$row['username']] = [
            'hash' => $row['password_hash'],
            'role' => $row['role'] === 'admin' ? 'admin' : 'user',
        ];
    }
    return $list;
}

/** User name => password hash. */
function members(): array
{
    $list = [];
    foreach (member_rows() as $user => $row) {
        $list[$user] = $row['hash'];
    }
    return $list;
}

function member_role(string $user): string
{
    $rows = member_rows();
    return isset($rows[$user]) ? $rows[$user]['role'] : 'user';
}

function count_admins(): int
{
    $count = 0;
    foreach (member_rows() as $row) {
        if ($row['role'] === 'admin') {
            $count++;
        }
    }
    return $count;
}

/** Make a member. False when the name is bad or already used. */
function add_member(string $user, string $password, string $role = 'user'): bool
{
    if (!preg_match('/^[A-Za-z0-9._-]{3,32}$/', $user) || strlen($password) < 6) {
        return false;
    }

    $check = db()->prepare('SELECT 1 FROM members WHERE username = ?');
    $check->execute([$user]);
    if ($check->fetch() !== false) {
        return false;
    }

    $stmt = db()->prepare('INSERT INTO members (username, password_hash, role) VALUES (?, ?, ?)');
    $stmt->execute([
        $user,
        password_hash($password, PASSWORD_DEFAULT),
        $role === 'admin' ? 'admin' : 'user',
    ]);
    return true;
}

/** Change an account between user and admin. The last admin must stay. */
function set_member_role(string $user, string $role): bool
{
    if (!in_array($role, ['admin', 'user'], true)) {
        return false;
    }
    $rows = member_rows();
    if (!isset($rows[$user])) {
        return false;
    }
    if ($rows[$user]['role'] === $role) {
        return true;
    }
    if ($role === 'user' && $rows[$user]['role'] === 'admin' && count_admins() <= 1) {
        return false;
    }
    $stmt = db()->prepare('UPDATE members SET role = ? WHERE username = ?');
    $stmt->execute([$role, $user]);
    return true;
}

function set_member_password(string $user, string $password): bool
{
    if (strlen($password) < 6) {
        return false;
    }
    $stmt = db()->prepare('UPDATE members SET password_hash = ? WHERE username = ?');
    $stmt->execute([password_hash($password, PASSWORD_DEFAULT), $user]);
    return $stmt->rowCount() > 0;
}

/** Remove a member. The last admin cannot be removed. */
function remove_member(string $user): bool
{
    if (member_role($user) === 'admin' && count_admins() <= 1) {
        return false;
    }
    $stmt = db()->prepare('DELETE FROM members WHERE username = ?');
    $stmt->execute([$user]);
    return $stmt->rowCount() > 0;
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('medscan');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function current_member(): ?string
{
    start_session();
    return isset($_SESSION['member']) ? (string)$_SESSION['member'] : null;
}

function check_login(string $user, string $password): bool
{
    $list = members();
    if (!isset($list[$user])) {
        return false;
    }
    return password_verify($password, (string)$list[$user]);
}

function login_member(string $user): void
{
    start_session();
    session_regenerate_id(true);
    $_SESSION['member'] = $user;
}

function logout_member(): void
{
    start_session();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

function is_admin(): bool
{
    $user = current_member();
    return $user !== null && member_role($user) === 'admin';
}

// API files: stop with 401 when the caller is not a member.
function require_login_api(): void
{
    if (current_member() === null) {
        json_response(['error' => 'Please log in first.'], 401);
    }
}

// Pages: send the visitor to the login page.
function require_login_page(): void
{
    if (current_member() === null) {
        header('Location: login.php');
        exit;
    }
}

// Admin pages: only an admin may open them.
function require_admin_page(): void
{
    require_login_page();
    if (!is_admin()) {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><title>No access</title>'
            . '<p style="font-family:system-ui;padding:2rem">'
            . 'This page is for the administrator only. '
            . '<a href="index.php">Back to the kiosk</a></p>';
        exit;
    }
}
