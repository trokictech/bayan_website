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
ledgerInit($sampleDb);
$_SERVER['SERVER_NAME'] = 'example.invalid';
seedPreviewTimes($sampleDb);
check(openSlots($sampleDb) === []);
$_SERVER['SERVER_NAME'] = PREVIEW_HOST;
seedPreviewTimes($sampleDb);
seedPreviewTimes($sampleDb);
$samples = openSlots($sampleDb);
check(count($samples) === 18 && array_sum(array_column($samples, 'sample')) === 18);
check($samples[0]['starts'] > time() + 12 * 3600);
removeSlot($sampleDb, $samples[0]['id']);
seedPreviewTimes($sampleDb);
check(count(openSlots($sampleDb)) === 17);
addSlot($sampleDb, $samples[0]['starts']);
check(openSlots($sampleDb)[0]['sample'] === 0);
seedPreviewTimes($db);
check($db->query("SELECT COUNT(*) FROM preview_slots")->fetchColumn() === 0);
echo "Ledger tests passed.\n";
