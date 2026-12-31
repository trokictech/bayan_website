<?php
declare(strict_types=1);

require __DIR__ . '/account.php';
require __DIR__ . '/ledger.php';
require __DIR__ . '/views.php';

ini_set('display_errors', '0');
date_default_timezone_set('America/Los_Angeles');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; object-src 'none'; form-action 'self'; frame-ancestors " . HOME);
requirePreviewHost();

/* Only this preview form can initiate a POST. The dashboard itself cannot be framed. */
$origin = PHP_SAPI === 'cli-server' ? 'http://' . $_SERVER['HTTP_HOST'] : 'https://' . PREVIEW_HOST;
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post && ($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) {
    http_response_code(403);
    exit('Please reopen checkout from Simply Bayan.');
}

/* The two preview sites are on different domains. Never depend on third-party
   cookies or send account data to the parent window. Each form carries a
   short-lived, single-use key for one action by one verified login. */
function checkoutKey(PDO $db, array $user, string $action, int $count): string
{
    $key = bin2hex(random_bytes(32));
    ledgerQuery($db, 'DELETE FROM checkout_keys WHERE expires <= ?', [time()]);
    ledgerQuery($db, 'INSERT INTO checkout_keys (digest, client_id, version, action, count, expires)
        VALUES (?, ?, ?, ?, ?, ?)', [hash('sha256', $key), $user['id'], $user['version'], $action, $count, time() + 600]);
    return $key;
}

function redeemKey(PDO $db, string $action): array
{
    $row = ledgerQuery($db, 'DELETE FROM checkout_keys WHERE digest=? AND action=? AND expires>?
        RETURNING client_id AS id, version, count', [hash('sha256', field('key')), $action, time()])->fetch();
    if (!$row || !ledgerQuery($db, "SELECT 1 FROM users WHERE id=? AND version=? AND role='client'",
        [$row['id'], $row['version']])->fetchColumn()) {
        throw new DomainException('This step has expired or was already completed. Check My sessions before trying again.');
    }
    return $row;
}

$db = database();
$call = ($_GET['flow'] ?? '') === 'call';
$plan = (int)($_GET['plan'] ?? 0);
$screen = $call ? 'call' : (isset(PLANS[$plan]) ? (($_GET['view'] ?? '') === 'login' ? 'login' : 'register') : 'choose');
$error = $recovery = '';
if ($post && !$call) {
    $db->exec("CREATE TABLE IF NOT EXISTS checkout_keys (
        digest TEXT PRIMARY KEY, client_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        version INTEGER NOT NULL, action TEXT NOT NULL, count INTEGER NOT NULL, expires INTEGER NOT NULL
    )");
}

try {
    if ($call) {
        seedPreviewTimes($db);
        if ($post) {
            $starts = bookDiscovery($db, (int)field('id'), field('name'), field('email'));
            $screen = 'booked';
        }
    } elseif ($post) {
        $action = field('action');
        if ($action === 'dashboard') {
            $user = redeemKey($db, 'dashboard');
            startSession($db);
            newSession($user);
            header('Location: /', true, 303);
            exit;
        }
        if ($action === 'simulate_payment') {
            $screen = 'expired';
            $user = redeemKey($db, 'simulate_payment');
            $plan = (int)$user['count'];
            startCheckout($db, $user['id'], $plan);
            $pending = ledgerQuery($db, "SELECT id FROM plans WHERE client_id=? AND count=? AND status='pending'",
                [$user['id'], $plan])->fetchColumn();
            finishPreviewCheckout($db, $user['id'], (int)$pending, true);
            $available = balance($db, $user['id'])['available'];
            $key = checkoutKey($db, $user, 'dashboard', 0);
            $screen = 'paid';
        } elseif ($action === $screen && in_array($action, ['register', 'login'], true)) {
            [$user, $recovery] = authenticateAccount($db, $action);
            if ($user['role'] !== 'client') {
                throw new DomainException('Use a client account to purchase sessions.');
            }
            $key = checkoutKey($db, $user, 'simulate_payment', $plan);
            $screen = 'review';
        } else {
            throw new DomainException('Please choose a package to continue.');
        }
    }
} catch (DomainException $exception) {
    $error = $exception->getMessage();
    http_response_code(422);
}
if ($screen === 'call') {
    $slots = openSlots($db);
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $call ? 'Free discovery call' : 'Purchase sessions' ?> | Simply Bayan preview</title>
  <?php foreach (['styles.css', 'portal.css', 'checkout.css'] as $css): ?>
    <link rel="stylesheet" href="/<?= $css ?>?v=<?= filemtime(__DIR__ . '/' . $css) ?>">
  <?php endforeach ?>
  <script src="/portal.js?v=<?= filemtime(__DIR__ . '/portal.js') ?>" defer></script>
  <script src="/checkout.js?v=<?= filemtime(__DIR__ . '/checkout.js') ?>" defer></script>
</head>
<body>
<main data-checkout-screen="<?= $screen ?>">
  <p class="eyebrow">Simply Bayan · Preview</p>
  <?php if ($error): ?><p class="notice" role="alert"><?= h($error) ?></p><?php endif ?>
  <?php if ($screen === 'call'): ?>
    <h1 id="schedule">Free <em>discovery call.</em></h1>
    <p class="note">30 minutes · Pacific time · Sample availability</p>
    <?php if (!$slots): ?>
      <p>There are no open times right now. Please check back soon.</p>
    <?php else: ?>
      <form method="post" action="/checkout.php?flow=call" class="times">
        <div id="pick-time">
          <?php timeFields($slots, 1); ?>
          <button class="button" id="continue" hidden>Continue</button>
        </div>
        <div id="contact" class="stack">
          <div id="selected" hidden>
            <strong></strong>
            <button type="button" class="text-link">Change time</button>
          </div>
          <label>First name<input name="name" autocomplete="given-name" maxlength="40" required value="<?= h(field('name')) ?>"></label>
          <label>Email<input name="email" type="email" autocomplete="email" maxlength="254" required value="<?= h(field('email')) ?>"></label>
          <p class="note">Use test details. This saves a preview booking only. Jenny’s calendar won’t change and no email will be sent.</p>
          <button class="button">Confirm free call</button>
        </div>
      </form>
    <?php endif ?>
  <?php elseif ($screen === 'booked'): ?>
    <h1>Call <em>scheduled.</em></h1>
    <p class="summary"><strong><?= date('l, F j, Y · g:i a T', $starts) ?></strong><br>Free discovery call · 30 minutes</p>
    <p class="note">Saved in the preview. No email or Zoom invitation will be sent.</p>
    <a href="<?= HOME ?>/" class="button" data-done>Done</a>
  <?php elseif ($screen === 'choose'): ?>
    <h1>Purchase <em>sessions.</em></h1>
    <p class="note">Each session lasts 60 minutes. Schedule after purchase.</p>
    <form class="choices" action="/checkout.php" method="get">
      <input type="hidden" name="flow" value="buy">
      <?php planChoices(0); ?>
      <button class="button">Continue</button>
    </form>
    <p class="note">Preview only. No payment will be taken.</p>
  <?php elseif ($screen === 'register' || $screen === 'login'): ?>
    <h1><?= h(PLANS[$plan][0]) ?></h1>
    <p class="note"><strong><?= $plan ?> <?= $plan === 1 ? 'session' : 'sessions' ?> · $<?= PLANS[$plan][1] ?> USD</strong> · <a href="?flow=buy">Change package</a></p>
    <div class="entry">
      <nav aria-label="Client account">
        <a href="?flow=buy&amp;plan=<?= $plan ?>" <?= $screen === 'register' ? 'aria-current="page"' : '' ?>>Create account</a>
        <a href="?flow=buy&amp;plan=<?= $plan ?>&amp;view=login" <?= $screen === 'login' ? 'aria-current="page"' : '' ?>>Sign in</a>
      </nav>
      <form method="post" action="/checkout.php?flow=buy&amp;plan=<?= $plan ?>&amp;view=<?= $screen ?>" class="stack">
        <input type="hidden" name="action" value="<?= $screen ?>">
        <?php accountFields($screen); ?>
        <p class="note"><?= $screen === 'register' ? 'Use test details. Jenny can see your profile and sessions.' : 'Sign in with your preview account.' ?></p>
        <button class="button"><?= $screen === 'register' ? 'Create account' : 'Sign in' ?> and review</button>
      </form>
    </div>
  <?php elseif ($screen === 'review'): ?>
    <h1>Review <em>your package.</em></h1>
    <p class="summary"><strong><?= packageName($plan) ?></strong><br>60 minutes each · $<?= PLANS[$plan][1] ?> USD total</p>
    <?php if ($recovery): ?>
      <div class="notice">Save your account recovery code. It’s shown only once.<code><?= h($recovery) ?></code></div>
    <?php endif ?>
    <p class="note">Simulate payment to activate your package. No card is needed and you won’t be charged.</p>
    <form method="post" action="/checkout.php?flow=buy">
      <input type="hidden" name="action" value="simulate_payment">
      <input type="hidden" name="key" value="<?= h($key) ?>">
      <button class="button">Simulate payment</button>
    </form>
    <a href="<?= HOME ?>/" class="text-link" data-done>Cancel checkout</a>
  <?php elseif ($screen === 'paid'): ?>
    <h1>Sessions <em>added.</em></h1>
    <p class="summary"><strong><?= packageName($plan) ?></strong><br>$<?= PLANS[$plan][1] ?> USD · Simulated payment</p>
    <p>You have <strong><?= $available ?> <?= $available === 1 ? 'session' : 'sessions' ?> available</strong> to book. No money was charged.</p>
    <form method="post" action="/checkout.php?flow=buy" target="_top">
      <input type="hidden" name="action" value="dashboard">
      <input type="hidden" name="key" value="<?= h($key) ?>">
      <button class="button">View my sessions</button>
    </form>
    <a href="<?= HOME ?>/" class="text-link" data-done>Done</a>
  <?php else: ?>
    <a href="/" target="_top" class="button">My sessions</a>
  <?php endif ?>
</main>
</body>
</html>
