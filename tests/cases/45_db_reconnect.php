<?php
use Sitewright\Core\{Config, Database, DatabaseException};

if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb();

test('a connection the server dropped is replaced on the next use (what stopped the background worker for six days), and other errors do not drop it', function () use ($db) {
    $before = Database::getInstance(); eq((int)$before->fetchOne('SELECT 1 AS n')['n'], 1);
    $id = (int)$before->fetchOne('SELECT CONNECTION_ID() AS c')['c'];
    $other = Database::connect(Config::get('db')); $other->exec('KILL ' . $id); usleep(200000);
    $e = throws(DatabaseException::class, fn () => $before->fetchOne('SELECT 1 AS n'));   // the dead handle fails, as seen in the journal
    ok(Database::reconnectIfLost($e), 'recognised as a lost connection');
    $after = Database::getInstance(); ok($after !== $before, 'a new connection'); eq((int)$after->fetchOne('SELECT 1 AS n')['n'], 1);
    $syntax = throws(DatabaseException::class, fn () => $after->query('SELEKT 1')); ok(!Database::reconnectIfLost($syntax), 'a bad query is not a lost connection'); ok(Database::getInstance() === $after, 'and keeps the connection');
    ok(!Database::reconnectIfLost(new RuntimeException('x')));
});
