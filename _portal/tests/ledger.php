<?php
declare(strict_types=1);

require __DIR__ . '/../public/account.php';
require __DIR__ . '/../public/ledger.php';

function check(bool $result): void
{
    if (!$result) {
        throw new RuntimeException('Failed check on line ' . debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
    }
}

function denied(callable $operation): void
{
    try {
        $operation();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException('Unexpected success on line ' . debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
}

$db = new PDO('sqlite::memory:');
$db->exec("PRAGMA foreign_keys = ON;
    CREATE TABLE users (id INTEGER PRIMARY KEY, role TEXT);
    INSERT INTO users VALUES (1, 'client'), (2, 'client'), (3, 'coach')");
ledgerInit($db);
ledgerInit($db);

denied(fn() => startCheckout($db, 3, 1));
denied(fn() => startCheckout($db, 1, 4));
startCheckout($db, 1, 6);
startCheckout($db, 1, 6);
denied(fn() => startCheckout($db, 1, 3));
check(count(plansFor($db, 1)) === 1 && balance($db, 1)['available'] === 0);
denied(fn() => finishPreviewCheckout($db, 2, 1, true));
finishPreviewCheckout($db, 1, 1, false);
check((int)$db->query("SELECT COUNT(*) FROM simulated_payments")->fetchColumn() === 0);
denied(fn() => finishPreviewCheckout($db, 1, 1, true));
startCheckout($db, 1, 3);
startCheckout($db, 2, 1);

$start = time() + 86400;
denied(fn() => addSlot($db, time() - 3600));
addSlot($db, $start);
denied(fn() => addSlot($db, $start - 3599));
denied(fn() => addSlot($db, $start + 3599));
addSlot($db, $start + 3600);
addSlot($db, $start + 7200);
addSlot($db, $start + 10800);
addSlot($db, time() + 3600);
check(array_column(openSlots($db), 'id') === [5, 1, 2, 3, 4]);
denied(fn() => bookSlot($db, 1, 1));
finishPreviewCheckout($db, 1, 2, true);
finishPreviewCheckout($db, 2, 3, true);
denied(fn() => finishPreviewCheckout($db, 1, 2, true));
check((int)$db->query("SELECT COUNT(*) FROM simulated_payments")->fetchColumn() === 2);
check((int)$db->query("SELECT amount_usd FROM simulated_payments WHERE plan_id = 2")->fetchColumn() === 255);
bookSlot($db, 1, 1);
denied(fn() => bookSlot($db, 2, 1));
denied(fn() => removeSlot($db, 1));
denied(fn() => changeBooking($db, 1, 'completed'));
denied(fn() => changeBooking($db, 1, 'cancelled', 2));
check(bookingsFor($db, 2) === []);
check(balance($db, 1) === ['purchased' => 3, 'completed' => 0, 'forfeited' => 0, 'scheduled' => 1, 'available' => 2]);
changeBooking($db, 1, 'cancelled', 1);
denied(fn() => changeBooking($db, 1, 'cancelled'));
check(balance($db, 1)['available'] === 3 && count(openSlots($db)) === 5);
removeSlot($db, 1);
check(bookingsFor($db, 1)[0]['starts'] === $start);
addSlot($db, $start);
denied(fn() => bookSlot($db, 1, 1));
bookSlot($db, 2, 5);
denied(fn() => changeBooking($db, 2, 'cancelled', 2));
denied(fn() => bookSlot($db, 2, 2));
changeBooking($db, 2, 'cancelled');
check(balance($db, 2)['available'] === 1);

startCheckout($db, 1, 6);
finishPreviewCheckout($db, 1, 4, true);
foreach ([2, 3, 4, 6] as $slot) {
    bookSlot($db, 1, $slot);
}
check(array_column(plansFor($db, 1), 'available') === [5, 0, 0]);
/* Move two test sessions into the past without changing the server clock. */
$db->exec('UPDATE bookings SET starts = starts - 172800 WHERE id IN (3, 4)');
denied(fn() => changeBooking($db, 3, 'completed', 1));
changeBooking($db, 3, 'completed');
changeBooking($db, 4, 'forfeited');
check(balance($db, 1) === ['purchased' => 9, 'completed' => 1, 'forfeited' => 1, 'scheduled' => 2, 'available' => 5]);
changeBooking($db, 4, 'scheduled');
changeBooking($db, 4, 'completed');
check(balance($db, 1)['completed'] === 2 && balance($db, 1)['available'] === 5);

/* The sample calendar belongs only to the temporary preview. */
$sampleDb = new PDO('sqlite::memory:');
$sampleDb->exec("PRAGMA foreign_keys = ON;
    CREATE TABLE users (id INTEGER PRIMARY KEY, role TEXT);
    INSERT INTO users VALUES (1, 'client')");
ledgerInit($sampleDb);
$_SERVER['SERVER_NAME'] = 'example.invalid';
seedPreviewTimes($sampleDb);
check(openSlots($sampleDb) === []);
check($sampleDb->query("SELECT COUNT(*) FROM preview_slots")->fetchColumn() === 0);
$_SERVER['SERVER_NAME'] = PREVIEW_HOST;

$today = new DateTimeImmutable('today', new DateTimeZone('America/Los_Angeles'));
$expected = [];
for ($i = 2; $i <= 90; $i++) {
    $day = $today->modify("+$i days");
    if ($day->format('N') <= 5) {
        foreach ([9, 12, 15] as $hour) {
            $expected[] = $day->setTime($hour, 0)->getTimestamp();
        }
    }
}

/* Upgrade the original six weekdays, including one deleted and one reserved hour. */
foreach (array_slice($expected, 0, 18) as $starts) {
    ledgerQuery($sampleDb, 'INSERT INTO preview_slots (starts) VALUES (?)', [$starts]);
    ledgerQuery($sampleDb, 'INSERT INTO slots (starts) VALUES (?)', [$starts]);
}
removeSlot($sampleDb, 1);
startCheckout($sampleDb, 1, 1);
finishPreviewCheckout($sampleDb, 1, 1, true);
bookSlot($sampleDb, 1, 2);
seedPreviewTimes($sampleDb);
$changes = $sampleDb->query('SELECT total_changes()')->fetchColumn();
seedPreviewTimes($sampleDb);
check($sampleDb->query('SELECT total_changes()')->fetchColumn() === $changes);
$samples = openSlots($sampleDb);
check(array_column($samples, 'starts') === array_slice($expected, 2));
check(array_sum(array_column($samples, 'sample')) === count($samples));
check($samples[0]['id'] === 3 && balance($sampleDb, 1)['scheduled'] === 1);
changeBooking($sampleDb, 1, 'cancelled', 1);
check(openSlots($sampleDb)[0]['id'] === 2 && balance($sampleDb, 1)['available'] === 1);

/* Simulate the next weekday rolling into the window. */
$lastDay = $expected[count($expected) - 3];
ledgerQuery($sampleDb, 'DELETE FROM slots WHERE starts >= ?', [$lastDay]);
ledgerQuery($sampleDb, 'DELETE FROM preview_slots WHERE starts >= ?', [$lastDay]);
removeSlot($sampleDb, 3);
seedPreviewTimes($sampleDb);
check(array_column(openSlots($sampleDb), 'starts') === [$expected[1], ...array_slice($expected, 3)]);
addSlot($sampleDb, $expected[0]);
check(openSlots($sampleDb)[0]['sample'] === 0);
seedPreviewTimes($db);
check($db->query("SELECT COUNT(*) FROM preview_slots")->fetchColumn() === 0);

/* Guest calls compete for the same times as paid sessions, without using a client account. */
$sampleDb->exec("CREATE TABLE attempts (bucket TEXT PRIMARY KEY, failures INTEGER NOT NULL, expires INTEGER NOT NULL)");
$guest = 'guest@example.test';
denied(fn() => bookDiscovery($sampleDb, 2, '  ', $guest, 'Tester', '34'));
denied(fn() => bookDiscovery($sampleDb, 2, 'Guest', 'invalid', 'Tester', '34'));
denied(fn() => bookDiscovery($sampleDb, 3, 'Guest', $guest, 'Tester', '34'));
check(bookDiscovery($sampleDb, 2, ' Guest ', strtoupper($guest), 'Tester', '34') === $expected[1]);
check(!in_array(2, array_column(openSlots($sampleDb), 'id'), true));
check($sampleDb->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1);
denied(fn() => bookDiscovery($sampleDb, 2, 'Other', 'other@example.test', 'Tester', '34'));
denied(fn() => bookDiscovery($sampleDb, 4, 'Guest', $guest, 'Tester', '34'));
denied(fn() => bookSlot($sampleDb, 1, 2));
denied(fn() => removeSlot($sampleDb, 2));
check(balance($sampleDb, 1)['available'] === 1);
cancelDiscovery($sampleDb, 1);
denied(fn() => cancelDiscovery($sampleDb, 1));
check(in_array(2, array_column(openSlots($sampleDb), 'id'), true));
bookSlot($sampleDb, 1, 2);
denied(fn() => bookDiscovery($sampleDb, 2, 'Guest', $guest, 'Tester', '34'));
check(bookDiscovery($sampleDb, 4, 'Guest', $guest, 'Tester', '34') === $expected[3]);
denied(fn() => cancelDiscovery($sampleDb, 1));
check(balance($sampleDb, 1)['scheduled'] === 1);
$sampleDb->exec('UPDATE attempts SET failures = 10');
denied(fn() => bookDiscovery($sampleDb, 5, 'Other', 'other@example.test', 'Tester', '34'));
$sampleDb->exec('UPDATE attempts SET expires = 0');
check(bookDiscovery($sampleDb, 5, 'Other', 'other@example.test', 'Tester', '34') === $expected[4]);
echo "Ledger tests passed.\n";
