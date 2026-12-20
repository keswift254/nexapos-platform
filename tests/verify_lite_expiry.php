<?php

declare(strict_types=1);

// Expiry dates for the lite till (app/Services/LiteCatalog.php): with Chemist features on, each product in the lite
// catalog carries the batch that sells next - worked out by the SAME rule as app 2.1.14 (ExpiryService.batches +
// remainingPerBatch, nextToSellByProduct). The cases below are the app's own (test/domain/services/chemist_data_test.dart),
// so a till and the lite till show the same expiry for the same shop. Then a real database run of the whole catalog.
// Needs MySQL for the database part (DB_HOST / DB_PORT / DB_USER / DB_PASS; on a local XAMPP root with no password);
// the throwaway database is dropped afterwards.
//
//   php tests/verify_lite_expiry.php

require __DIR__ . '/../app/Services/LiteCatalog.php';

use Platform\Services\LiteCatalog;

$failures = 0;
$checks = 0;
function check(bool $condition, string $message): void
{
    global $failures, $checks;
    $checks++;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "FAIL: $message\n");
    }
}
function same(mixed $actual, mixed $expected, string $message): void
{
    check($actual === $expected, $message . ' (expected ' . json_encode($expected) . ', got ' . json_encode($actual) . ')');
}

$minute = 0;
/** A stock movement as a till syncs it (only the fields the rule reads, plus deletedAt). */
function movement(string $product, int $quantity, ?string $batch, ?string $expiry, ?string $createdAt = null, ?string $deletedAt = null): array
{
    global $minute;
    $minute++;
    return ['id' => 'm' . $minute, 'productId' => $product, 'quantity' => $quantity, 'batchNumber' => $batch, 'expiryDate' => $expiry,
        'createdAt' => $createdAt ?? sprintf('2027-01-15T09:%02d:00.000000Z', $minute), 'deletedAt' => $deletedAt];
}
$next = static fn (array $movements, int $stock, string $product = 'p'): ?array => LiteCatalog::shelfExpiries($movements, [$product => $stock])[$product] ?? null;
$shown = static fn (?array $e): ?string => $e === null ? null : $e['expiryDate'] . ' ' . ($e['batchNumber'] ?? '-') . ' +' . $e['otherBatches'];

// ---- what is left of each batch (app: 'the stock on the shelf is the latest-expiring stock') ----------------------------
$abc = [movement('p', 10, 'A', '2027-01-31'), movement('p', 20, 'B', '2027-06-30'), movement('p', 15, 'C', '2027-03-31')];
same($shown($next($abc, 45)), '2027-01-31 A +2', 'all 45 on the shelf: A sells next, B and C are left too');
same($shown($next($abc, 30)), '2027-03-31 C +1', '30 left (A gone, 10 of C): C sells next, then B');
same($shown($next($abc, 25)), '2027-03-31 C +1', '25 left (5 of C): C still sells next');
same($shown($next($abc, 3)), '2027-06-30 B +0', '3 left: only the latest-expiring batch B');
same($next($abc, 0), null, 'nothing on the shelf: no expiry');
// what is left of each (app: remainingPerBatch(batches, 45/30/25/3) = [10,20,15] [0,20,10] [0,20,5] [0,3,0]), earliest first
$left = static fn (int $stock): array => array_map(static fn (array $b): string => $b['batchNumber'] . ' ' . $b['received'] . '/' . $b['remaining'],
    LiteCatalog::shelfBatches($abc, ['p' => $stock])['p'] ?? []);
same($left(45), ['A 10/10', 'C 15/15', 'B 20/20'], 'all 45: every batch full');
same($left(30), ['C 15/10', 'B 20/20'], '30: A gone, 10 of C');
same($left(25), ['C 15/5', 'B 20/20'], '25: 5 of C');
same($left(3), ['B 20/3'], '3: 3 of B');
same($left(0), [], '0: nothing');
same($next($abc, -4), null, 'stock below zero: no expiry');
// a batch never shows more than it received (the rest came in without a date)
same($shown($next([movement('p', 10, null, '2027-01-31'), movement('p', 20, null, '2027-06-30'), movement('p', 470, null, null)], 500)),
    '2027-01-31 - +1', 'undated stock: both dated batches are still there in full');
// the same batch received twice is one batch
same($shown($next([movement('p', 5, 'A', '2027-01-31'), movement('p', 5, 'A', '2027-01-31'), movement('p', 10, 'B', '2027-06-30')], 15)),
    '2027-01-31 A +1', 'two deliveries of batch A count as one batch of 10');
same(LiteCatalog::shelfBatches([movement('p', 5, 'A', '2027-01-31'), movement('p', 7, 'A', '2027-01-31')], ['p' => 12])['p'][0]['received'] ?? null, 12,
    'two deliveries of one batch: what it received is added up');
// same expiry: filled from the larger batch number, the smaller one sells next
same($shown($next([movement('p', 10, 'X2', '2027-01-31'), movement('p', 10, 'X1', '2027-01-31')], 15)), '2027-01-31 X1 +1', 'same expiry: X1 first');
same($shown($next([movement('p', 10, 'X2', '2027-01-31'), movement('p', 10, 'X1', '2027-01-31')], 10)), '2027-01-31 X2 +0', 'same expiry, 10 left: that is X2');
// sales take stock out without a date and do not count as batches
same($shown($next([movement('p', 10, 'OLD', '2027-01-10'), movement('p', 10, 'SOON', '2027-02-10'), movement('p', -10, null, null)], 10)),
    '2027-02-10 SOON +0', 'after selling 10, the old batch is gone');
// a deleted movement does not count
same($shown($next([movement('p', 10, 'A', '2027-01-31', null, '2027-01-16T00:00:00.000000Z'), movement('p', 10, 'B', '2027-06-30')], 20)),
    '2027-06-30 B +0', 'a deleted delivery is not a batch');
// expired is still shown (the lite till marks it red)
same($shown($next([movement('p', 10, 'OLD', '2026-01-31')], 10)), '2026-01-31 OLD +0', 'an expired batch on the shelf is shown');

// ---- re-dating (app: 'changing only the expiry gives all the stock on the shelf the new date') --------------------------
$redate = [
    movement('p', 10, 'A', '2027-12-31', '2027-01-15T09:00:00.000000Z'),
    movement('p', 5, null, null, '2027-01-15T09:00:01.000000Z'),
    // the re-date: everything out, and back in, with the new date
    movement('p', -15, 'A', '2027-01-31', '2027-01-15T09:01:00.000000Z'),
    movement('p', 15, 'A', '2027-01-31', '2027-01-15T09:01:00.000000Z'),
];
same($shown($next($redate, 15)), '2027-01-31 A +0', 'after re-dating, all 15 carry the new date; the old batch is gone');
$redate[] = movement('p', 6, 'B', '2028-06-30', '2027-01-15T09:06:00.000000Z');
$redate[] = movement('p', -4, null, null, '2027-01-15T09:07:00.000000Z');
same($shown($next($redate, 17)), '2027-01-31 A +1', 'stock received after the re-date is a batch of its own; A (11 left) sells next');
// a later re-date replaces an earlier one
$twice = [
    movement('p', 10, 'A', '2027-12-31', '2027-01-15T09:00:00.000000Z'),
    movement('p', -10, 'A', '2027-06-30', '2027-01-15T09:01:00.000000Z'), movement('p', 10, 'A', '2027-06-30', '2027-01-15T09:01:00.000000Z'),
    movement('p', -10, 'A', '2027-03-31', '2027-01-15T09:02:00.000000Z'), movement('p', 10, 'A', '2027-03-31', '2027-01-15T09:02:00.000000Z'),
];
same($shown($next($twice, 10)), '2027-03-31 A +0', 'the latest re-date wins');

// ---- several products, nothing dated ------------------------------------------------------------------------------------
$many = LiteCatalog::shelfExpiries([movement('a', 5, 'A1', '2027-05-31'), movement('b', 5, null, null), movement('c', 5, 'C1', '2027-09-30')],
    ['a' => 5, 'b' => 5, 'c' => 0]);
same(array_keys($many), ['a'], 'only products with dated stock on the shelf are listed');
same(LiteCatalog::shelfExpiries([], ['a' => 3]), [], 'no movements: nothing');

// ---- the database part: the whole catalog --------------------------------------------------------------------------------
$name = 'nexapos_lite_expiry_test_' . getmypid();
$dbHost = getenv('DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('DB_PORT') ?: '3306';
$dbUser = getenv('DB_USER') ?: 'root';
$dbPass = getenv('DB_PASS') ?: '';
try {
    $admin = new PDO("mysql:host=$dbHost;port=$dbPort;charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Throwable $e) {
    fwrite(STDERR, 'The database part needs the local MySQL: ' . $e->getMessage() . "\n");
    exit(2);
}
$admin->exec("DROP DATABASE IF EXISTS `$name`");
$admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
try {
    $pdo = new PDO("mysql:host=$dbHost;port=$dbPort;dbname=$name;charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('CREATE TABLE sync_changes (id BIGINT AUTO_INCREMENT PRIMARY KEY, shop_id INT NOT NULL, table_name VARCHAR(40) NOT NULL, row_id VARCHAR(40) NOT NULL,
        device_id VARCHAR(64) NOT NULL, local_rev INT NOT NULL, updated_at VARCHAR(40) NOT NULL, payload MEDIUMTEXT NOT NULL, INDEX (shop_id, id),
        UNIQUE KEY uq (shop_id, device_id, local_rev))');
    $rev = 0;
    $put = static function (int $shop, string $table, array $payload, string $device = 'dev-a') use ($pdo, &$rev): void {
        $payload['updatedAt'] ??= $payload['createdAt'] ?? '2027-01-15T09:00:00.000000Z';
        $stmt = $pdo->prepare('INSERT INTO sync_changes (shop_id, table_name, row_id, device_id, local_rev, updated_at, payload) VALUES (?,?,?,?,?,?,?)');
        $stmt->execute([$shop, $table, $payload['id'], $device, ++$rev, $payload['updatedAt'], json_encode($payload, JSON_THROW_ON_ERROR)]);
    };
    $product = static fn (string $id, string $name, array $extra = []): array => array_merge(['id' => $id, 'name' => $name, 'sku' => $id, 'categoryId' => 'c1',
        'retailPriceCents' => 1000, 'status' => 'active', 'updatedAt' => '2027-01-01T00:00:00.000000Z', 'deletedAt' => null], $extra);
    $settings = static fn (bool $chemist, string $updatedAt): array => ['id' => 'bs', 'businessName' => 'Chemist', 'currency' => 'KES', 'paperWidthMm' => 58,
        'chemistFeatures' => $chemist, 'updatedAt' => $updatedAt, 'deletedAt' => null];
    $expiryOf = static function (int $shop) use ($pdo): array {
        $out = [];
        foreach (LiteCatalog::build($pdo, $shop)['products'] as $p) {
            $out[$p['name']] = $p['expiry'];
        }
        return $out;
    };

    $batchesOf = static function (int $shop) use ($pdo): array {
        $out = [];
        foreach (LiteCatalog::build($pdo, $shop)['products'] as $p) {
            $out[$p['name']] = $p['batches'];
        }
        return $out;
    };

    $put(1, 'products', $product('pan', 'Panadol'));
    $put(1, 'products', $product('ibu', 'Ibuprofen'));
    $put(1, 'products', $product('soda', 'Soda'));
    $put(1, 'products', $product('old', 'Disabled Syrup', ['status' => 'disabled']));
    $put(1, 'stock_movements', movement('pan', 10, 'P1', '2027-03-31'));
    $put(1, 'stock_movements', movement('pan', 20, 'P2', '2027-08-31'));
    $put(1, 'stock_movements', movement('pan', -5, null, null));                       // a sale, from batch P1
    $put(1, 'stock_movements', movement('ibu', 12, 'I1', '2026-12-31'));               // expired
    $put(1, 'stock_movements', movement('soda', 24, null, null));                      // never dated
    $put(1, 'stock_movements', movement('old', 3, 'S1', '2027-02-28'));
    // a delivery typed with the wrong batch, then corrected (a newer version of the same record, from another device)
    $wrong = movement('pan', 6, 'TYPO', '2027-12-31');
    $put(1, 'stock_movements', $wrong);
    $put(1, 'stock_movements', array_merge($wrong, ['batchNumber' => 'P3', 'updatedAt' => '2027-01-16T00:00:00.000000Z']), 'dev-b');
    // ... and an OLDER copy of it arriving last (a till that was offline) does not undo the correction
    $put(1, 'stock_movements', array_merge($wrong, ['batchNumber' => 'STALE', 'updatedAt' => '2027-01-15T23:00:00.000000Z']), 'dev-c');
    // a delivery entered by mistake and deleted
    $mistake = movement('ibu', 50, 'X', '2030-01-31');
    $put(1, 'stock_movements', $mistake);
    $put(1, 'stock_movements', array_merge($mistake, ['deletedAt' => '2027-01-16T00:00:00.000000Z', 'updatedAt' => '2027-01-16T00:00:00.000000Z']));

    // Chemist features off: no expiry at all (the lite till looks exactly as before)
    $put(1, 'business_settings', $settings(false, '2027-01-01T00:00:00.000000Z'));
    same(array_values(array_unique($expiryOf(1), SORT_REGULAR)), [null], 'Chemist features off: no product carries an expiry');
    same(array_values(array_unique($batchesOf(1), SORT_REGULAR)), [[]], 'Chemist features off: no product carries batches');

    $put(1, 'business_settings', $settings(true, '2027-01-02T00:00:00.000000Z'));
    $listed = $expiryOf(1);
    same($listed['Panadol'] ?? 'missing', ['expiryDate' => '2027-03-31', 'batchNumber' => 'P1', 'otherBatches' => 2],
        'Panadol: P1 (5 of 10 left) sells next, P2 and the corrected P3 are left');
    $batches = $batchesOf(1);
    same($batches['Panadol'], [['batchNumber' => 'P1', 'expiryDate' => '2027-03-31', 'received' => 10],
        ['batchNumber' => 'P2', 'expiryDate' => '2027-08-31', 'received' => 20], ['batchNumber' => 'P3', 'expiryDate' => '2027-12-31', 'received' => 6]],
        'Panadol: the batches on the shelf, earliest first, each with what it received (for the lite till to work out again)');
    same([$batches['Soda'], $batches['Disabled Syrup']], [[], []], 'no batches for undated or disabled products');
    same($listed['Ibuprofen'] ?? 'missing', ['expiryDate' => '2026-12-31', 'batchNumber' => 'I1', 'otherBatches' => 0],
        'Ibuprofen: the expired batch, and the deleted delivery does not count');
    same(array_key_exists('Soda', $listed) ? $listed['Soda'] : 'missing', null, 'Soda: never dated, no expiry');
    same(array_key_exists('Disabled Syrup', $listed) ? $listed['Disabled Syrup'] : 'missing', null, 'a disabled product shows no expiry (the app does not list it either)');
    // another shop's batches never leak in
    $put(2, 'products', $product('pan', 'Panadol'));
    $put(2, 'business_settings', $settings(true, '2027-01-02T00:00:00.000000Z'));
    $put(2, 'stock_movements', movement('pan', 4, null, null));
    same(array_key_exists('Panadol', $two = $expiryOf(2)) ? $two['Panadol'] : 'missing', null, 'shop 2 has no dated stock of its own');
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$name`");
}

if ($failures > 0) {
    fwrite(STDERR, "$failures of $checks checks FAILED\n");
    exit(1);
}
echo "Lite expiry tests passed: $checks checks.\n";
