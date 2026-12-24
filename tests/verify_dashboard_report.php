<?php

declare(strict_types=1);

// The owner dashboard's own numbers (app/Services/DashboardReport.php) on top of LiteReport's: top products, sales by
// cashier and the stock list - exact, hand-checked. Pure (no database).
//
//   php tests/verify_dashboard_report.php

require __DIR__ . '/../app/Services/LiteReport.php';
require __DIR__ . '/../app/Services/LiteCatalog.php';
require __DIR__ . '/../app/Services/DashboardReport.php';
require __DIR__ . '/../app/Services/SupportMailer.php';
require __DIR__ . '/../app/Services/DashboardRefusal.php';
require __DIR__ . '/../app/Services/OwnerDashboard.php';

use Platform\Services\DashboardReport;
use Platform\Services\OwnerDashboard;

$failures = 0;
$checks = 0;
function same(mixed $actual, mixed $expected, string $message): void
{
    global $failures, $checks;
    $checks++;
    if ($actual !== $expected) {
        $failures++;
        fwrite(STDERR, "FAIL: $message (expected " . json_encode($expected) . ', got ' . json_encode($actual) . ")\n");
    }
}

function sale(string $id, array $extra = []): array
{
    return array_merge(['id' => $id, 'createdAt' => '2026-12-24T10:00:00.000000Z', 'saleNumber' => 'S-' . $id, 'userId' => 'u1',
        'saleType' => 'retail', 'paymentMethod' => 'cash', 'totalCents' => 0, 'status' => 'paid'], $extra);
}
function item(string $saleId, ?string $productId, string $name, int $qty, int $unit, int $cost, array $extra = []): array
{
    return array_merge(['saleId' => $saleId, 'productId' => $productId, 'itemName' => $name, 'quantity' => $qty, 'unitPriceCents' => $unit,
        'costPriceCents' => $cost, 'lineTotalCents' => $qty * $unit, 'createdAt' => '2026-12-24T10:00:00.000000Z'], $extra);
}

// ---- top products -----------------------------------------------------------------------------------------------------
$paid = [
    's1' => sale('s1', ['totalCents' => 23000]),
    's2' => sale('s2', ['totalCents' => 5000, 'userId' => 'u2']),
    // a refund of one soda from s1, the next day
    'r1' => sale('r1', ['saleType' => 'refund', 'totalCents' => -1000, 'refundOfSaleId' => 's1']),
    // packs: 2 strips of 10
    's3' => sale('s3', ['totalCents' => 6000]),
    // not paid: never counted
    'w1' => sale('w1', ['status' => 'pending', 'totalCents' => 99900]),
];
$items = [
    's1' => [item('s1', 'p-soda', 'Soda', 3, 1000, 600), item('s1', 'p-bread', 'Bread', 4, 5000, 4000)],
    's2' => [item('s2', 'p-soda', 'Soda 500ml', 5, 1000, 600, ['createdAt' => '2026-12-24T11:00:00.000000Z'])],
    'r1' => [item('r1', 'p-soda', 'Soda', -1, 1000, 600, ['createdAt' => '2026-12-24T09:00:00.000000Z'])],
    's3' => [item('s3', 'p-pan', 'Panadol', 2, 3000, 2000, ['packName' => 'Strip', 'packUnits' => 10]),
        item('s3', null, 'Delivery', 1, 0, 0), item('s3', null, 'delivery', 1, 0, 0)],
    'w1' => [item('w1', 'p-soda', 'Soda', 999, 100, 0)],
];
$top = DashboardReport::topProducts($paid, $items);
same($top['count'], 4, 'four products (manual items kept by name, case ignored)');
same(array_column($top['list'], 'name'), ['Bread', 'Soda 500ml', 'Panadol', 'delivery'], 'most money first; the newest name a product sold under');
same($top['list'][0]['units'], 4, 'bread units');
same($top['list'][0]['salesCents'], 20000, 'bread money');
same($top['list'][0]['profitCents'], 4000, 'bread margin');
same($top['list'][1]['units'], 7, 'soda: 3 + 5 - 1 refunded');
same($top['list'][1]['salesCents'], 7000, 'soda money, the refund taken back');
same($top['list'][1]['costCents'], 4200, 'soda cost, the refund taken back');
same($top['list'][2]['units'], 20, 'packs count single units (2 strips x 10)');
same($top['list'][2]['salesCents'], 6000, 'pack money');
same($top['list'][2]['costCents'], 4000, 'pack cost is per pack');
same($top['list'][3]['units'], 2, 'the two manual lines added up');
same($top['truncated'], false, 'not truncated');

// ---- cashiers ---------------------------------------------------------------------------------------------------------
$cashiers = DashboardReport::cashiers($paid, ['u1' => 'Amina', 'u2' => 'Brian']);
same(array_column($cashiers, 'name'), ['Amina', 'Brian'], 'most money first');
same($cashiers[0]['transactionCount'], 2, 'Amina: s1 and s3 (the refund is not a sale, the pending sale not counted)');
same($cashiers[0]['salesCents'], 29000, 'Amina money');
same($cashiers[0]['refundCount'], 1, 'Amina gave one refund');
same($cashiers[0]['refundsCents'], 1000, 'refund as a positive amount');
same($cashiers[1]['salesCents'], 5000, 'Brian money');
$unknown = DashboardReport::cashiers(['x' => sale('x', ['userId' => 'gone', 'totalCents' => 100])], []);
same($unknown[0]['name'], 'Unknown', 'a user no longer known');

// ---- stock ------------------------------------------------------------------------------------------------------------
$stock = DashboardReport::stockFrom(
    [
        'p-soda' => ['name' => 'Soda', 'reorderLevel' => 10, 'costPriceCents' => 600, 'retailPriceCents' => 1000, 'categoryId' => 'c1'],
        'p-bread' => ['name' => 'bread', 'reorderLevel' => 2, 'costPriceCents' => 4000, 'retailPriceCents' => 5000],
        'p-old' => ['name' => 'Old item', 'reorderLevel' => 0, 'costPriceCents' => 100, 'status' => 'inactive'],
        'p-neg' => ['name' => 'Apples', 'reorderLevel' => 0, 'costPriceCents' => 50],
    ],
    ['p-soda' => 10, 'p-bread' => 7, 'p-neg' => -3],
    ['c1' => ['name' => 'Drinks']]
);
same($stock['productCount'], 4, 'every product, inactive ones too (as the app counts)');
same($stock['lowCount'], 3, 'low = stock at or below the reorder level: soda (10<=10), old item (0<=0), apples (-3<=0)');
same($stock['outCount'], 2, 'out of stock: old item and apples');
same($stock['stockValueCents'], 10 * 600 + 7 * 4000 + 0 * 100 - 3 * 50, 'stock value at cost, every product (as the app)');
same(array_column($stock['products'], 'name'), ['Apples', 'Old item', 'Soda', 'bread'], 'low first, then by name (case ignored)');
same($stock['products'][2]['category'], 'Drinks', 'category name');
same($stock['products'][3]['low'], false, 'bread is fine');

// ---- the dashboard member's label -------------------------------------------------------------------------------------
same(OwnerDashboard::maskedEmail('jane.doe@example.com'), "j\u{2022}\u{2022}\u{2022}@example.com", 'masked email');

echo $failures === 0 ? "OK: $checks checks\n" : "FAILED: $failures of $checks checks\n";
exit($failures === 0 ? 0 : 1);
