<?php

declare(strict_types=1);

namespace Platform\Services;

use PDO;

/**
 * The owner dashboard's reports for one linked shop (OwnerDashboard decides which shops an account may see). Every
 * number comes from the same records and by the same rules as the apps' and the Lite till's Reports (LiteReport): the
 * newest version of each record wins, only paid sales count, a refund is its own sale on the day the money went back,
 * gross profit is per sale (total minus the cost of its items), expenses are by their own date.
 *
 * On top of LiteReport:
 *  - topProducts(): what sold, by product - quantity (single units: a line of packs counts packs x units per pack, the
 *    stock it moved), money taken (the lines' totals, before a discount on the whole sale) and the cost and margin of
 *    those lines; a refund's negative lines take theirs back;
 *  - cashiers(): sales, money taken and refunds by the user who rang each up;
 *  - stock(): every product's stock (the sum of its stock movements, as LiteCatalog), low stock as the app counts it
 *    (stock at or below the reorder level) and the stock's value at cost (stock x cost price, every product), as the
 *    app's dashboard does.
 *
 * The periods are chosen by the page in the owner's own local time; this class only compares. Read-only.
 */
final class DashboardReport
{
    public const MAX_PRODUCTS_LISTED = 200;
    public const MAX_STOCK_LISTED = 3000;

    /**
     * One shop's report for [bounds[0], bounds[last]) with, when there are more than two edges, the figures of each
     * period between them (the chart: days, or months for a long range).
     *
     * @param list<string> $bounds UTC instants, ascending
     * @param list<string> $dates  the same edges as plain dates
     * @return array<string,mixed>
     */
    public static function shop(PDO $pdo, int $shopId, array $bounds, array $dates): array
    {
        $last = count($bounds) - 1;
        [$paid, $itemsBySale, $expenses, $names, $originals, $refunded] = LiteReport::load($pdo, $shopId, $bounds[0], $bounds[$last], $dates[0], $dates[$last], true);
        $summary = LiteReport::aggregate($paid, $itemsBySale, $expenses, $names, $bounds[0], $bounds[$last], $dates[0], $dates[$last], false, $refunded, $originals);

        return [
            'summary' => $summary,
            'series' => $last > 1 ? LiteReport::buckets($paid, $itemsBySale, $expenses, $names, $bounds, $dates) : [],
            'products' => self::topProducts($paid, $itemsBySale),
            'cashiers' => self::cashiers($paid, $names),
        ];
    }

    /**
     * What sold in these paid sales, by product, the most money first.
     *
     * @param array<string,array<string,mixed>> $paidSales
     * @param array<string,list<array<string,mixed>>> $itemsBySale
     * @return array{list:list<array<string,mixed>>,count:int,truncated:bool}
     */
    public static function topProducts(array $paidSales, array $itemsBySale): array
    {
        $byProduct = [];
        foreach ($paidSales as $saleId => $sale) {
            if (($sale['status'] ?? '') !== 'paid') {
                continue;
            }
            foreach ($itemsBySale[(string) $saleId] ?? [] as $item) {
                $productId = (string) ($item['productId'] ?? '');
                $name = trim((string) ($item['itemName'] ?? ''));
                // A manual item (no product) is kept by its name.
                $key = $productId !== '' ? 'p:' . $productId : 'n:' . mb_strtolower($name);
                $quantity = (int) ($item['quantity'] ?? 0);
                $perPack = isset($item['packUnits']) && (int) $item['packUnits'] > 0 ? (int) $item['packUnits'] : 1;
                $lineTotal = isset($item['lineTotalCents']) ? (int) $item['lineTotalCents'] : $quantity * (int) ($item['unitPriceCents'] ?? 0);
                $cost = $quantity * (int) ($item['costPriceCents'] ?? 0);
                $row = $byProduct[$key] ?? ['productId' => $productId !== '' ? $productId : null, 'name' => $name, 'units' => 0, 'salesCents' => 0, 'costCents' => 0, 'lines' => 0, 'nameAt' => ''];
                // The newest name it was sold under.
                $at = (string) ($item['createdAt'] ?? '');
                if ($name !== '' && strcmp($at, $row['nameAt']) >= 0) {
                    $row['name'] = $name;
                    $row['nameAt'] = $at;
                }
                $row['units'] += $quantity * $perPack;
                $row['salesCents'] += $lineTotal;
                $row['costCents'] += $cost;
                $row['lines']++;
                $byProduct[$key] = $row;
            }
        }
        $list = [];
        foreach ($byProduct as $row) {
            $list[] = [
                'productId' => $row['productId'],
                'name' => $row['name'] !== '' ? $row['name'] : 'Item',
                'units' => $row['units'],
                'salesCents' => $row['salesCents'],
                'costCents' => $row['costCents'],
                'profitCents' => $row['salesCents'] - $row['costCents'],
            ];
        }
        usort($list, static fn (array $a, array $b): int => [$b['salesCents'], $b['units'], $a['name']] <=> [$a['salesCents'], $a['units'], $b['name']]);
        return ['list' => array_slice($list, 0, self::MAX_PRODUCTS_LISTED), 'count' => count($list), 'truncated' => count($list) > self::MAX_PRODUCTS_LISTED];
    }

    /**
     * Sales by the user who rang each up: how many, the money, and the refunds they gave, the most money first.
     *
     * @param array<string,array<string,mixed>> $paidSales
     * @param array<string,string> $userNames
     * @return list<array<string,mixed>>
     */
    public static function cashiers(array $paidSales, array $userNames): array
    {
        $byUser = [];
        foreach ($paidSales as $sale) {
            if (($sale['status'] ?? '') !== 'paid') {
                continue;
            }
            $userId = (string) ($sale['userId'] ?? '');
            $row = $byUser[$userId] ?? ['userId' => $userId !== '' ? $userId : null, 'name' => ($userNames[$userId] ?? '') !== '' ? $userNames[$userId] : 'Unknown',
                'transactionCount' => 0, 'salesCents' => 0, 'refundCount' => 0, 'refundsCents' => 0];
            $total = (int) ($sale['totalCents'] ?? 0);
            if (($sale['saleType'] ?? '') === 'refund') {
                $row['refundCount']++;
                $row['refundsCents'] -= $total;
            } else {
                $row['transactionCount']++;
                $row['salesCents'] += $total;
            }
            $byUser[$userId] = $row;
        }
        $list = array_values($byUser);
        usort($list, static fn (array $a, array $b): int => [$b['salesCents'], $b['transactionCount'], $a['name']] <=> [$a['salesCents'], $a['transactionCount'], $b['name']]);
        return $list;
    }

    /** @return array<string,mixed> */
    public static function stock(PDO $pdo, int $shopId): array
    {
        $cursorStmt = $pdo->prepare('SELECT COALESCE(MAX(id), 0) FROM sync_changes WHERE shop_id = ?');
        $cursorStmt->execute([$shopId]);
        $cursor = (int) $cursorStmt->fetchColumn();
        return self::stockFrom(
            LiteReport::newest($pdo, $shopId, $cursor, 'products', '', []),
            LiteCatalog::stockByProduct($pdo, $shopId, $cursor),
            LiteReport::newest($pdo, $shopId, $cursor, 'categories', '', [])
        );
    }

    /**
     * The stock list from products already resolved to their newest versions (pure, so it can be tested exactly): low
     * stock first, then by name.
     *
     * @param array<string,array<string,mixed>> $products
     * @param array<string,int> $stock product id => stock
     * @param array<string,array<string,mixed>> $categories
     * @return array<string,mixed>
     */
    public static function stockFrom(array $products, array $stock, array $categories = []): array
    {
        $categoryNames = [];
        foreach ($categories as $id => $category) {
            $categoryNames[(string) $id] = (string) ($category['name'] ?? '');
        }
        $list = [];
        $low = 0;
        $value = 0;
        $out = 0;
        foreach ($products as $id => $p) {
            $qty = $stock[(string) $id] ?? 0;
            $reorder = (int) ($p['reorderLevel'] ?? 0);
            $cost = (int) ($p['costPriceCents'] ?? 0);
            $isLow = $qty <= $reorder;
            $low += $isLow ? 1 : 0;
            $out += $qty <= 0 ? 1 : 0;
            $value += $qty * $cost;
            $list[] = [
                'id' => (string) $id,
                'name' => (string) ($p['name'] ?? ''),
                'sku' => (string) ($p['sku'] ?? ''),
                'category' => $categoryNames[(string) ($p['categoryId'] ?? '')] ?? '',
                'status' => (string) ($p['status'] ?? 'active'),
                'stockQty' => $qty,
                'reorderLevel' => $reorder,
                'costPriceCents' => $cost,
                'retailPriceCents' => (int) ($p['retailPriceCents'] ?? 0),
                'low' => $isLow,
            ];
        }
        usort($list, static fn (array $a, array $b): int => [$b['low'], strtolower($a['name'])] <=> [$a['low'], strtolower($b['name'])]);
        return [
            'productCount' => count($list),
            'lowCount' => $low,
            'outCount' => $out,
            'stockValueCents' => $value,
            'products' => array_slice($list, 0, self::MAX_STOCK_LISTED),
            'truncated' => count($list) > self::MAX_STOCK_LISTED,
        ];
    }
}
