<?php

declare(strict_types=1);

namespace Platform\Services;

use PDO;

/**
 * What the old-iPad "lite" till needs to know about its shop, worked out on the server: the CURRENT
 * products, categories, cashiers and business details, with each product's stock already added up.
 *
 * A full app keeps its own database and merges every sync record itself. The lite till is a small
 * plain-JavaScript page that must not: re-implementing that merge (and pulling a shop's whole
 * history of sales to do it) on an old iPad would be slow and a place for bugs. So the rules the app
 * uses are applied here, once, in tested code:
 *
 *  - for each record the newest version wins - the later updatedAt, and on an exact tie the larger
 *    device id (SyncService._applyWithLastWriteWins), never "the one that arrived last";
 *  - a deleted record is not listed;
 *  - a product's stock is the sum of its stock movements (SyncService._recomputeStockQty); the
 *    stockQty inside a product record is not synced and is never used;
 *  - with Settings > Chemist features on, a prescription-only medicine is left out: the lite till cannot record the
 *    prescription the main till asks for (and the sync guard refuses a lite sale of one);
 *  - with Chemist features on, each medicine carries its next-to-sell batch ("expiry": its expiry date, batch number
 *    and how many other batches are left) and the batches on the shelf it was worked out from ("batches", each with
 *    what it received), by the app's own rule - see shelfBatches(). The lite till works the expiry out again from
 *    "batches" as its own sales take stock out between two catalogs, so selling out a batch moves it on at once.
 *
 * Read-only. Everything is bounded by one cursor (the newest sync id at the start), returned so a later
 * refresh can ask what changed since.
 */
final class LiteCatalog
{
    private const TABLES = ['products', 'categories', 'users', 'roles', 'business_settings'];

    /** @return array<string,mixed> */
    public static function build(PDO $pdo, int $shopId): array
    {
        $cursorStmt = $pdo->prepare('SELECT COALESCE(MAX(id), 0) FROM sync_changes WHERE shop_id = ?');
        $cursorStmt->execute([$shopId]);
        $cursor = (int) $cursorStmt->fetchColumn();

        // The newest version of every master-data record (rows are read one at a time: a shop can hold
        // many revisions of many products).
        $newest = [];
        $rows = $pdo->prepare(
            'SELECT table_name, row_id, device_id, updated_at, payload FROM sync_changes
             WHERE shop_id = ? AND id <= ? AND table_name IN (' . implode(',', array_fill(0, count(self::TABLES), '?')) . ')
             ORDER BY id'
        );
        $rows->execute(array_merge([$shopId, $cursor], self::TABLES));
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
            $key = $row['table_name'] . '/' . $row['row_id'];
            $current = $newest[$key] ?? null;
            if ($current === null
                || strcmp($row['updated_at'], $current['updated_at']) > 0
                || ($row['updated_at'] === $current['updated_at'] && strcmp($row['device_id'], $current['device_id']) > 0)) {
                $newest[$key] = ['updated_at' => $row['updated_at'], 'device_id' => $row['device_id'], 'payload' => $row['payload']];
            }
        }

        $byTable = array_fill_keys(self::TABLES, []);
        foreach ($newest as $key => $version) {
            $payload = json_decode((string) $version['payload'], true);
            if (!is_array($payload) || ($payload['deletedAt'] ?? null) !== null) {
                continue;
            }
            $byTable[explode('/', $key, 2)[0]][] = $payload;
        }

        $stock = self::stockByProduct($pdo, $shopId, $cursor);

        $business = null;
        $chemistOn = false;
        foreach ($byTable['business_settings'] as $b) {
            $business = self::businessDetails($b);
            $chemistOn = ($b['chemistFeatures'] ?? null) === true;
        }

        $shelf = $chemistOn ? self::shelfBatches(self::datedMovements($pdo, $shopId, $cursor), $stock) : [];

        $products = [];
        foreach ($byTable['products'] as $p) {
            if ($chemistOn && ($p['prescriptionOnly'] ?? null) === true) {
                continue;
            }
            $products[] = [
                'id' => (string) $p['id'],
                'sku' => (string) ($p['sku'] ?? ''),
                'name' => (string) ($p['name'] ?? ''),
                'barcode' => isset($p['barcode']) ? (string) $p['barcode'] : null,
                'categoryId' => (string) ($p['categoryId'] ?? ''),
                'retailPriceCents' => (int) ($p['retailPriceCents'] ?? 0),
                'wholesalePriceCents' => (int) ($p['wholesalePriceCents'] ?? 0),
                'costPriceCents' => (int) ($p['costPriceCents'] ?? 0),
                'reorderLevel' => (int) ($p['reorderLevel'] ?? 0),
                'status' => (string) ($p['status'] ?? 'active'),
                'stockQty' => $stock[(string) $p['id']] ?? 0,
                // Chemist features: the batch that sells next (null when off, or nothing dated is on the shelf) and the
                // batches on the shelf, earliest expiry first (empty then)
                'expiry' => ($p['status'] ?? 'active') === 'active' ? self::nextToSell($shelf[(string) $p['id']] ?? []) : null,
                'batches' => ($p['status'] ?? 'active') === 'active' ? array_map(
                    static fn (array $b): array => ['batchNumber' => $b['batchNumber'], 'expiryDate' => $b['expiryDate'], 'received' => $b['received']],
                    $shelf[(string) $p['id']] ?? []
                ) : [],
            ];
        }
        usort($products, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        $categories = [];
        foreach ($byTable['categories'] as $c) {
            $categories[] = ['id' => (string) $c['id'], 'name' => (string) ($c['name'] ?? ''), 'status' => (string) ($c['status'] ?? 'active')];
        }
        usort($categories, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        $users = [];
        foreach ($byTable['users'] as $u) {
            $users[] = [
                'id' => (string) $u['id'],
                'roleId' => (string) ($u['roleId'] ?? ''),
                'name' => (string) ($u['name'] ?? ''),
                'username' => (string) ($u['username'] ?? ''),
                'passwordHash' => (string) ($u['passwordHash'] ?? ''),
                'status' => (string) ($u['status'] ?? 'active'),
            ];
        }
        usort($users, static fn (array $a, array $b): int => strcasecmp($a['username'], $b['username']));

        $roles = [];
        foreach ($byTable['roles'] as $r) {
            $roles[] = ['id' => (string) $r['id'], 'name' => (string) ($r['name'] ?? '')];
        }

        return [
            'cursor' => $cursor,
            'business' => $business,
            'categories' => $categories,
            'products' => $products,
            'users' => $users,
            'roles' => $roles,
        ];
    }

    /**
     * Each product's stock: the sum of every stock movement of the product (product id => quantity), up to [$cursor].
     * Public for the owner dashboard's stock list (DashboardReport).
     *
     * @return array<string,int>
     */
    public static function stockByProduct(PDO $pdo, int $shopId, int $cursor): array
    {
        $stock = [];
        $sums = $pdo->prepare(
            "SELECT JSON_UNQUOTE(JSON_EXTRACT(payload, '$.productId')) AS product_id,
                    SUM(CAST(JSON_EXTRACT(payload, '$.quantity') AS SIGNED)) AS quantity
             FROM sync_changes
             WHERE shop_id = ? AND id <= ? AND table_name = 'stock_movements'
               AND (JSON_EXTRACT(payload, '$.deletedAt') IS NULL OR JSON_TYPE(JSON_EXTRACT(payload, '$.deletedAt')) = 'NULL')
             GROUP BY product_id"
        );
        $sums->execute([$shopId, $cursor]);
        foreach ($sums->fetchAll(PDO::FETCH_ASSOC) as $sum) {
            $stock[(string) $sum['product_id']] = (int) $sum['quantity'];
        }
        return $stock;
    }

    /**
     * The newest version of every stock movement that carries an expiry date and is not deleted (the same newest-wins
     * rule as the records above). Only these can say anything about batches.
     *
     * @return list<array<string,mixed>>
     */
    private static function datedMovements(PDO $pdo, int $shopId, int $cursor): array
    {
        $rows = $pdo->prepare(
            "SELECT row_id, device_id, updated_at, payload FROM sync_changes
             WHERE shop_id = ? AND id <= ? AND table_name = 'stock_movements'
               AND JSON_TYPE(JSON_EXTRACT(payload, '$.expiryDate')) = 'STRING'
             ORDER BY id"
        );
        $rows->execute([$shopId, $cursor]);
        $newest = [];
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
            $current = $newest[$row['row_id']] ?? null;
            if ($current === null
                || strcmp($row['updated_at'], $current['updated_at']) > 0
                || ($row['updated_at'] === $current['updated_at'] && strcmp($row['device_id'], $current['device_id']) > 0)) {
                $newest[$row['row_id']] = $row;
            }
        }
        $movements = [];
        foreach ($newest as $row) {
            $payload = json_decode((string) $row['payload'], true);
            if (is_array($payload) && ($payload['deletedAt'] ?? null) === null) {
                $movements[] = $payload;
            }
        }
        return $movements;
    }

    /**
     * Each product's batches still on the shelf, by the app's own rule (app 2.1.14, lib/domain/services/expiry_service.dart
     * ExpiryService.batches + remainingPerBatch):
     *
     *  - a batch is the stock RECEIVED (quantity > 0) with one batch number and expiry date, added up - counting only
     *    what came in at or after the product's latest re-dating (a movement taking stock out that carries an expiry
     *    date);
     *  - cashiers never say which batch they sell: the earliest expiry is taken to go out first, so what is still on the
     *    shelf is the LATEST-expiring stock - the batches are filled from the latest expiry back (on the same expiry, the
     *    larger batch number first), each up to what it received, until the stock on the shelf is used up.
     *
     * Returned earliest expiry first (on the same expiry, the smaller batch number first), each with what it received
     * and what is left of it. Products with nothing dated on the shelf are left out.
     *
     * @param list<array<string,mixed>> $movements stock movement records (not deleted) that carry an expiry date
     * @param array<string,int> $stock product id => stock on the shelf
     * @return array<string, list<array{batchNumber: ?string, expiryDate: string, received: int, remaining: int}>>
     */
    public static function shelfBatches(array $movements, array $stock): array
    {
        $dated = static fn (array $m): bool => is_string($m['expiryDate'] ?? null) && $m['expiryDate'] !== ''
            && is_string($m['productId'] ?? null) && ($m['deletedAt'] ?? null) === null;
        $redated = [];
        foreach ($movements as $m) {
            if ($dated($m) && (int) ($m['quantity'] ?? 0) < 0) {
                $created = (string) ($m['createdAt'] ?? '');
                $productId = $m['productId'];
                if (!isset($redated[$productId]) || strcmp($created, $redated[$productId]) > 0) {
                    $redated[$productId] = $created;
                }
            }
        }
        $received = [];
        foreach ($movements as $m) {
            if (!$dated($m) || (int) ($m['quantity'] ?? 0) <= 0
                || strcmp((string) ($m['createdAt'] ?? ''), $redated[$m['productId']] ?? '') < 0) {
                continue;
            }
            $batchNumber = is_string($m['batchNumber'] ?? null) ? $m['batchNumber'] : null;
            $key = json_encode([$batchNumber, $m['expiryDate']]);
            $received[$m['productId']][$key] ??= ['batchNumber' => $batchNumber, 'expiryDate' => $m['expiryDate'], 'received' => 0];
            $received[$m['productId']][$key]['received'] += (int) $m['quantity'];
        }

        $result = [];
        foreach ($received as $productId => $batches) {
            $batches = array_values($batches);
            // fill from the latest expiry back
            usort($batches, static function (array $a, array $b): int {
                $byExpiry = strcmp($b['expiryDate'], $a['expiryDate']);
                return $byExpiry !== 0 ? $byExpiry : strcmp($b['batchNumber'] ?? '', $a['batchNumber'] ?? '');
            });
            $left = max(0, (int) ($stock[$productId] ?? 0));
            $onShelf = [];
            foreach ($batches as $batch) {
                if ($left === 0) {
                    break;
                }
                $take = min($batch['received'], $left);
                if ($take > 0) {
                    $onShelf[] = $batch + ['remaining' => $take];
                }
                $left -= $take;
            }
            if ($onShelf === []) {
                continue;
            }
            usort($onShelf, static function (array $a, array $b): int {
                $byExpiry = strcmp($a['expiryDate'], $b['expiryDate']);
                return $byExpiry !== 0 ? $byExpiry : strcmp($a['batchNumber'] ?? '', $b['batchNumber'] ?? '');
            });
            $result[(string) $productId] = $onShelf;
        }
        return $result;
    }

    /**
     * The batch that sells next (app: nextToSellByProduct): the first of the batches on the shelf (they come earliest
     * expiry first), with how many others are left; null when nothing dated is on the shelf.
     *
     * @param list<array{batchNumber: ?string, expiryDate: string}> $onShelf
     * @return array{expiryDate: string, batchNumber: ?string, otherBatches: int}|null
     */
    public static function nextToSell(array $onShelf): ?array
    {
        if ($onShelf === []) {
            return null;
        }
        return ['expiryDate' => $onShelf[0]['expiryDate'], 'batchNumber' => $onShelf[0]['batchNumber'], 'otherBatches' => count($onShelf) - 1];
    }

    /**
     * Each product's next-to-sell batch (products with nothing dated on the shelf are left out).
     *
     * @param list<array<string,mixed>> $movements
     * @param array<string,int> $stock
     * @return array<string, array{expiryDate: string, batchNumber: ?string, otherBatches: int}>
     */
    public static function shelfExpiries(array $movements, array $stock): array
    {
        return array_map(static fn (array $onShelf): ?array => self::nextToSell($onShelf), self::shelfBatches($movements, $stock));
    }

    /**
     * The shop's details a receipt shows, from its business_settings record (the owner dashboard's receipts use it too).
     *
     * @param array<string,mixed> $b
     * @return array<string,mixed>
     */
    public static function businessDetails(array $b): array
    {
        return [
            'businessName' => (string) ($b['businessName'] ?? ''),
            'address' => isset($b['address']) ? (string) $b['address'] : null,
            'phone' => isset($b['phone']) ? (string) $b['phone'] : null,
            'receiptFooter' => isset($b['receiptFooter']) ? (string) $b['receiptFooter'] : null,
            'currency' => (string) ($b['currency'] ?? 'KES'),
            'paperWidthMm' => (int) ($b['paperWidthMm'] ?? 58),
            // app 2.1.5's receipt details, so the lite till prints the same receipt (null = not set; '' is a
            // detail that was taken away, so also none)
            'poBox' => self::detail($b, 'poBox'),
            'email' => self::detail($b, 'email'),
            'receiptPaymentType' => in_array($b['receiptPaymentType'] ?? null, ['paybill', 'buy_goods', 'pochi'], true)
                ? $b['receiptPaymentType'] : null,
            'receiptPaymentNumber' => self::detail($b, 'receiptPaymentNumber'),
            'receiptPaymentAccount' => self::detail($b, 'receiptPaymentAccount'),
        ];
    }

    /** A receipt detail of the business settings as text, or null when it is not set (absent, null, '' or not text). */
    private static function detail(array $settings, string $key): ?string
    {
        $value = $settings[$key] ?? null;
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        return $value === '' ? null : $value;
    }
}
