<?php
declare(strict_types=1);

const PREVIEW_HOST = 'worthy-royalblue-yak-24.hostingersite.com';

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

function finishPreviewCheckout(PDO $db, int $client, int $id, bool $paid): void
{
    if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)
        && ($_SERVER['SERVER_NAME'] ?? '') !== PREVIEW_HOST) {
        throw new DomainException('Simulated checkout is available on the preview only.');
    }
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
    $removed = ledgerQuery($db, "DELETE FROM slots WHERE id = ? AND starts > ?
        AND NOT EXISTS (SELECT 1 FROM bookings WHERE slot_id = slots.id AND status != 'cancelled')",
        [$slot, time()]);
    if (!$removed->rowCount()) {
        throw new DomainException('Only unbooked future times can be removed.');
    }
}

function openSlots(PDO $db): array
{
    return ledgerQuery($db, "SELECT id, starts, starts IN (SELECT starts FROM preview_slots) AS sample
        FROM slots WHERE starts > ?
        AND NOT EXISTS (SELECT 1 FROM bookings WHERE slot_id = slots.id AND status != 'cancelled')
        ORDER BY starts", [time()])->fetchAll(PDO::FETCH_ASSOC);
}

function plansFor(PDO $db, int $client): array
{
    return ledgerQuery($db, "SELECT p.*, payment.amount_usd, payment.paid_at,
        CASE WHEN p.status = 'approved' THEN p.count - COUNT(b.id) ELSE 0 END AS available,
        COUNT(CASE WHEN b.status = 'scheduled' THEN 1 END) AS scheduled,
        COUNT(CASE WHEN b.status = 'completed' THEN 1 END) AS completed,
        COUNT(CASE WHEN b.status = 'forfeited' THEN 1 END) AS forfeited
        FROM plans p LEFT JOIN simulated_payments payment ON payment.plan_id = p.id
        LEFT JOIN bookings b
          ON b.client_id = p.client_id AND b.plan_id = p.id AND b.status != 'cancelled'
        WHERE p.client_id = ? GROUP BY p.id ORDER BY p.id DESC", [$client])->fetchAll(PDO::FETCH_ASSOC);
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

function bookSlot(PDO $db, int $client, int $slot): void
{
    ledgerWrite($db, function () use ($db, $client, $slot) {
        $starts = ledgerQuery($db, "SELECT starts FROM slots WHERE id = ? AND starts > ?
            AND NOT EXISTS (SELECT 1 FROM bookings WHERE slot_id = slots.id AND status != 'cancelled')",
            [$slot, time()])->fetchColumn();
        if (!$starts) {
            throw new DomainException('That time is no longer available. Please choose another.');
        }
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
