<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'; object-src 'none'");
date_default_timezone_set('America/Los_Angeles');

set_exception_handler(static function (Throwable $error): void {
    error_log('Portal error: ' . get_class($error) . ' in ' . basename($error->getFile()) . ' line ' . $error->getLine());
    http_response_code(500);
    exit('We couldn’t load your account. Please try again or contact Jenny.');
});

require __DIR__ . '/account.php';
require __DIR__ . '/ledger.php';
require __DIR__ . '/views.php';

function redirectTo(string $path, string $message = ''): never
{
    if ($message !== '') {
        $_SESSION['notice'] = $message;
    }
    header('Location: ' . $path, true, 303);
    exit;
}

function handlePost(PDO $db, ?array $user): never
{
    if (!hash_equals($_SESSION['csrf'], field('csrf'))) {
        http_response_code(403);
        exit('Your form has expired. <a href="/">Return to your account</a>.');
    }
    $action = field('action');
    if (!$user && in_array($action, ['register', 'login', 'activate', 'recover'], true)) {
        account($db, $action);
        redirectTo(isset(PLANS[(int)field('plan')]) ? '/?view=add' : '/');
    }
    if (!$user) {
        http_response_code(403);
        exit('Please <a href="/">sign in</a> to continue.');
    }
    if ($action === 'logout') {
        newSession();
        redirectTo('/');
    }
    $id = (int)field('id');
    if ($user['role'] === 'coach') {
        $return = (int)field('client') > 0 ? '/?client=' . (int)field('client') : '/';
        switch ($action) {
            case 'add_slot':
                $value = field('starts');
                $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
                if (!$date || $date->format('Y-m-d\TH:i') !== $value) {
                    throw new DomainException('Choose a valid date and time in Pacific time.');
                }
                addSlot($db, $date->getTimestamp());
                redirectTo('/', 'This time is available to clients.');
            case 'remove_slot':
                removeSlot($db, $id);
                redirectTo('/', 'Time removed.');
            case 'link_guest':
                if (field('verified') !== '1') {
                    throw new DomainException('Confirm the client’s identity before linking the booking.');
                }
                ledgerWrite($db, fn() => attachDiscovery($db, (int)field('client'), $id));
                redirectTo('/', 'The guest booking is now in the client’s upcoming sessions.');
            case 'cancel_discovery':
                cancelDiscovery($db, $id);
                redirectTo('/', 'Discovery call cancelled. The time is available again.');
            case 'complete':
            case 'forfeit':
            case 'cancel':
            case 'undo':
                $status = ['complete'=>'completed', 'forfeit'=>'forfeited', 'cancel'=>'cancelled', 'undo'=>'scheduled'];
                changeBooking($db, $id, $status[$action]);
                redirectTo($return, 'Session updated.');
        }
    } else {
        $client = $user['id'];
        switch ($action) {
            case 'send_discovery_code':
                sendDiscoveryCode($db, $client);
                $_SESSION['discovery_sent'] = true;
                redirectTo('/#guest-booking');
            case 'claim_discovery':
                claimDiscovery($db, $client, trim(field('code')));
                unset($_SESSION['discovery_sent']);
                redirectTo('/#upcoming', 'Your discovery call is now in Upcoming sessions.');
            case 'move_discovery':
                changeDiscovery($db, $client, (int)field('call'), $id);
                redirectTo('/', 'Your free discovery call has been rescheduled.');
            case 'cancel_discovery':
                changeDiscovery($db, $client, $id, null);
                redirectTo('/', 'Your free discovery call has been cancelled.');
            case 'request_refund':
                requestRefund($db, $client, $id, (int)filter_var(field('quantity'), FILTER_VALIDATE_INT));
                redirectTo('/#purchases', 'Refund requested in the preview. Your balance and bookings are unchanged.');
            case 'withdraw_refund':
                withdrawRefund($db, $client, $id);
                redirectTo('/#purchases', 'Refund request withdrawn.');
            case 'checkout':
                startCheckout($db, $client, (int)field('plan'));
                redirectTo('/?view=add');
            case 'simulate_payment':
            case 'cancel_checkout':
                $paid = $action === 'simulate_payment';
                finishPreviewCheckout($db, $client, $id, $paid);
                redirectTo('/', $paid
                    ? 'Simulated payment successful. Your package is active. No money was charged.'
                    : 'Checkout cancelled. Your balance is unchanged.');
            case 'book':
                bookSlot($db, $client, $id);
                redirectTo('/', 'Your preview session is scheduled.');
            case 'cancel':
                changeBooking($db, $id, 'cancelled', $client);
                redirectTo('/', 'Session cancelled. Your credit is available again.');
            case 'delete_empty':
                $delete = $db->prepare("DELETE FROM users WHERE id=? AND role='client'
                    AND NOT EXISTS (SELECT 1 FROM plans WHERE client_id=?)");
                $delete->execute([$client, $client]);
                if (!$delete->rowCount()) {
                    throw new DomainException('Contact Jenny to remove an account with package history.');
                }
                newSession();
                redirectTo('/', 'Your preview account was deleted.');
        }
    }
    http_response_code(403);
    exit('This action is unavailable. <a href="/">Return to your account</a>.');
}

$db = database();
$user = startSession($db);
$error = '';
$plan = (int)($_GET['plan'] ?? 0);
$screen = $_GET['view'] ?? (isset(PLANS[$plan]) ? 'register' : 'login');
$clientId = (int)($_GET['client'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        handlePost($db, $user);
    } catch (DomainException $exception) {
        http_response_code(422);
        $error = $exception->getMessage();
        $screen = field('action');
        $plan = (int)field('plan');
        $clientId = (int)field('client');
        if (!$user && isset($_SESSION['uid'])) {
            redirectTo('/', $error);
        }
    }
}
if ($user) {
    seedPreviewTimes($db);
}
$notice = $_SESSION['notice'] ?? '';
$recovery = $_SESSION['recovery'] ?? '';
$openPurchase = ($user['role'] ?? '') === 'client'
    && (isset(PLANS[$plan]) || in_array($screen, ['add', 'checkout', 'simulate_payment', 'cancel_checkout'], true));
unset($_SESSION['notice'], $_SESSION['recovery']);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= ($user['role'] ?? '') === 'coach' ? 'Coach dashboard' : 'Client area' ?> | Simply Bayan preview</title>
  <link rel="icon" href="/assets/simply-bayan-mark.svg">
  <link rel="stylesheet" href="/styles.css">
  <link rel="stylesheet" href="/portal.css?v=<?= filemtime(__DIR__ . '/portal.css') ?>">
</head>
<body>
<header class="wrap bar">
  <a class="brand" href="<?= HOME ?>/" aria-label="Simply Bayan home"><img src="/assets/simply-bayan.svg" alt="Simply Bayan" width="1019" height="302"></a>
  <nav aria-label="Account">
    <?php if ($user): ?>
      <a href="/"><?= $user['role'] === 'coach' ? 'Dashboard' : 'My sessions' ?></a>
      <?php actionButton('logout', 'Sign out'); ?>
    <?php else: ?>
      <a href="<?= HOME ?>/">Back to home</a>
    <?php endif ?>
  </nav>
</header>
<main>
  <?php if ($error && !$openPurchase): ?><p role="alert" class="wrap notice"><?= h($error) ?></p><?php endif ?>
  <?php if ($notice): ?><p role="status" class="wrap notice"><?= h($notice) ?></p><?php endif ?>
  <?php if ($recovery): ?>
    <div class="wrap notice" id="recovery"><strong>Save your recovery code now.</strong> You’ll need it if you forget your password. It’s shown only once.
      <code><?= h($recovery) ?></code>
    </div>
  <?php endif ?>
  <?php
  if (!$user) {
      signIn(is_string($screen) ? $screen : 'login', $plan);
  } elseif ($user['role'] === 'coach') {
      coachView($db, $clientId);
  } else {
      clientView($db, $user, $plan, $openPurchase, $openPurchase ? $error : '');
  }
  ?>
</main>
<footer class="wrap">
  <a href="<?= HOME ?>/privacy/">Privacy</a>
  <a href="<?= HOME ?>/terms/">Booking terms</a>
  <a href="mailto:<?= COACH ?>"><?= COACH ?></a>
</footer>
</body>
</html>
