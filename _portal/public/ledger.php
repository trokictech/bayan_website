<?php
declare(strict_types=1);

const PREVIEW_HOST = 'worthy-royalblue-yak-24.hostingersite.com';
const REFUND_DAYS = 30;

function ledgerInit(PDO $db): void
{
    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS plans (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            client_id INTEGER NOT NULL REFERENCES users(id),
            count INTEGER NOT NULL CHECK (count IN (1, 3, 6)),
            status TEXT NOT NULL CHECK (status IN ('pending', 'approved', 'declined')),
            created_at INTEGER NOT NULL,
            UNIQUE (id, client_id)
        );
        CREATE UNIQUE INDEX IF NOT EXISTS pending_plan ON plans(client_id) WHERE status = 'pending';
        CREATE INDEX IF NOT EXISTS client_plans ON plans(client_id, id);
        CREATE TABLE IF NOT EXISTS simulated_payments (
            plan_id INTEGER PRIMARY KEY REFERENCES plans(id),
            amount_usd INTEGER NOT NULL,
            paid_at INTEGER NOT NULL
        );
        CREATE TABLE IF NOT EXISTS refund_requests (
            plan_id INTEGER PRIMARY KEY REFERENCES plans(id),
            quantity INTEGER NOT NULL CHECK (quantity BETWEEN 1 AND 6),
            requested_at INTEGER NOT NULL,
            email_queued INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE IF NOT EXISTS slots (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            starts INTEGER NOT NULL UNIQUE
        );
        CREATE TABLE IF NOT EXISTS preview_slots (
            starts INTEGER PRIMARY KEY
        );
        CREATE TABLE IF NOT EXISTS bookings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            client_id INTEGER NOT NULL,
            plan_id INTEGER NOT NULL,
            slot_id INTEGER REFERENCES slots(id) ON DELETE SET NULL,
            starts INTEGER NOT NULL,
            status TEXT NOT NULL CHECK (status IN ('scheduled', 'completed', 'forfeited', 'cancelled')),
            FOREIGN KEY (plan_id, client_id) REFERENCES plans(id, client_id),
            CHECK (slot_id IS NOT NULL OR status = 'cancelled')
        );
        CREATE UNIQUE INDEX IF NOT EXISTS taken_slot ON bookings(slot_id) WHERE status != 'cancelled';
        CREATE INDEX IF NOT EXISTS client_bookings ON bookings(client_id, plan_id);
        CREATE TABLE IF NOT EXISTS discovery_calls (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            slot_id INTEGER NOT NULL UNIQUE REFERENCES slots(id),
            name TEXT NOT NULL,
            last_name TEXT NOT NULL DEFAULT '',
            age INTEGER,
            email TEXT NOT NULL COLLATE NOCASE
        );
        CREATE TABLE IF NOT EXISTS discovery_links (
            call_id INTEGER PRIMARY KEY REFERENCES discovery_calls(id) ON DELETE CASCADE,
            digest TEXT UNIQUE,
            expires INTEGER NOT NULL,
            client_id INTEGER REFERENCES users(id) ON DELETE CASCADE
        );
        CREATE TABLE IF NOT EXISTS discovery_codes (
            client_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
            call_id INTEGER NOT NULL REFERENCES discovery_calls(id) ON DELETE CASCADE,
            version INTEGER NOT NULL,
            digest TEXT NOT NULL,
            expires INTEGER NOT NULL,
            attempts INTEGER NOT NULL DEFAULT 0
        );
        CREATE VIEW IF NOT EXISTS unbooked_slots AS
            SELECT id, starts FROM slots
            WHERE NOT EXISTS (SELECT 1 FROM bookings WHERE slot_id = slots.id AND status != 'cancelled')
              AND NOT EXISTS (SELECT 1 FROM discovery_calls WHERE slot_id = slots.id);
        SQL);
}

/* Serialize the availability check and its write across concurrent requests. */
function ledgerWrite(PDO $db, callable $operation): void
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $operation();
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

function ledgerQuery(PDO $db, string $sql, array $params): PDOStatement
{
    $query = $db->prepare($sql);
    $query->execute($params);
    return $query;
}

function startCheckout(PDO $db, int $client, int $count): void
{
    if (!isset(PLANS[$count])) {
        throw new DomainException('Please choose one, three or six sessions.');
    }
    ledgerWrite($db, function () use ($db, $client, $count) {
        $pending = ledgerQuery($db, "SELECT count FROM plans WHERE client_id = ? AND status = 'pending'", [$client])->fetchColumn();
        if ($pending !== false) {
            if ((int) $pending === $count) {
                return;
            }
            throw new DomainException('Cancel the current checkout before choosing a different package.');
        }
        $added = ledgerQuery($db, "INSERT INTO plans (client_id, count, status, created_at)
            SELECT id, ?, 'pending', ? FROM users WHERE id = ? AND role = 'client'", [$count, time(), $client]);
        if (!$added->rowCount()) {
            throw new DomainException('Please use a client account to choose sessions.');
        }
    });
}

function requirePreviewHost(): void
{
    if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)
        && ($_SERVER['SERVER_NAME'] ?? '') !== PREVIEW_HOST) {
        throw new DomainException('This action is available on the preview only.');
    }
}

function finishPreviewCheckout(PDO $db, int $client, int $id, bool $paid): void
{
    requirePreviewHost();
    /* A payment and its credits share one transaction, even on a double submit. */
    ledgerWrite($db, function () use ($db, $client, $id, $paid) {
        $count = ledgerQuery($db, "UPDATE plans SET status = ?
            WHERE id = ? AND client_id = ? AND status = 'pending' RETURNING count",
            [$paid ? 'approved' : 'declined', $id, $client])->fetchColumn();
        if ($count === false) {
            throw new DomainException('This checkout is no longer open.');
        }
        if ($paid) {
            ledgerQuery($db, 'INSERT INTO simulated_payments (plan_id, amount_usd, paid_at) VALUES (?, ?, ?)',
                [$id, PLANS[$count][1], time()]);
        }
    });
}

/* Give the temporary preview a bookable calendar until the coach supplies her own. */
function seedPreviewTimes(PDO $db): void
{
    if (($_SERVER['SERVER_NAME'] ?? '') !== PREVIEW_HOST) {
        return;
    }
    $today = new DateTimeImmutable('today', new DateTimeZone('America/Los_Angeles'));
    $last = $today->modify('+90 days');
    if ($last->format('N') > 5) {
        $last = $last->modify('previous Friday');
    }
    $through = $last->setTime(15, 0)->getTimestamp();
    $seeded = "SELECT 1 FROM preview_slots WHERE starts = ?
        UNION ALL SELECT 1 FROM slots WHERE starts NOT IN (SELECT starts FROM preview_slots) LIMIT 1";
    if (ledgerQuery($db, $seeded, [$through])->fetchColumn()) {
        return;
    }
    ledgerWrite($db, function () use ($db, $seeded, $through, $today, $last) {
        if (ledgerQuery($db, $seeded, [$through])->fetchColumn()) {
            return;
        }
        /* Markers survive removal so extending the calendar never reopens a deleted time. */
        $mark = $db->prepare('INSERT OR IGNORE INTO preview_slots (starts) VALUES (?)');
        $add = $db->prepare('INSERT INTO slots (starts) VALUES (?)');
        for ($day = $today->modify('+2 days'); $day <= $last; $day = $day->modify('+1 day')) {
            if ($day->format('N') > 5) {
                continue;
            }
            foreach ([9, 12, 15] as $hour) {
                $starts = $day->setTime($hour, 0)->getTimestamp();
                $mark->execute([$starts]);
                if ($mark->rowCount()) {
                    $add->execute([$starts]);
                }
            }
        }
    });
}

function addSlot(PDO $db, int $starts): void
{
    ledgerWrite($db, function () use ($db, $starts) {
        if ($starts <= time() || $starts > 253402297199) {
            throw new DomainException('Please choose a future time.');
        }
        $overlap = ledgerQuery($db, 'SELECT 1 FROM slots WHERE starts > ? AND starts < ? LIMIT 1',
            [$starts - 3600, $starts + 3600])->fetchColumn();
        if ($overlap) {
            throw new DomainException('That hour overlaps another session time.');
        }
        ledgerQuery($db, 'DELETE FROM preview_slots WHERE starts = ?', [$starts]);
        ledgerQuery($db, 'INSERT INTO slots (starts) VALUES (?)', [$starts]);
    });
}

function removeSlot(PDO $db, int $slot): void
{
    $removed = ledgerQuery($db, 'DELETE FROM slots WHERE id IN (SELECT id FROM unbooked_slots WHERE id = ? AND starts > ?)',
        [$slot, time()]);
    if (!$removed->rowCount()) {
        throw new DomainException('Only unbooked future times can be removed.');
    }
}

function openSlots(PDO $db): array
{
    return ledgerQuery($db, "SELECT id, starts, starts IN (SELECT starts FROM preview_slots) AS sample
        FROM unbooked_slots WHERE starts > ?
        ORDER BY starts", [time()])->fetchAll(PDO::FETCH_ASSOC);
}

function plansFor(PDO $db, int $client): array
{
    return ledgerQuery($db, "SELECT p.*, payment.amount_usd, payment.paid_at, refund.quantity AS requested, refund.email_queued,
        CASE WHEN p.status = 'approved' THEN p.count - COUNT(b.id) ELSE 0 END AS available,
        COUNT(CASE WHEN b.status = 'scheduled' THEN 1 END) AS scheduled,
        COUNT(CASE WHEN b.status = 'completed' THEN 1 END) AS completed,
        COUNT(CASE WHEN b.status = 'forfeited' THEN 1 END) AS forfeited
        FROM plans p LEFT JOIN simulated_payments payment ON payment.plan_id = p.id
        LEFT JOIN refund_requests refund ON refund.plan_id = p.id
        LEFT JOIN bookings b
          ON b.client_id = p.client_id AND b.plan_id = p.id AND b.status != 'cancelled'
        WHERE p.client_id = ? GROUP BY p.id ORDER BY p.id DESC", [$client])->fetchAll(PDO::FETCH_ASSOC);
}

function refundEligible(array $plan): bool
{
    return $plan['status'] === 'approved' && $plan['available'] > 0 &&
        ($plan['paid_at'] ?? $plan['created_at']) + REFUND_DAYS * 86400 >= time();
}

/* A request is for review only. Recheck the available credits inside the booking lock. */
function requestRefund(PDO $db, int $client, int $id, int $quantity): void
{
    requirePreviewHost();
    $now = time();
    ledgerWrite($db, function () use ($db, $client, $id, $quantity, $now, &$purchase) {
        foreach (plansFor($db, $client) as $plan) {
            if ((int)$plan['id'] !== $id) continue;
            if ($plan['requested']) {
                throw new DomainException('A refund request is already pending for this purchase.');
            }
            if (!refundEligible($plan) || $quantity < 1 || $quantity > $plan['available']) break;
            /* Withdrawing a request must not bypass the email rate limit. */
            ledgerQuery($db, 'DELETE FROM attempts WHERE expires <= ?', [$now]);
            foreach (['client:' . $client, 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? 'cli')] as $source) {
                $sent = ledgerQuery($db, 'INSERT INTO attempts VALUES (?, 1, ?)
                    ON CONFLICT(bucket) DO UPDATE SET failures=failures+1 RETURNING failures',
                    [hash('sha256', 'refund:' . $source), $now + 3600])->fetchColumn();
                if ($sent > 5) {
                    throw new DomainException('Please wait before submitting another request or email Jenny.');
                }
            }
            $purchase = $plan;
            ledgerQuery($db, 'INSERT INTO refund_requests (plan_id, quantity, requested_at) VALUES (?, ?, ?)',
                [$id, $quantity, $now]);
            return;
        }
        throw new DomainException('Check the purchase date and available sessions before requesting a refund.');
    });
    /* Notify only after commit. A mail failure must never lose the request. */
    if (notifyRefund($purchase, $quantity)) {
        ledgerQuery($db, 'UPDATE refund_requests SET email_queued=1 WHERE plan_id=? AND requested_at=?', [$id, $now]);
    }
}

function notifyRefund(array $plan, int $quantity): bool
{
    $id = $plan['id'];
    $client = $plan['client_id'];
    $amount = $quantity * ($plan['amount_usd'] ?? PLANS[$plan['count']][1]) / $plan['count'];
    $subject = "[Simply Bayan preview] Refund request for purchase #$id";
    $body = "Hi Jenny,\n\nThis is a preview request. No money has moved.\n\n"
        . "Client #$client requested a refund for " . $quantity . " of " . $plan['count'] . " sessions.\n"
        . PLANS[$plan['count']][0] . " (purchase #$id, " . date('M j, Y', $plan['paid_at'] ?? $plan['created_at']) . ")\n"
        . "Requested refund of $" . $amount . " USD\n\n"
        . "Sign in to review the current request and balance.\nhttps://" . PREVIEW_HOST . "/?client=$client\n";
    return previewMail(COACH, $subject, $body, 'refund');
}

function previewMail(string $recipient, string $subject, string $body, string $kind): bool
{
    if (in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
        return file_put_contents(dirname(__DIR__) . "/private/$kind-mail.log",
            "$recipient\n$subject\n$body\n", FILE_APPEND | LOCK_EX) !== false;
    }
    return function_exists('mail') && mail($recipient, $subject, $body, [
        'From' => 'Simply Bayan preview <no-reply@' . PREVIEW_HOST . '>',
        'Content-Type' => 'text/plain; charset=UTF-8',
    ]);
}

function withdrawRefund(PDO $db, int $client, int $id): void
{
    requirePreviewHost();
    $removed = ledgerQuery($db, 'DELETE FROM refund_requests WHERE plan_id = ?
        AND EXISTS (SELECT 1 FROM plans WHERE id=refund_requests.plan_id AND client_id=?)', [$id, $client]);
    if (!$removed->rowCount()) {
        throw new DomainException('There is no pending request for this purchase.');
    }
}

function balance(PDO $db, int $client): array
{
    $totals = ['purchased' => 0, 'completed' => 0, 'forfeited' => 0, 'scheduled' => 0, 'available' => 0];
    foreach (plansFor($db, $client) as $plan) {
        if ($plan['status'] === 'approved') {
            $totals['purchased'] += $plan['count'];
            foreach (['completed', 'forfeited', 'scheduled', 'available'] as $key) {
                $totals[$key] += $plan[$key];
            }
        }
    }
    return $totals;
}

function bookingsFor(PDO $db, int $client): array
{
    return ledgerQuery($db, 'SELECT id, starts, status, plan_id FROM bookings
        WHERE client_id = ? ORDER BY starts, id', [$client])->fetchAll(PDO::FETCH_ASSOC);
}

function clientBookings(PDO $db, int $client): array
{
    $now = time();
    $upcoming = $previous = [];
    foreach (bookingsFor($db, $client) as $row) {
        if ($row['status'] === 'scheduled' && $row['starts'] > $now) {
            $upcoming[] = $row;
        } else {
            $previous[] = $row;
        }
    }
    /* Only linked calls belong on the dashboard. They have no package or attendance status. */
    $call = null;
    $calls = ledgerQuery($db, 'SELECT d.id, s.starts FROM discovery_links l
        JOIN discovery_calls d ON d.id=l.call_id JOIN slots s ON s.id=d.slot_id
        WHERE l.client_id=?', [$client]);
    foreach ($calls as $row) {
        if ($row['starts'] > $now) {
            $call = $row;
        } else {
            $previous[] = $row;
        }
    }
    usort($previous, static fn($a, $b) => $b['starts'] <=> $a['starts'] ?: $b['id'] <=> $a['id']);
    return [$upcoming, $previous, $call];
}

/* Check availability inside the same write transaction that reserves the slot. */
function slotStart(PDO $db, int $slot): int
{
    $starts = ledgerQuery($db, 'SELECT starts FROM unbooked_slots WHERE id = ? AND starts > ?',
        [$slot, time()])->fetchColumn();
    if (!$starts) {
        throw new DomainException('That time is no longer available. Please choose another.');
    }
    return (int)$starts;
}

function bookDiscovery(PDO $db, int $slot, string $name, string $email, string $last, string $years, string $invite = ''): int
{
    requirePreviewHost();
    [$name, $last, $age] = clientDetails($name, $last, $years);
    $email = strtolower(trim($email));
    if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new DomainException('Please enter a valid email address.');
    }
    /* Limit guest requests separately from account sign-ins. */
    $db->exec('DELETE FROM attempts WHERE expires <= ' . time());
    $source = hash('sha256', 'discovery:' . ($_SERVER['REMOTE_ADDR'] ?? 'cli'));
    $requests = ledgerQuery($db, 'INSERT INTO attempts (bucket, failures, expires) VALUES (?, 1, ?)
        ON CONFLICT(bucket) DO UPDATE SET failures = failures + 1 RETURNING failures',
        [$source, time() + 900])->fetchColumn();
    if ($requests > 10) {
        throw new DomainException('Please wait 15 minutes before trying again.');
    }
    ledgerWrite($db, function () use ($db, $slot, $name, $last, $age, $email, $invite, &$starts) {
        $starts = slotStart($db, $slot);
        $existing = ledgerQuery($db, 'SELECT 1 FROM discovery_calls d JOIN slots s ON d.slot_id = s.id
            WHERE d.email = ? AND s.starts > ?', [$email, time()])->fetchColumn();
        if ($existing) {
            throw new DomainException('Only one upcoming discovery call is available per email address.');
        }
        /* A 30-minute call reserves the entire preview slot, without touching client credits. */
        ledgerQuery($db, 'INSERT INTO discovery_calls (slot_id, name, last_name, age, email) VALUES (?, ?, ?, ?, ?)',
            [$slot, $name, $last, $age, $email]);
        if ($invite !== '') {
            $call = (int)$db->lastInsertId();
            ledgerQuery($db, 'DELETE FROM discovery_links WHERE client_id IS NULL AND expires <= ?', [time()]);
            ledgerQuery($db, 'INSERT INTO discovery_links (call_id, digest, expires) VALUES (?, ?, ?)',
                [$call, hash('sha256', $invite), time() + 900]);
        }
    });
    return $starts;
}

function discoveryInvite(PDO $db, string $invite): array
{
    $call = ledgerQuery($db, 'SELECT d.id, d.name, d.last_name, d.age, d.email, s.starts FROM discovery_links l
        JOIN discovery_calls d ON d.id = l.call_id JOIN slots s ON s.id = d.slot_id
        WHERE l.digest = ? AND l.client_id IS NULL AND l.expires > ? AND s.starts > ?',
        [hash('sha256', $invite), time(), time()])->fetch(PDO::FETCH_ASSOC);
    if (!$call) {
        throw new DomainException('This signup link is no longer active. You can close this window and use Returning clients.');
    }
    return $call;
}

function discoveryFor(PDO $db, int $client): ?array
{
    return ledgerQuery($db, 'SELECT d.id, s.starts FROM discovery_links l
        JOIN discovery_calls d ON d.id = l.call_id JOIN slots s ON s.id = d.slot_id
        WHERE l.client_id = ? AND s.starts > ?', [$client, time()])->fetch(PDO::FETCH_ASSOC) ?: null;
}

function limitCodeMail(PDO $db, string $purpose, int $client, string $email): void
{
    $now = time();
    $db->exec('DELETE FROM attempts WHERE expires <= ' . $now);
    foreach (['ip:' . ($_SERVER['REMOTE_ADDR'] ?? 'cli') => 15, 'client:' . $client => 5, 'email:' . $email => 5] as $source => $limit) {
        $sent = ledgerQuery($db, 'INSERT INTO attempts VALUES (?, 1, ?)
            ON CONFLICT(bucket) DO UPDATE SET failures=failures+1 RETURNING failures',
            [hash('sha256', $purpose . '-mail:' . $source), $now + 3600])->fetchColumn();
        if ($sent > $limit) {
            throw new DomainException('Please wait before requesting another code.');
        }
    }
}

/* An account email is self-reported. Only send proof to the booking address. */
function sendDiscoveryCode(PDO $db, int $client): void
{
    requirePreviewHost();
    $now = time();
    $db->exec('DELETE FROM discovery_codes WHERE expires <= ' . $now);
    $email = ledgerQuery($db, "SELECT email FROM users WHERE id=? AND role='client'", [$client])->fetchColumn();
    limitCodeMail($db, 'discovery', $client, $email);
    $guest = ledgerQuery($db, "SELECT d.id, d.email, u.version FROM users u
        JOIN discovery_calls d ON d.email=u.email JOIN slots s ON s.id=d.slot_id
        LEFT JOIN discovery_links l ON l.call_id=d.id
        WHERE u.id=? AND u.role='client' AND s.starts>? AND l.client_id IS NULL", [$client, $now])->fetch();
    if (!$guest) {
        return;
    }
    $code = (string)random_int(10000000, 99999999);
    $digest = password_hash($code, PASSWORD_DEFAULT);
    ledgerQuery($db, 'INSERT OR REPLACE INTO discovery_codes (client_id,call_id,version,digest,expires)
        VALUES (?,?,?,?,?)', [$client, $guest['id'], $guest['version'], $digest, $now + 600]);
    $body = "Enter this code in My sessions to link your guest booking to your Simply Bayan preview account.\n\n"
        . "$code\n\nIt expires in 10 minutes. Only enter it if you requested it. Please don’t share it.";
    if (!previewMail($guest['email'], '[Simply Bayan preview] Your booking code', $body, 'discovery')) {
        ledgerQuery($db, 'DELETE FROM discovery_codes WHERE client_id=? AND digest=?', [$client, $digest]);
        throw new DomainException('We couldn’t send the code. Please try again later or contact Jenny.');
    }
}

function claimDiscovery(PDO $db, int $client, string $code): void
{
    requirePreviewHost();
    $linked = false;
    ledgerWrite($db, function () use ($db, $client, $code, &$linked) {
        $proof = ledgerQuery($db, 'UPDATE discovery_codes SET attempts=attempts+1
            WHERE client_id=? AND version=(SELECT version FROM users WHERE id=?)
            AND attempts<5 AND expires>? RETURNING call_id, digest', [$client, $client, time()])->fetch();
        if ($proof && preg_match('/^[0-9]{8}$/D', $code) && password_verify($code, $proof['digest'])) {
            attachDiscovery($db, $client, $proof['call_id']);
            $linked = true;
        }
    });
    /* Count incorrect attempts even though the form is rejected. */
    if (!$linked) {
        throw new DomainException('Check your latest eight-digit booking code or request a new one.');
    }
}

/* Recheck the specific booking under the write lock, including older calls without an invite. */
function attachDiscovery(PDO $db, int $client, int $call): void
{
    requirePreviewHost();
    $link = ledgerQuery($db, "INSERT INTO discovery_links (call_id, client_id, expires)
        SELECT d.id, u.id, 0 FROM discovery_calls d JOIN slots s ON s.id=d.slot_id
        JOIN users u ON u.email=d.email
        WHERE d.id=? AND u.id=? AND u.role='client' AND s.starts>?
        ON CONFLICT(call_id) DO UPDATE SET client_id=excluded.client_id, digest=NULL, expires=0
        WHERE discovery_links.client_id IS NULL", [$call, $client, time()]);
    if (!$link->rowCount()) {
        throw new DomainException('This guest booking is no longer available to link.');
    }
    ledgerQuery($db, 'DELETE FROM discovery_codes WHERE call_id=?', [$call]);
}

function cancelDiscovery(PDO $db, int $id): void
{
    requirePreviewHost();
    $deleted = ledgerQuery($db, 'DELETE FROM discovery_calls WHERE id = ? AND slot_id IN
        (SELECT id FROM slots WHERE starts > ?)', [$id, time()]);
    if (!$deleted->rowCount()) {
        throw new DomainException('This discovery call is no longer scheduled.');
    }
}

function changeDiscovery(PDO $db, int $client, int $id, ?int $slot): void
{
    requirePreviewHost();
    ledgerWrite($db, function () use ($db, $client, $id, $slot) {
        $call = discoveryFor($db, $client);
        if (!$call || $call['id'] !== $id) {
            throw new DomainException('This call is unavailable.');
        }
        if ($call['starts'] < time() + 12 * 3600) {
            throw new DomainException('Please contact Jenny about changes within 12 hours of your call.');
        }
        if ($slot === null) {
            cancelDiscovery($db, $id);
        } else {
            slotStart($db, $slot);
            ledgerQuery($db, 'UPDATE discovery_calls SET slot_id=? WHERE id=?', [$slot, $id]);
        }
    });
}

function bookSlot(PDO $db, int $client, int $slot): void
{
    ledgerWrite($db, function () use ($db, $client, $slot) {
        $starts = slotStart($db, $slot);
        foreach (array_reverse(plansFor($db, $client)) as $plan) {
            if ($plan['available'] > 0) {
                ledgerQuery($db, "INSERT INTO bookings (client_id, plan_id, slot_id, starts, status)
                    VALUES (?, ?, ?, ?, 'scheduled')", [$client, $plan['id'], $slot, $starts]);
                return;
            }
        }
        throw new DomainException('You have no sessions available to book.');
    });
}

function changeBooking(PDO $db, int $id, string $status, ?int $client = null): void
{
    ledgerWrite($db, function () use ($db, $id, $status, $client) {
        $booking = ledgerQuery($db, 'SELECT client_id, starts, status FROM bookings WHERE id = ?', [$id])->fetch(PDO::FETCH_ASSOC);
        if (!$booking || ($client !== null && ((int) $booking['client_id'] !== $client || $status !== 'cancelled'))) {
            throw new DomainException('That change is unavailable.');
        }
        $now = time();
        if ($client !== null && $booking['starts'] < $now + 12 * 3600) {
            throw new DomainException('Please contact Jenny about changes within 12 hours of a session.');
        }
        $valid = match ($booking['status']) {
            'scheduled' => $status === 'cancelled'
                || ($booking['starts'] <= $now && in_array($status, ['completed', 'forfeited'], true)),
            'completed', 'forfeited' => $status === 'scheduled',
            default => false,
        };
        if (!$valid) {
            throw new DomainException('That session cannot be updated this way.');
        }
        ledgerQuery($db, 'UPDATE bookings SET status = ? WHERE id = ?', [$status, $id]);
    });
}
