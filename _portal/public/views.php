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
            <p class="lead">Enter your most recent recovery code. You’ll receive a new code when you reset your password.</p>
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
            <?php accountFields($view); ?>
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

function currentPasswordField(string $email): void
{
    ?>
    <input type="hidden" name="username" autocomplete="username" value="<?= h($email) ?>">
    <label>Current password
      <input type="password" name="password" autocomplete="current-password" required maxlength="72">
    </label>
    <?php
}

function accountSettings(PDO $db, array $user): void
{
    $pending = $_SESSION['email_change'] ?? null;
    if ($pending && $pending['expires'] <= time()) {
        unset($_SESSION['email_change']);
        $pending = null;
    }
    ?>
    <div class="wash">
      <div class="wrap intro overview">
        <p class="eyebrow">Preview · <?= fullName($user) ?></p>
        <h1>Account <em>settings.</em></h1>
        <p class="note">Changing your password or email signs you out on other devices and gives you a new recovery code.</p>
      </div>
    </div>
    <div class="wrap dashboard split settings">
      <section>
        <h2>Email address</h2>
        <p>Signed in as <strong><?= h($user['email']) ?></strong></p>
        <?php if ($pending): ?>
          <p class="note">Enter the eight-digit code sent to <strong><?= h($pending['email']) ?></strong>. It expires in 10 minutes. Your current address stays active until you confirm.</p>
          <?php formStart('change_email', 'stack'); ?>
            <label>Verification code
              <input name="code" inputmode="numeric" pattern="[0-9]{8}" maxlength="8" autocomplete="one-time-code" required>
            </label>
            <button class="button">Confirm new email</button>
          </form>
          <?php actionButton('cancel_email', 'Cancel email change'); ?>
        <?php else: ?>
          <?php formStart('send_email_code', 'stack'); ?>
            <label>New email address
              <input type="email" name="new_email" autocomplete="email" required maxlength="254" value="<?= h(field('new_email')) ?>">
            </label>
            <?php currentPasswordField($user['email']); ?>
            <p class="note">The preview sends a real code to your new inbox.
              <?php if ($user['role'] === 'coach'): ?>
                Client messages and refund requests still go to <?= COACH ?>.
              <?php else: ?>
                You’ll keep your purchases and linked bookings.
              <?php endif ?>
            </p>
            <button class="button">Send verification code</button>
          </form>
        <?php endif ?>
      </section>
      <section>
        <h2>Change password</h2>
        <?php formStart('change_password', 'stack'); ?>
          <?php currentPasswordField($user['email']); ?>
          <label>New password <span class="note">· At least 12 characters</span>
            <input type="password" name="new_password" autocomplete="new-password" required minlength="12" maxlength="72">
          </label>
          <label>Confirm new password
            <input type="password" name="confirm_password" autocomplete="new-password" required minlength="12" maxlength="72">
          </label>
          <button class="button">Update password</button>
        </form>
      </section>
      <?php if ($user['role'] === 'client' && !plansFor($db, $user['id'])): ?>
        <?php [, $previous, $call] = clientBookings($db, $user['id']); ?>
        <details class="remove"><summary><?= $call || $previous ? 'Remove my account' : 'Remove this empty account' ?></summary>
          <p class="note">Your registration will be permanently deleted.</p>
          <?php if ($call): ?><p class="note">Your discovery call will stay booked as a guest.</p><?php endif ?>
          <?php actionButton('delete_empty', 'Delete my account'); ?>
        </details>
      <?php endif ?>
    </div>
    <?php
}

function fullName(array $row): string
{
    return h(trim($row['name'] . ' ' . $row['last_name']));
}

function profileFields(): void
{
    ?>
    <div class="names">
      <label>First name<input name="name" autocomplete="given-name" required maxlength="40" value="<?= h(field('name')) ?>"></label>
      <label>Last name<input name="last_name" autocomplete="family-name" required maxlength="40" value="<?= h(field('last_name')) ?>"></label>
    </div>
    <label>Age in years <span class="note">· Adults only</span><input name="age" type="number" min="18" max="120" inputmode="numeric" required value="<?= h(field('age')) ?>"></label>
    <?php
}

function accountFields(string $view, ?array $guest = null): void
{
    ?>
    <?php if ($guest): ?>
      <input type="hidden" name="email" autocomplete="username" value="<?= h($guest['email']) ?>">
    <?php elseif ($view === 'register'): ?>
      <?php profileFields(); ?>
    <?php endif ?>
    <?php if (!$guest && $view !== 'activate'): ?>
      <label>Email<input type="email" name="email" autocomplete="username" maxlength="254" required value="<?= h(field('email')) ?>"></label>
    <?php endif ?>
    <?php if ($view === 'activate' || $view === 'recover'): ?>
      <label><?= $view === 'activate' ? 'Setup' : 'Recovery' ?> code<input name="code" type="password" required autocomplete="off"></label>
    <?php endif ?>
    <label><?= $view === 'login' ? 'Password' : 'New password <span class="note">· At least 12 characters</span>' ?>
      <input type="password" name="password" required minlength="12" maxlength="72" autocomplete="<?= $view === 'login' ? 'current-password' : 'new-password' ?>">
    </label>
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
    <section id="checkout">
      <h2 id="purchase-title" tabindex="-1"><?= h(PLANS[$count][0]) ?></h2>
      <p><strong><?= $count ?> <?= $count === 1 ? 'session' : 'sessions' ?> · $<?= PLANS[$count][1] ?> USD</strong></p>
      <p class="note">Simulate payment to activate your package immediately. No card is needed and you won’t be charged.</p>
      <div class="choices">
        <?php actionButton('simulate_payment', 'Simulate payment', $plan['id'], 0, 'button'); ?>
        <?php actionButton('cancel_checkout', 'Cancel checkout', $plan['id']); ?>
      </div>
    </section>
    <?php
}

function showPackages(array $plans, bool $coach = false): void
{
    $plans = array_filter($plans, fn($row) => $row['status'] === 'approved');
    ?>
    <h2>Purchase history</h2>
    <?php if (!$plans): ?><p class="note">No purchases yet.</p><?php endif ?>
    <?php foreach ($plans as $row): ?>
      <div class="row">
        <div>
          <strong><?= packageName($row['count']) ?></strong>
          <p class="note">#<?= $row['id'] ?> · <?= date('M j, Y', $row['paid_at'] ?? $row['created_at']) ?> · $<?= $row['amount_usd'] ?? PLANS[$row['count']][1] ?> USD<?= $row['paid_at'] ? ' · Simulated payment' : '' ?></p>
          <p><?= $row['completed'] ?> completed · <?= $row['scheduled'] ?> scheduled
            <?= $row['forfeited'] ? ' · ' . $row['forfeited'] . ' forfeited' : '' ?> · <strong><?= $row['available'] ?> available</strong></p>
          <?php if ($row['requested']): ?>
            <p class="refund-status" role="status">Refund requested · <?= $row['requested'] ?> <?= $row['requested'] === 1 ? 'session' : 'sessions' ?> · Pending review</p>
            <?php if (!$coach && !$row['email_queued']): ?>
              <p class="note">Your request is on Jenny’s dashboard, but the email couldn’t be sent. <a href="mailto:<?= COACH ?>?subject=Refund%20request%20%23<?= $row['id'] ?>">Email Jenny</a></p>
            <?php endif ?>
            <?php if (!$coach) actionButton('withdraw_refund', 'Withdraw request', $row['id']); ?>
          <?php elseif (!$coach && refundEligible($row)): ?>
            <details class="refund">
              <summary>Request refund</summary>
              <?php formStart('request_refund', 'stack'); ?>
                <input type="hidden" name="id" value="<?= $row['id'] ?>">
                <label>Unused sessions
                  <select name="quantity" required>
                    <?php $rate = ($row['amount_usd'] ?? PLANS[$row['count']][1]) / $row['count'];
                    for ($n = $row['available']; $n > 0; $n--): ?>
                      <option value="<?= $n ?>"><?= $n ?> <?= $n === 1 ? 'session' : 'sessions' ?> · $<?= $rate * $n ?> USD</option>
                    <?php endfor ?>
                  </select>
                </label>
                <p class="note">Request a refund within <?= REFUND_DAYS ?> days of purchase. Submitting this preview request emails Jenny and saves it on her dashboard. No money, bookings or credits will change. <a href="<?= HOME ?>/terms/#refunds">Refund terms</a></p>
                <button class="button">Submit request</button>
              </form>
            </details>
          <?php elseif (!$coach && $row['scheduled'] && !$row['available']): ?>
            <p class="note">This purchase has no available sessions. <a href="<?= HOME ?>/terms/#refunds">Refund terms</a></p>
          <?php endif ?>
        </div>
      </div>
    <?php endforeach;
}

function showCoachTimes(array $slots): void
{
    ?>
    <h2>Open times</h2>
    <p class="note">60 minutes · Pacific time · Preview only</p>
    <?php formStart('add_slot', 'slot-form'); ?>
      <label>Start time<input type="datetime-local" required name="starts" min="<?= date('Y-m-d\TH:i') ?>"></label>
      <button class="button">Add time</button>
    </form>
    <?php if (!$slots): ?><p>Add a time for clients to choose.</p><?php endif ?>
    <?php
    $samples = [];
    foreach ($slots as $slot) {
        if ($slot['sample']) {
            $samples[date('F Y', $slot['starts'])][] = $slot;
        } else {
            coachTime($slot);
        }
    }
    foreach ($samples as $month => $times): ?>
      <details>
        <summary>Sample times · <?= $month ?></summary>
        <?php foreach ($times as $slot) coachTime($slot); ?>
      </details>
    <?php endforeach;
}

function coachTime(array $slot): void
{
    ?>
      <div class="row">
        <strong><?= date('D, M j, Y · g:i a T', $slot['starts']) ?></strong>
        <?php actionButton('remove_slot', 'Remove', $slot['id']); ?>
      </div>
    <?php
}

function showCalendar(array $days): void
{
    /* Use the same Pacific dates as the time rows, regardless of the browser's time zone. */
    $months = [];
    foreach (array_keys($days) as $date) {
        $months[substr($date, 0, 7)] = true;
    }
    ?>
    <div class="time-views" role="group" aria-label="View availability" hidden>
      <button type="button" aria-pressed="true">Next available</button>
      <button type="button" aria-pressed="false">Calendar</button>
    </div>
    <div class="calendar" hidden>
      <div class="month-nav">
        <button type="button" aria-label="Previous month">‹</button>
        <strong aria-live="polite"></strong>
        <button type="button" aria-label="Next month">›</button>
      </div>
      <div class="weekdays" aria-hidden="true">
        <?php foreach (['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $day): ?><span><?= $day ?></span><?php endforeach ?>
      </div>
      <?php foreach ($months as $month => $_):
          $first = new DateTimeImmutable($month . '-01'); ?>
        <div class="month" data-month="<?= $first->format('F Y') ?>" hidden>
          <?= str_repeat('<span></span>', (int)$first->format('w')) ?>
          <?php for ($n = 1; $n <= (int)$first->format('t'); $n++):
              $date = sprintf('%s-%02d', $month, $n); ?>
            <?php if (isset($days[$date])): ?>
              <button type="button" data-date="<?= $date ?>" aria-pressed="false"
                aria-label="<?= date('l, F j, Y', $days[$date][0]['starts']) ?>"><?= $n ?></button>
            <?php else: ?>
              <span><?= $n ?></span>
            <?php endif ?>
          <?php endfor ?>
        </div>
      <?php endforeach ?>
    </div>
    <?php
}

function showTimes(array $slots, int $available): void
{
    ?>
    <h2 id="schedule">Schedule a session</h2>
    <?php if (!$available): ?>
      <p class="note">You have no sessions available to book. <a href="#add-sessions" aria-haspopup="dialog">Add sessions</a> to book a time.</p>
    <?php endif ?>
    <?php if (!$slots): ?>
      <p class="note">There are no open times right now. <a href="mailto:<?= COACH ?>">Ask Jenny about availability</a>.</p>
    <?php else: ?>
      <p class="note">60 minutes · Pacific time<?= array_sum(array_column($slots, 'sample')) ? ' · Sample times for testing' : '' ?></p>
      <?php formStart('book', 'times'); ?>
        <?php timeFields($slots, $available); ?>
        <?php if ($available): ?><button class="button">Schedule session</button><?php endif ?>
      </form>
    <?php endif;
}

function timeFields(array $slots, int $available, string $label = 'schedule'): void
{
    $days = [];
    foreach ($slots as $slot) {
        $days[date('Y-m-d', $slot['starts'])][] = $slot;
    }
    showCalendar($days);
    ?>
    <fieldset aria-labelledby="<?= $label ?>" <?= $available ? '' : 'disabled' ?>>
      <?php foreach ($days as $date => $times): ?>
        <div class="day" data-date="<?= $date ?>">
          <strong><?= date('D, M j', $times[0]['starts']) ?></strong>
          <div>
            <?php foreach ($times as $slot): ?>
              <label>
                <input type="radio" name="id" value="<?= $slot['id'] ?>" required
                  aria-label="<?= date('l, F j, Y, g:i a T', $slot['starts']) ?>">
                <span><?= date('g:i a', $slot['starts']) ?></span>
              </label>
            <?php endforeach ?>
          </div>
        </div>
      <?php endforeach ?>
    </fieldset>
    <?php
}

function guestBooking(string $email): void
{
    $sent = !empty($_SESSION['discovery_sent']);
    ?>
    <details class="history note" id="guest-booking" <?= $sent || field('action') === 'send_discovery_code' ? 'open' : '' ?>>
      <summary>Link a guest booking</summary>
      <?php if ($sent): ?>
        <p class="note">If there’s an upcoming guest call for <strong><?= h($email) ?></strong>, check that inbox for an eight-digit code. It expires in 10 minutes.</p>
        <?php formStart('claim_discovery', 'stack'); ?>
          <label>Booking code
            <input name="code" inputmode="numeric" pattern="[0-9]{8}" maxlength="8" autocomplete="one-time-code" required>
          </label>
          <button class="button">Link my call</button>
        </form>
      <?php else: ?>
        <p class="note">Booked a discovery call before signing up? Request a code to link it. This sends a real email to <strong><?= h($email) ?></strong> if there’s a matching guest call.</p>
      <?php endif ?>
      <?php actionButton('send_discovery_code', $sent ? 'Send another code' : 'Email me a code'); ?>
      <p class="note">Can’t access that inbox? <a href="mailto:<?= COACH ?>">Ask Jenny</a> to verify your booking.</p>
    </details>
    <?php
}

function showDiscovery(array $call, array $slots): void
{
    ?>
    <div class="row">
      <div>
        <strong id="discovery">Free discovery call</strong>
        <p><?= date('D, M j, Y · g:i a T', $call['starts']) ?></p>
        <p class="note">30 minutes · No session credit needed</p>
      </div>
      <?php if ($call['starts'] >= time() + 12 * 3600): ?>
        <?php actionButton('cancel_discovery', 'Cancel call', $call['id']); ?>
      <?php else: ?>
        <a href="mailto:<?= COACH ?>">Contact Jenny to change</a>
      <?php endif ?>
    </div>
    <?php if ($slots && $call['starts'] >= time() + 12 * 3600): ?>
      <details class="history note">
        <summary>Reschedule call</summary>
        <p class="note">Choose a new time in Pacific time. Your current booking stays in place until you confirm.</p>
        <?php formStart('move_discovery', 'times move-call'); ?>
          <input type="hidden" name="call" value="<?= $call['id'] ?>">
          <?php timeFields($slots, 1, 'discovery'); ?>
          <button class="button">Confirm new time</button>
        </form>
      </details>
    <?php endif;
}

function showBookings(array $bookings, int $client = 0, ?array $call = null, array $slots = [], string $email = ''): void
{
    ?>
    <h2><?= $client ? 'Appointments' : 'Upcoming sessions' ?></h2>
    <?php if ($call) showDiscovery($call, $slots); ?>
    <?php if (!$bookings && !$call): ?><p class="note">No sessions scheduled yet.</p><?php endif ?>
    <?php bookingRows($bookings, $client); ?>
    <?php if (!$client && $bookings): ?>
      <p class="note">Cancel at least 12 hours ahead to get your credit back. To reschedule, cancel and choose another time.</p>
    <?php endif ?>
    <?php if (!$client && !$call) guestBooking($email);
}

function bookingRows(array $bookings, int $client): void
{
    foreach ($bookings as $row):
        $id = $row['id'];
        $started = $row['starts'] <= time(); ?>
      <div class="row">
        <div>
          <strong><?= date('D, M j, Y', $row['starts']) ?> · <span class="start-time"><?= date('g:i a T', $row['starts']) ?></span></strong>
          <?php if (isset($row['plan_id'])): ?>
            <p class="note">Package #<?= $row['plan_id'] ?> · <?= $started && $row['status'] === 'scheduled' ? 'Awaiting attendance' : ucfirst($row['status']) ?></p>
          <?php else: ?>
            <p class="note">Free discovery call · 30 minutes</p>
          <?php endif ?>
        </div>
        <?php if (($row['status'] ?? null) === 'scheduled'): ?>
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

function purchaseDialog(array $plans, int $choice, bool $open, string $error): void
{
    $pending = array_search('pending', array_column($plans, 'status'), true);
    ?>
    <dialog id="add-sessions" class="chooser" aria-labelledby="purchase-title"<?= $open ? ' open' : '' ?>>
      <a href="#my-sessions" class="close-purchase" aria-label="Close dialog">×</a>
      <p class="eyebrow">Preview checkout</p>
      <p role="alert" class="notice"<?= $error ? '' : ' hidden' ?>><?= h($error) ?></p>
      <?php if ($pending !== false): ?>
        <?php showCheckout($plans[$pending]); ?>
      <?php else: ?>
        <section>
          <h2 id="purchase-title" tabindex="-1">Add <em>sessions.</em></h2>
          <p class="note">Each session lasts 60 minutes. No payment will be taken.</p>
          <?php formStart('checkout', 'choices'); ?>
            <?php planChoices($choice); ?>
            <button class="button">Review package</button>
          </form>
        </section>
      <?php endif ?>
    </dialog>
    <script src="/portal.js?v=<?= filemtime(__DIR__ . '/portal.js') ?>" defer></script>
    <?php
}

function planChoices(int $choice): void
{
    foreach (PLANS as $count => [$name, $price]): ?>
      <label><input type="radio" name="plan" value="<?= $count ?>" <?= $choice === $count ? 'checked' : '' ?> required>
        <span><strong><?= h($name) ?></strong><br><?= $count ?> <?= $count === 1 ? 'session' : 'sessions' ?> · $<?= $price ?> USD</span>
      </label>
    <?php endforeach;
}

function clientView(PDO $db, array $user, int $choice, bool $open, string $error): void
{
    $id = $user['id'];
    $plans = plansFor($db, $id);
    $balance = balance($db, $id);
    [$upcoming, $previous, $call] = clientBookings($db, $id);
    $slots = openSlots($db);
    ?>
    <div class="wash" id="my-sessions">
      <div class="wrap intro overview">
        <p class="eyebrow">Client preview · <?= fullName($user) ?></p>
        <div class="session-heading">
          <h1>My <em>sessions.</em></h1>
          <a class="button<?= $balance['available'] ? ' returning-client' : '' ?>" href="#add-sessions" aria-haspopup="dialog"><?= $balance['purchased'] ? 'Add more sessions' : 'Add sessions' ?></a>
        </div>
        <p class="note">Preview only. No charges or bookings on Jenny’s live calendar.</p>
        <?php showBalance($balance); ?>
      </div>
    </div>
    <div class="wrap dashboard split sessions">
      <section><?php showTimes($slots, $balance['available']); ?></section>
      <div class="records">
        <section id="upcoming"><?php showBookings($upcoming, 0, $call, $slots, $user['email']); ?></section>
        <section id="previous">
          <h2>Previous sessions</h2>
          <?php if (!$previous): ?><p class="note">No previous sessions yet.</p><?php endif ?>
          <?php bookingRows($previous, 0); ?>
        </section>
        <section id="purchases"><?php showPackages($plans); ?></section>
      </div>
    </div>
    <?php
    purchaseDialog($plans, $choice, $open, $error);
}

function coachView(PDO $db, int $client): void
{
    if ($client) {
        $row = ledgerQuery($db, "SELECT name,last_name,email,age FROM users WHERE id=? AND role='client'", [$client])->fetch();
        if (!$row) {
            echo '<p class="wrap">Client unavailable. <a href="/">Back to dashboard</a></p>';
            return;
        }
        ?>
        <div class="wash">
          <div class="wrap intro">
            <a href="/" class="text-link">← All clients</a>
            <h1><?= fullName($row) ?></h1>
            <p><?= h($row['email']) ?> · Age at registration <?= $row['age'] ?></p>
            <p class="note">Preview only. The email is self-reported. Simulated payments activate packages automatically.</p>
            <?php showBalance(balance($db, $client)); ?>
          </div>
        </div>
        <div class="wrap dashboard split">
          <section><?php showPackages(plansFor($db, $client), true); ?></section>
          <section><?php showBookings(bookingsFor($db, $client), $client); ?></section>
        </div>
        <?php
        return;
    }
    $clients = $db->query("SELECT id, name, last_name, email FROM users WHERE role='client' ORDER BY name, last_name")->fetchAll();
    $refunds = $db->query('SELECT r.*, u.id AS client, u.name, u.last_name, p.count FROM refund_requests r
        JOIN plans p ON p.id = r.plan_id JOIN users u ON u.id = p.client_id ORDER BY r.requested_at')->fetchAll();
    $schedule = $db->query("SELECT b.starts, u.id, u.name, u.last_name FROM bookings b JOIN users u ON b.client_id=u.id
        WHERE b.status='scheduled' ORDER BY b.starts")->fetchAll();
    $calls = ledgerQuery($db, "SELECT d.id, d.name, d.last_name, d.age, d.email, s.starts, l.client_id,
        u.id AS candidate, u.name AS first, u.last_name AS last FROM discovery_calls d
        JOIN slots s ON d.slot_id = s.id LEFT JOIN discovery_links l ON l.call_id=d.id
        LEFT JOIN users u ON u.email=d.email AND u.role='client'
        WHERE s.starts > ? ORDER BY s.starts", [time()])->fetchAll();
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
        <?php if ($refunds): ?>
          <h2>Refund requests</h2>
          <?php foreach ($refunds as $row): ?>
            <div class="row"><div>
              <a href="/?client=<?= $row['client'] ?>"><strong><?= fullName($row) ?></strong> · Purchase #<?= $row['plan_id'] ?></a>
              <p class="note"><?= h(PLANS[$row['count']][0]) ?> · <?= $row['quantity'] ?> of <?= $row['count'] ?> requested · <?= date('M j, Y', $row['requested_at']) ?></p>
            </div></div>
          <?php endforeach ?>
        <?php endif ?>
        <h2>Clients</h2>
        <?php if (!$clients): ?><p>No registrations yet.</p><?php endif ?>
        <?php foreach ($clients as $row): ?>
          <div class="row">
            <div><a href="/?client=<?= $row['id'] ?>"><strong><?= fullName($row) ?></strong> · <?= h($row['email']) ?></a>
            </div>
            <a class="text-link" href="/?client=<?= $row['id'] ?>">View account →</a>
          </div>
        <?php endforeach ?>
        <h2>Scheduled sessions</h2>
        <?php if (!$schedule): ?><p>No sessions scheduled yet.</p><?php endif ?>
        <?php foreach ($schedule as $row): ?>
            <div class="row"><a href="/?client=<?= $row['id'] ?>"><?= fullName($row) ?> · <?= date('M j, Y · g:i a T', $row['starts']) ?></a>
            <?= $row['starts'] <= time() ? 'Record attendance' : '' ?></div>
        <?php endforeach ?>
        <h2>Upcoming discovery calls</h2>
        <?php if (!$calls): ?><p>No discovery calls scheduled yet.</p><?php endif ?>
        <?php foreach ($calls as $row): ?>
          <div class="row">
            <div>
              <strong><?= date('D, M j, Y · g:i a T', $row['starts']) ?> · 30 minutes</strong>
              <p class="note"><?= fullName($row) ?><?= $row['age'] ? ' · Age ' . (int)$row['age'] : '' ?> · <?= h($row['email']) ?></p>
            </div>
            <?php actionButton('cancel_discovery', 'Cancel call', $row['id']); ?>
          </div>
          <?php if ($row['candidate'] && !$row['client_id']): ?>
            <details class="history">
              <summary>Link guest call to <?= h(trim($row['first'] . ' ' . $row['last'])) ?></summary>
              <?php formStart('link_guest', 'stack'); ?>
                <input type="hidden" name="id" value="<?= $row['id'] ?>">
                <input type="hidden" name="client" value="<?= $row['candidate'] ?>">
                <label><input type="checkbox" name="verified" value="1" required> I’ve verified that this client made the guest booking.</label>
                <button class="button">Link to account</button>
              </form>
            </details>
          <?php endif ?>
        <?php endforeach ?>
      </section>
      <section><?php showCoachTimes(openSlots($db)); ?></section>
    </div>
    <?php
}
