<?php
/**
 * Tests without WordPress: a fake Store and a fake HTTP transport. Run: php tests/run.php
 */

$lib = __DIR__ . '/../stegopay-payments/includes/core/';
foreach (['Money', 'Client', 'Store', 'Logic'] as $f) {
    require $lib . $f . '.php';
}

use StegoPay\Woo\{Client, Logic, Money, Store};

final class FakeStore implements Store
{
    public $orders = [];
    public $rates = ['EUR' => '1.0597', 'GBP' => '1.2711'];
    public $payments = [];   // order id => last payment
    public $claimed = [];
    public $completed = [];  // [order, pid]
    public $held = [];       // [order, note]
    public $notes = [];      // [order, note]
    public $logs = [];
    public $failComplete = false;

    public function order(int $id): ?array { return $this->orders[$id] ?? null; }
    public function usdRate(string $c): ?string { return $this->rates[$c] ?? null; }
    public function lastPayment(int $id): ?array { return $this->payments[$id] ?? null; }
    public function savePayment(int $id, string $pid, string $usd, string $amt, string $cur, int $now): void
    {
        $this->payments[$id] = ['payment_id' => $pid, 'amount_usd' => $usd, 'amount' => $amt, 'currency' => $cur, 'created_at' => $now];
    }
    public function claim(string $pid): bool
    {
        if (isset($this->claimed[$pid])) { return false; }
        return $this->claimed[$pid] = true;
    }
    public function unclaim(string $pid): void { unset($this->claimed[$pid]); }
    public function complete(int $id, string $pid, string $note): void
    {
        if ($this->failComplete) { throw new RuntimeException('db down'); }
        $this->completed[] = [$id, $pid];
        $this->orders[$id]['needs_payment'] = false;
        $this->orders[$id]['status'] = 'processing';
    }
    public function hold(int $id, string $note): void { $this->held[] = [$id, $note]; $this->orders[$id]['status'] = 'on-hold'; }
    public function note(int $id, string $note): void { $this->notes[] = [$id, $note]; }
    public function log(string $level, string $m, array $c = []): void { $this->logs[] = [$level, $m]; }
}

final class FakeApi
{
    public $calls = [];
    public $payments = [];   // pid => payment as the API returns it
    public $down = false;
    public $next = 1;

    public function transport(): callable
    {
        return function ($method, $url, $headers, $body) {
            $this->calls[] = [$method, parse_url($url, PHP_URL_PATH), $body === null ? null : json_decode($body, true)];
            if ($this->down) { return [502, '{"detail":"down"}']; }
            if ($method === 'POST') {
                $b = json_decode($body, true);
                $pid = 'pay_test' . $this->next++;
                $this->payments[$pid] = ['payment_id' => $pid, 'status' => 'open', 'amount_usd' => $b['amount_usd'], 'metadata' => $b['metadata'],
                                         'checkout_url' => 'https://stegopay.com/checkout/' . $pid, 'asset' => null];
                return [201, json_encode($this->payments[$pid])];
            }
            $pid = basename(parse_url($url, PHP_URL_PATH));
            return isset($this->payments[$pid]) ? [200, json_encode($this->payments[$pid])] : [404, '{"detail":"no such payment"}'];
        };
    }
    public function creates(): int { return count(array_filter($this->calls, function ($c) { return $c[0] === 'POST'; })); }
}

$pass = 0; $fail = 0;
function t(string $name, callable $f) {
    global $pass, $fail;
    try { $f(); $pass++; echo "ok   $name\n"; }
    catch (Throwable $e) { $fail++; echo "FAIL $name: " . $e->getMessage() . ' @' . $e->getLine() . "\n"; }
}
function eq($a, $b, string $m = '') { if ($a !== $b) { throw new Exception(($m ? "$m: " : '') . var_export($a, true) . ' !== ' . var_export($b, true)); } }
function throwsMsg(callable $f, string $re) {
    try { $f(); } catch (RuntimeException $e) { if (!preg_match($re, $e->getMessage())) { throw new Exception('wrong message: ' . $e->getMessage()); } return; }
    throw new Exception('did not throw');
}

const NOW = 1798700000;
const SECRET = 'whsec_live';
$OPTS = ['live_api_key' => 'stego_live_x', 'live_webhook_secret' => SECRET, 'test_api_key' => 'stego_test_x', 'test_webhook_secret' => 'whsec_test', 'test_mode' => 'no', 'accept_late' => 'yes'];
$URLS = ['success' => 'https://shop.example/checkout/order-received/7/?key=wc_order_abc', 'cancel' => 'https://shop.example/checkout/order-pay/7/?pay_for_order=true&key=wc_order_abc'];

function world(array $order = []): array {
    $w = new FakeStore();
    $w->orders[7] = $order + ['id' => 7, 'key' => 'wc_order_abc', 'total' => '49.00', 'currency' => 'USD', 'needs_payment' => true, 'status' => 'pending'];
    $api = new FakeApi();
    return [$w, $api, new Client('https://api.stegopay.com', 'stego_live_x', $api->transport())];
}
function signed(array $ev, string $secret = SECRET, int $ts = NOW): array {
    $raw = json_encode($ev);
    return [$raw, (string) $ts, hash_hmac('sha256', $ts . '.' . $raw, $secret)];
}
function hook(FakeApi $api, Client $c, FakeStore $w, string $type, string $pid, array $s, string $secret = SECRET): array {
    list($raw, $ts, $sig) = signed(['event_id' => 'evt_1', 'type' => $type, 'created_at' => '2026-12-31T00:00:00Z', 'data' => ['payment_id' => $pid, 'status' => 'paid']], $secret);
    return Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW);
}
function paidFlow(array $order = [], string $status = 'paid'): array {
    global $URLS, $OPTS;
    list($w, $api, $c) = world($order);
    $s = Logic::settings($OPTS);
    Logic::startPayment(7, $URLS, $s, $c, $w, NOW);
    $pid = $w->payments[7]['payment_id'];
    $api->payments[$pid]['status'] = $status;
    $api->payments[$pid]['asset'] = 'USDT-TRON';
    return [$w, $api, $c, $s, $pid];
}

// ------------------------------------------------------------------ starting a payment
t('USD order: one payment for the exact total, tied to the order and its key, with return links', function () use ($OPTS, $URLS) {
    list($w, $api, $c) = world();
    $url = Logic::startPayment(7, $URLS, Logic::settings($OPTS), $c, $w, NOW);
    eq($url, 'https://stegopay.com/checkout/pay_test1');
    $body = $api->calls[0][2];
    eq($body['amount_usd'], '49.00');
    eq($body['metadata'], ['wc_order_id' => 7, 'wc_order_key' => 'wc_order_abc', 'amount' => '49.00', 'currency' => 'USD']);
    eq([$body['success_url'], $body['cancel_url']], [$URLS['success'], $URLS['cancel']]);
    eq($body['description'], 'Order #7');
    eq($w->payments[7]['payment_id'], 'pay_test1');
});
t('EUR order: converted with the rate, rounded half-up', function () use ($OPTS, $URLS) {
    list($w, $api, $c) = world(['total' => '46.00', 'currency' => 'EUR']);
    Logic::startPayment(7, $URLS, Logic::settings($OPTS), $c, $w, NOW);
    eq($api->calls[0][2]['amount_usd'], '48.75');   // 46 × 1.0597 = 48.7462
    eq($api->calls[0][2]['metadata']['amount'], '46.00');
});
t('no exchange rate: refused, nothing created', function () use ($OPTS, $URLS) {
    list($w, $api, $c) = world(['currency' => 'JPY', 'total' => '7000']);
    throwsMsg(function () use ($w, $c, $OPTS, $URLS) { Logic::startPayment(7, $URLS, Logic::settings($OPTS), $c, $w, NOW); }, '/unavailable right now/');
    eq($api->creates(), 0);
});
t('under $0.50: refused', function () use ($OPTS, $URLS) {
    list($w, $api, $c) = world(['total' => '0.49']);
    throwsMsg(function () use ($w, $c, $OPTS, $URLS) { Logic::startPayment(7, $URLS, Logic::settings($OPTS), $c, $w, NOW); }, '/too small/');
});
t('not set up (no key for the mode): refused', function () use ($OPTS, $URLS) {
    list($w, $api, $c) = world();
    $s = Logic::settings(['test_mode' => 'yes', 'test_api_key' => ''] + $OPTS);
    eq([$s['test'], $s['key']], [true, '']);
    throwsMsg(function () use ($w, $c, $s, $URLS) { Logic::startPayment(7, $URLS, $s, $c, $w, NOW); }, '/not set up/');
    eq($api->creates(), 0);
});
t('order already paid: refused', function () use ($OPTS, $URLS) {
    list($w, $api, $c) = world(['needs_payment' => false, 'status' => 'processing']);
    throwsMsg(function () use ($w, $c, $OPTS, $URLS) { Logic::startPayment(7, $URLS, Logic::settings($OPTS), $c, $w, NOW); }, '/not awaiting payment/');
});
t('placing the order again: the open payment is reused, not a second one', function () use ($OPTS, $URLS) {
    list($w, $api, $c) = world();
    $s = Logic::settings($OPTS);
    $a = Logic::startPayment(7, $URLS, $s, $c, $w, NOW);
    $b = Logic::startPayment(7, $URLS, $s, $c, $w, NOW + 600);
    eq([$a, $api->creates()], [$b, 1]);
});
t('a new payment when the old one expired, is too old, the total changed, or the API failed', function () use ($OPTS, $URLS) {
    list($w, $api, $c) = world();
    $s = Logic::settings($OPTS);
    Logic::startPayment(7, $URLS, $s, $c, $w, NOW);
    $api->payments['pay_test1']['status'] = 'expired';
    Logic::startPayment(7, $URLS, $s, $c, $w, NOW + 60);
    eq($api->creates(), 2, 'expired');
    Logic::startPayment(7, $URLS, $s, $c, $w, NOW + 60 + Logic::REUSE_SECONDS);
    eq($api->creates(), 3, 'too old');
    $w->orders[7]['total'] = '50.00';
    Logic::startPayment(7, $URLS, $s, $c, $w, NOW + 70 + Logic::REUSE_SECONDS);
    eq($api->creates(), 4, 'total changed');
    unset($api->payments[$w->payments[7]['payment_id']]);   // 404 on read
    Logic::startPayment(7, $URLS, $s, $c, $w, NOW + 80 + Logic::REUSE_SECONDS);
    eq($api->creates(), 5, 'unreadable');
});
t('API down while creating: a customer-safe message and a log line', function () use ($OPTS, $URLS) {
    list($w, $api, $c) = world();
    $api->down = true;
    throwsMsg(function () use ($w, $c, $OPTS, $URLS) { Logic::startPayment(7, $URLS, Logic::settings($OPTS), $c, $w, NOW); }, '/unavailable right now/');
    eq($w->logs[0][0], 'error');
    eq($w->payments, []);
});

// ------------------------------------------------------------------ webhooks
t('paid: read back from the API, then the order completes once with the payment id', function () {
    list($w, $api, $c, $s, $pid) = paidFlow();
    eq(hook($api, $c, $w, 'payment.paid', $pid, $s), [200, 'ok']);
    eq($w->completed, [[7, $pid]]);
    eq(hook($api, $c, $w, 'payment.paid', $pid, $s), [200, 'already recorded']);
    eq(count($w->completed), 1);
});
t('a forged "paid" the API does not back: nothing completes', function () {
    list($w, $api, $c, $s, $pid) = paidFlow([], 'pending');
    eq(hook($api, $c, $w, 'payment.paid', $pid, $s)[0], 200);
    eq($w->completed, []);
});
t('bad signature, other secret, or a stale timestamp: 401 and nothing read', function () {
    list($w, $api, $c, $s, $pid) = paidFlow();
    $n = count($api->calls);
    eq(hook($api, $c, $w, 'payment.paid', $pid, $s, 'whsec_wrong')[0], 401);
    list($raw, $ts, $sig) = signed(['type' => 'payment.paid', 'data' => ['payment_id' => $pid]], SECRET, NOW - 301);
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW)[0], 401);
    eq(Logic::webhook('{"type":"payment.paid","data":{}}', (string) NOW, '', $s, $c, $w, NOW)[0], 401);
    eq(count($api->calls), $n);
    eq($w->completed, []);
});
t('another store\'s payment (order key differs): ignored', function () {
    list($w, $api, $c, $s, $pid) = paidFlow();
    $api->payments[$pid]['metadata']['wc_order_key'] = 'wc_order_other';
    eq(hook($api, $c, $w, 'payment.paid', $pid, $s), [200, 'ignored']);
    eq($w->completed, []);
});
t('paid late: completes when allowed, held for review when not', function () use ($OPTS) {
    list($w, $api, $c, $s, $pid) = paidFlow([], 'paid_late');
    eq(hook($api, $c, $w, 'payment.paid_late', $pid, $s), [200, 'ok']);
    eq($w->completed, [[7, $pid]]);
    list($w, $api, $c, $s, $pid) = paidFlow([], 'paid_late');
    $s = Logic::settings(['accept_late' => 'no'] + $OPTS);
    hook($api, $c, $w, 'payment.paid_late', $pid, $s);
    eq([$w->completed, count($w->held)], [[], 1]);
});
t('order total changed since the payment started: held, not completed', function () {
    list($w, $api, $c, $s, $pid) = paidFlow();
    $w->orders[7]['total'] = '59.00';
    hook($api, $c, $w, 'payment.paid', $pid, $s);
    eq([$w->completed, count($w->held)], [[], 1]);
    eq((bool) preg_match('/order is now 59.00 USD/', $w->held[0][1]), true);
});
t('paid twice: an order already processing keeps its status, gets a note', function () {
    list($w, $api, $c, $s, $pid) = paidFlow();
    $w->orders[7]['needs_payment'] = false; $w->orders[7]['status'] = 'processing';
    hook($api, $c, $w, 'payment.paid', $pid, $s);
    eq([$w->completed, $w->held, $w->orders[7]['status']], [[], [], 'processing']);
    eq((bool) preg_match('/paid twice/', end($w->notes)[1]), true);
});
t('an older checkout for a different total paid after the order was paid: note only, the paid order is never held', function () use ($OPTS) {
    list($w, $api, $c, $s, $pid) = paidFlow();
    $w->orders[7]['total'] = '92.00';   // the cart changed and a second checkout was paid first
    $w->orders[7]['needs_payment'] = false; $w->orders[7]['status'] = 'completed';
    eq(hook($api, $c, $w, 'payment.paid', $pid, $s), [200, 'ok']);
    eq([$w->completed, $w->held, $w->orders[7]['status']], [[], [], 'completed']);
    eq((bool) preg_match('/paid twice/', end($w->notes)[1]), true);
    list($w, $api, $c, $s, $pid) = paidFlow([], 'paid_late');
    $w->orders[7]['needs_payment'] = false; $w->orders[7]['status'] = 'processing';
    hook($api, $c, $w, 'payment.paid_late', $pid, Logic::settings(['accept_late' => 'no'] + $OPTS));
    eq([$w->completed, $w->held, $w->orders[7]['status']], [[], [], 'processing'], 'late, setting off, order already paid');
});
t('paid after the order was cancelled: held for the merchant', function () {
    list($w, $api, $c, $s, $pid) = paidFlow();
    $w->orders[7]['needs_payment'] = false; $w->orders[7]['status'] = 'cancelled';
    hook($api, $c, $w, 'payment.paid', $pid, $s);
    eq([$w->completed, count($w->held)], [[], 1]);
});
t('short payment ended: held; seen and expired: notes only', function () {
    list($w, $api, $c, $s, $pid) = paidFlow([], 'underpaid');
    hook($api, $c, $w, 'payment.underpaid', $pid, $s);
    eq(count($w->held), 1);
    list($w, $api, $c, $s, $pid) = paidFlow([], 'confirming');
    $before = count($w->notes);
    hook($api, $c, $w, 'payment.confirming', $pid, $s);
    $api->payments[$pid]['status'] = 'expired';
    hook($api, $c, $w, 'payment.expired', $pid, $s);
    eq([count($w->notes) - $before, $w->held, $w->completed], [2, [], []]);
});
t('API down while confirming a paid webhook: 503 so it is retried, and nothing claimed', function () {
    list($w, $api, $c, $s, $pid) = paidFlow();
    $api->down = true;
    eq(hook($api, $c, $w, 'payment.paid', $pid, $s)[0], 503);
    $api->down = false;
    eq(hook($api, $c, $w, 'payment.paid', $pid, $s), [200, 'ok']);
});
t('recording fails: 500, unclaimed, and the retry completes it', function () {
    list($w, $api, $c, $s, $pid) = paidFlow();
    $w->failComplete = true;
    eq(hook($api, $c, $w, 'payment.paid', $pid, $s)[0], 500);
    $w->failComplete = false;
    eq(hook($api, $c, $w, 'payment.paid', $pid, $s), [200, 'ok']);
    eq(count($w->completed), 1);
});
t('non-payment events are ignored without an API call', function () {
    list($w, $api, $c, $s, $pid) = paidFlow();
    $n = count($api->calls);
    list($raw, $ts, $sig) = signed(['type' => 'deposit.confirmed', 'data' => ['x' => 1]]);
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'ignored']);
    eq(count($api->calls), $n);
});
t('the test secret picks test mode', function () use ($OPTS) {
    list($raw, $ts, $sig) = signed(['type' => 'payment.paid', 'data' => []], 'whsec_test');
    $s = Logic::webhookMode($OPTS, $raw, $ts, $sig, NOW);
    eq([$s['test'], $s['key']], [true, 'stego_test_x']);
    eq(Logic::webhookMode($OPTS, $raw, $ts, 'bad', NOW), null);
});

// ------------------------------------------------------------------ settings and money
t('API base: https only; plain http to 127.0.0.1 only with the env switch', function () use ($OPTS) {
    eq(Logic::settings(['api_base' => 'http://evil.example'] + $OPTS)['api'], Logic::DEFAULT_API);
    eq(Logic::settings(['api_base' => 'http://127.0.0.1:8472'] + $OPTS)['api'], Logic::DEFAULT_API);
    putenv('STEGOPAY_WOO_ALLOW_LOCAL_HTTP=1');
    eq(Logic::settings(['api_base' => 'http://127.0.0.1:8472'] + $OPTS)['api'], 'http://127.0.0.1:8472');
    putenv('STEGOPAY_WOO_ALLOW_LOCAL_HTTP');
    eq(Logic::settings(['api_base' => 'https://api.example.com'] + $OPTS)['api'], 'https://api.example.com');
});
t('powered-by line: on by default (also for installs from before the setting), off when switched off', function () {
    $on = Logic::poweredBy(Logic::settings(['live_api_key' => 'stego_live_x']));
    eq((bool) preg_match('#^<p class="crypto-powered-by" style="[^"<>]*">Powered by <a href="https://stegopay\.com" target="_blank" rel="noopener" style="[^"<>]*">StegoPay</a></p>$#', $on), true, $on);
    foreach (['yes', 'on', '1', true] as $v) {
        eq(Logic::poweredBy(Logic::settings(['powered_by' => $v] + ['live_api_key' => 'stego_live_x'])), $on, var_export($v, true));
    }
    foreach (['no', 'off', '0', '', false] as $v) {
        eq(Logic::poweredBy(Logic::settings(['powered_by' => $v] + ['live_api_key' => 'stego_live_x'])), '', var_export($v, true));
    }
});
t('money: rounding and refusals', function () {
    eq(Money::toUsd('10.00', '1.0597'), '10.60');
    eq(Money::toUsd('0.01', '0.5'), '0.01');   // 0.005 rounds up
    eq(Money::norm('7'), '7.00');
    foreach (['-1', '1e3', 'abc', ''] as $bad) {
        try { Money::norm($bad); throw new Exception("accepted $bad"); } catch (InvalidArgumentException $e) {}
    }
    try { Money::toUsd('1.00', '0'); throw new Exception('zero rate accepted'); } catch (InvalidArgumentException $e) {}
});

require __DIR__ . '/store.php';

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
