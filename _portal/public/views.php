<?php
declare(strict_types=1);

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function packageName(int $count): string
{
    return h(PLANS[$count][0]) . ' · ' . $count . ($count === 1 ? ' session' : ' sessions');
}

function formStart(string $action, string $class = ''): void
{
    ?>
    <form method="post" action="/" class="<?= $class ?>">
      <input type="hidden" name="csrf" value="<?= $_SESSION['csrf'] ?>">
      <input type="hidden" name="action" value="<?= $action ?>">
    <?php
}

function actionButton(string $action, string $label, int $id = 0, int $client = 0, string $style = 'text-link'): void
{
    formStart($action);
    ?>
      <input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="client" value="<?= $client ?>">
      <button class="<?= $style ?>"><?= h($label) ?></button>
    </form>
    <?php
}

function signIn(string $view, int $plan): void
{
    $selected = isset(PLANS[$plan]);
    $views = [
        'login' => ['Welcome <em>back.</em>', 'Sign in'],
        'register' => ['Your private <em>account.</em>', $selected ? 'Create account and continue' : 'Create account'],
        'activate' => ['Coach <em>setup.</em>', 'Activate coach account'],
        'recover' => ['Reset your <em>password.</em>', 'Save new password'],
    ];
    if (!isset($views[$view])) {
        $view = 'login';
    }
    [$title, $button] = $views[$view];
    $suffix = $selected ? '&amp;plan=' . $plan : '';
    ?>
    <div class="wash">
      <section class="wrap split access">
        <div>
          <p class="eyebrow">Simply Bayan · Private preview</p>
          <h1><?= $title ?></h1>
          <?php if ($view === 'activate'): ?>
            <p class="lead">Set a password for <strong><?= COACH ?></strong> using your one-time setup code.</p>
          <?php elseif ($view === 'recover'): ?>
            <p class="lead">Enter the recovery code you saved when you created your account. You’ll receive a new code when you reset your password.</p>
          <?php elseif ($selected): ?>
            <p class="lead"><strong><?= packageName($plan) ?></strong><br>$<?= PLANS[$plan][1] ?> USD · 60 minutes each</p>
            <p>Review your package and simulate payment to add the sessions to your account immediately.</p>
            <a class="text-link" href="<?= HOME ?>/coaching-for-women/#pricing">Compare packages</a>
          <?php else: ?>
            <p class="lead">Check your session balance, choose your next time and see your past appointments.</p>
          <?php endif ?>
          <p class="note">This preview saves your details. Use test information only. No payments or live appointments are made here.</p>
        </div>
        <div class="entry">
          <?php if (in_array($view, ['register', 'login'], true)): ?>
            <nav aria-label="Sign in or register">
              <a href="/?view=login<?= $suffix ?>" <?= $view === 'login' ? 'aria-current="page"' : '' ?>>Sign in</a>
              <a href="/?view=register<?= $suffix ?>" <?= $view === 'register' ? 'aria-current="page"' : '' ?>>Create account</a>
            </nav>
          <?php endif ?>
          <?php formStart($view, 'stack'); ?>
            <?php if ($selected): ?><input type="hidden" name="plan" value="<?= $plan ?>"><?php endif ?>
            <?php if ($view === 'register'): ?>
              <label>First name<input name="name" autocomplete="given-name" required maxlength="40" value="<?= h(field('name')) ?>"></label>
              <label>Age in years <span class="note">· Adults only</span><input name="age" type="number" min="18" max="120" inputmode="numeric" required value="<?= h(field('age')) ?>"></label>
            <?php endif ?>
            <?php if ($view !== 'activate'): ?>
              <label>Email<input type="email" name="email" autocomplete="username" maxlength="254" required value="<?= h(field('email')) ?>"></label>
            <?php endif ?>
            <?php if ($view === 'activate' || $view === 'recover'): ?>
              <label><?= $view === 'activate' ? 'Setup' : 'Recovery' ?> code<input name="code" type="password" required autocomplete="off"></label>
            <?php endif ?>
            <label><?= $view === 'login' ? 'Password' : 'New password <span class="note">· At least 12 characters</span>' ?>
              <input type="password" name="password" required minlength="12" maxlength="72" autocomplete="<?= $view === 'login' ? 'current-password' : 'new-password' ?>">
            </label>
            <button class="button"><?= $button ?></button>
          </form>
          <?php if ($view === 'login'): ?>
            <a class="text-link" href="/?view=recover">Forgot your password?</a>
          <?php elseif ($view === 'register'): ?>
            <p class="note">Jenny can see your details and session history. <a href="<?= HOME ?>/privacy/">Privacy policy</a></p>
          <?php else: ?>
            <a class="text-link" href="/">Back to sign in</a>
          <?php endif ?>
        </div>
      </section>
    </div>
    <?php
}

function showBalance(array $balance): void
{
    $labels = ['purchased'=>'Purchased', 'completed'=>'Completed', 'forfeited'=>'Forfeited', 'scheduled'=>'Scheduled', 'available'=>'Available to book'];
    ?>
    <dl class="session-balance">
      <?php foreach ($labels as $key => $label):
          if ($key === 'forfeited' && !$balance[$key]) continue; ?>
        <div><dt><?= $label ?></dt><dd id="<?= $key ?>"><?= $balance[$key] ?></dd></div>
      <?php endforeach ?>
    </dl>
    <?php
}

function showCheckout(array $plan): void
{
    $count = $plan['count'];
    ?>
    <section class="chooser" id="checkout" aria-labelledby="checkout-title">
      <p class="eyebrow">Preview checkout</p>
      <h2 id="checkout-title"><?= packageName($count) ?></h2>
      <p><strong>$<?= PLANS[$count][1] ?> USD</strong> · 60 minutes per session</p>
      <p class="note">Simulate payment to activate your package immediately. No card is needed and you won’t be charged.</p>
      <div class="choices">
        <?php actionButton('simulate_payment', 'Simulate payment', $plan['id'], 0, 'button'); ?>
        <?php actionButton('cancel_checkout', 'Cancel checkout', $plan['id']); ?>
      </div>
    </section>
    <?php
}

function showPackages(array $plans): void
{
    $plans = array_filter($plans, fn($row) => $row['status'] !== 'pending');
    ?>
    <h2>Package history</h2>
    <?php if (!$plans): ?><p>No packages yet.</p><?php endif ?>
    <?php foreach ($plans as $row): ?>
      <div class="row">
        <div>
          <strong><?= packageName($row['count']) ?></strong>
          <p class="note">#<?= $row['id'] ?> · <?= date('M j, Y', $row['paid_at'] ?? $row['created_at']) ?> · $<?= $row['amount_usd'] ?? PLANS[$row['count']][1] ?> USD<?= $row['paid_at'] ? ' · Simulated payment' : '' ?></p>
          <?php if ($row['status'] === 'approved'): ?>
            <p><?= $row['completed'] ?> completed · <?= $row['scheduled'] ?> scheduled
              <?= $row['forfeited'] ? ' · ' . $row['forfeited'] . ' forfeited' : '' ?> · <strong><?= $row['available'] ?> available</strong></p>
          <?php else: ?>
            <p>Checkout closed without payment</p>
          <?php endif ?>
        </div>
      </div>
    <?php endforeach;
}

function showTimes(array $slots, bool $coach): void
{
    ?>
    <h2><?= $coach ? 'Open times' : 'Choose a time' ?></h2>
    <p class="note">60 minutes · Pacific time · Preview only</p>
    <?php if ($coach): ?>
      <?php formStart('add_slot', 'slot-form'); ?>
        <label>Start time<input type="datetime-local" required name="starts" min="<?= date('Y-m-d\TH:i') ?>"></label>
        <button class="button">Add time</button>
      </form>
    <?php endif ?>
    <?php if (!$slots): ?><p><?= $coach ? 'Add a time for clients to choose.' : 'Jenny hasn’t posted any open times yet. Please check back soon.' ?></p><?php endif ?>
    <?php foreach ($slots as $slot): ?>
      <div class="row">
        <strong><?= date('D, M j, Y · g:i a T', $slot['starts']) ?></strong>
        <?php if ($coach) actionButton('remove_slot', 'Remove', $slot['id']);
              else actionButton('book', 'Book this time', $slot['id'], 0, 'button'); ?>
      </div>
    <?php endforeach;
}

function showBookings(array $bookings, int $client = 0): void
{
    ?>
    <h2>Appointments</h2>
    <?php if (!$bookings): ?><p>No sessions scheduled yet.</p><?php endif ?>
    <?php foreach ($bookings as $row):
        $id = $row['id'];
        $started = $row['starts'] <= time(); ?>
      <div class="row">
        <div>
          <strong><?= date('D, M j, Y · g:i a T', $row['starts']) ?></strong>
          <p class="note">Package #<?= $row['plan_id'] ?> · <?= $started && $row['status'] === 'scheduled' ? 'Awaiting attendance' : ucfirst($row['status']) ?></p>
        </div>
        <?php if ($row['status'] === 'scheduled'): ?>
          <?php if ($client && $started): ?>
            <?php actionButton('complete', 'Mark completed', $id, $client, 'button'); ?>
            <?php actionButton('forfeit', 'Forfeit credit', $id, $client); ?>
          <?php endif ?>
          <?php if ($client || $row['starts'] >= time() + 12 * 3600): ?>
            <?php actionButton('cancel', 'Cancel session', $id, $client); ?>
          <?php elseif (!$started): ?>
            <a href="mailto:<?= COACH ?>">Contact Jenny to change</a>
          <?php endif ?>
        <?php elseif ($client && $row['status'] !== 'cancelled'): ?>
          <?php actionButton('undo', 'Undo attendance', $id, $client); ?>
        <?php endif ?>
      </div>
    <?php endforeach;
}

function clientView(PDO $db, array $user, int $choice): void
{
    $id = $user['id'];
    $plans = plansFor($db, $id);
    $balance = balance($db, $id);
    $pending = array_search('pending', array_column($plans, 'status'), true);
    ?>
    <div class="wash">
      <div class="wrap intro">
        <p class="eyebrow">Client preview · <?= h($user['name']) ?></p>
        <h1>Your coaching <em>sessions.</em></h1>
        <p class="note">These preview bookings are saved here only. You won’t be charged or added to Jenny’s live calendar.</p>
        <?php showBalance($balance); ?>
      </div>
    </div>
    <div class="wrap dashboard">
      <?php if ($pending !== false): ?>
        <?php showCheckout($plans[$pending]); ?>
      <?php else: ?>
        <details class="chooser" <?= (!$balance['purchased'] || isset(PLANS[$choice])) ? 'open' : '' ?>>
          <summary>Choose a package</summary>
          <p class="note">Review your selection before simulating payment. No card or charge is involved.</p>
          <?php formStart('checkout', 'choices'); ?>
            <?php foreach (PLANS as $count => [$name, $price]): ?>
              <label><input type="radio" name="plan" value="<?= $count ?>" <?= $choice === $count ? 'checked' : '' ?> required>
                <span><strong><?= h($name) ?></strong><br><?= $count ?> <?= $count === 1 ? 'session' : 'sessions' ?> · $<?= $price ?> USD</span>
              </label>
            <?php endforeach ?>
            <button class="button">Review package</button>
          </form>
        </details>
      <?php endif ?>
      <div class="split">
        <section>
          <?php showPackages($plans); ?>
          <?php if (!$plans): ?>
            <details class="remove"><summary>Remove this empty account</summary>
              <p class="note">Your registration will be permanently deleted.</p>
              <?php actionButton('delete_empty', 'Delete my account'); ?>
            </details>
          <?php endif ?>
        </section>
        <section>
          <?php if ($balance['available']) showTimes(openSlots($db), false); ?>
          <?php showBookings(bookingsFor($db, $id)); ?>
          <?php if ($balance['scheduled']): ?><p class="note">To reschedule, cancel at least 12 hours ahead and choose another time.</p><?php endif ?>
        </section>
      </div>
    </div>
    <?php
}

function coachView(PDO $db, int $client): void
{
    if ($client) {
        $row = ledgerQuery($db, "SELECT name,email,age FROM users WHERE id=? AND role='client'", [$client])->fetch();
        if (!$row) {
            echo '<p class="wrap">Client unavailable. <a href="/">Back to dashboard</a></p>';
            return;
        }
        ?>
        <div class="wash">
          <div class="wrap intro">
            <a href="/" class="text-link">← All clients</a>
            <h1><?= h($row['name']) ?></h1>
            <p><?= h($row['email']) ?> · Age at registration <?= $row['age'] ?></p>
            <p class="note">Preview only. The email is self-reported. Simulated payments activate packages automatically.</p>
            <?php showBalance(balance($db, $client)); ?>
          </div>
        </div>
        <div class="wrap dashboard split">
          <section><?php showPackages(plansFor($db, $client)); ?></section>
          <section><?php showBookings(bookingsFor($db, $client), $client); ?></section>
        </div>
        <?php
        return;
    }
    $clients = $db->query("SELECT id, name, email FROM users WHERE role='client' ORDER BY name")->fetchAll();
    $schedule = $db->query("SELECT b.starts, u.id, u.name FROM bookings b JOIN users u ON b.client_id=u.id
        WHERE b.status='scheduled' ORDER BY b.starts")->fetchAll();
    ?>
    <div class="wash">
      <div class="wrap intro">
        <p class="eyebrow">Coach preview</p>
        <h1>Welcome, <em>Jenny.</em></h1>
        <p>Open a client’s account to view her balance or record attendance. Add open times for clients to book.</p>
        <p class="note">Test records only. This dashboard is separate from your store and live calendar.</p>
      </div>
    </div>
    <div class="wrap dashboard split">
      <section>
        <h2>Clients</h2>
        <?php if (!$clients): ?><p>No registrations yet.</p><?php endif ?>
        <?php foreach ($clients as $row): ?>
          <div class="row">
            <div><a href="/?client=<?= $row['id'] ?>"><strong><?= h($row['name']) ?></strong> · <?= h($row['email']) ?></a>
            </div>
            <a class="text-link" href="/?client=<?= $row['id'] ?>">View account →</a>
          </div>
        <?php endforeach ?>
        <h2>Scheduled sessions</h2>
        <?php if (!$schedule): ?><p>No sessions scheduled yet.</p><?php endif ?>
        <?php foreach ($schedule as $row): ?>
          <div class="row"><a href="/?client=<?= $row['id'] ?>"><?= h($row['name']) ?> · <?= date('M j, Y · g:i a T', $row['starts']) ?></a>
            <?= $row['starts'] <= time() ? 'Record attendance' : '' ?></div>
        <?php endforeach ?>
      </section>
      <section><?php showTimes(openSlots($db), true); ?></section>
    </div>
    <?php
}
