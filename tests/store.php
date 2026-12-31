<?php
/**
 * WooStore's payment-id claim against a $wpdb on in-memory SQLite and stand-ins for the WordPress option functions.
 * add_option() is modelled on WordPress 7.2 (wp-includes/option.php): it looks for the option first, then runs
 * INSERT ... ON DUPLICATE KEY UPDATE, so it can return true for two requests at once.
 * Included from run.php.
 */

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}
require_once __DIR__ . '/../stegopay-payments/includes/WooStore.php';

use StegoPay\Woo\WooStore;

final class FakeWpdb
{
    public $prefix = 'wp_';
    public $options = 'wp_options';
    public $last_error = '';
    public $pdo;
    public $dead = false;
    /** @var callable|null runs once, just before the next write: another request getting in at that moment */
    public $beforeWrite;
    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT, autoload TEXT)');
    }
    public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci'; }
    public function prepare($sql, ...$args)
    {
        $i = 0;
        return preg_replace_callback('/%[sd]/', function ($m) use (&$i, $args) {
            $v = $args[$i++];
            return $m[0] === '%d' ? (string) (int) $v : "'" . str_replace("'", "''", (string) $v) . "'";
        }, $sql);
    }
    public function get_var($sql)
    {
        $r = $this->pdo->query($sql)->fetchColumn();
        return $r === false ? null : $r;
    }
    public function query($sql)
    {
        if ($this->dead) {
            $this->last_error = 'MySQL server has gone away';
            return false;
        }
        if (preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', $sql) && $this->beforeWrite) {
            $f = $this->beforeWrite;
            $this->beforeWrite = null;
            $f();
        }
        $sql = str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $sql);
        $sql = preg_replace('/ON DUPLICATE KEY UPDATE .*$/s', 'ON CONFLICT(option_name) DO UPDATE SET option_value = excluded.option_value', $sql);
        $sql = preg_replace('/\)\s*DEFAULT CHARACTER SET \w+ COLLATE \w+\s*$/', ')', $sql);
        try {
            $n = $this->pdo->exec($sql);
            $this->last_error = '';
            return $n;
        } catch (PDOException $e) {
            $this->last_error = $e->getMessage();
            return false;
        }
    }
    public function claims(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM wp_stegopay_claims')->fetchColumn();
    }
}

function get_option($name, $default = false)
{
    global $wpdb;
    $v = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM wp_options WHERE option_name = %s', $name));
    return $v === null ? $default : $v;
}
function add_option($name, $value = '', $deprecated = '', $autoload = null)
{
    global $wpdb;
    if (get_option($name) !== false) {
        return false;
    }
    $r = $wpdb->query($wpdb->prepare('INSERT INTO wp_options (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)',
                                     $name, $value, $autoload ? 'on' : 'off'));
    return $r !== false;
}
function update_option($name, $value, $autoload = null)
{
    global $wpdb;
    return $wpdb->query($wpdb->prepare('INSERT INTO wp_options (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)',
                                       $name, $value, $autoload ? 'on' : 'off')) !== false;
}
function delete_option($name)
{
    global $wpdb;
    return $wpdb->query($wpdb->prepare('DELETE FROM wp_options WHERE option_name = %s', $name)) !== false;
}

function freshWpdb(bool $installed = true): FakeWpdb
{
    $GLOBALS['wpdb'] = new FakeWpdb();
    if ($installed) {
        WooStore::install();
    }
    return $GLOBALS['wpdb'];
}

// ------------------------------------------------------------------ claiming a payment id (WooStore)
t('store: two webhooks for the same payment at once: only one claims it', function () {
    $db = freshWpdb();
    $a = new WooStore(); $b = new WooStore();
    $rb = null;
    $db->beforeWrite = function () use ($b, &$rb) { $rb = $b->claim('pay_race'); };
    $ra = $a->claim('pay_race');
    eq([$ra, $rb], [false, true], 'the request that wrote first wins, the other is refused');
    eq($a->claim('pay_race'), false, 'and later ones too');
});
t('store: a claim is kept, undone by unclaim, and per payment id', function () {
    $db = freshWpdb();
    $w = new WooStore();
    eq([$w->claim('pay_1'), $w->claim('pay_1'), $w->claim('pay_2')], [true, false, true]);
    $w->unclaim('pay_1');
    eq([$w->claim('pay_1'), $db->claims()], [true, 2]);
});
t('store: a payment claimed by version 0.1.0 (an option) stays claimed after the upgrade', function () {
    freshWpdb();
    update_option('stegopay_done_' . md5('pay_old'), '1798600000', false);
    $w = new WooStore();
    eq([$w->claim('pay_old'), $w->claim('pay_new')], [false, true]);
});
t('store: upgrading an existing install makes the claims table once', function () {
    $db = freshWpdb(false);
    update_option('stegopay_done_' . md5('pay_old'), '1798600000', false);   // a 0.1.0 install
    WooStore::upgrade();
    eq([get_option(WooStore::DB_OPTION), $db->claims()], [WooStore::DB_VERSION, 0]);
    $db->dead = true;
    WooStore::upgrade();   // already done: no query at all, so a dead database doesn't matter
    $db->dead = false;
    eq((new WooStore())->claim('pay_1'), true);
});
t('store: claims table missing (plugin copied in, never activated): made on the spot', function () {
    $db = freshWpdb(false);
    eq([(new WooStore())->claim('pay_1'), $db->claims()], [true, 1]);
});
t('store: database down: claim throws, so the webhook answers 500 and is retried', function () {
    $db = freshWpdb();
    $db->dead = true;
    throwsMsg(function () { (new WooStore())->claim('pay_1'); }, '/could not record the payment id/');
});
