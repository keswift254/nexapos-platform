<?php

declare(strict_types=1);

namespace Platform\Services;

use PDO;

/**
 * The fields app 1.0.100's Chemist features (and 1.0.101's price type of a sale line) add to existing sync records (no new tables: a record of any other table would
 * make an older server refuse a device's whole upload). Tills running an older app version do not know them: they drop them
 * from what they pull and send records without them. So:
 *
 *  - a new revision of a record that can change (a product, a sale, the business settings) that lacks one of them takes
 *    the value from the revision of that record stored before it (carryForward) - otherwise a price change made on an
 *    older till would wipe a product's packs and its prescription-only mark from the shop, and from every till that pulls
 *    it afterwards;
 *  - whether a revision the shop already holds, sent again, is the same revision does not depend on these fields at all
 *    (withoutThem), and the copy stored first is kept: an older till re-sends a revision that was stored with them
 *    carried forward; a till that updated re-sends its old revisions; a till passing another till's revision on over
 *    the LAN rebuilds it from its own copy, which may know them when the original did not. A revision number is never
 *    used twice by a working till, so a difference in these fields alone is never a different revision - and refusing
 *    one would stall that till's whole upload queue;
 *  - a till that ran an older version while others used these features missed them (it drops what it does not know);
 *    once updated it asks once for what the shop knows (known) and fills in only what it does not have.
 *
 * The app does the same on its side: a pulled record without a field leaves the till's own value as it is, and a till
 * leaves out a field it does not know rather than sending it empty (sync_table_registry.dart).
 */
final class ChemistFields
{
    public const FIELDS = [
        'products' => ['prescriptionOnly', 'packs'],
        'sales' => ['patientName', 'prescriberName', 'prescriptionNumber'],
        // priceType (app 1.0.101: 'retail' or 'wholesale', the price that line was sold at - one sale can mix them) is not a
        // Chemist feature, but it is a field added to an existing record that older tills drop, so it follows the same rules.
        'sale_items' => ['packName', 'packUnits', 'priceType'],
        'stock_movements' => ['batchNumber', 'expiryDate'],
        // app 2.1.5: the receipt's P.O. Box, email and payment details, and the Chemist pricing (whether the product form
        // fills the cost and wholesale prices in, and the factors) - business settings fields older tills drop too.
        'business_settings' => [
            'chemistFeatures', 'expiryWarningDays',
            'poBox', 'email', 'receiptPaymentType', 'receiptPaymentNumber', 'receiptPaymentAccount',
            'autoPrices', 'costFactor', 'wholesaleFactor',
            // app 2.1.16: the Shop sections switch
            'categorySections',
        ],
        // app 2.1.16, Shop sections: the section a category is in (pharmacy, cosmetics, general) and the one an expense is
        // for (those, or 'shop' for the whole shop).
        'categories' => ['section'],
        'expenses' => ['section'],
    ];

    /** Records that are changed after they are made (sale_items and stock_movements never are). */
    private const CARRIED = ['products', 'sales', 'business_settings', 'categories', 'expenses'];

    /** The fields of [table] that [payload] does not have at all. */
    public static function missing(string $table, array $payload): array
    {
        return array_values(array_filter(self::FIELDS[$table] ?? [], static fn (string $field): bool => !array_key_exists($field, $payload)));
    }

    /** Whether a new revision of [table] lacking fields should look for the previous revision's values. */
    public static function needsCarry(string $table, array $payload): bool
    {
        return in_array($table, self::CARRIED, true) && self::missing($table, $payload) !== [];
    }

    /** [payload] with each field it lacks taken from [previous] (the record's revision stored before it), when that has it. */
    public static function carryForward(string $table, array $payload, ?array $previous): array
    {
        if ($previous === null || !in_array($table, self::CARRIED, true)) {
            return $payload;
        }
        foreach (self::missing($table, $payload) as $field) {
            if (array_key_exists($field, $previous)) {
                $payload[$field] = $previous[$field];
            }
        }
        return $payload;
    }

    /** [payload] without these fields: what decides whether a re-sent revision is the one already stored. */
    public static function withoutThem(string $table, array $payload): array
    {
        foreach (self::FIELDS[$table] ?? [] as $field) {
            unset($payload[$field]);
        }
        return $payload;
    }

    /** Records that change: the newest version of each (last-write-wins) decides. */
    private const CHANGING = ['products', 'sales', 'business_settings', 'categories', 'expenses'];

    /** The switch whose use means a till may have missed a table's fields (business_settings: always answered). */
    private const SWITCH_OF = ['categories' => 'categorySections', 'expenses' => 'categorySections'];

    /** Records read per page of the ones that never change (every sale line of a shop can be many). */
    public const PAGE = 5000;

    /**
     * What the shop knows of these fields for one table, for a till that may have missed them: every record whose
     * current version has at least one of them set, with the ones that are set. For a record that changes, the current
     * version is the newest (the later updatedAt, and on an exact tie the larger device id - the apps' last-write-wins);
     * a record that never changes has one version. Records that never change come a page at a time, from after the
     * sync id [after]; [next] is where the next page starts, null when there is none.
     *
     * @return array{records: list<array<string,mixed>>, next: ?int}
     */
    public static function known(PDO $pdo, int $shopId, string $table, int $after = 0): array
    {
        $fields = self::FIELDS[$table] ?? null;
        // The business settings (one record) are always answered: since app 2.1.5 they carry the receipt details too,
        // which a shop has without ever turning Chemist features on.
        if ($fields === null || ($table !== 'business_settings' && !self::everUsed($pdo, $shopId, self::SWITCH_OF[$table] ?? 'chemistFeatures'))) {
            return ['records' => [], 'next' => null];
        }
        $extracts = implode(', ', array_map(static fn (string $f, int $i): string => "JSON_EXTRACT(payload, '$.$f') AS f$i", $fields, array_keys($fields)));
        $values = static function (array $row) use ($fields): array {
            $set = [];
            foreach ($fields as $i => $field) {
                $raw = $row["f$i"] ?? null;
                $value = $raw === null ? null : json_decode((string) $raw, true);
                if ($value !== null) {
                    $set[$field] = $value;
                }
            }
            return $set;
        };

        if (!in_array($table, self::CHANGING, true)) {
            $rows = $pdo->prepare("SELECT id, row_id, $extracts FROM sync_changes WHERE shop_id = ? AND table_name = ? AND id > ? ORDER BY id LIMIT " . self::PAGE);
            $rows->execute([$shopId, $table, $after]);
            $records = [];
            $last = null;
            $count = 0;
            while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                $count++;
                $last = (int) $row['id'];
                $set = $values($row);
                if ($set !== []) {
                    $records[] = ['id' => (string) $row['row_id']] + $set;
                }
            }
            return ['records' => $records, 'next' => $count === self::PAGE ? $last : null];
        }

        $rows = $pdo->prepare("SELECT row_id, device_id, updated_at, $extracts FROM sync_changes WHERE shop_id = ? AND table_name = ?");
        $rows->execute([$shopId, $table]);
        $newest = [];
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
            $id = (string) $row['row_id'];
            $current = $newest[$id] ?? null;
            if ($current === null
                || strcmp((string) $row['updated_at'], $current['updated_at']) > 0
                || ((string) $row['updated_at'] === $current['updated_at'] && strcmp((string) $row['device_id'], $current['device_id']) > 0)) {
                $newest[$id] = ['updated_at' => (string) $row['updated_at'], 'device_id' => (string) $row['device_id'], 'set' => $values($row)];
            }
        }
        $records = [];
        foreach ($newest as $id => $version) {
            if ($version['set'] !== []) {
                $records[] = ['id' => (string) $id] + $version['set'];
            }
        }
        return ['records' => $records, 'next' => null];
    }

    /**
     * Whether the shop ever had Settings > Chemist features on - or, with [switch] 'categorySections', Settings > Shop
     * sections (app 2.1.16) - no till can have missed anything otherwise.
     */
    public static function everUsed(PDO $pdo, int $shopId, string $switch = 'chemistFeatures'): bool
    {
        if (!in_array($switch, ['chemistFeatures', 'categorySections'], true)) {
            return false;
        }
        $any = $pdo->prepare("SELECT 1 FROM sync_changes WHERE shop_id = ? AND table_name = 'business_settings'
            AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.$switch')) = 'true' LIMIT 1");
        $any->execute([$shopId]);
        return (bool) $any->fetchColumn();
    }

    /**
     * Whether the shop has Settings > Chemist features on: the newest version of its business settings (the later
     * updatedAt, and on an exact tie the larger device id - the apps' last-write-wins) says so.
     */
    public static function shopHasThemOn(PDO $pdo, int $shopId): bool
    {
        $rows = $pdo->prepare("SELECT updated_at, device_id, payload FROM sync_changes WHERE shop_id = ? AND table_name = 'business_settings'");
        $rows->execute([$shopId]);
        $newest = null;
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
            if ($newest === null
                || strcmp((string) $row['updated_at'], (string) $newest['updated_at']) > 0
                || ((string) $row['updated_at'] === (string) $newest['updated_at'] && strcmp((string) $row['device_id'], (string) $newest['device_id']) > 0)) {
                $newest = $row;
            }
        }
        if ($newest === null) {
            return false;
        }
        $payload = json_decode((string) $newest['payload'], true);
        return is_array($payload) && ($payload['deletedAt'] ?? null) === null && ($payload['chemistFeatures'] ?? null) === true;
    }

    /** A product the till must not sell without a prescription, in a shop with the switch on. */
    public static function isPrescriptionOnly(?array $product): bool
    {
        return is_array($product) && ($product['prescriptionOnly'] ?? null) === true;
    }

    /** A sale line of packs ("Strip" of 10), not of single units. */
    public static function isPackLine(?array $item): bool
    {
        return is_array($item) && ($item['packUnits'] ?? null) !== null;
    }
}
