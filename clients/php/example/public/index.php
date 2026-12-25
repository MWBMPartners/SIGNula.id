<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';

$session = currentSession();
if ($session === null) {
    page('<h1>Example app</h1>
        <form method="post" action="/login.php">
            <label>User name <input name="user" autocomplete="username"></label>
            <label>Password <input name="password" type="password" autocomplete="current-password"></label>
            <button>Sign in</button>
        </form>
        <p><a href="/signula-start.php">Sign in with SIGNula.id</a></p>');
}
page('<h1>Signed in as ' . e($session['user']) . '</h1>
    <p>Signed in with ' . ($session['sub'] === null ? 'your password' : 'SIGNula.id') . '.</p>
    <p><a href="/signula-link.php">Connect SIGNula.id to this account</a></p>
    <form method="post" action="/logout.php">
        <label><input type="checkbox" name="everywhere" value="1"> Also sign out of SIGNula.id</label>
        <button>Sign out</button>
    </form>');
