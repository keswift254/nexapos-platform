<?php

declare(strict_types=1);

// Chemist features (app 1.0.100), and a sale line's price type (1.0.101), on the shop server, without a database:
//  1. a re-sent revision that differs from the stored one only in these fields is the same revision (no clash, which
//     would stall that till's whole upload queue): a till that updated re-sends an old revision with them, an older till
//     re-sends one stored with them carried forward, a LAN relay rebuilds another till's revision from its own copy;
//     any other difference is still a different revision;
//  2. a new revision from an older till keeps the fields of the revision stored before it;
//  3. a lite till cannot sell a prescription-only medicine (switch on), record a prescription, a pack or a batch, or
//     refund a line sold by the pack;
//  4. the lite report names a pack line the way the apps do.
//
//   php tests/verify_chemist_fields.php

require __DIR__ . '/../app/Services/ChemistFields.php';
require __DIR__ . '/../app/Services/SyncGuard.php';
require __DIR__ . '/../app/Services/LiteReport.php';

use Platform\Services\ChemistFields;
use Platform\Services\LiteReport;
use Platform\Services\SyncGuard;
use Platform\Services\SyncGuardViolation;

$failures = [];
function check(bool $condition, string $message): void
{
    global $failures;
    if (!$condition) {
        $failures[] = $message;
    }
}

/** What push_changes' revisionPayloadsMatch decides for the Chemist fields (device-local fields aside). */
function sameRevision(string $table, array $stored, array $incoming): bool
{
    return ChemistFields::withoutThem($table, $stored) == ChemistFields::withoutThem($table, $incoming);
}

// ---- 1. a re-sent revision ---------------------------------------------------------------------------------------
$product = ['id' => 'p1', 'localRev' => 5, 'updatedAt' => '2026-12-01T10:00:00.000000Z', 'name' => 'Amoxil', 'retailPriceCents' => 2000];
$packs = '[{"name":"Strip","units":10,"retailPriceCents":18000,"wholesalePriceCents":0}]';

check(sameRevision('products', $product, $product + ['prescriptionOnly' => null, 'packs' => null]),
    'A revision stored by 1.0.99 and re-sent by the same till after updating (new fields empty) was a clash.');
check(sameRevision('products', $product + ['prescriptionOnly' => true, 'packs' => $packs], $product),
    'A revision stored with the fields carried forward, re-sent by the older till that made it, was a clash.');
check(sameRevision('products', $product + ['prescriptionOnly' => true, 'packs' => $packs], $product + ['prescriptionOnly' => true, 'packs' => $packs]),
    'The same revision with the same fields was a clash.');
check(sameRevision('products', $product, $product + ['prescriptionOnly' => true, 'packs' => $packs]),
    'A LAN relay of a revision rebuilt from a copy that knows the fields was a clash.');
check(sameRevision('products', $product + ['prescriptionOnly' => false, 'packs' => null], $product + ['prescriptionOnly' => true]),
    'A re-sent revision differing only in the fields was a clash.');
check(!sameRevision('products', $product, ['retailPriceCents' => 2500] + $product + ['packs' => null]),
    'A re-sent revision with another price was accepted as the same.');
check(!sameRevision('products', $product + ['packs' => $packs], ['name' => 'Other'] + $product + ['packs' => $packs]),
    'A re-sent revision with another name was accepted as the same.');
$sale = ['id' => 's1', 'saleNumber' => 'S-1', 'totalCents' => 5000];
check(sameRevision('sales', $sale, $sale + ['patientName' => null, 'prescriberName' => null, 'prescriptionNumber' => null]),
    'A sale re-sent after the update was a clash.');
check(!sameRevision('sales', $sale, ['totalCents' => 1] + $sale + ['patientName' => null]), 'A sale re-sent with another total was accepted as the same.');
$item = ['id' => 'i1', 'saleId' => 's1', 'quantity' => 2];
check(sameRevision('sale_items', $item, $item + ['packName' => null, 'packUnits' => null]), 'A sale line re-sent after the update was a clash.');
// 1.0.101: each line records the price it was sold at. A 1.0.100 till passing a 1.0.101 till's line on over the LAN
// drops it; a till that updated re-sends its old lines without it.
check(sameRevision('sale_items', $item + ['priceType' => 'wholesale'], $item + ['packName' => null, 'packUnits' => null]),
    'A 1.0.101 sale line relayed by an older till was a clash.');
check(sameRevision('sale_items', $item, $item + ['priceType' => 'retail']), 'A sale line re-sent with its price type was a clash.');
check(!sameRevision('sale_items', $item + ['priceType' => 'wholesale'], ['quantity' => 3] + $item + ['priceType' => 'wholesale']),
    'A sale line re-sent with another quantity was accepted as the same.');
$movement = ['id' => 'm1', 'productId' => 'p1', 'quantity' => 10];
check(sameRevision('stock_movements', $movement, $movement + ['batchNumber' => null, 'expiryDate' => null]),
    'A stock movement re-sent after the update was a clash.');
$settings = ['id' => 'b1', 'businessName' => 'Afya'];
check(sameRevision('business_settings', $settings, $settings + ['chemistFeatures' => null, 'expiryWarningDays' => null]),
    'The business settings re-sent after the update were a clash.');
// The allowance is for these fields only.
check(!sameRevision('categories', ['id' => 'c1'], ['id' => 'c1', 'packs' => null]), 'The allowance leaked to another table.');
check(!sameRevision('products', $product, $product + ['barcode' => null]), 'The allowance leaked to another field.');

// ---- 2. carried forward ------------------------------------------------------------------------------------------
$previous = $product + ['prescriptionOnly' => true, 'packs' => $packs];
$fromOlderTill = ['localRev' => 9, 'retailPriceCents' => 2500] + $product;
check(ChemistFields::needsCarry('products', $fromOlderTill), 'A product without the fields was not looked at.');
$carried = ChemistFields::carryForward('products', $fromOlderTill, $previous);
check(($carried['prescriptionOnly'] ?? null) === true && ($carried['packs'] ?? null) === $packs,
    'A price change from an older till did not keep the product\'s packs and prescription mark.');
check($carried['retailPriceCents'] === 2500 && $carried['localRev'] === 9, 'Carrying the fields forward changed the rest of the revision.');
$cleared = $product + ['prescriptionOnly' => null, 'packs' => null];
check(!ChemistFields::needsCarry('products', $cleared) && ChemistFields::carryForward('products', $cleared, $previous) === $cleared,
    'A revision from an updated till that cleared the fields had them put back.');
check(ChemistFields::carryForward('products', $fromOlderTill, $product) === $fromOlderTill,
    'Fields were made up for a record whose earlier revision never had them.');
check(ChemistFields::carryForward('products', $fromOlderTill, null) === $fromOlderTill, 'A new record was changed.');
$partly = $fromOlderTill + ['packs' => null];
$partlyCarried = ChemistFields::carryForward('products', $partly, $previous);
check(($partlyCarried['prescriptionOnly'] ?? null) === true && $partlyCarried['packs'] === null, 'Only the missing field may be carried.');
$saleBefore = $sale + ['patientName' => 'Jane W.', 'prescriberName' => 'Dr. Otieno', 'prescriptionNumber' => 'RX-1'];
$saleAfter = ChemistFields::carryForward('sales', ['totalCents' => 5000, 'status' => 'paid'] + $sale, $saleBefore);
check(($saleAfter['prescriptionNumber'] ?? null) === 'RX-1' && ($saleAfter['patientName'] ?? null) === 'Jane W.',
    'A sale changed on an older till lost its prescription.');
$settingsAfter = ChemistFields::carryForward('business_settings', ['businessName' => 'Afya Chemist'] + $settings,
    $settings + ['chemistFeatures' => true, 'expiryWarningDays' => 60]);
check(($settingsAfter['chemistFeatures'] ?? null) === true && ($settingsAfter['expiryWarningDays'] ?? null) === 60,
    'Saving the business details on an older till switched Chemist features off.');
$receiptDetails = ['poBox' => '123-00100', 'email' => 'afya@example.com', 'receiptPaymentType' => 'paybill',
    'receiptPaymentNumber' => '522522', 'receiptPaymentAccount' => '77', 'autoPrices' => false, 'costFactor' => 8000,
    'wholesaleFactor' => 12000];
$settingsFromOlder = ['businessName' => 'Afya'] + $settings;
check(ChemistFields::needsCarry('business_settings', $settingsFromOlder), 'Business settings without the 2.1.5 fields were not looked at.');
$carried215 = ChemistFields::carryForward('business_settings', $settingsFromOlder, $settings + $receiptDetails);
foreach ($receiptDetails as $field => $value) {
    check(array_key_exists($field, $carried215) && $carried215[$field] === $value,
        "Saving the business details on an older till lost $field.");
}
$cleared = ['businessName' => 'Afya', 'poBox' => ''] + $settings;
check(ChemistFields::carryForward('business_settings', $cleared, $settings + $receiptDetails)['poBox'] === '',
    'A P.O. Box taken away on an up-to-date till was put back.');
check(!ChemistFields::needsCarry('sale_items', $item) && !ChemistFields::needsCarry('stock_movements', $movement)
    && ChemistFields::carryForward('sale_items', $item, $item + ['priceType' => 'retail']) === $item,
    'A record that never changes was looked at for carrying.');

// 2.1.16, Shop sections: a category's section, an expense's section and the switch travel the same way.
$category = ['id' => 'c1', 'localRev' => 3, 'name' => 'Antibiotics'];
check(sameRevision('categories', $category, $category + ['section' => 'pharmacy']), 'A category re-sent with its section was a clash.');
check(!sameRevision('categories', $category + ['section' => 'pharmacy'], ['name' => 'Other'] + $category + ['section' => 'pharmacy']),
    'A category re-sent with another name was accepted as the same.');
$renamed = ChemistFields::carryForward('categories', ['localRev' => 4, 'name' => 'Antibiotics & antifungals'] + $category,
    $category + ['section' => 'pharmacy']);
check(($renamed['section'] ?? null) === 'pharmacy' && $renamed['name'] === 'Antibiotics & antifungals',
    'Renaming a category on an older till took it out of its section.');
$expense = ['id' => 'e1', 'localRev' => 2, 'title' => 'Rent', 'amountCents' => 500000];
check(sameRevision('expenses', $expense, $expense + ['section' => 'cosmetics']), 'An expense re-sent with its section was a clash.');
$deleted = ChemistFields::carryForward('expenses', ['localRev' => 3, 'deletedAt' => '2026-12-20T10:00:00.000000Z'] + $expense,
    $expense + ['section' => 'cosmetics']);
check(($deleted['section'] ?? null) === 'cosmetics', 'Deleting an expense on an older till lost its section.');
$sectionsOn = ChemistFields::carryForward('business_settings', ['businessName' => 'Afya'] + $settings,
    $settings + ['categorySections' => true]);
check(($sectionsOn['categorySections'] ?? null) === true, 'Saving the business details on an older till switched Shop sections off.');
check(sameRevision('business_settings', $settings, $settings + ['categorySections' => true]),
    'The business settings re-sent with the Shop sections switch were a clash.');

// ---- 3. the lite till --------------------------------------------------------------------------------------------
function scenarios(string $file): array
{
    $data = json_decode((string) file_get_contents(__DIR__ . '/fixtures/sync_guard/' . $file), true, 512, JSON_THROW_ON_ERROR);
    $out = [];
    foreach ($data['scenarios'] as $scenario) {
        $out[$scenario['name']] = $scenario;
    }
    return $out;
}
function newShop(array $context): array
{
    $store = [];
    foreach (['products', 'users'] as $table) {
        foreach ($context[$table] as $payload) {
            $store[$table . '/' . $payload['id']] = $payload;
        }
    }
    return $store;
}
function remember(array &$store, array $changes): void
{
    foreach ($changes as $change) {
        $store[$change['table_name'] . '/' . $change['row_id']] = $change['payload'];
    }
}
/** Null when the guard accepts the changes, else its message. */
function guard(array $changes, string $deviceId, array $store, bool $chemistOn): ?string
{
    $stored = static fn (string $table, string $id): ?array => $store[$table . '/' . $id] ?? null;
    $storedItems = static fn (string $saleId): array => array_values(array_filter($store,
        static fn (array $row, string $key): bool => str_starts_with($key, 'sale_items/') && ($row['saleId'] ?? null) === $saleId, ARRAY_FILTER_USE_BOTH));
    $refundsOf = static fn (string $saleId): array => array_values(array_filter($store,
        static fn (array $row, string $key): bool => str_starts_with($key, 'sales/') && ($row['saleType'] ?? '') === 'refund' && ($row['refundOfSaleId'] ?? null) === $saleId, ARRAY_FILTER_USE_BOTH));
    try {
        SyncGuard::check($changes, $deviceId, $stored, $storedItems, $refundsOf, $chemistOn);
        return null;
    } catch (SyncGuardViolation $e) {
        return $e->getMessage();
    }
}
/** [changes] with [edit] applied to the payload of each change of [table]. */
function edited(array $changes, string $table, callable $edit): array
{
    foreach ($changes as &$change) {
        if ($change['table_name'] === $table) {
            $change['payload'] = $edit($change['payload']);
        }
    }
    return $changes;
}

$sales = scenarios('sale_scenarios.json');
$two = $sales['cash_sale_two_lines'];
$device = $two['context']['deviceId'];
$changes = $two['stages'][0]['changes'];
$shop = newShop($two['context']);
check(guard($changes, $device, $shop, true) === null, 'The fixture sale itself was refused: ' . guard($changes, $device, $shop, true));

$soldProduct = null;
foreach ($changes as $change) {
    if ($change['table_name'] === 'sale_items' && $change['payload']['productId'] !== null) {
        $soldProduct = $change['payload']['productId'];
        break;
    }
}
$prescriptionShop = $shop;
$prescriptionShop['products/' . $soldProduct]['prescriptionOnly'] = true;
$refused = guard($changes, $device, $prescriptionShop, true);
check($refused !== null && str_contains($refused, 'prescription-only medicine'),
    'A lite sale of a prescription-only medicine was accepted with Chemist features on: ' . var_export($refused, true));
check(guard($changes, $device, $prescriptionShop, false) === null,
    'With Chemist features off, a product marked prescription-only could not be sold on the lite till.');
$notMarked = $shop;
$notMarked['products/' . $soldProduct]['prescriptionOnly'] = false;
check(guard($changes, $device, $notMarked, true) === null, 'A product not marked prescription-only could not be sold on the lite till.');

// The fields as the app writes them (empty) are fine; a value is not.
$asApp = edited(edited(edited($changes, 'sales', static fn (array $p): array => $p + ['patientName' => null, 'prescriberName' => null, 'prescriptionNumber' => null]),
    'sale_items', static fn (array $p): array => $p + ['packName' => null, 'packUnits' => null]),
    'stock_movements', static fn (array $p): array => $p + ['batchNumber' => null, 'expiryDate' => null]);
check(guard($asApp, $device, $shop, true) === null, 'A sale with the Chemist fields empty, as the app writes it, was refused: ' . guard($asApp, $device, $shop, true));
foreach ([
    ['sales', 'prescriptionNumber', 'RX-1'],
    ['sales', 'patientName', 'Jane'],
    ['sale_items', 'packUnits', 10],
    ['sale_items', 'packName', 'Strip'],
    ['stock_movements', 'batchNumber', 'B1'],
    ['stock_movements', 'expiryDate', '2027-01-01'],
] as [$table, $field, $value]) {
    $bad = edited($asApp, $table, static function (array $p) use ($field, $value): array {
        $p[$field] = $value;
        return $p;
    });
    $why = guard($bad, $device, $shop, true);
    check($why !== null && str_contains($why, 'cannot record prescriptions, packs or batches'),
        "A lite record with $table.$field set was accepted: " . var_export($why, true));
}
// A line's price type (1.0.101): the app writes it on each product line, and mixes them only on its own till. A lite till
// writes none; a line with one is at the sale's own price, never on a manual line, never on a refund line.
$withType = static fn (string $type): callable => static fn (array $p): array => $p + ['priceType' => $type];
check(guard(edited($asApp, 'sale_items', $withType('retail')), $device, $shop, true) === null,
    'A retail sale with its lines marked retail, as the app writes it, was refused: ' . guard(edited($asApp, 'sale_items', $withType('retail')), $device, $shop, true));
$why = guard(edited($asApp, 'sale_items', $withType('wholesale')), $device, $shop, true);
check($why !== null && str_contains($why, "every line of a lite till's sale is at the sale's price"),
    'A lite retail sale with wholesale lines was accepted: ' . var_export($why, true));
$why = guard(edited($asApp, 'sale_items', $withType('bulk')), $device, $shop, true);
check($why !== null && str_contains($why, 'priceType is not one of'), 'A line with an unknown price type was accepted: ' . var_export($why, true));

// A refund of a line sold by the pack.
$refunds = scenarios('refund_scenarios.json');
$whole = $refunds['refund_whole_cash_sale'];
$refundShop = newShop($whole['context']);
remember($refundShop, $whole['stages'][0]['changes']);
$refundChanges = $whole['stages'][1]['changes'];
$refundDevice = $whole['context']['deviceId'];
check(guard($refundChanges, $refundDevice, $refundShop, true) === null,
    'The fixture refund itself was refused: ' . guard($refundChanges, $refundDevice, $refundShop, true));
$packShop = $refundShop;
foreach ($packShop as $key => $row) {
    if (str_starts_with($key, 'sale_items/') && ($row['productId'] ?? null) !== null) {
        $packShop[$key]['packName'] = 'Strip';
        $packShop[$key]['packUnits'] = 10;
        break;
    }
}
$why = guard($refundChanges, $refundDevice, $packShop, true);
check($why !== null && str_contains($why, 'sold by the pack - refund it on the main till'),
    'A lite refund of a line sold by the pack was accepted: ' . var_export($why, true));
$why = guard($refundChanges, $refundDevice, $packShop, false);
check($why !== null && str_contains($why, 'sold by the pack'), 'A lite refund of a pack line was accepted with the switch off.');
$why = guard(edited($refundChanges, 'sale_items', $withType('retail')), $refundDevice, $refundShop, true);
check($why !== null && str_contains($why, 'a refund line records no price type'), 'A refund line with a price type was accepted: ' . var_export($why, true));
$manualSale = $refunds['refund_manual_item'];
$manualChanges = $manualSale['stages'][0]['changes'];
check(guard($manualChanges, $manualSale['context']['deviceId'], newShop($manualSale['context']), true) === null,
    'The fixture sale with a manual line was refused.');
$why = guard(edited($manualChanges, 'sale_items', static fn (array $p): array => ['priceType' => 'retail'] + $p),
    $manualSale['context']['deviceId'], newShop($manualSale['context']), true);
check($why !== null && str_contains($why, 'a manual line has no price type'), 'A manual line with a price type was accepted: ' . var_export($why, true));

// ---- 4. the lite report ------------------------------------------------------------------------------------------
$reportSale = ['id' => 'a', 'createdAt' => '2026-11-12T10:00:00.000000Z', 'updatedAt' => '2026-11-12T10:00:00.000000Z', 'deletedAt' => null,
    'saleNumber' => 'S-a', 'userId' => 'u1', 'saleType' => 'retail', 'paymentMethod' => 'cash',
    'subtotalCents' => 41000, 'discountCents' => 0, 'totalCents' => 41000, 'status' => 'paid', 'cashReceivedCents' => null];
$reportItems = ['a' => [
    ['id' => 'l1', 'saleId' => 'a', 'itemName' => 'Panadol', 'quantity' => 2, 'costPriceCents' => 10000, 'createdAt' => '2026-11-12T10:00:00.000000Z', 'deletedAt' => null, 'packName' => 'Strip', 'packUnits' => 10],
    ['id' => 'l2', 'saleId' => 'a', 'itemName' => 'Panadol', 'quantity' => 3, 'costPriceCents' => 1000, 'createdAt' => '2026-11-12T10:00:01.000000Z', 'deletedAt' => null, 'packName' => null, 'packUnits' => null],
    ['id' => 'l3', 'saleId' => 'a', 'itemName' => 'Soda', 'quantity' => 1, 'costPriceCents' => 3000, 'createdAt' => '2026-11-12T10:00:02.000000Z', 'deletedAt' => null],
]];
$report = LiteReport::aggregate(['a' => $reportSale], $reportItems, [], ['u1' => 'Wanjiru'],
    '2026-11-12T00:00:00.000Z', '2026-11-13T00:00:00.000Z', '2026-11-12', '2026-11-13');
check($report['sales'][0]['itemNames'] === 'Panadol Strip (10) x2, Panadol x3, Soda x1',
    'The lite report did not name the pack: ' . var_export($report['sales'][0]['itemNames'], true));
check($report['grossProfitCents'] === 41000 - (2 * 10000 + 3 * 1000 + 3000), 'A pack line\'s cost (a pack\'s cost per pack) was not counted right.');

if ($failures) {
    fwrite(STDERR, implode("\n", array_map(static fn (string $f): string => "FAIL: $f", $failures)) . "\n");
    exit(1);
}
echo "Chemist fields: all checks passed.\n";
