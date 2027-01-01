<?php

declare(strict_types=1);

spl_autoload_register(function (string $class): void {
    $prefix = 'Platform\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $path = __DIR__ . '/../app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (file_exists($path)) {
        require $path;
    }
});

use Platform\Core\Auth;
use Platform\Core\Database;
use Platform\Core\InviteCode;
use Platform\Services\PaystackClient;
use Platform\Services\ChemistFields;
use Platform\Services\LiteCatalog;
use Platform\Services\LiteReport;
use Platform\Services\DashboardReport;
use Platform\Services\DashboardRefusal;
use Platform\Services\OwnerDashboard;
use Platform\Services\ShopSignin;
use Platform\Services\ShopSigninRefusal;
use Platform\Services\LiteSale;
use Platform\Services\SyncGuard;
use Platform\Services\SyncGuardViolation;
use Platform\Services\PaymentReconciler;
use Platform\Services\IntaSendClient;
use Platform\Services\IntaSendReconciler;
use Platform\Services\MaintenanceService;
use Platform\Services\SyncSnapshot;
use Platform\Services\SupportMailer;
use Platform\Services\SupportNotifier;
use Platform\Services\SupportAttachments;
use Platform\Services\MpesaSms;
use Platform\Services\PaymentInbox;
use Platform\Services\PaymentInboxRefusal;
use Platform\Services\LicenseCheck;
use Platform\Services\DarajaClient;
use Platform\Services\DarajaPayments;
use Platform\Services\DarajaVault;

/**
 * The 10 SyncedColumns tables on the phone (see _syncedTableNames in
 * nexapos_mobile's database.dart) - kept as an explicit allow-list here
 * so push_changes can never be used to smuggle rows into an arbitrary
 * table name.
 */
const SYNCED_TABLE_NAMES = [
    'roles', 'users', 'categories', 'products', 'sales', 'sale_items',
    'expenses', 'stock_movements', 'payment_records', 'business_settings',
];

/**
 * Payload fields that are device-local and never applied by any receiver
 * (see the products adapter in the app's sync_table_registry.dart, which
 * overwrites both with Value.absent()): stockQty is recomputed on every
 * device from stock_movements and imagePath is a file path on that one
 * device. The device recomputes stockQty without bumping local_rev, so a
 * re-sent revision (e.g. after a lost acknowledgement) can legitimately
 * carry a different value - that must not be read as "same revision,
 * different content", which stalls the device's entire upload queue.
 */
const DEVICE_LOCAL_PAYLOAD_FIELDS = [
    // A device recounts a product's stock after every sale and every sync without a new revision, and until app 1.0.90
    // that also moved the product's updatedAt (a database trigger stamps any update that leaves it alone). None of the
    // three is content another device takes from the revision.
    'products' => ['stockQty', 'imagePath', 'updatedAt'],
];

/**
 * A device sent a revision number the shop already holds for it with other content: its revision counter went back (its
 * data was restored from an older copy) or a row changed under an old number. [maxLocalRev] is the highest revision
 * recorded for that device, so the device can number its unsent changes above it and send them again.
 */
final class RevisionClash extends \RuntimeException
{
    public $sourceDeviceId;
    public $localRev;
    public $maxLocalRev;

    public function __construct(string $sourceDeviceId, int $localRev, int $maxLocalRev)
    {
        parent::__construct('A source revision was already recorded with different content.');
        $this->sourceDeviceId = $sourceDeviceId;
        $this->localRev = $localRev;
        $this->maxLocalRev = $maxLocalRev;
    }
}

/**
 * True when a re-sent revision matches the stored one, ignoring device-local fields and the Chemist features fields (see
 * ChemistFields: a copy may know them when another does not).
 */
function revisionPayloadsMatch(string $tableName, $stored, array $incoming): bool
{
    if (!is_array($stored)) {
        return false;
    }
    foreach (DEVICE_LOCAL_PAYLOAD_FIELDS[$tableName] ?? [] as $field) {
        unset($stored[$field], $incoming[$field]);
    }
    return ChemistFields::withoutThem($tableName, $stored) == ChemistFields::withoutThem($tableName, $incoming);
}

function jsonResponse(array $payload, int $status = 200): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload);
    exit;
}

function requestBody(): array
{
    $data = json_decode((string) file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

function supportImages(array $body): array
{
    try {
        return SupportAttachments::validate($body['attachments'] ?? []);
    } catch (InvalidArgumentException $e) {
        jsonResponse(['success' => false, 'message' => $e->getMessage()], 422);
    }
}

function supportWrite(PDO $pdo, callable $write): void
{
    $pdo->beginTransaction();
    try {
        $write();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof InvalidArgumentException) {
            jsonResponse(['success' => false, 'message' => $e->getMessage()], 422);
        }
        throw $e;
    }
}

function supportTicketForShop(PDO $pdo, int $ticketId, int $shopId): ?array
{
    $stmt = $pdo->prepare('SELECT id, shop_id, subject, customer_email, status, created_at, updated_at FROM support_tickets WHERE id = ? AND shop_id = ?');
    $stmt->execute([$ticketId, $shopId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? normalizeSupportTicket($row) : null;
}

function normalizeSupportTicket(array $ticket): array
{
    $ticket['id'] = (int) $ticket['id'];
    if (isset($ticket['shop_id'])) {
        $ticket['shop_id'] = (int) $ticket['shop_id'];
    }
    return $ticket;
}

function normalizeSupportMessage(array $message): array
{
    $message['id'] = (int) $message['id'];
    return $message;
}

/**
 * The reactions a side may leave on a message (iMessage-style tapbacks), keyed by the emoji
 * without its variation selector so a client may send either form.
 */
const SUPPORT_REACTIONS = [
    "\u{2764}" => "\u{2764}\u{FE0F}", // red heart
    "\u{1F44D}" => "\u{1F44D}",       // thumbs up
    "\u{1F44E}" => "\u{1F44E}",       // thumbs down
    "\u{1F602}" => "\u{1F602}",       // laughing
    "\u{203C}" => "\u{203C}\u{FE0F}", // double exclamation
    "\u{2753}" => "\u{2753}",         // question mark
];

/** The stored form of a reaction, null for "take my reaction off"; 422 for anything else. */
function supportCanonicalReaction($emoji): ?string
{
    $text = trim((string) $emoji);
    if ($text === '') {
        return null;
    }
    $key = str_replace("\u{FE0F}", '', $text);
    if (!isset(SUPPORT_REACTIONS[$key])) {
        jsonResponse(['success' => false, 'message' => 'That reaction is not available.'], 422);
    }
    return SUPPORT_REACTIONS[$key];
}

/**
 * A ticket's messages, oldest first, each with the message it quotes (reply_to) and the
 * reactions on it. For the vendor's dashboard it also says which device wrote a customer's message.
 */
function supportThreadMessages(PDO $pdo, int $ticketId, bool $forAdmin): array
{
    $stmt = $pdo->prepare(
        'SELECT m.id, m.sender, m.body, m.reply_to_id, m.created_at'
        . ($forAdmin ? ', m.read_at' : '')
        . ($forAdmin ? ', c.device_id, c.device_label' : '')
        . ' FROM support_messages m '
        . ($forAdmin ? 'LEFT JOIN clients c ON c.id = m.client_id ' : '')
        . 'WHERE m.ticket_id = ? ORDER BY m.id ASC LIMIT 500'
    );
    $stmt->execute([$ticketId]);
    $messages = array_map('normalizeSupportMessage', $stmt->fetchAll(PDO::FETCH_ASSOC));

    $reactions = [];
    $found = $pdo->prepare(
        'SELECT r.message_id, r.sender, r.emoji FROM support_reactions r
         JOIN support_messages m ON m.id = r.message_id
         WHERE m.ticket_id = ? ORDER BY r.created_at, r.sender'
    );
    $found->execute([$ticketId]);
    foreach ($found->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $reactions[(int) $row['message_id']][] = ['sender' => $row['sender'], 'emoji' => $row['emoji']];
    }

    $byId = [];
    foreach ($messages as $message) {
        $byId[$message['id']] = $message;
    }
    foreach ($messages as &$message) {
        $quoted = $message['reply_to_id'] !== null ? ($byId[(int) $message['reply_to_id']] ?? null) : null;
        $message['reply_to_id'] = $quoted === null ? null : $quoted['id'];
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) ($quoted['body'] ?? '')));
        $message['reply_to'] = $quoted === null ? null : [
            'id' => $quoted['id'],
            'sender' => $quoted['sender'],
            'snippet' => mb_substr($text, 0, 120),
        ];
        $message['reactions'] = $reactions[$message['id']] ?? [];
    }
    unset($message);
    return SupportAttachments::withMetadata($pdo, $ticketId, $messages);
}

/** The id of the message a new message quotes, if it is one of this ticket's; 422 if not. */
function supportReplyTarget(PDO $pdo, int $ticketId, $raw): ?int
{
    $id = (int) $raw;
    if ($id <= 0) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT id FROM support_messages WHERE id = ? AND ticket_id = ?');
    $stmt->execute([$id, $ticketId]);
    if ($stmt->fetchColumn() === false) {
        jsonResponse(['success' => false, 'message' => 'The message you are replying to is not in this conversation.'], 422);
    }
    return $id;
}

/** Sets (or, with null, removes) one side's reaction to one message of a ticket. */
function supportSetReaction(PDO $pdo, int $ticketId, int $messageId, string $sender, ?string $emoji): void
{
    $stmt = $pdo->prepare('SELECT id FROM support_messages WHERE id = ? AND ticket_id = ?');
    $stmt->execute([$messageId, $ticketId]);
    if ($stmt->fetchColumn() === false) {
        jsonResponse(['success' => false, 'message' => 'Message not found.'], 404);
    }
    if ($emoji === null) {
        $pdo->prepare('DELETE FROM support_reactions WHERE message_id = ? AND sender = ?')->execute([$messageId, $sender]);
        return;
    }
    $pdo->prepare(
        'INSERT INTO support_reactions (message_id, sender, emoji) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE emoji = VALUES(emoji), created_at = CURRENT_TIMESTAMP'
    )->execute([$messageId, $sender, $emoji]);
}

/**
 * The address replies to a ticket are emailed to: the one given on the ticket, or - for a ticket
 * opened before an email address was required - the one its shop gave on an earlier ticket.
 */
function supportCustomerEmail(PDO $pdo, array $ticket): ?string
{
    $email = trim((string) ($ticket['customer_email'] ?? ''));
    if ($email !== '') {
        return $email;
    }
    if (empty($ticket['shop_id'])) {
        return null;
    }
    $stmt = $pdo->prepare(
        "SELECT customer_email FROM support_tickets
         WHERE shop_id = ? AND customer_email IS NOT NULL AND customer_email <> '' ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([(int) $ticket['shop_id']]);
    $found = $stmt->fetchColumn();
    return $found === false ? null : (string) $found;
}

/** A valid email address, or null. A ticket's contact address must be one a reply can really reach. */
function supportValidEmail($raw): ?string
{
    $email = trim((string) $raw);
    if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return null;
    }
    return $email;
}

/** One line of at most $max characters: control characters become spaces. */
function webChatLine($raw, int $max): string
{
    $text = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', (string) $raw));
    return mb_substr($text, 0, $max);
}

/**
 * The visitor's chat, if the secret their browser sent belongs to it. Only a hash of the secret
 * is stored, and the comparison does not leak how much of it matched.
 */
function webChatTicket(PDO $pdo, int $ticketId, string $token): ?array
{
    if ($ticketId <= 0 || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $stmt = $pdo->prepare(
        "SELECT id, subject, customer_email, status, visitor_name, visitor_token_hash, created_at, updated_at
         FROM support_tickets WHERE id = ? AND channel = 'website'"
    );
    $stmt->execute([$ticketId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || !hash_equals((string) $row['visitor_token_hash'], hash('sha256', $token))) {
        return null;
    }
    unset($row['visitor_token_hash']);
    return normalizeSupportTicket($row);
}

/** A keyed hash of the visitor's network address: enough to count messages per address, useless for finding anyone. */
function webChatSourceHash(array $platformConfig): string
{
    $key = (string) ($platformConfig['admin_secret'] ?? '') ?: 'nexapos-website-chat';
    return hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), $key);
}

/**
 * How many photos a visitor may send: 12 an hour from one network address, 150 an hour overall.
 * $count is how many the message carries (not yet checked as images - this runs before that work).
 */
function webChatPhotoLimit(PDO $pdo, string $ipHash, int $count): void
{
    if ($count <= 0) {
        return;
    }
    $join = 'SELECT COUNT(*) FROM support_attachments a JOIN support_messages m ON m.id = a.message_id
             WHERE m.created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)';
    $own = $pdo->prepare($join . ' AND m.source_ip_hash = ?');
    $own->execute([$ipHash]);
    if ((int) $own->fetchColumn() + $count > 12) {
        jsonResponse(['success' => false, 'message' => 'You have sent a lot of photos. Please try again in a little while.'], 429);
    }
    $all = $pdo->query($join . ' AND m.source_ip_hash IS NOT NULL');
    if ((int) $all->fetchColumn() + $count > 150) {
        jsonResponse(['success' => false, 'message' => 'Photo uploads are very busy right now. Please try again in a little while.'], 429);
    }
}

/** One count against one limit; answers 429 itself when the limit is reached. */
function webChatLimit(PDO $pdo, string $sql, array $params, int $limit, string $message): void
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    if ((int) $stmt->fetchColumn() >= $limit) {
        jsonResponse(['success' => false, 'message' => $message], 429);
    }
}

/**
 * Same case-insensitive-header gotcha Auth::authorizationHeader()
 * already documents: $_SERVER['HTTP_...'] is unset under some
 * Apache/PHP configs, and a literal getallheaders() lookup misses
 * lowercase header names some clients send. Mirrors nexapos_license's
 * own headerValue() exactly.
 */
function headerValue(string $name): string
{
    $server = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (!empty($_SERVER[$server])) {
        return (string) $_SERVER[$server];
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return (string) $value;
            }
        }
    }
    return '';
}

/** Mirrors nexapos_license's own requireAdmin exactly - gates the one
 * cross-shop admin action this service has (list_all_devices). */
function requireAdmin(array $platformConfig): void
{
    global $pdo;
    // (security check 2026-12-30) Wrong secrets are counted by network address (admin_auth_failures). After
    // admin_failures_per_ip of them in 15 minutes the address is refused until the window passes - even with the right
    // secret, or the lock would not slow guessing down. Only a secret that was sent counts: a request without one guesses
    // nothing. Counted per address only, never for everyone, so no stranger can lock the owner or the licence server out.
    $ip = substr(trim((string) ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 45);
    if ($ip !== '') {
        $recent = $pdo->prepare('SELECT COUNT(*) FROM admin_auth_failures WHERE ip_address = ? AND failed_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE)');
        $recent->execute([$ip]);
        if ((int) $recent->fetchColumn() >= max(1, (int) ($platformConfig['admin_failures_per_ip'] ?? 10))) {
            header('Retry-After: 900');
            jsonResponse(['success' => false, 'message' => 'Too many wrong admin secrets from this address. Wait 15 minutes and try again.'], 429);
        }
    }
    $secret = trim(headerValue('X-Admin-Secret'));
    $expected = (string) $platformConfig['admin_secret'];
    if ($expected === '' || !hash_equals($expected, $secret)) {
        if ($secret !== '' && $ip !== '') {
            $pdo->prepare('INSERT INTO admin_auth_failures (ip_address, failed_at) VALUES (?, UTC_TIMESTAMP())')->execute([$ip]);
        }
        jsonResponse(['success' => false, 'message' => 'Invalid or missing admin secret.'], 401);
    }
}

/**
 * Stops here when the shop's license, as the license server knows it, is not active and the vendor has switched
 * enforcement on (see LicenseCheck). [$what]: 'payments' answers 402; 'sync' answers 503 with Retry-After, which every
 * app version and the Lite till treat as "try again later" - never 401/403, which the apps read as "this device was
 * removed". Uploads (push_changes) are never refused: nothing a till records is lost.
 */
function refuseWithoutLicense(PDO $pdo, array $client, string $what): void
{
    static $settings = null;
    try {
        $settings ??= LicenseCheck::settings($pdo);
    } catch (\Throwable $e) {
        // The settings cannot be read (the table is not there yet): nothing is enforced.
        error_log('[nexapos_platform] License settings unreadable: ' . $e->getMessage());
        return;
    }
    $why = LicenseCheck::refusal($client, $settings, $what);
    if ($why === null) {
        return;
    }
    if ($what === 'sync') {
        header('Retry-After: 3600');
        jsonResponse(['success' => false, 'status' => false, 'reason' => 'license_required', 'message' => $why], 503);
    }
    jsonResponse(['success' => false, 'status' => false, 'reason' => 'license_required', 'message' => $why], 402);
}

/** Checks the shop's license with the license server again when the last check is older than the configured age. */
function refreshShopLicenseIfOld(PDO $pdo, array $platformConfig, array $client, int $timeoutSeconds): void
{
    $checkedAt = $client['license_verified_at'] ?? null;
    $maxAge = max(1, (int) ($platformConfig['license_check_max_age_hours'] ?? 6)) * 3600;
    $at = is_string($checkedAt) ? strtotime($checkedAt . ' UTC') : false;
    if ($at !== false && time() - $at < $maxAge) {
        return;
    }
    try {
        (new LicenseCheck($pdo, $platformConfig))->refresh([(int) $client['shop_id']], $timeoutSeconds);
    } catch (\Throwable $e) {
        error_log('[nexapos_platform] License check failed: ' . $e->getMessage());
    }
}

/**
 * The next number for the email Paystack is given for one of this shop's payments (s<shop>-<number>@nexapos.cc, see
 * PaystackClient::customerEmail). Handed out one at a time from shop_payment_numbers - the row is locked while it is
 * counted up - so every payment gets its own number, also when two tills start one at the same moment and when a prompt
 * that failed is sent again. The first time a shop needs one it carries on from the shop's payments so far, so the
 * addresses already used by the old running count are not handed out again. Only a label: if the number cannot be had
 * it is made from the payment's own reference instead, and a payment is never stopped for it.
 */
function nextPaymentNumber(PDO $pdo, int $shopId, string $reference): int
{
    try {
        $bump = $pdo->prepare('UPDATE shop_payment_numbers SET last_number = LAST_INSERT_ID(last_number + 1) WHERE shop_id = ?');
        $bump->execute([$shopId]);
        if ($bump->rowCount() !== 1) {
            $pdo->prepare('INSERT IGNORE INTO shop_payment_numbers (shop_id, last_number)
                SELECT ?, COUNT(*) FROM transactions t JOIN clients c ON c.id = t.client_id WHERE c.shop_id = ?')
                ->execute([$shopId, $shopId]);
            $bump->execute([$shopId]);
        }
        if ($bump->rowCount() === 1) {
            $number = (int) $pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();
            if ($number > 0) {
                return $number;
            }
        }
        error_log('[nexapos_platform] No payment number for shop ' . $shopId . '.');
    } catch (\Throwable $e) {
        error_log('[nexapos_platform] Could not number the shop\'s payment: ' . $e->getMessage());
    }
    return crc32($reference) % 1000000;
}

/**
 * Stops here when the shop is on its free trial (LicenseCheck::onTrial), which is one device and cash only. [$what]:
 * 'devices' (an invite code, or joining a shop) answers 409; 'payments' (M-Pesa prompt, card, till) answers 402. Both
 * with reason 'trial' and words the app shows as they are - never 401/403, which the apps read as "this device was
 * removed". Invites and joins ask the license server every time (rare, and a shop that has just started its trial must
 * not slip through); payments trust a "no license" answer for LicenseCheck::TRIAL_RECHECK_SECONDS.
 */
function refuseDuringTrial(PDO $pdo, array $platformConfig, array $shop, string $what): void
{
    try {
        $onTrial = (new LicenseCheck($pdo, $platformConfig))->onTrial($shop, $what === 'devices' ? 0 : LicenseCheck::TRIAL_RECHECK_SECONDS);
    } catch (\Throwable $e) {
        error_log('[nexapos_platform] Free trial check failed: ' . $e->getMessage());
        return;
    }
    if (!$onTrial) {
        return;
    }
    if ($what === 'devices') {
        jsonResponse(['success' => false, 'status' => false, 'reason' => 'trial',
            'message' => 'The free trial is for one device. Buy a license to use NexaPOS on more devices in this shop.'], 409);
    }
    jsonResponse(['success' => false, 'status' => false, 'reason' => 'trial',
        'message' => 'During the free trial NexaPOS takes cash only. Buy a license to take M-Pesa and till payments.'], 402);
}

/**
 * Lazily creates this shop's IntaSend WORKING wallet on first use, so
 * collecting a payment never needs a separate "set up IntaSend" step the
 * way Paystack's subaccount does - see IntaSendClient::createWallet's
 * doc for why no bank details are needed up front. Idempotent: once
 * shops.intasend_wallet_id is set, every later call just returns it.
 */
function ensureIntaSendWallet(PDO $pdo, array $client, IntaSendClient $intasend): string
{
    $existing = trim((string) ($client['intasend_wallet_id'] ?? ''));
    if ($existing !== '') {
        return $existing;
    }

    $label = trim((string) ($client['business_name'] ?? '')) ?: ('NexaPOS Shop #' . $client['shop_id']);
    $result = $intasend->createWallet($label);
    $walletId = trim((string) ($result['body']['id'] ?? ''));
    if ($walletId === '') {
        throw new \RuntimeException('IntaSend did not return a wallet id.');
    }

    $update = $pdo->prepare('UPDATE shops SET intasend_wallet_id = ? WHERE id = ?');
    $update->execute([$walletId, $client['shop_id']]);
    return $walletId;
}

/** The key store for shops' Daraja keys; answers 503 when the server cannot read or make its key. */
function darajaVault(array $platformConfig): DarajaVault
{
    try {
        return DarajaVault::fromConfig($platformConfig);
    } catch (\RuntimeException $e) {
        error_log('[nexapos_platform] ' . $e->getMessage());
        jsonResponse(['success' => false, 'status' => false, 'message' => 'The server cannot keep Daraja keys just now. Try again later.'], 503);
    }
}

/** Makes the DarajaClient for a shop's settings (Safaricom's address, or the configured stand-in for tests). */
function darajaClientFor(array $platformConfig): callable
{
    $base = (string) ($platformConfig['daraja_api_base'] ?? '');
    return static fn (array $settings): DarajaClient => new DarajaClient($base === '' ? $settings : ['base_url' => $base] + $settings);
}

set_exception_handler(function (\Throwable $e): void {
    error_log('[nexapos_platform] ' . $e->getMessage());
    jsonResponse(['success' => false, 'status' => false, 'message' => 'Server error.'], 500);
});

// Planned maintenance, e.g. moving the database: while config/maintenance.flag exists
// every request answers 503 BEFORE the database is touched. Every client treats 503 as
// "try again later" - never as "recorded" - so nothing can be written to a database that
// is being copied, and nothing is lost. Delete the file to go live again.
if (is_file(__DIR__ . '/../config/maintenance.flag')) {
    header('Retry-After: 120');
    jsonResponse([
        'success' => false,
        'status' => false,
        'message' => 'NexaPOS is being upgraded. Please try again in a few minutes.',
    ], 503);
}

$pdo = Database::connection();
$action = (string) ($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'];
$platformConfig = require __DIR__ . '/../config/platform.php';

// Every other action here is called by the Flutter app (not subject to
// CORS). The browser-hosted admin dashboard is granted only its
// configured origin; holding the admin secret remains the real auth
// boundary, while the origin allow-list reduces browser exposure.
$origin = trim(headerValue('Origin'));
$allowedOrigins = $platformConfig['cors_allowed_origins'] ?? [];
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    // The website chat polls with a custom header; let the browser reuse one preflight answer.
    header('Access-Control-Max-Age: 600');
}
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Admin-Secret, X-Chat-Token');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if ($method === 'OPTIONS') {
    if ($origin !== '' && !in_array($origin, $allowedOrigins, true)) {
        jsonResponse(['success' => false, 'message' => 'Origin is not allowed.'], 403);
    }
    http_response_code(204);
    exit;
}

/**
 * Safaricom's callback for an M-Pesa prompt sent on a shop's own Daraja keys (see DarajaPayments::callback): found by the
 * token in its address, and never trusted on its own - it only makes us ask Safaricom now. Always answered "accepted".
 */
if (($action === 'sale_pay_notice' || $action === 'daraja_callback') && $method === 'POST') {
    $rawPayload = (string) file_get_contents('php://input');
    if ($rawPayload !== '' && strlen($rawPayload) <= 65_536) {
        $payload = json_decode($rawPayload, true);
        if (is_array($payload)) {
            try {
                DarajaPayments::callback($pdo, (string) ($_GET['k'] ?? $_GET['token'] ?? ''), $payload, darajaVault($platformConfig), darajaClientFor($platformConfig));
            } catch (\Throwable $e) {
                error_log('[nexapos_platform] Daraja callback failed: ' . $e->getMessage());
            }
        }
    }
    jsonResponse(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
}

if ($action === 'paystack_webhook' && $method === 'POST') {
    $rawPayload = (string) file_get_contents('php://input');
    if ($rawPayload === '' || strlen($rawPayload) > 1_048_576) {
        jsonResponse(['success' => false, 'message' => 'Invalid webhook payload.'], 422);
    }
    if (!PaymentReconciler::hasValidSignature(
        $rawPayload,
        headerValue('X-Paystack-Signature'),
        (string) $platformConfig['paystack_secret_key']
    )) {
        jsonResponse(['success' => false, 'message' => 'Invalid webhook signature.'], 401);
    }

    try {
        $event = json_decode($rawPayload, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($event)) {
            throw new \RuntimeException('Webhook payload must be an object.');
        }
        $paystack = new PaystackClient();
        $reconciler = new PaymentReconciler($pdo, [$paystack, 'verifyTransaction']);
        $result = $reconciler->handleWebhook($event, $rawPayload);
    } catch (\JsonException $e) {
        jsonResponse(['success' => false, 'message' => 'Invalid webhook JSON.'], 422);
    } catch (\Throwable $e) {
        error_log('[nexapos_platform] Paystack webhook failed: ' . $e->getMessage());
        jsonResponse(['success' => false, 'message' => 'Webhook processing will be retried.'], 503);
    }

    jsonResponse(['success' => true, 'outcome' => $result['outcome']]);
}

if ($action === 'intasend_webhook' && $method === 'POST') {
    $rawPayload = (string) file_get_contents('php://input');
    if ($rawPayload === '' || strlen($rawPayload) > 1_048_576) {
        jsonResponse(['success' => false, 'message' => 'Invalid webhook payload.'], 422);
    }

    try {
        $event = json_decode($rawPayload, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($event)) {
            throw new \RuntimeException('Webhook payload must be an object.');
        }
    } catch (\JsonException $e) {
        jsonResponse(['success' => false, 'message' => 'Invalid webhook JSON.'], 422);
    }

    if (!IntaSendReconciler::hasValidChallenge(
        (string) ($event['challenge'] ?? ''),
        (string) $platformConfig['intasend_webhook_challenge']
    )) {
        jsonResponse(['success' => false, 'message' => 'Invalid webhook challenge.'], 401);
    }

    try {
        $intasend = new IntaSendClient();
        $reconciler = new IntaSendReconciler($pdo, [$intasend, 'status']);
        $result = $reconciler->handleWebhook($event, $rawPayload);
    } catch (\Throwable $e) {
        error_log('[nexapos_platform] IntaSend webhook failed: ' . $e->getMessage());
        jsonResponse(['success' => false, 'message' => 'Webhook processing will be retried.'], 503);
    }

    jsonResponse(['success' => true, 'outcome' => $result['outcome']]);
}

// "Manual Till/Paybill": the shop's payment inbox (see PaymentInbox). The customer pays the shop's own M-Pesa till or
// paybill; the phone that gets Safaricom's "payment received" SMS passes it on here, and any till of the shop can check a
// code against what arrived. A code can be used on one sale only.

/** Answers with what the payment inbox refused, in the shape every client of this API expects. */
function paymentInboxRefused(PaymentInboxRefusal $refusal): void
{
    jsonResponse(array_merge(['success' => false, 'reason' => $refusal->reason, 'message' => $refusal->getMessage()], $refusal->details), $refusal->status);
}

/** The M-Pesa code in a request, in its stored form; 422 when it cannot be one. */
function paymentInboxCode($raw): string
{
    $code = MpesaSms::normalizeCode((string) $raw);
    if ($code === null) {
        jsonResponse(['success' => false, 'reason' => 'bad_code', 'message' => 'That does not look like an M-Pesa code. It is the 10 letters and numbers at the start of the message.'], 422);
    }
    return $code;
}

// A phone passing an SMS on. NOT a device of the shop: it proves itself with the key it was given when it was set up,
// sent in the body (never in the address, where it would end up in server logs). Only payments RECEIVED are kept.
if ($action === 'payment_inbox_ingest' && $method === 'POST') {
    $raw = (string) file_get_contents('php://input');
    if (strlen($raw) > 16384) {
        jsonResponse(['success' => false, 'reason' => 'too_long', 'message' => 'That is too long to be an SMS.'], 422);
    }
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        // An iPhone Shortcut may send a form instead of JSON.
        $body = $_POST;
    }
    // The field names are typed by hand on the phone, and an iPhone writes the first letter as a capital by itself: "Key",
    // "TEXT " and "key" all mean the same field.
    $named = [];
    foreach ($body as $name => $value) {
        $named[strtolower(trim((string) $name))] ??= $value;
    }
    $key = $named['key'] ?? '';
    $text = $named['text'] ?? '';
    // Who the SMS came from. Anything but text counts as not given (the message is still read, as before the check).
    $sender = $named['sender'] ?? null;
    $sender = is_string($sender) ? mb_substr($sender, 0, 200) : null;
    if (!is_string($key) || !is_string($text) || trim($text) === '') {
        jsonResponse(['success' => false, 'reason' => 'bad_request', 'message' => 'Send "key" (this phone\'s key) and "text" (the SMS).'], 422);
    }
    if (mb_strlen($text) > MpesaSms::MAX_LENGTH) {
        jsonResponse(['success' => false, 'reason' => 'too_long', 'message' => 'That is too long to be an SMS.'], 422);
    }
    try {
        $result = PaymentInbox::ingest($pdo, trim($key), $text, $sender);
    } catch (PaymentInboxRefusal $refusal) {
        paymentInboxRefused($refusal);
    }
    jsonResponse(['success' => true, 'recorded' => $result['recorded'], 'reason' => $result['reason']]);
}

// The shop's phones that pass messages on (never their keys).
if ($action === 'payment_inbox_sources' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    jsonResponse(['success' => true, 'phones' => PaymentInbox::sources($pdo, (int) $client['shop_id']), 'max_phones' => PaymentInbox::MAX_SOURCES]);
}

/**
 * Tells the shop's owner a till phone was added (security check 2026-12-30): to the addresses the owner has proved (see
 * PaymentInbox::ownerAddresses). Best effort - the phone is added whether or not an email goes out. How many were sent.
 */
function tillPhoneAddedEmail(PDO $pdo, array $platformConfig, int $shopId, string $shopName, array $source, string $byUser, string $fromDevice): int
{
    try {
        $addresses = PaymentInbox::ownerAddresses($pdo, $shopId);
        if ($addresses === []) {
            return 0;
        }
        $mail = PaymentInbox::addedEmail(PaymentInbox::shopName($pdo, $shopId, $shopName), $source, $byUser, $fromDevice,
            new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $mailer = SupportMailer::fromConfig($platformConfig);
        $sent = 0;
        foreach ($addresses as $to) {
            if ($mailer->send($to, $mail['subject'], $mail['body'])) {
                $sent++;
            }
        }
        return $sent;
    } catch (Throwable) {
        return 0;
    }
}

// Sets a phone up: answers with its key, once. Whoever holds a key can pass on a made-up message, so this needs the
// password of an administrator of the shop, checked here against the shop's own users - not just a device of the shop -
// and (security check 2026-12-30) the shop's MAIN device: every device holds the users' password hashes, so a cashier who
// guessed an administrator's PIN could otherwise add their own phone from any till. The owner is emailed.
if ($action === 'payment_inbox_add_source' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    refuseDuringTrial($pdo, $platformConfig, $client, 'payments');
    $body = requestBody();
    try {
        PaymentInbox::requireMainDevice($client);
        $admin = PaymentInbox::requireAdmin($pdo, (int) $client['shop_id'], (string) ($body['user_id'] ?? ''), (string) ($body['password'] ?? ''));
        $added = PaymentInbox::addSource($pdo, (int) $client['shop_id'], (int) $client['id'], (string) ($body['label'] ?? ''), $admin['username']);
    } catch (PaymentInboxRefusal $refusal) {
        paymentInboxRefused($refusal);
    }
    $emailed = tillPhoneAddedEmail($pdo, $platformConfig, (int) $client['shop_id'], (string) ($client['business_name'] ?? ''),
        $added['source'], $admin['username'], (string) ($client['device_label'] ?? ''));
    jsonResponse(['success' => true, 'key' => $added['key'], 'phone' => $added['source'], 'owner_emailed' => $emailed], 201);
}

if ($action === 'payment_inbox_remove_source' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    $body = requestBody();
    try {
        PaymentInbox::requireMainDevice($client);
        PaymentInbox::requireAdmin($pdo, (int) $client['shop_id'], (string) ($body['user_id'] ?? ''), (string) ($body['password'] ?? ''));
    } catch (PaymentInboxRefusal $refusal) {
        paymentInboxRefused($refusal);
    }
    if (!PaymentInbox::removeSource($pdo, (int) $client['shop_id'], (int) ($body['phone_id'] ?? 0))) {
        jsonResponse(['success' => false, 'reason' => 'not_found', 'message' => 'The shop has no such phone.'], 404);
    }
    jsonResponse(['success' => true, 'phones' => PaymentInbox::sources($pdo, (int) $client['shop_id'])]);
}

// What arrived and what was used lately, newest first.
if ($action === 'payment_inbox_list' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    $hours = (int) ($_GET['hours'] ?? 24);
    jsonResponse([
        'success' => true,
        'server_time' => gmdate('Y-m-d\TH:i:s\Z'),
        'phones' => count(PaymentInbox::sources($pdo, (int) $client['shop_id'])),
        'payments' => PaymentInbox::recent($pdo, (int) $client['shop_id'], $hours < 1 ? 24 : $hours),
    ]);
}

// One code: has its message arrived, for how much, and is it used?
if ($action === 'payment_inbox_check' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    $code = paymentInboxCode($_GET['code'] ?? '');
    $payment = PaymentInbox::find($pdo, (int) $client['shop_id'], $code);
    jsonResponse(['success' => true, 'code' => $code, 'found' => $payment !== null, 'payment' => $payment]);
}

// Uses a code on one sale (see PaymentInbox::claim).
if ($action === 'payment_inbox_claim' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    refuseDuringTrial($pdo, $platformConfig, $client, 'payments');
    $body = requestBody();
    $code = paymentInboxCode($body['code'] ?? '');
    $saleId = (string) ($body['sale_id'] ?? '');
    $saleNumber = trim((string) ($body['sale_number'] ?? ''));
    $amount = $body['amount_cents'] ?? null;
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $saleId) !== 1
        || $saleNumber === '' || mb_strlen($saleNumber) > 60 || !is_int($amount) || $amount <= 0) {
        jsonResponse(['success' => false, 'reason' => 'bad_request', 'message' => 'sale_id, sale_number and amount_cents (a whole number above 0) are required.'], 422);
    }
    try {
        $claimed = PaymentInbox::claim(
            $pdo, (int) $client['shop_id'], (int) $client['id'], $code, $saleId, $saleNumber, $amount,
            ($body['require_message'] ?? false) === true, ($body['accept_amount'] ?? false) === true
        );
    } catch (PaymentInboxRefusal $refusal) {
        paymentInboxRefused($refusal);
    }
    jsonResponse(['success' => true, 'confirmed' => $claimed['confirmed'], 'payment' => $claimed['payment']]);
}

// Archives a payment that arrived - it is no longer suggested at checkout on any till - or, with "archived": false, suggests
// it again. It stays in the list of payments received, and its code can still be typed. Any device of the shop may do it.
if ($action === 'payment_inbox_archive' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    $body = requestBody();
    $code = paymentInboxCode($body['code'] ?? '');
    $archived = ($body['archived'] ?? true) !== false;
    $payment = PaymentInbox::archive($pdo, (int) $client['shop_id'], (int) $client['id'], $code, $archived);
    if ($payment === null) {
        jsonResponse(['success' => false, 'reason' => 'not_found', 'message' => 'The shop has no M-Pesa payment with this code.'], 404);
    }
    jsonResponse(['success' => true, 'payment' => $payment]);
}

// Frees a code a sale had used (the sale was cancelled before it was finished).
if ($action === 'payment_inbox_release' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    $body = requestBody();
    $code = paymentInboxCode($body['code'] ?? '');
    jsonResponse(['success' => true, 'released' => PaymentInbox::release($pdo, (int) $client['shop_id'], $code, (string) ($body['sale_id'] ?? ''))]);
}

// The nexapos.cc shop (2026-12-19). Its orders live on the licence server: when a customer pays the owner's till or
// paybill, the owner's till phone passes Safaricom's message on to the owner's own shop's inbox here, and the licence
// server - with the admin secret, never a browser - reads it and uses a code on ONE website order, exactly as a till
// uses a code on one sale (so no till can use that payment again, and no order can use a till's).
if (str_starts_with($action, 'store_inbox_')) {
    requireAdmin($platformConfig);
    $body = $method === 'POST' ? requestBody() : [];
    $storeShopId = (int) ($method === 'POST' ? ($body['shop_id'] ?? 0) : ($_GET['shop_id'] ?? 0));
    if ($action === 'store_inbox_shops' && $method === 'GET') {
        jsonResponse(['success' => true, 'shops' => PaymentInbox::shopsWithPhones($pdo)]);
    }
    if ($storeShopId <= 0) {
        jsonResponse(['success' => false, 'reason' => 'bad_request', 'message' => 'shop_id is required.'], 422);
    }
    // The owner's till phones, set up from the shop admin page (the same keys a shop's administrator makes in the app).
    // A key is answered ONCE, when the phone is added; whoever holds it can pass messages on to that shop's inbox.
    if (in_array($action, ['store_inbox_phones', 'store_inbox_add_phone', 'store_inbox_remove_phone'], true)) {
        $shopName = $pdo->prepare('SELECT business_name FROM shops WHERE id = ?');
        $shopName->execute([$storeShopId]);
        $name = $shopName->fetchColumn();
        if ($name === false) {
            jsonResponse(['success' => false, 'reason' => 'not_found', 'message' => 'There is no shop number ' . $storeShopId . '.'], 404);
        }
        $shop = ['id' => $storeShopId, 'name' => (string) ($name ?? '')];
        if ($action === 'store_inbox_phones' && $method === 'GET') {
            jsonResponse(['success' => true, 'shop' => $shop, 'phones' => PaymentInbox::sources($pdo, $storeShopId), 'max_phones' => PaymentInbox::MAX_SOURCES]);
        }
        if ($action === 'store_inbox_add_phone' && $method === 'POST') {
            try {
                $added = PaymentInbox::addSource($pdo, $storeShopId, null, (string) ($body['label'] ?? ''), 'NexaPOS shop admin');
            } catch (PaymentInboxRefusal $refusal) {
                paymentInboxRefused($refusal);
            }
            $emailed = tillPhoneAddedEmail($pdo, $platformConfig, $storeShopId, $shop['name'], $added['source'], 'NexaPOS shop admin', '');
            jsonResponse(['success' => true, 'shop' => $shop, 'key' => $added['key'], 'phone' => $added['source'], 'owner_emailed' => $emailed], 201);
        }
        if ($action === 'store_inbox_remove_phone' && $method === 'POST') {
            if (!PaymentInbox::removeSource($pdo, $storeShopId, (int) ($body['phone_id'] ?? 0))) {
                jsonResponse(['success' => false, 'reason' => 'not_found', 'message' => 'The shop has no such phone.'], 404);
            }
            jsonResponse(['success' => true, 'shop' => $shop, 'phones' => PaymentInbox::sources($pdo, $storeShopId)]);
        }
    }
    if ($action === 'store_inbox_payments' && $method === 'GET') {
        $since = (string) ($_GET['since'] ?? '');
        $oldest = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $since) !== 1 || $since < $oldest) {
            $since = $oldest;
        }
        jsonResponse(['success' => true, 'server_time' => gmdate('Y-m-d H:i:s'), 'payments' => PaymentInbox::unclaimedSince($pdo, $storeShopId, $since)]);
    }
    if ($action === 'store_inbox_find' && $method === 'GET') {
        $code = paymentInboxCode($_GET['code'] ?? '');
        jsonResponse(['success' => true, 'code' => $code, 'payment' => PaymentInbox::find($pdo, $storeShopId, $code)]);
    }
    if ($action === 'store_inbox_claim' && $method === 'POST') {
        $code = paymentInboxCode($body['code'] ?? '');
        $orderNumber = (string) ($body['order_number'] ?? '');
        $amount = $body['amount_cents'] ?? null;
        if (preg_match('/^NX\d{6}-[A-Z0-9]{4}$/', $orderNumber) !== 1 || !is_int($amount) || $amount <= 0) {
            jsonResponse(['success' => false, 'reason' => 'bad_request', 'message' => 'order_number and amount_cents (a whole number above 0) are required.'], 422);
        }
        try {
            // the message must be there (never a code on the customer's word); the licence server judges the amount
            $claimed = PaymentInbox::claim($pdo, $storeShopId, null, $code, PaymentInbox::websiteOrderSaleId($orderNumber), 'Website order ' . $orderNumber, $amount, true, true);
        } catch (PaymentInboxRefusal $refusal) {
            paymentInboxRefused($refusal);
        }
        jsonResponse(['success' => true, 'payment' => $claimed['payment']]);
    }
    jsonResponse(['success' => false, 'message' => 'Unknown action.'], 404);
}

// Customer support tickets. Every action is authenticated and shop-scoped:
 // devices in one shop may collaborate on the same ticket thread, but can
 // never enumerate or address another shop's ticket id.
if (in_array($action, ['support_attachment', 'admin_support_attachment'], true) && $method === 'GET') {
    $shopId = null;
    if ($action === 'admin_support_attachment') {
        requireAdmin($platformConfig);
    } else {
        $client = Auth::requireClient($pdo);
        $shopId = (int) $client['shop_id'];
    }
    $query = $pdo->prepare('SELECT a.mime_type, a.image_data FROM support_attachments a JOIN support_tickets t ON t.id = a.ticket_id WHERE a.id = ?' . ($shopId === null ? '' : ' AND t.shop_id = ?'));
    $query->execute($shopId === null ? [(int) ($_GET['id'] ?? 0)] : [(int) ($_GET['id'] ?? 0), $shopId]);
    $image = $query->fetch(PDO::FETCH_ASSOC);
    if (!$image) jsonResponse(['success' => false, 'message' => 'Photo not found.'], 404);
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: ' . $image['mime_type']);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header("Content-Security-Policy: default-src 'none'");
    echo $image['image_data'];
    exit;
}

if ($action === 'support_list' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    $stmt = $pdo->prepare(
        "SELECT id, subject, customer_email, status, created_at, updated_at,
                (SELECT MAX(id) FROM support_messages WHERE ticket_id = support_tickets.id AND sender = 'support') AS last_support_message_id
         FROM support_tickets WHERE shop_id = ? ORDER BY updated_at DESC, id DESC LIMIT 100"
    );
    $stmt->execute([(int) $client['shop_id']]);
    jsonResponse(['success' => true, 'tickets' => array_map('normalizeSupportTicket', $stmt->fetchAll(PDO::FETCH_ASSOC))]);
}

if ($action === 'support_open' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    $body = requestBody();
    $subject = trim((string) ($body['subject'] ?? ''));
    $message = trim((string) ($body['message'] ?? ''));
    $images = supportImages($body);
    $given = trim((string) ($body['email'] ?? ''));
    if (mb_strlen($subject) < 3 || mb_strlen($subject) > 160) {
        jsonResponse(['success' => false, 'message' => 'Subject must be between 3 and 160 characters.'], 422);
    }
    if (($message === '' && !$images) || mb_strlen($message) > 8000) {
        jsonResponse(['success' => false, 'message' => 'Describe the issue in 1 to 8000 characters.'], 422);
    }
    // An email address is required: every reply support writes is also emailed there. An older app
    // that leaves the field blank is served by the address its shop gave on an earlier ticket.
    if ($given !== '') {
        $email = supportValidEmail($given);
        if ($email === null) {
            jsonResponse(['success' => false, 'message' => 'Enter a valid email address.'], 422);
        }
    } else {
        $email = supportCustomerEmail($pdo, ['shop_id' => $client['shop_id']]);
        if ($email === null) {
            jsonResponse(['success' => false, 'message' => 'An email address is required so we can send you a copy of every reply.'], 422);
        }
    }
    $pdo->beginTransaction();
    try {
        $ticket = $pdo->prepare(
            "INSERT INTO support_tickets (shop_id, opened_by_client_id, subject, customer_email, status)
             VALUES (?, ?, ?, ?, 'open')"
        );
        $ticket->execute([(int) $client['shop_id'], (int) $client['id'], $subject, $email ?: null]);
        $ticketId = (int) $pdo->lastInsertId();
        $msg = $pdo->prepare(
            "INSERT INTO support_messages (ticket_id, client_id, sender, body)
             VALUES (?, ?, 'customer', ?)"
        );
        $msg->execute([$ticketId, (int) $client['id'], $message]);
        SupportAttachments::save($pdo, $ticketId, (int) $pdo->lastInsertId(), $images);
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof InvalidArgumentException) jsonResponse(['success' => false, 'message' => $e->getMessage()], 422);
        throw $e;
    }
    SupportNotifier::fromConfig($platformConfig)->ticketOpened([
        'ticketId' => $ticketId,
        'subject' => $subject,
        'shopName' => (string) ($client['business_name'] ?? ''),
        'shopId' => (int) $client['shop_id'],
        'deviceId' => (string) ($client['device_id'] ?? ''),
        'deviceLabel' => (string) ($client['device_label'] ?? ''),
        'customerEmail' => $email !== '' ? $email : null,
        'message' => $message,
        'photoCount' => count($images),
    ]);
    jsonResponse(['success' => true, 'ticket_id' => $ticketId], 201);
}

if ($action === 'support_thread' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    $ticketId = (int) ($_GET['ticket_id'] ?? 0);
    $ticket = supportTicketForShop($pdo, $ticketId, (int) $client['shop_id']);
    if ($ticket === null) {
        jsonResponse(['success' => false, 'message' => 'Support ticket not found.'], 404);
    }
    jsonResponse([
        'success' => true,
        'ticket' => $ticket,
        'messages' => supportThreadMessages($pdo, $ticketId, false),
    ]);
}

// A receipt is sent only by the shop's open conversation screen after it has
// rendered the messages. Listing tickets and background notifications never
// mark an admin reply as read. The shop-scoped auth prevents one shop from
// acknowledging another shop's messages.
if ($action === 'support_mark_read' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    $body = requestBody();
    $ticketId = (int) ($body['ticket_id'] ?? 0);
    $throughId = (int) ($body['through_message_id'] ?? 0);
    if (supportTicketForShop($pdo, $ticketId, (int) $client['shop_id']) === null) {
        jsonResponse(['success' => false, 'message' => 'Support ticket not found.'], 404);
    }
    if ($throughId <= 0) {
        jsonResponse(['success' => false, 'message' => 'Choose a support message to mark as read.'], 422);
    }
    $found = $pdo->prepare("SELECT id FROM support_messages WHERE id = ? AND ticket_id = ? AND sender = 'support'");
    $found->execute([$throughId, $ticketId]);
    if ($found->fetchColumn() === false) {
        jsonResponse(['success' => false, 'message' => 'Support message not found.'], 404);
    }
    $marked = 0;
    supportWrite($pdo, function () use ($pdo, $ticketId, $throughId, &$marked) {
        $update = $pdo->prepare(
            "UPDATE support_messages SET read_at = UTC_TIMESTAMP()
             WHERE ticket_id = ? AND sender = 'support' AND id <= ? AND read_at IS NULL"
        );
        $update->execute([$ticketId, $throughId]);
        $marked = $update->rowCount();
    });
    jsonResponse(['success' => true, 'marked' => $marked]);
}

if ($action === 'support_reply' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    $body = requestBody();
    $ticketId = (int) ($body['ticket_id'] ?? 0);
    $message = trim((string) ($body['message'] ?? ''));
    $images = supportImages($body);
    $ticket = supportTicketForShop($pdo, $ticketId, (int) $client['shop_id']);
    if ($ticket === null) {
        jsonResponse(['success' => false, 'message' => 'Support ticket not found.'], 404);
    }
    if (($message === '' && !$images) || mb_strlen($message) > 8000) {
        jsonResponse(['success' => false, 'message' => 'Message must be between 1 and 8000 characters.'], 422);
    }
    $replyTo = supportReplyTarget($pdo, $ticketId, $body['reply_to_id'] ?? null);
    $messageId = 0;
    supportWrite($pdo, function () use ($pdo, $ticketId, $message, $images, $client, $replyTo, &$messageId) {
    $stmt = $pdo->prepare(
        "INSERT INTO support_messages (ticket_id, client_id, sender, body, reply_to_id)
         VALUES (?, ?, 'customer', ?, ?)"
    );
    $stmt->execute([$ticketId, (int) $client['id'], $message, $replyTo]);
    $messageId = (int) $pdo->lastInsertId();
    SupportAttachments::save($pdo, $ticketId, $messageId, $images);
    $pdo->prepare("UPDATE support_tickets SET status = 'open', updated_at = UTC_TIMESTAMP() WHERE id = ?")
        ->execute([$ticketId]);
    });
    SupportNotifier::fromConfig($platformConfig)->customerReplied([
        'ticketId' => $ticketId,
        'subject' => (string) $ticket['subject'],
        'shopName' => (string) ($client['business_name'] ?? ''),
        'shopId' => (int) $client['shop_id'],
        'deviceId' => (string) ($client['device_id'] ?? ''),
        'deviceLabel' => (string) ($client['device_label'] ?? ''),
        'customerEmail' => supportCustomerEmail($pdo, $ticket),
        'message' => $message,
        'photoCount' => count($images),
    ], $messageId);
    jsonResponse(['success' => true, 'message_id' => $messageId]);
}

// A reaction on a message of the shop's own ticket: ?action=support_react with
// {ticket_id, message_id, emoji} - an empty or missing emoji takes the shop's reaction off.
if ($action === 'support_react' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    $body = requestBody();
    $ticketId = (int) ($body['ticket_id'] ?? 0);
    if (supportTicketForShop($pdo, $ticketId, (int) $client['shop_id']) === null) {
        jsonResponse(['success' => false, 'message' => 'Support ticket not found.'], 404);
    }
    supportSetReaction($pdo, $ticketId, (int) ($body['message_id'] ?? 0), 'customer', supportCanonicalReaction($body['emoji'] ?? null));
    jsonResponse(['success' => true]);
}

if ($action === 'support_close' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    $ticketId = (int) (requestBody()['ticket_id'] ?? 0);
    if (supportTicketForShop($pdo, $ticketId, (int) $client['shop_id']) === null) {
        jsonResponse(['success' => false, 'message' => 'Support ticket not found.'], 404);
    }
    $pdo->prepare("UPDATE support_tickets SET status = 'closed', updated_at = UTC_TIMESTAMP() WHERE id = ?")
        ->execute([$ticketId]);
    jsonResponse(['success' => true]);
}

// Support chat on the public website (nexapos.cc). A visitor has no shop and no device, so
// instead of a device key they hold a secret that only that browser knows: ?action=web_chat_start
// hands it out once, and every later call sends it in X-Chat-Token. The ticket lives in the same
// tables as an app ticket (channel 'website', no shop), so the vendor answers it from the same
// dashboard, and every reply is emailed to the address the visitor had to give. Anyone on the
// internet can call these, so each one is limited per network address, per email address and
// overall, and nothing here ever emails an address the visitor did not type in.
const WEB_CHAT_MAX_MESSAGE = 2000;

/** The visitor's message text: no control characters except line breaks and tabs. */
function webChatText($raw): string
{
    return trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', (string) $raw));
}

if ($action === 'web_chat_start' && $method === 'POST') {
    $body = requestBody();
    // A hidden field no person ever sees: only a bot fills it in. It is answered like a success
    // (so the bot moves on) but nothing is stored or sent.
    if (trim((string) ($body['website'] ?? '')) !== '') {
        jsonResponse(['success' => true, 'ticket_id' => 0, 'token' => bin2hex(random_bytes(32))], 201);
    }
    $name = webChatLine($body['name'] ?? '', 80);
    $email = supportValidEmail($body['email'] ?? '');
    $message = webChatText($body['message'] ?? '');
    if ($email === null) {
        jsonResponse(['success' => false, 'message' => 'Enter your email address - we send a copy of every reply there.'], 422);
    }
    $photoCount = is_array($body['attachments'] ?? null) ? count($body['attachments']) : 0;
    if (mb_strlen($message) > WEB_CHAT_MAX_MESSAGE || (mb_strlen($message) < 2 && $photoCount === 0)) {
        jsonResponse(['success' => false, 'message' => 'Write your message in 2 to ' . WEB_CHAT_MAX_MESSAGE . ' characters.'], 422);
    }
    $ipHash = webChatSourceHash($platformConfig);
    $tooMany ='Too many chats were started just now. Please try again in a little while, or message us on WhatsApp.';
    webChatLimit(
        $pdo,
        "SELECT COUNT(*) FROM support_messages m
         WHERE m.source_ip_hash = ? AND m.created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)
           AND m.id = (SELECT MIN(earliest.id) FROM support_messages earliest WHERE earliest.ticket_id = m.ticket_id)",
        [$ipHash], 4, $tooMany
    );
    webChatLimit(
        $pdo,
        "SELECT COUNT(*) FROM support_tickets WHERE channel = 'website' AND customer_email = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)",
        [$email], 3, $tooMany
    );
    webChatLimit(
        $pdo,
        'SELECT COUNT(*) FROM support_messages WHERE source_ip_hash IS NOT NULL AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)',
        [], 400, 'Chat is very busy right now. Please try again in a little while, or message us on WhatsApp.'
    );
    webChatPhotoLimit($pdo, $ipHash, $photoCount);
    $images = supportImages($body);

    $line = webChatLine($message, 200);
    $subject = mb_strlen($line) >= 3 ? (mb_strlen($line) > 60 ? rtrim(mb_substr($line, 0, 59)) . '…' : $line) : ($images ? 'Website chat (photo)' : 'Website chat');
    $token = bin2hex(random_bytes(32));
    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            "INSERT INTO support_tickets (shop_id, opened_by_client_id, subject, customer_email, status, channel, visitor_name, visitor_token_hash)
             VALUES (NULL, NULL, ?, ?, 'open', 'website', ?, ?)"
        )->execute([$subject, $email, $name !== '' ? $name : null, hash('sha256', $token)]);
        $ticketId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO support_messages (ticket_id, client_id, sender, body, source_ip_hash) VALUES (?, NULL, 'customer', ?, ?)")
            ->execute([$ticketId, $message, $ipHash]);
        SupportAttachments::save($pdo, $ticketId, (int) $pdo->lastInsertId(), $images);
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof InvalidArgumentException) jsonResponse(['success' => false, 'message' => $e->getMessage()], 422);
        throw $e;
    }
    SupportNotifier::fromConfig($platformConfig)->ticketOpened([
        'ticketId' => $ticketId,
        'subject' => $subject,
        'shopName' => '',
        'shopId' => 0,
        'deviceId' => '',
        'deviceLabel' => '',
        'customerEmail' => $email,
        'message' => $message,
        'photoCount' => count($images),
        'channel' => 'website',
        'visitorName' => $name,
    ]);
    jsonResponse(['success' => true, 'ticket_id' => $ticketId, 'token' => $token], 201);
}

if ($action === 'web_chat_thread' && $method === 'GET') {
    $ticketId = (int) ($_GET['ticket_id'] ?? 0);
    $ticket = webChatTicket($pdo, $ticketId, trim(headerValue('X-Chat-Token')));
    if ($ticket === null) {
        jsonResponse(['success' => false, 'message' => 'Chat not found.'], 404);
    }
    // The widget asks for this only while the conversation is on screen: that is what "read" means.
    if (($_GET['mark_read'] ?? '') === '1') {
        $pdo->prepare("UPDATE support_messages SET read_at = UTC_TIMESTAMP() WHERE ticket_id = ? AND sender = 'support' AND read_at IS NULL")
            ->execute([$ticketId]);
    }
    unset($ticket['customer_email']);
    jsonResponse(['success' => true, 'ticket' => $ticket, 'messages' => supportThreadMessages($pdo, $ticketId, false)]);
}

if ($action === 'web_chat_send' && $method === 'POST') {
    $body = requestBody();
    $ticketId = (int) ($body['ticket_id'] ?? 0);
    $ticket = webChatTicket($pdo, $ticketId, trim(headerValue('X-Chat-Token')));
    if ($ticket === null) {
        jsonResponse(['success' => false, 'message' => 'Chat not found.'], 404);
    }
    $message = webChatText($body['message'] ?? '');
    $photoCount = is_array($body['attachments'] ?? null) ? count($body['attachments']) : 0;
    if (($message === '' && $photoCount === 0) || mb_strlen($message) > WEB_CHAT_MAX_MESSAGE) {
        jsonResponse(['success' => false, 'message' => 'Write your message in 1 to ' . WEB_CHAT_MAX_MESSAGE . ' characters.'], 422);
    }
    $ipHash = webChatSourceHash($platformConfig);
    webChatLimit(
        $pdo,
        'SELECT COUNT(*) FROM support_messages WHERE source_ip_hash = ? AND created_at > DATE_SUB(NOW(), INTERVAL 10 MINUTE)',
        [$ipHash], 30, 'You are sending messages very quickly. Please wait a moment.'
    );
    webChatLimit(
        $pdo,
        "SELECT COUNT(*) FROM support_messages WHERE ticket_id = ? AND sender = 'customer'",
        [$ticketId], 200, 'This chat has reached its message limit. Please start a new chat.'
    );
    webChatLimit(
        $pdo,
        'SELECT COUNT(*) FROM support_messages WHERE source_ip_hash IS NOT NULL AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)',
        [], 400, 'Chat is very busy right now. Please try again in a little while, or message us on WhatsApp.'
    );
    webChatPhotoLimit($pdo, $ipHash, $photoCount);
    $images = supportImages($body);
    $replyTo = supportReplyTarget($pdo, $ticketId, $body['reply_to_id'] ?? null);
    $messageId = 0;
    supportWrite($pdo, function () use ($pdo, $ticketId, $message, $images, $replyTo, $ipHash, &$messageId) {
        $pdo->prepare("INSERT INTO support_messages (ticket_id, client_id, sender, body, reply_to_id, source_ip_hash) VALUES (?, NULL, 'customer', ?, ?, ?)")
            ->execute([$ticketId, $message, $replyTo, $ipHash]);
        $messageId = (int) $pdo->lastInsertId();
        SupportAttachments::save($pdo, $ticketId, $messageId, $images);
        $pdo->prepare("UPDATE support_tickets SET status = 'open', updated_at = UTC_TIMESTAMP() WHERE id = ?")->execute([$ticketId]);
    });
    SupportNotifier::fromConfig($platformConfig)->customerReplied([
        'ticketId' => $ticketId,
        'subject' => (string) $ticket['subject'],
        'shopName' => '',
        'shopId' => 0,
        'deviceId' => '',
        'deviceLabel' => '',
        'customerEmail' => (string) $ticket['customer_email'],
        'message' => $message,
        'photoCount' => count($images),
        'channel' => 'website',
        'visitorName' => (string) ($ticket['visitor_name'] ?? ''),
    ], $messageId);
    jsonResponse(['success' => true, 'message_id' => $messageId]);
}

// A photo support attached to a reply in the visitor's own chat. The browser fetches it with its
// secret in the header (a plain <img> cannot send one) and shows it from the bytes.
if ($action === 'web_chat_attachment' && $method === 'GET') {
    $ticketId = (int) ($_GET['ticket_id'] ?? 0);
    if (webChatTicket($pdo, $ticketId, trim(headerValue('X-Chat-Token'))) === null) {
        jsonResponse(['success' => false, 'message' => 'Chat not found.'], 404);
    }
    $query = $pdo->prepare('SELECT mime_type, image_data FROM support_attachments WHERE id = ? AND ticket_id = ?');
    $query->execute([(int) ($_GET['id'] ?? 0), $ticketId]);
    $image = $query->fetch(PDO::FETCH_ASSOC);
    if (!$image) jsonResponse(['success' => false, 'message' => 'Photo not found.'], 404);
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: ' . $image['mime_type']);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header("Content-Security-Policy: default-src 'none'");
    echo $image['image_data'];
    exit;
}

// The vendor's side of support - every action above is shop-scoped (a
// device can only ever see its own shop's tickets); these are
// requireAdmin-gated instead, so the vendor can see and answer every
// shop's tickets from one place (nexapos_license's dashboard.html).
if ($action === 'admin_list_support_tickets' && $method === 'GET') {
    requireAdmin($platformConfig);
    $stmt = $pdo->query(
        "SELECT support_tickets.id, support_tickets.shop_id, shops.business_name,
                support_tickets.subject, support_tickets.customer_email, support_tickets.status,
                support_tickets.channel, support_tickets.visitor_name,
                support_tickets.created_at, support_tickets.updated_at,
                 (SELECT COUNT(*) FROM support_messages WHERE support_messages.ticket_id = support_tickets.id) AS message_count,
                 (SELECT COUNT(*) FROM support_attachments WHERE support_attachments.ticket_id = support_tickets.id) AS attachment_count
         FROM support_tickets
         LEFT JOIN shops ON shops.id = support_tickets.shop_id
         ORDER BY FIELD(support_tickets.status, 'open', 'pending', 'closed'), support_tickets.updated_at DESC
         LIMIT 500"
    );
    jsonResponse(['success' => true, 'tickets' => array_map('normalizeSupportTicket', $stmt->fetchAll(PDO::FETCH_ASSOC))]);
}

if ($action === 'admin_support_thread' && $method === 'GET') {
    requireAdmin($platformConfig);
    $ticketId = (int) ($_GET['ticket_id'] ?? 0);
    $stmt = $pdo->prepare(
        'SELECT support_tickets.id, support_tickets.shop_id, shops.business_name,
                support_tickets.subject, support_tickets.customer_email, support_tickets.status,
                support_tickets.channel, support_tickets.visitor_name,
                support_tickets.created_at, support_tickets.updated_at,
                opener.device_id AS opened_by_device_id, opener.device_label AS opened_by_device_label
         FROM support_tickets LEFT JOIN shops ON shops.id = support_tickets.shop_id
         LEFT JOIN clients opener ON opener.id = support_tickets.opened_by_client_id
         WHERE support_tickets.id = ?'
    );
    $stmt->execute([$ticketId]);
    $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($ticket === false) {
        jsonResponse(['success' => false, 'message' => 'Support ticket not found.'], 404);
    }
    jsonResponse([
        'success' => true,
        'ticket' => normalizeSupportTicket($ticket),
        'messages' => supportThreadMessages($pdo, $ticketId, true),
    ]);
}

/**
 * The vendor's reply. Marks the ticket 'pending' (waiting on the
 * customer now) - the mirror of what the customer's own support_reply
 * does to 'open' (waiting on us) - so admin_list_support_tickets' default
 * ordering always puts tickets that actually need the vendor's attention
 * first. client_id is NULL: this message did not come from any
 * device/client row, so there is nothing real to attribute it to.
 */
if ($action === 'admin_support_reply' && $method === 'POST') {
    requireAdmin($platformConfig);
    $body = requestBody();
    $ticketId = (int) ($body['ticket_id'] ?? 0);
    $message = trim((string) ($body['message'] ?? ''));
    $images = supportImages($body);
    $exists = $pdo->prepare(
        'SELECT support_tickets.subject, support_tickets.customer_email, support_tickets.shop_id, support_tickets.channel,
                support_tickets.visitor_name, shops.business_name
         FROM support_tickets LEFT JOIN shops ON shops.id = support_tickets.shop_id WHERE support_tickets.id = ?'
    );
    $exists->execute([$ticketId]);
    $recipient = $exists->fetch(PDO::FETCH_ASSOC);
    if ($recipient === false) {
        jsonResponse(['success' => false, 'message' => 'Support ticket not found.'], 404);
    }
    if (($message === '' && !$images) || mb_strlen($message) > 8000) {
        jsonResponse(['success' => false, 'message' => 'Message must be between 1 and 8000 characters.'], 422);
    }
    $replyTo = supportReplyTarget($pdo, $ticketId, $body['reply_to_id'] ?? null);
    $messageId = 0;
    supportWrite($pdo, function () use ($pdo, $ticketId, $message, $images, $replyTo, &$messageId) {
    $stmt = $pdo->prepare(
        "INSERT INTO support_messages (ticket_id, client_id, sender, body, reply_to_id)
         VALUES (?, NULL, 'support', ?, ?)"
    );
    $stmt->execute([$ticketId, $message, $replyTo]);
    $messageId = (int) $pdo->lastInsertId();
    SupportAttachments::save($pdo, $ticketId, $messageId, $images);
    $pdo->prepare("UPDATE support_tickets SET status = 'pending', updated_at = UTC_TIMESTAMP() WHERE id = ?")
        ->execute([$ticketId]);
    });
    $emailed = SupportNotifier::fromConfig($platformConfig)->supportReplied([
        'ticketId' => $ticketId,
        'subject' => (string) $recipient['subject'],
        'shopName' => (string) ($recipient['business_name'] ?? ''),
        'shopId' => (int) $recipient['shop_id'],
        'deviceId' => '',
        'deviceLabel' => '',
        // Every reply is copied to the client's email, whichever way they wrote in.
        'customerEmail' => supportCustomerEmail($pdo, $recipient),
        'message' => $message,
        'photoCount' => count($images),
        'channel' => (string) $recipient['channel'],
        'visitorName' => (string) ($recipient['visitor_name'] ?? ''),
    ], $messageId);
    jsonResponse(['success' => true, 'message_id' => $messageId, 'emailed' => $emailed]);
}

// The vendor's reaction to a message (see support_react).
if ($action === 'admin_support_react' && $method === 'POST') {
    requireAdmin($platformConfig);
    $body = requestBody();
    $ticketId = (int) ($body['ticket_id'] ?? 0);
    $exists = $pdo->prepare('SELECT id FROM support_tickets WHERE id = ?');
    $exists->execute([$ticketId]);
    if ($exists->fetchColumn() === false) {
        jsonResponse(['success' => false, 'message' => 'Support ticket not found.'], 404);
    }
    supportSetReaction($pdo, $ticketId, (int) ($body['message_id'] ?? 0), 'support', supportCanonicalReaction($body['emoji'] ?? null));
    jsonResponse(['success' => true]);
}

/**
 * Lets the vendor mark a ticket resolved, with or without a final reply
 * of its own - otherwise every ticket ever opened stays 'open' or
 * 'pending' forever, with no way to say "done" the way support_reply's
 * 'open' and admin_support_reply's 'pending' already can for each other.
 */
if ($action === 'admin_close_support_ticket' && $method === 'POST') {
    requireAdmin($platformConfig);
    $body = requestBody();
    $ticketId = (int) ($body['ticket_id'] ?? 0);
    $update = $pdo->prepare("UPDATE support_tickets SET status = 'closed', updated_at = UTC_TIMESTAMP() WHERE id = ?");
    $update->execute([$ticketId]);
    if ($update->rowCount() !== 1) {
        jsonResponse(['success' => false, 'message' => 'Support ticket not found.'], 404);
    }
    jsonResponse(['success' => true]);
}

// Render's health check hits this - deliberately goes through
// Database::connection() above rather than skipping it, so a deploy
// only reports healthy once the DB is actually reachable, not just PHP.
if ($action === 'health' && $method === 'GET') {
    // (security check 2026-12-30) No database host any more: there is one database (localhost on NameCrane) since the
    // Aiven standby went, and a health answer tells strangers nothing about the set-up.
    jsonResponse(['success' => true, 'service' => 'nexapos_platform']);
}

/**
 * Admin action - every device across every shop, for the vendor-wide
 * device dashboard. Unlike list_devices (owner-only, one shop's own
 * peers), this deliberately crosses shop boundaries, so it's gated by
 * admin_secret rather than a device's own Bearer token - there is no
 * per-shop "owner" concept that should ever see other shops' devices.
 */
if ($action === 'list_all_devices' && $method === 'GET') {
    $platformConfig = require __DIR__ . '/../config/platform.php';
    requireAdmin($platformConfig);

    $stmt = $pdo->query('
        SELECT clients.id, clients.device_id, clients.device_label, clients.shop_id,
               clients.is_owner, clients.status, clients.last_seen_at, clients.created_at,
               shops.business_name
        FROM clients
        JOIN shops ON shops.id = clients.shop_id
        ORDER BY clients.shop_id, clients.id
    ');
    jsonResponse(['success' => true, 'devices' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($action === 'run_maintenance' && $method === 'POST') {
    requireAdmin($platformConfig);
    $deleted = (new MaintenanceService($pdo, $platformConfig))->run();
    jsonResponse(['success' => true, 'deleted' => $deleted]);
}

/**
 * Admin action - the dashboard's "Delete" button. Same effect as the
 * existing owner-only revoke_device (status -> 'disabled', which
 * Auth::requireClient already enforces everywhere), not a real SQL
 * DELETE - clients.id is referenced by transactions.client_id via a
 * foreign key, so a hard delete would either fail outright for any
 * device that ever took a real payment or orphan its transaction
 * history, and would strand a shop with no owner at all if the
 * deleted device happened to be the founding one. Unlike
 * revoke_device, not scoped to the caller's own shop (there is no
 * "caller's own shop" for an admin_secret-authenticated request) and
 * has no self-revoke guard (an admin isn't authenticating as a
 * device), so it can target any device in any shop.
 */
/**
 * Retires a shop's LAN key once a device leaves it (revoked, or moved to another shop). Every device of a shop
 * encrypts its LAN sync with the one shop key (see lan_sync_credentials), so a removed till - a lost phone, a
 * former employee's PC - would otherwise keep reading and writing the shop's data over the shop's Wi-Fi for good.
 * The next device to ask lan_sync_credentials makes a new key; every device still in the shop asks at least every
 * two minutes while it is online. A till that only ever reaches the shop over the LAN needs to be online once.
 */
function retireShopLanKey(PDO $pdo, int $shopId): void
{
    if ($shopId > 0) {
        $pdo->prepare('UPDATE shops SET lan_sync_secret = NULL WHERE id = ?')->execute([$shopId]);
    }
}

/** The shop a device (by its clients.id) belongs to, or 0. */
function shopOfClient(PDO $pdo, int $clientId): int
{
    $stmt = $pdo->prepare('SELECT shop_id FROM clients WHERE id = ?');
    $stmt->execute([$clientId]);
    return (int) $stmt->fetchColumn();
}

if ($action === 'admin_revoke_device' && $method === 'POST') {
    $platformConfig = require __DIR__ . '/../config/platform.php';
    requireAdmin($platformConfig);

    $body = requestBody();
    $clientId = (int) ($body['client_id'] ?? 0);
    if ($clientId <= 0) {
        jsonResponse(['success' => false, 'message' => 'client_id is required.'], 422);
    }
    $update = $pdo->prepare("UPDATE clients SET status = 'disabled' WHERE id = ? AND status != 'disabled'");
    $update->execute([$clientId]);
    if ($update->rowCount() !== 1) {
        jsonResponse(['success' => false, 'message' => 'Device not found, or already disabled.'], 404);
    }
    retireShopLanKey($pdo, shopOfClient($pdo, $clientId));
    jsonResponse(['success' => true]);
}

/**
 * Same effect as admin_revoke_device, keyed by device_id instead of this
 * service's own client_id - lets nexapos_license's revoke action cut off
 * a device's platform/sync access when its license gets revoked,
 * without first needing a round trip to look up its client_id. Not a
 * general public action - still requireAdmin-gated, same as
 * admin_revoke_device, since a caller that doesn't hold the shared
 * admin secret has no business disabling any device this way.
 */
if ($action === 'admin_revoke_device_by_device_id' && $method === 'POST') {
    $platformConfig = require __DIR__ . '/../config/platform.php';
    requireAdmin($platformConfig);

    $body = requestBody();
    $deviceId = trim((string) ($body['device_id'] ?? ''));
    if ($deviceId === '') {
        jsonResponse(['success' => false, 'message' => 'device_id is required.'], 422);
    }
    $update = $pdo->prepare("UPDATE clients SET status = 'disabled' WHERE device_id = ? AND status != 'disabled'");
    $update->execute([$deviceId]);
    if ($update->rowCount() !== 1) {
        jsonResponse(['success' => false, 'message' => 'Device not found, not registered for sync, or already disabled.'], 404);
    }
    // The revoked license belonged to the shop's main device: tell the shop's other
    // devices (they read it from client_status) rather than leave them counting.
    $pdo->prepare("
        UPDATE shops SET license_state = 'revoked', license_valid_until = NULL, license_checked_at = ?
        WHERE id = (SELECT shop_id FROM (SELECT shop_id FROM clients WHERE device_id = ? AND is_owner = 1) AS owner_shop)
    ")->execute([(int) floor(microtime(true) * 1000), $deviceId]);
    $revokedShop = $pdo->prepare('SELECT shop_id FROM clients WHERE device_id = ?');
    $revokedShop->execute([$deviceId]);
    retireShopLanKey($pdo, (int) $revokedShop->fetchColumn());
    jsonResponse(['success' => true]);
}

/**
 * Inverse of admin_revoke_device_by_device_id - lets nexapos_license's
 * unrevoke action give a device its platform/sync access back once its
 * license has been reinstated (a revoke by mistake, or a dispute that got
 * resolved). Only ever touches a device that is currently 'disabled', and
 * puts it back to 'active' - the state a normal, in-good-standing device is
 * in - so this can never disturb a device that was never revoked. Same
 * requireAdmin gate as the revoke it undoes: nothing that lacks the shared
 * admin secret has any business re-enabling a disabled device.
 */
if ($action === 'admin_restore_device_by_device_id' && $method === 'POST') {
    $platformConfig = require __DIR__ . '/../config/platform.php';
    requireAdmin($platformConfig);

    $body = requestBody();
    $deviceId = trim((string) ($body['device_id'] ?? ''));
    if ($deviceId === '') {
        jsonResponse(['success' => false, 'message' => 'device_id is required.'], 422);
    }
    $update = $pdo->prepare("UPDATE clients SET status = 'active' WHERE device_id = ? AND status = 'disabled'");
    $update->execute([$deviceId]);
    if ($update->rowCount() !== 1) {
        jsonResponse(['success' => false, 'message' => 'Device not found, not registered for sync, or not disabled.'], 404);
    }
    // No longer revoked: forget the shop's "revoked" mark. The main device reports the
    // license's real state itself the next time it checks with the license server.
    $pdo->prepare("
        UPDATE shops SET license_state = NULL, license_valid_until = NULL, license_checked_at = NULL
        WHERE license_state = 'revoked'
          AND id = (SELECT shop_id FROM (SELECT shop_id FROM clients WHERE device_id = ? AND is_owner = 1) AS owner_shop)
    ")->execute([$deviceId]);
    jsonResponse(['success' => true]);
}

/**
 * Admin action - the dashboard's "Revoke shop" button. Disables every
 * device belonging to the given shop in one call (same 'disabled'
 * status admin_revoke_device already uses per-device) - there is no
 * separate shop-level active/inactive flag, a shop's real access is
 * entirely defined by whether any of its devices can still
 * authenticate, so cutting off a shop just means cutting off all of
 * them at once. Zero devices actually revoked (already all disabled,
 * or a shop with none) is still success, not an error - unlike
 * admin_revoke_device there's no single expected target row to miss.
 */
if ($action === 'admin_revoke_shop' && $method === 'POST') {
    $platformConfig = require __DIR__ . '/../config/platform.php';
    requireAdmin($platformConfig);

    $body = requestBody();
    $shopId = (int) ($body['shop_id'] ?? 0);
    if ($shopId <= 0) {
        jsonResponse(['success' => false, 'message' => 'shop_id is required.'], 422);
    }
    $update = $pdo->prepare("UPDATE clients SET status = 'disabled' WHERE shop_id = ? AND status != 'disabled'");
    $update->execute([$shopId]);
    retireShopLanKey($pdo, $shopId);
    jsonResponse(['success' => true, 'devices_revoked' => $update->rowCount()]);
}

/**
 * The vendor's license check (see LicenseCheck): every shop with what its main device says, what the license server
 * says, which device holds the license, and whether - and from when - anything would be refused.
 */
if ($action === 'admin_license_report' && $method === 'GET') {
    requireAdmin($platformConfig);
    jsonResponse(['success' => true] + (new LicenseCheck($pdo, $platformConfig))->report());
}

/** Checks every shop (or one: {"shop_id": n}) with the license server now, then answers the report. */
if ($action === 'admin_license_check' && $method === 'POST') {
    requireAdmin($platformConfig);
    $shopId = (int) (requestBody()['shop_id'] ?? 0);
    $check = new LicenseCheck($pdo, $platformConfig);
    $result = $check->refresh($shopId > 0 ? [$shopId] : null);
    jsonResponse(['success' => true, 'check' => $result] + $check->report());
}

/** Switches enforcement: {"mode": "off" | "payments" | "full", "grace_days": 0-90}. */
if ($action === 'admin_license_settings' && $method === 'POST') {
    requireAdmin($platformConfig);
    $body = requestBody();
    try {
        LicenseCheck::saveSettings($pdo, (string) ($body['mode'] ?? ''), is_int($body['grace_days'] ?? null) ? $body['grace_days'] : -1);
    } catch (InvalidArgumentException $e) {
        jsonResponse(['success' => false, 'message' => $e->getMessage()], 422);
    }
    jsonResponse(['success' => true, 'settings' => LicenseCheck::settings($pdo)]);
}

if ($action === 'register_device' && $method === 'POST') {
    $body = requestBody();
    $deviceId = trim((string) ($body['device_id'] ?? ''));
    // Anyone may call this, and both values are shown on the vendor's dashboard: the id must be a plain identifier
    // (every app makes a UUID, the lite till "lite-" and hex - never quotes, brackets or spaces), and the name is one
    // line of at most 160 characters (the column's size) with no control characters.
    if ($deviceId !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/D', $deviceId) !== 1) {
        jsonResponse(['success' => false, 'message' => 'device_id must be 1 to 64 letters, digits, dots, dashes, underscores or colons.'], 422);
    }
    $deviceLabel = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($body['device_label'] ?? ''))), 0, 160) ?: 'Unnamed device';
    // Client-generated, sent on every registration attempt for this
    // device_id (first and any retry) - see clients.registration_secret_hash's
    // schema comment for why this exists. Not optional: a client too
    // old to send one simply can't use the grace-window retry path,
    // which is the intended, safer behavior, not a bug.
    $registrationSecret = trim((string) ($body['registration_secret'] ?? ''));
    // Stamped once here, on the brand-new-shop INSERT path only, and
    // never touched again - same immutable-after-creation pattern as
    // is_owner just below. An unrecognized value (or none - every native
    // build predating this field) is treated as 'native', so this is
    // opt-in for the browser build specifically, never something a
    // client can accidentally leave itself gated out of.
    // 'lite' is the plain-JavaScript till for old iPads: browser restrictions plus a strict check of
    // everything it pushes (see SyncGuard). Anything unrecognised is 'native'.
    $requestedChannel = (string) ($body['channel'] ?? '');
    $channel = in_array($requestedChannel, ['browser', 'lite'], true) ? $requestedChannel : 'native';
    if ($deviceId === '') {
        jsonResponse(['success' => false, 'message' => 'device_id is required.'], 422);
    }

    // Concurrent first registrations can deadlock on the missing device row.
    // Retry the whole transaction so recovery always rechecks the stored secret.
    for ($registrationAttempt = 0; $registrationAttempt < 3; $registrationAttempt++) {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT * FROM clients WHERE device_id = ? FOR UPDATE');
            $stmt->execute([$deviceId]);
            $existing = $stmt->fetch();

            $secretMatches = $existing
                && $registrationSecret !== ''
                && $existing['registration_secret_hash'] !== null
                && hash_equals($existing['registration_secret_hash'], hash('sha256', $registrationSecret));
            // Originally also required status = 'pending_settlement' AND being
            // within 10 minutes of created_at - both dropped, approved by the
            // user 2026-08-28. The secret match is what actually protects this
            // (a 256-bit value never transmitted anywhere except this one call
            // over HTTPS, generated once, stored only in this device's own
            // local DB - see registration_secret_hash's own comment) - the
            // extra time bound on top of an already-secret-gated retry wasn't
            // adding real protection, it was just permanently locking out any
            // device whose local secure storage lost its api_key (lost app
            // data, a botched update, a factory reset that somehow kept the
            // same local DB file) more than 10 minutes after its first
            // registration. Still unconditionally blocked for a disabled
            // (admin-revoked) device - status alone decides that, regardless of
            // secret, so revoke_device/admin_revoke_device's guarantee that
            // there's no way back in via the API is untouched.
            $canRecover = $existing && $existing['status'] !== 'disabled' && $secretMatches;

            if ($existing && !$canRecover) {
                $pdo->rollBack();
                jsonResponse(['success' => false, 'message' => 'This device is already registered.'], 409);
            }

            $apiKey = bin2hex(random_bytes(32));
            $apiKeyHash = hash('sha256', $apiKey);

            if ($existing) {
                // registration_secret_hash is deliberately left untouched here.
                $update = $pdo->prepare('UPDATE clients SET device_label = ?, api_key_hash = ? WHERE id = ?');
                $update->execute([$deviceLabel, $apiKeyHash, $existing['id']]);
            } else {
                // Every device starts as the sole member of a brand-new shop;
                // joining an existing shop is a separate authenticated step.
                if ($registrationSecret === '') {
                    $pdo->rollBack();
                    jsonResponse(['success' => false, 'message' => 'registration_secret is required.'], 422);
                }
                // Anyone may call this and each new device creates a shop: a limit per network address and in all.
                // A device getting its own registration back (above) is never counted.
                $registrationIp = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
                $perIp = $pdo->prepare('SELECT COUNT(*) FROM registration_attempts WHERE ip_address = ? AND attempted_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
                $perIp->execute([$registrationIp]);
                $overall = $pdo->query('SELECT COUNT(*) FROM registration_attempts WHERE attempted_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
                if ((int) $perIp->fetchColumn() >= max(1, (int) ($platformConfig['registrations_per_ip_per_hour'] ?? 30))
                    || (int) $overall->fetchColumn() >= max(1, (int) ($platformConfig['registrations_per_hour'] ?? 600))) {
                    $pdo->rollBack();
                    header('Retry-After: 900');
                    jsonResponse(['success' => false, 'message' => 'Too many new devices were set up from this connection just now. Please try again in a little while.'], 429);
                }
                $registrationSecretHash = hash('sha256', $registrationSecret);
                $pdo->exec('INSERT INTO shops () VALUES ()');
                $shopId = (int) $pdo->lastInsertId();
                $insert = $pdo->prepare('INSERT INTO clients (device_id, device_label, api_key_hash, registration_secret_hash, shop_id, is_owner, channel) VALUES (?, ?, ?, ?, ?, 1, ?)');
                $insert->execute([$deviceId, $deviceLabel, $apiKeyHash, $registrationSecretHash, $shopId, $channel]);
                $pdo->prepare('INSERT INTO registration_attempts (ip_address, attempted_at) VALUES (?, UTC_TIMESTAMP())')->execute([$registrationIp]);
            }
            $pdo->commit();
            break;
        } catch (\PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            if ($registrationAttempt < 2 && in_array($driverCode, [1062, 1205, 1213], true)) {
                usleep(random_int(10000, 50000));
                continue;
            }
            if ((int) $e->getCode() === 23000) {
                jsonResponse(['success' => false, 'message' => 'This device is already registered.'], 409);
            }
            throw $e;
        }
    }

    jsonResponse(['success' => true, 'api_key' => $apiKey], 201);
}

/**
 * Read-only recovery helper - lets a device that still has its own
 * registration_secret (survives independently of api_key, see
 * device_meta_table.dart in nexapos_mobile) see what it's currently
 * registered as before deciding what to type, instead of only finding
 * out via a 409 on submit. Same secret-match trust boundary as
 * register_device's own recovery path. Deliberately generic on any
 * mismatch (wrong secret OR no such device_id) so this can't be used to
 * enumerate device_ids - device_id alone was never secret, the label/
 * shop info behind it is what this actually protects.
 */
if ($action === 'registration_lookup' && $method === 'POST') {
    $body = requestBody();
    $deviceId = trim((string) ($body['device_id'] ?? ''));
    $registrationSecret = trim((string) ($body['registration_secret'] ?? ''));

    $notFound = static function () {
        jsonResponse(['success' => false, 'message' => 'Not registered yet.'], 404);
    };
    if ($deviceId === '' || $registrationSecret === '') {
        $notFound();
    }

    $stmt = $pdo->prepare('
        SELECT clients.device_label, clients.status, clients.registration_secret_hash, clients.is_owner, shops.business_name
        FROM clients JOIN shops ON shops.id = clients.shop_id
        WHERE clients.device_id = ?
    ');
    $stmt->execute([$deviceId]);
    $existing = $stmt->fetch();

    $matches = $existing
        && $existing['registration_secret_hash'] !== null
        && hash_equals($existing['registration_secret_hash'], hash('sha256', $registrationSecret));
    if (!$matches) {
        $notFound();
    }

    jsonResponse([
        'success' => true,
        'device_label' => $existing['device_label'],
        'business_name' => $existing['business_name'],
        'is_disabled' => $existing['status'] === 'disabled',
        // Lets the app decide, before the person types anything, whether to offer a
        // no-code Reconnect (a device that joined someone else's shop) or point this
        // device at its license key instead (the device that founded its own shop -
        // register_device/client_status already refuse to reconnect it, but only
        // after a round trip, so the join screen could not avoid showing the button).
        'is_owner' => (bool) $existing['is_owner'],
    ]);
}

if ($action === 'join_shop' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    $body = requestBody();
    $code = strtoupper(trim((string) ($body['invite_code'] ?? '')));
    if ($code === '') {
        jsonResponse(['success' => false, 'message' => 'invite_code is required.'], 422);
    }

    // Rate limit BEFORE ever looking at the code: InviteCode's alphabet
    // (32 chars) x length (8) is only ~40 bits, guessable given enough
    // unthrottled attempts against a code that just needs to be valid
    // for its 15-minute window, not globally unique forever. Checked by
    // BOTH client_id and ip_address - register_device is free and
    // unlimited, so client_id alone resets on request for anyone
    // willing to mint a fresh device; ip_address is the actual backstop
    // against that. join_attempts only ever logs failures (see below),
    // so no legitimate device that gets its own code right the first
    // time is ever affected by this.
    $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    $recentByClient = $pdo->prepare('SELECT COUNT(*) FROM join_attempts WHERE client_id = ? AND attempted_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
    $recentByClient->execute([$client['id']]);
    $recentByIp = $ip === '' ? null : $pdo->prepare('SELECT COUNT(*) FROM join_attempts WHERE ip_address = ? AND attempted_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
    $recentByIp?->execute([$ip]);
    if ((int) $recentByClient->fetchColumn() >= 10 || ($recentByIp && (int) $recentByIp->fetchColumn() >= 10)) {
        jsonResponse(['success' => false, 'message' => 'Too many attempts. Try again later.'], 429);
    }

    // Shop-switching isn't supported once a shop has genuine co-tenants:
    // moving a device out from under peers that rely on its pushed rows
    // would orphan that data and make everyone's cursors meaningless
    // against the new shop's independent id sequence. Reject outright
    // rather than silently half-migrate.
    //
    // A solo device's OWN sync history doesn't trigger this - every
    // device pushes its own seed data (roles, business settings) on its
    // very first sync cycle, before a user ever gets a chance to enter
    // an invite code, so gating on "any sync_changes at all" would make
    // joining fail for essentially every real device. No peer has ever
    // pulled a solo device's rows, so nothing is orphaned by moving it.
    $coTenants = $pdo->prepare('SELECT COUNT(*) FROM clients WHERE shop_id = ?');
    $coTenants->execute([$client['shop_id']]);
    if ((int) $coTenants->fetchColumn() > 1) {
        jsonResponse(['success' => false, 'message' => 'This device already belongs to a shop with other devices.'], 409);
    }

    // The free trial is for one device: joining a shop that is on its trial is refused - also with a code made before
    // the license server could say so. Asked here, before the claim below: no network call inside its transaction.
    $peek = $pdo->prepare('SELECT s.id AS shop_id, s.license_verified_state, s.license_verified_at
        FROM shop_invites i JOIN shops s ON s.id = i.shop_id
        WHERE i.code = ? AND i.used_at IS NULL AND i.expires_at > UTC_TIMESTAMP()');
    $peek->execute([$code]);
    $target = $peek->fetch(PDO::FETCH_ASSOC);
    if ($target && (int) $target['shop_id'] !== (int) $client['shop_id']) {
        refuseDuringTrial($pdo, $platformConfig, $target, 'devices');
    }

    // Atomic claim: an UPDATE that only succeeds once, so two concurrent
    // redemptions of the same code can never both pass (no separate
    // SELECT-then-UPDATE race).
    $pdo->beginTransaction();
    try {
        $claim = $pdo->prepare('UPDATE shop_invites SET used_at = UTC_TIMESTAMP() WHERE code = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()');
        $claim->execute([$code]);
        if ($claim->rowCount() !== 1) {
            $pdo->rollBack();
            $log = $pdo->prepare('INSERT INTO join_attempts (client_id, ip_address) VALUES (?, ?)');
            $log->execute([$client['id'], $ip]);
            jsonResponse(['success' => false, 'message' => 'Invalid or expired invite code.'], 422);
        }

        $invite = $pdo->prepare('SELECT shop_id FROM shop_invites WHERE code = ?');
        $invite->execute([$code]);
        $newShopId = (int) $invite->fetchColumn();

        if ($newShopId <= 0 || $newShopId === (int) $client['shop_id']) {
            $pdo->rollBack();
            jsonResponse(['success' => false, 'message' => 'Choose an invite for a different shop.'], 422);
        }

        $update = $pdo->prepare('UPDATE clients SET shop_id = ?, is_owner = 0 WHERE id = ?');
        $update->execute([$newShopId, $client['id']]);
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    if ($newShopId <= 0) {
        $log = $pdo->prepare('INSERT INTO join_attempts (client_id, ip_address) VALUES (?, ?)');
        $log->execute([$client['id'], $ip]);
        jsonResponse(['success' => false, 'message' => 'Invalid or expired invite code.'], 422);
    }

    // is_owner reset to 0: this device is redeeming someone ELSE's
    // invite code, so by definition it didn't found the shop it's about
    // to join - whichever device generated the invite code did (or is
    // itself just another non-owner peer, if ownership was never
    // transferred - either way, this device isn't it). Without this
    // reset, a solo device that founded its own shop (is_owner=1) could
    // join_shop into a different, unrelated shop and incorrectly
    // inherit owner-only settlement rights there.
    jsonResponse(['success' => true, 'shop_id' => $newShopId]);
}

/**
 * Self-service equivalent of register_device's "brand new shop" branch,
 * for a device that's already registered and wants to detach from its
 * current shop entirely - e.g. it was set up for the wrong shop, or a
 * demo/test that's done. Same co-tenant guard as join_shop above, and
 * for the identical reason documented there: this device's already-
 * synced rows are relied on by any peer still in its CURRENT shop, so
 * leaving one that still has other devices would orphan their sync
 * state exactly the way switching into one would. A solo device (the
 * common case - it's that shop's sole, founding member) has no peers to
 * orphan, so it's always free to leave; the shop it leaves behind
 * simply becomes permanently empty (unreachable via Auth ever again,
 * since it then has zero clients) rather than orphaned-with-a-stranded-
 * owner. api_key is untouched - still the same device, same credential,
 * just a different (brand new, empty) shop_id.
 */
if ($action === 'leave_shop' && $method === 'POST') {
    $client = Auth::requireClient($pdo);

    $coTenants = $pdo->prepare('SELECT COUNT(*) FROM clients WHERE shop_id = ?');
    $coTenants->execute([$client['shop_id']]);
    if ((int) $coTenants->fetchColumn() > 1 && (bool) $client['is_owner']) {
        jsonResponse(['success' => false, 'message' => 'The owner cannot leave while other devices belong to this shop. Remove those devices first.'], 409);
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec('INSERT INTO shops () VALUES ()');
        $newShopId = (int) $pdo->lastInsertId();
        $update = $pdo->prepare('UPDATE clients SET shop_id = ?, is_owner = 1 WHERE id = ?');
        $update->execute([$newShopId, $client['id']]);
        // The device left: the shop it left gets a new LAN key (see retireShopLanKey).
        retireShopLanKey($pdo, (int) $client['shop_id']);
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    jsonResponse(['success' => true, 'shop_id' => $newShopId]);
}

if ($action === 'generate_invite' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    if (!(bool) $client['is_owner']) {
        jsonResponse(['success' => false, 'message' => 'Only the shop owner can invite devices.'], 403);
    }
    $platformConfig = require __DIR__ . '/../config/platform.php';
    // The free trial is for one device: no invite code (and so no LAN invite either) while the shop is on it.
    refuseDuringTrial($pdo, $platformConfig, $client, 'devices');
    $expiryMinutes = (int) $platformConfig['sync_invite_expiry_minutes'];

    $code = InviteCode::generate($pdo);
    $insert = $pdo->prepare("INSERT INTO shop_invites (shop_id, code, expires_at) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? MINUTE))");
    $insert->execute([$client['shop_id'], $code, $expiryMinutes]);

    $expiresAt = $pdo->prepare('SELECT expires_at FROM shop_invites WHERE code = ?');
    $expiresAt->execute([$code]);

    jsonResponse(['success' => true, 'code' => $code, 'expires_at' => $expiresAt->fetchColumn()]);
}

// The shop's owner dashboard code (2026-12-25, app 2.1.27): the primary device makes it and the owner types it on
// nexapos.cc/dashboard/ to link the shop. It never expires but links one dashboard, once; a new one cancels the unused
// one. GET says whether one is waiting (the code itself is shown only when made: only its hash is kept).
if ($action === 'dashboard_link_code' && ($method === 'GET' || $method === 'POST')) {
    $client = Auth::requireClient($pdo);
    if (!(bool) $client['is_owner']) {
        jsonResponse(['success' => false, 'message' => 'Only the shop\'s main device can make the owner dashboard code.'], 403);
    }
    $platformConfig = require __DIR__ . '/../config/platform.php';
    $linkCodes = new OwnerDashboard($pdo, $platformConfig);
    if ($method === 'GET') {
        jsonResponse(['success' => true] + $linkCodes->linkCodeStatus((int) $client['shop_id']));
    }
    jsonResponse(['success' => true] + $linkCodes->makeLinkCode((int) $client['shop_id'], (int) $client['id']));
}

/**
 * Lets the owner see every device currently in their shop, so they have
 * something concrete to revoke_device against. Owner-only, same
 * reasoning as save_settlement_details - device management is the other
 * action (besides settlement) where letting any peer act would be
 * meaningfully worse than the sync access every joined device already
 * needs.
 */
if ($action === 'list_devices' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    if (!$client['is_owner']) {
        jsonResponse(['success' => false, 'message' => 'Only the device that originally set up this shop can manage devices.'], 403);
    }
    // Disabled clients remain in the database for audit/foreign-key history,
    // but are no longer members the owner can act on in this screen.
    $stmt = $pdo->prepare("SELECT id, device_label, is_owner, channel, status, created_at, last_seen_at FROM clients WHERE shop_id = ? AND status != 'disabled' ORDER BY id");
    $stmt->execute([$client['shop_id']]);
    jsonResponse(['success' => true, 'devices' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

/**
 * The current primary hands management of this shop to an already joined
 * native device. Shop records stay in the same shop and continue to sync;
 * no device keys or local database files are copied. Locking the shop row
 * serializes competing handovers, and the owner check is repeated inside
 * the transaction so a former owner cannot hand it over again.
 */
if ($action === 'transfer_primary_device' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    if (!(bool) $client['is_owner'] || $client['channel'] !== 'native') {
        jsonResponse(['success' => false, 'message' => 'Only the current primary device can transfer this shop.'], 403);
    }
    $targetId = (int) (requestBody()['client_id'] ?? 0);
    if ($targetId <= 0 || $targetId === (int) $client['id']) {
        jsonResponse(['success' => false, 'message' => 'Choose another device in this shop.'], 422);
    }
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT id FROM shops WHERE id = ? FOR UPDATE');
        $lock->execute([$client['shop_id']]);
        $countPrimary = $pdo->prepare('SELECT COUNT(*) FROM clients WHERE shop_id = ? AND is_owner = 1');
        $countPrimary->execute([$client['shop_id']]);
        if ((int) $countPrimary->fetchColumn() !== 1) {
            $pdo->rollBack();
            jsonResponse(['success' => false, 'message' => 'This shop needs one clear primary device before transfer. Contact support.'], 409);
        }
        $members = $pdo->prepare('SELECT id, is_owner, status, channel FROM clients WHERE shop_id = ? AND id IN (?, ?) FOR UPDATE');
        $members->execute([$client['shop_id'], $client['id'], $targetId]);
        $byId = [];
        foreach ($members->fetchAll(PDO::FETCH_ASSOC) as $member) {
            $byId[(int) $member['id']] = $member;
        }
        $source = $byId[(int) $client['id']] ?? null;
        $target = $byId[$targetId] ?? null;
        if (!$source || (int) $source['is_owner'] !== 1 || $source['status'] === 'disabled') {
            $pdo->rollBack();
            jsonResponse(['success' => false, 'message' => 'This device is no longer the primary device. Refresh the list.'], 409);
        }
        if (!$target || $target['status'] === 'disabled' || $target['channel'] !== 'native' || (int) $target['is_owner'] !== 0) {
            $pdo->rollBack();
            jsonResponse(['success' => false, 'message' => 'Choose an active installed device in this shop.'], 422);
        }
        $demote = $pdo->prepare('UPDATE clients SET is_owner = 0 WHERE id = ? AND shop_id = ? AND is_owner = 1');
        $demote->execute([$client['id'], $client['shop_id']]);
        $promote = $pdo->prepare("UPDATE clients SET is_owner = 1 WHERE id = ? AND shop_id = ? AND status != 'disabled' AND channel = 'native' AND is_owner = 0");
        $promote->execute([$targetId, $client['shop_id']]);
        if ($demote->rowCount() !== 1 || $promote->rowCount() !== 1) {
            throw new \RuntimeException('Could not complete primary device transfer.');
        }
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    jsonResponse(['success' => true]);
}

// Sign in on a new device with the shop's email (2026-12-30, app 2.1.28; on by default with an emailed code since
// 2027-01-02, app 2.1.30) - see ShopSignin.

/** The shop's primary device (an installed app), or a 403 - the only device that sets sign-in up. */
function requireSigninMainDevice(PDO $pdo): array
{
    $client = Auth::requireClient($pdo);
    if (!(bool) $client['is_owner'] || $client['channel'] !== 'native') {
        jsonResponse(['success' => false, 'message' => 'Only the shop\'s main device can turn on signing in from new devices.'], 403);
    }
    return $client;
}

/** An administrator of the shop with their password (PaymentInbox::requireAdmin), or the refusal as the answer. */
function requireSigninAdmin(PDO $pdo, array $client, array $body): array
{
    try {
        return PaymentInbox::requireAdmin($pdo, (int) $client['shop_id'], (string) ($body['user_id'] ?? ''), (string) ($body['password'] ?? ''));
    } catch (PaymentInboxRefusal $e) {
        jsonResponse(['success' => false, 'reason' => $e->reason, 'message' => $e->getMessage()], $e->status);
    }
}

/** A short plain-text email about sign-in to [$to]; false when it could not be sent. */
function sendSigninEmail(array $platformConfig, string $to, string $subject, string $body): bool
{
    try {
        return SupportMailer::fromConfig($platformConfig)->send($to, $subject, $body);
    } catch (Throwable) {
        return false;
    }
}

/** What a user-given name becomes inside an email: one line, at most 60 characters ([$fallback] when empty). */
function signinEmailText(string $text, string $fallback): string
{
    $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
    return mb_substr($text, 0, 60) ?: $fallback;
}

// shop_signin: the primary device asks (GET - a shop with no email yet starts with the email its license was bought
// with, see ShopSignin::adoptPaidEmail), turns it off (POST {enabled:false}) or back on (POST {enabled:true}), or -
// 2.1.28/2.1.29 - turns it on with an authenticator (POST {email, secret, code}).
if ($action === 'shop_signin' && ($method === 'GET' || $method === 'POST')) {
    $client = requireSigninMainDevice($pdo);
    $shopId = (int) $client['shop_id'];
    $signin = new ShopSignin($pdo);
    if ($method === 'GET') {
        $adopted = $signin->adoptPaidEmail($shopId, static fn (array $ids): array => (new LicenseCheck($pdo, $platformConfig))->paidEmails($ids, 5));
        if ($adopted !== null) {
            $shopName = signinEmailText(PaymentInbox::shopName($pdo, $shopId), 'your shop');
            sendSigninEmail($platformConfig, $adopted, "Sign in on new devices is on for $shopName",
                "Hello,\n\n"
                . "Signing in to $shopName on a new phone or computer is now on, with this email. When someone signs in on a new device, NexaPOS emails a 6-digit code here. With that code the device joins the shop and can take over as the shop's main device.\n\n"
                . "This is the email your NexaPOS license was bought with. To change it or turn this off, open NexaPOS on the shop's main device: Settings > Sync & Invites > Sign in on new devices.\n\n"
                . "No one can sign in without a code sent to this email, so never share one.\n\n"
                . "NexaPOS\n");
        }
        jsonResponse(['success' => true] + $signin->status($shopId));
    }
    $body = requestBody();
    if (($body['enabled'] ?? null) === false) {
        $signin->turnOff($shopId);
        jsonResponse(['success' => true] + $signin->status($shopId));
    }
    try {
        $status = ($body['enabled'] ?? null) === true && !isset($body['secret'])
            ? $signin->turnBackOn($shopId)
            : $signin->turnOn($shopId, (int) $client['id'], (string) ($body['email'] ?? ''), (string) ($body['secret'] ?? ''), (string) ($body['code'] ?? ''));
    } catch (ShopSigninRefusal $e) {
        jsonResponse(['success' => false, 'message' => $e->getMessage()], $e->status);
    }
    jsonResponse(['success' => true] + $status);
}

// The primary device confirms the shop's email: an administrator's password sends a code to it (start), the code sets
// it (confirm - with the administrator's authenticator key when they have one, so signing in needs its code too).
if ($action === 'shop_signin_email_start' && $method === 'POST') {
    $client = requireSigninMainDevice($pdo);
    $body = requestBody();
    $admin = requireSigninAdmin($pdo, $client, $body);
    $shopId = (int) $client['shop_id'];
    $signin = new ShopSignin($pdo);
    $email = ShopSignin::email((string) ($body['email'] ?? ''));
    try {
        $code = $signin->startConfirm($shopId, (int) $client['id'], $email);
    } catch (ShopSigninRefusal $e) {
        jsonResponse(['success' => false, 'message' => $e->getMessage()], $e->status);
    }
    $shopName = signinEmailText(PaymentInbox::shopName($pdo, $shopId), 'your shop');
    $by = signinEmailText($admin['name'] !== '' ? $admin['name'] : $admin['username'], 'An administrator');
    $sent = sendSigninEmail($platformConfig, $email, "Your NexaPOS code: $code",
        "Hello,\n\n"
        . "$by is setting this email up for signing in to $shopName on new devices.\n\n"
        . "Code: $code\n\n"
        . "Type it in NexaPOS on the shop's main device. It works once, for " . ShopSignin::CODE_MINUTES . " minutes.\n\n"
        . "Once it is set, a new phone or computer can sign in to the shop with a code NexaPOS emails here, and take over as the main device. If you did not ask for this, ignore this email.\n\n"
        . "NexaPOS\n");
    if (!$sent) {
        $signin->dropCode('confirm', $shopId, $email, $code);
        jsonResponse(['success' => false, 'message' => 'The code could not be emailed. Check the address and try again.'], 502);
    }
    jsonResponse(['success' => true, 'email' => $email, 'minutes' => ShopSignin::CODE_MINUTES]);
}

if ($action === 'shop_signin_email_confirm' && $method === 'POST') {
    $client = requireSigninMainDevice($pdo);
    $body = requestBody();
    $shopId = (int) $client['shop_id'];
    $secret = is_string($body['secret'] ?? null) && trim($body['secret']) !== '' ? (string) $body['secret'] : null;
    try {
        [$status, $former] = (new ShopSignin($pdo))->confirm($shopId, (int) $client['id'], (string) ($body['email'] ?? ''),
            (string) ($body['code'] ?? ''), $secret, (string) ($body['secret_code'] ?? ''));
    } catch (ShopSigninRefusal $e) {
        jsonResponse(['success' => false, 'message' => $e->getMessage()], $e->status);
    }
    if ($former !== null) {
        // The email it was set to before hears about the change (someone may have changed it without the owner).
        $shopName = signinEmailText(PaymentInbox::shopName($pdo, $shopId), 'your shop');
        sendSigninEmail($platformConfig, $former, "Sign-in email changed for $shopName",
            "Hello,\n\n"
            . "The email for signing in to $shopName on new devices was changed from this one to " . ShopSignin::masked((string) $status['email']) . ". Codes for signing in now go there.\n\n"
            . "If you did not change it, open NexaPOS on the shop's main device (Settings > Sync & Invites > Sign in on new devices) and set your email again, and check who can use that device.\n\n"
            . "NexaPOS\n");
    }
    jsonResponse(['success' => true] + $status);
}

// The primary device adds (POST {secret, code}) or removes (POST {remove:true}) the administrator's authenticator, with
// an administrator's password.
if ($action === 'shop_signin_authenticator' && $method === 'POST') {
    $client = requireSigninMainDevice($pdo);
    $body = requestBody();
    requireSigninAdmin($pdo, $client, $body);
    try {
        $status = (new ShopSignin($pdo))->setAuthenticator((int) $client['shop_id'], (int) $client['id'],
            ($body['remove'] ?? false) === true ? null : (string) ($body['secret'] ?? ''), (string) ($body['code'] ?? ''));
    } catch (ShopSigninRefusal $e) {
        jsonResponse(['success' => false, 'message' => $e->getMessage()], $e->status);
    }
    jsonResponse(['success' => true] + $status);
}

// A newly registered device asks for a sign-in code to the shop's email. The same answer whether or not a shop uses it.
if ($action === 'shop_signin_code' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    $body = requestBody();
    $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    // The same rule as join_shop: a device whose shop has other devices cannot move (see there).
    $coTenants = $pdo->prepare('SELECT COUNT(*) FROM clients WHERE shop_id = ?');
    $coTenants->execute([$client['shop_id']]);
    if ((int) $coTenants->fetchColumn() > 1) {
        jsonResponse(['success' => false, 'message' => 'This device already belongs to a shop with other devices.'], 409);
    }
    $signin = new ShopSignin($pdo);
    $email = ShopSignin::email((string) ($body['email'] ?? ''));
    try {
        $codes = $signin->signinCodes($email, $ip, (int) $client['id']);
    } catch (ShopSigninRefusal $e) {
        jsonResponse(['success' => false, 'message' => $e->getMessage()], $e->status);
    }
    if ($codes !== []) {
        $device = signinEmailText((string) ($client['device_label'] ?? ''), 'no name');
        $minutes = ShopSignin::CODE_MINUTES;
        if (count($codes) === 1) {
            $shopName = signinEmailText(PaymentInbox::shopName($pdo, $codes[0]['shop_id']), 'your shop');
            $subject = 'Your NexaPOS sign-in code: ' . $codes[0]['code'];
            $lines = "Someone is signing in to $shopName on a new device ($device).\n\nCode: {$codes[0]['code']}\n\n";
        } else {
            $subject = 'Your NexaPOS sign-in codes';
            $lines = "Someone is signing in on a new device ($device). This email is set up for more than one shop: each has its own code.\n\n";
            foreach ($codes as $one) {
                $lines .= signinEmailText(PaymentInbox::shopName($pdo, $one['shop_id']), 'Shop ' . $one['shop_id']) . ': ' . $one['code'] . "\n";
            }
            $lines .= "\n";
        }
        $sent = sendSigninEmail($platformConfig, $email, $subject, "Hello,\n\n" . $lines
            . "A code works once, for $minutes minutes, on that device only. With it, the device joins the shop and can take over as the shop's main device.\n\n"
            . "If this is not you, do not share the code: no one can sign in without it.\n\n"
            . "NexaPOS\n");
        if (!$sent) {
            foreach ($codes as $one) {
                $signin->dropCode('signin', $one['shop_id'], $email, $one['code']);
            }
            error_log('[nexapos_platform] a shop sign-in code could not be emailed.');
        }
    }
    jsonResponse(['success' => true, 'minutes' => ShopSignin::CODE_MINUTES,
        'message' => 'If this email is set up for signing in, a code has been sent to it. Check your inbox (and spam).']);
}

// A newly registered device signs in to its shop with the emailed code (and the authenticator code when the shop has
// one): like join_shop with an invite code, plus (installed apps only) a one-time grant to become the primary device.
// The same answer for an unknown email as for a wrong code.
if ($action === 'shop_signin_join' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    $body = requestBody();
    $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if (!isset($body['email_code'])) {
        // 2.1.28/2.1.29 sign in with the authenticator code alone, which is no longer enough.
        jsonResponse(['success' => false, 'reason' => 'update_required',
            'message' => 'Signing in with the shop\'s email now needs a code sent to that email. Update NexaPOS (the sign-in screen has an Update button), then try again, or use an invite code from the main device.'], 422);
    }
    // The same rule as join_shop: a device whose shop has other devices cannot move (see there).
    $coTenants = $pdo->prepare('SELECT COUNT(*) FROM clients WHERE shop_id = ?');
    $coTenants->execute([$client['shop_id']]);
    if ((int) $coTenants->fetchColumn() > 1) {
        jsonResponse(['success' => false, 'message' => 'This device already belongs to a shop with other devices.'], 409);
    }
    $signin = new ShopSignin($pdo);
    try {
        $found = $signin->findByEmailCode((string) ($body['email'] ?? ''), (string) $body['email_code'], (string) ($body['code'] ?? ''), $ip, (int) $client['id']);
    } catch (ShopSigninRefusal $e) {
        jsonResponse(['success' => false, 'message' => $e->getMessage()] + ($e->reason !== '' ? ['reason' => $e->reason] : []), $e->status);
    }
    if ($found === null) {
        jsonResponse(['success' => false, 'message' => 'The email or code is wrong. A code works for ' . ShopSignin::CODE_MINUTES . ' minutes, on the device that asked for it: ask for a new one if needed.'], 422);
    }
    $shopId = (int) $found['shop_id'];
    if ($shopId === (int) $client['shop_id']) {
        jsonResponse(['success' => false, 'message' => 'This device is already in that shop.'], 422);
    }
    // The free trial is for one device (as for an invite code). Asked before the transaction: it may call the license server.
    $target = $pdo->prepare('SELECT id AS shop_id, license_verified_state, license_verified_at FROM shops WHERE id = ?');
    $target->execute([$shopId]);
    $targetShop = $target->fetch(PDO::FETCH_ASSOC);
    if (!$targetShop) {
        jsonResponse(['success' => false, 'message' => 'The email or code is wrong.'], 422);
    }
    refuseDuringTrial($pdo, $platformConfig, $targetShop, 'devices');
    $token = null;
    $pdo->beginTransaction();
    try {
        if (!$signin->useCode((int) $found['code_id'])
            || ($found['step'] !== null && !$signin->spend($shopId, (int) $found['step']))) {
            $pdo->rollBack();
            jsonResponse(['success' => false, 'message' => 'That code has just been used. Ask for a new code and try again.'], 422);
        }
        $pdo->prepare('UPDATE clients SET shop_id = ?, is_owner = 0 WHERE id = ?')->execute([$shopId, $client['id']]);
        if ($client['channel'] === 'native') {
            $token = $signin->grant($shopId, (int) $client['id']);
        }
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    jsonResponse([
        'success' => true,
        'shop_id' => $shopId,
        'primary_token' => $token,
        'grant_hours' => ShopSignin::GRANT_HOURS,
        'primary' => $signin->primaryOf($shopId, (int) $client['id']),
    ]);
}

// The signed-in device becomes the primary device with its grant; the former primary device leaves the shop.
if ($action === 'shop_signin_take_primary' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    try {
        $removed = (new ShopSignin($pdo))->takePrimary($client, (string) (requestBody()['token'] ?? ''));
    } catch (ShopSigninRefusal $e) {
        jsonResponse(['success' => false, 'message' => $e->getMessage()], $e->status);
    }
    // A device left the shop (see retireShopLanKey).
    retireShopLanKey($pdo, (int) $client['shop_id']);
    jsonResponse(['success' => true, 'removed' => $removed]);
}

/**
 * Closes the device-revocation gap flagged in the 2026-08-25 security
 * review: until now, a lost/stolen phone or an ex-employee's device
 * stayed a fully-trusted shop peer forever - nothing anywhere could ever
 * move a client to 'disabled', even though Auth::requireClient already
 * enforces that status the moment it's set (schema.sql's clients.status
 * comment describes this as intentional, but no endpoint ever wrote it).
 * Scoped by shop_id in the UPDATE itself, not just the is_owner check,
 * so an owner can never revoke a device outside their own shop even by
 * guessing/iterating client ids.
 */
if ($action === 'revoke_device' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    if (!$client['is_owner']) {
        jsonResponse(['success' => false, 'message' => 'Only the device that originally set up this shop can manage devices.'], 403);
    }
    $body = requestBody();
    $targetId = (int) ($body['client_id'] ?? 0);
    if ($targetId === (int) $client['id']) {
        jsonResponse(['success' => false, 'message' => 'You cannot revoke the device you are currently using.'], 422);
    }
    // The founding/primary device is never revokable through shop device
    // management, even if a buggy or malicious client sends its id directly.
    $target = $pdo->prepare('SELECT is_owner FROM clients WHERE id = ? AND shop_id = ?');
    $target->execute([$targetId, $client['shop_id']]);
    if ((int) $target->fetchColumn() === 1) {
        jsonResponse(['success' => false, 'message' => 'The primary device cannot be revoked.'], 422);
    }
    $update = $pdo->prepare("UPDATE clients SET status = 'disabled' WHERE id = ? AND shop_id = ? AND is_owner = 0 AND status != 'disabled'");
    $update->execute([$targetId, $client['shop_id']]);
    if ($update->rowCount() !== 1) {
        jsonResponse(['success' => false, 'message' => 'Device not found, or already disabled.'], 404);
    }
    retireShopLanKey($pdo, (int) $client['shop_id']);
    jsonResponse(['success' => true]);
}

if ($action === 'push_changes' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    $body = requestBody();
    $changes = $body['changes'] ?? [];
    if (!is_array($changes)) {
        jsonResponse(['success' => false, 'message' => 'changes must be an array.'], 422);
    }
    $legacyBatchLimit = max(200, min(5000, (int) ($platformConfig['sync_legacy_batch_limit'] ?? 1000)));
    if (count($changes) > $legacyBatchLimit) {
        jsonResponse(['success' => false, 'message' => "A sync batch may contain at most $legacyBatchLimit changes."], 413);
    }

    $insert = $pdo->prepare('
        INSERT INTO sync_changes (shop_id, table_name, row_id, device_id, local_rev, updated_at, payload)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ');
    $existingRevision = $pdo->prepare('
        SELECT table_name, row_id, updated_at, payload
        FROM sync_changes
        WHERE shop_id = ? AND device_id = ? AND local_rev = ?
        LIMIT 1
    ');
    $sourceClient = $pdo->prepare('
        SELECT id FROM clients
        WHERE shop_id = ? AND device_id = ? AND channel = \'native\' AND status != \'disabled\'
        LIMIT 1
    ');
    $latestProtectedRow = $pdo->prepare('SELECT payload FROM sync_changes WHERE shop_id = ? AND table_name = ? AND row_id = ? ORDER BY id DESC LIMIT 1');
    $previousRevision = $pdo->prepare('
        SELECT payload FROM sync_changes
        WHERE shop_id = ? AND table_name = ? AND row_id = ?
        ORDER BY id DESC
        LIMIT 1
    ');

    $pdo->beginTransaction();
    try {
        // One row at a time, in the exact order the caller sent them -
        // load-bearing, not stylistic: local_rev is one counter shared
        // across every table on a device, so a parent row (e.g. a
        // category) always has a lower rev than a child that references
        // it (e.g. a product). Preserving push order preserves that
        // invariant for every other device's pull.
        $shopLock = $pdo->prepare('SELECT id FROM shops WHERE id = ? FOR UPDATE');
        $shopLock->execute([$client['shop_id']]);
        if ($client['channel'] === 'lite') {
            // A lite till (plain JavaScript on an old iPad) is held to exactly what the real app writes.
            // Changes already recorded (a retry after a lost reply) are left to the normal duplicate
            // check below; only the new ones are vetted, against what the shop already holds.
            $latestRow = $pdo->prepare('SELECT payload FROM sync_changes WHERE shop_id = ? AND table_name = ? AND row_id = ? ORDER BY id DESC LIMIT 1');
            $itemsOfSale = $pdo->prepare("SELECT payload FROM sync_changes WHERE shop_id = ? AND table_name = 'sale_items' AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.saleId')) = ?");
            $storedRow = static function (string $table, string $rowId) use ($latestRow, $client): ?array {
                $latestRow->execute([$client['shop_id'], $table, $rowId]);
                $json = $latestRow->fetchColumn();
                $decoded = is_string($json) ? json_decode($json, true) : null;
                return is_array($decoded) ? $decoded : null;
            };
            $storedItems = static function (string $saleId) use ($itemsOfSale, $client): array {
                $itemsOfSale->execute([$client['shop_id'], $saleId]);
                return array_values(array_filter(array_map(
                    static fn ($json): mixed => is_string($json) ? json_decode($json, true) : null,
                    $itemsOfSale->fetchAll(PDO::FETCH_COLUMN)
                ), 'is_array'));
            };
            $refundsOf = static fn (string $saleId): array => LiteSale::refundsOf($pdo, (int) $client['shop_id'], $saleId);
            $newChanges = [];
            foreach ($changes as $candidate) {
                $alreadyRecorded = false;
                if (is_array($candidate) && (int) ($candidate['local_rev'] ?? 0) > 0) {
                    $existingRevision->execute([$client['shop_id'], $client['device_id'], (int) $candidate['local_rev']]);
                    $alreadyRecorded = (bool) $existingRevision->fetch(PDO::FETCH_ASSOC);
                }
                if (!$alreadyRecorded) {
                    $newChanges[] = $candidate;
                }
            }
            try {
                SyncGuard::check($newChanges, (string) $client['device_id'], $storedRow, $storedItems, $refundsOf,
                    ChemistFields::shopHasThemOn($pdo, (int) $client['shop_id']));
            } catch (SyncGuardViolation $violation) {
                throw new \RuntimeException($violation->getMessage());
            }
        }
        $encodedBytes = 0;
        $validatedRelaySources = [];
        $requestByteLimit = max(1_048_576, min(67_108_864, (int) ($platformConfig['sync_request_payload_limit_bytes'] ?? 16_777_216)));
        foreach ($changes as $change) {
            if (!is_array($change)) {
                throw new \RuntimeException('Malformed change entry.');
            }
            $tableName = (string) ($change['table_name'] ?? '');
            $rowId = (string) ($change['row_id'] ?? '');
            $localRev = (int) ($change['local_rev'] ?? 0);
            $updatedAt = (string) ($change['updated_at'] ?? '');
            $payload = $change['payload'] ?? null;
            $sourceDeviceId = trim((string) ($change['source_device_id'] ?? $client['device_id']));
            if (!in_array($tableName, SYNCED_TABLE_NAMES, true)
                || $rowId === '' || strlen($rowId) > 40
                || $sourceDeviceId === '' || strlen($sourceDeviceId) > 64
                || $localRev < 1
                || $updatedAt === '' || strlen($updatedAt) > 40
                || !is_array($payload)
                || (string) ($payload['id'] ?? '') !== $rowId
                || (int) ($payload['localRev'] ?? 0) !== $localRev
                || (string) ($payload['createdByDeviceId'] ?? '') !== $sourceDeviceId
                || (string) ($payload['updatedAt'] ?? '') !== $updatedAt) {
                throw new \RuntimeException('Malformed change entry.');
            }
            if ($sourceDeviceId !== (string) $client['device_id']) {
                if ($client['channel'] !== 'native') {
                    throw new \RuntimeException('Browser clients cannot relay LAN changes.');
                }
                if (!isset($validatedRelaySources[$sourceDeviceId])) {
                    $sourceClient->execute([$client['shop_id'], $sourceDeviceId]);
                    if (!$sourceClient->fetchColumn()) {
                        throw new \RuntimeException('Relayed source device is not active in this shop.');
                    }
                    $validatedRelaySources[$sourceDeviceId] = true;
                }
            }
            // updated_at is what last-write-wins compares (as text) across
            // every device in the shop, so a value far in the future beats
            // every correct edit made afterwards - permanently, since
            // nobody's real clock ever catches up to it. Two ways that
            // happens for real: a PC whose dead CMOS battery reset its
            // clock to the wrong year, and someone forging it on purpose.
            // A day of tolerance covers ordinary drift and any
            // timezone-labelling slip (max UTC offset is 14h) while still
            // catching a wrong year or month; the failure is loud (the
            // device's sync error names its clock) instead of silently
            // corrupting every other device's data.
            try {
                $changeTime = new \DateTimeImmutable($updatedAt, new \DateTimeZone('UTC'));
            } catch (\Throwable $e) {
                throw new \RuntimeException('Change has an unreadable timestamp.');
            }
            if ($changeTime->getTimestamp() > time() + 86400) {
                throw new \RuntimeException('Change is dated more than a day in the future - check this device\'s date and time.');
            }
            $encodedPayload = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (strlen($encodedPayload) > 262144) {
                throw new \RuntimeException('Change payload is too large.');
            }
            $encodedBytes += strlen($encodedPayload);
            if ($encodedBytes > $requestByteLimit) {
                throw new \RuntimeException('Sync request payload is too large.');
            }
            $existingRevision->execute([$client['shop_id'], $sourceDeviceId, $localRev]);
            $existing = $existingRevision->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                // updated_at is part of what must match, except for a table whose updatedAt a device moves on its own
                // (products: see DEVICE_LOCAL_PAYLOAD_FIELDS), where the payload comparison below leaves it out too.
                $timeCounts = !in_array('updatedAt', DEVICE_LOCAL_PAYLOAD_FIELDS[$tableName] ?? [], true);
                if ($existing['table_name'] !== $tableName
                    || $existing['row_id'] !== $rowId
                    || ($timeCounts && $existing['updated_at'] !== $updatedAt)
                    || !revisionPayloadsMatch($tableName, json_decode((string) $existing['payload'], true), $payload)) {
                    $highest = $pdo->prepare('SELECT MAX(local_rev) FROM sync_changes WHERE shop_id = ? AND device_id = ?');
                    $highest->execute([$client['shop_id'], $sourceDeviceId]);
                    throw new RevisionClash($sourceDeviceId, $localRev, (int) $highest->fetchColumn());
                }
                continue;
            }
            // A joined device may sell and adjust stock, but it must not
            // change shop administrators or roles.
            // The current primary is checked from the database, rather than
            // trusting a role name supplied in the record body.
            if (in_array($tableName, ['users', 'roles'], true)
                && !(bool) $client['is_owner']) {
                throw new \RuntimeException('Only the primary device may change users or roles.');
            }
            // (security check 2026-12-30, owner: "do this") The shop's settings too: they carry the M-Pesa till/paybill
            // printed on every receipt (receiptPayment*), the price factors and the business name, so a cashier's device
            // must not be able to change them for the whole shop. Checked on the device that SENDS the change (a relayed
            // change names its source, which a sender could make up). The app sets such a refused row aside, shows it on
            // Sync & Invites and sends everything else.
            if ($tableName === 'business_settings' && !(bool) $client['is_owner']) {
                throw new \RuntimeException('Only the main device may change the shop\'s settings.');
            }
            // A finished sale's money and lines are historical records. A
            // refund is a separate sale, so no till needs to rewrite these.
            // The same record sent again (a till renumbering its changes)
            // still passes: only a different value is refused. A field the
            // stored copy does not have at all came from an older app that
            // did not know it, and is not compared.
            $changedField = static function (array $old, array $new, array $fields): ?string {
                foreach ($fields as $field) {
                    if (array_key_exists($field, $old) && $old[$field] !== ($new[$field] ?? null)) {
                        return $field;
                    }
                }
                return null;
            };
            if ($tableName === 'sales') {
                $latestProtectedRow->execute([$client['shop_id'], 'sales', $rowId]);
                $oldJson = $latestProtectedRow->fetchColumn();
                $old = is_string($oldJson) ? json_decode($oldJson, true) : null;
                if (is_array($old) && ($old['status'] ?? '') === 'paid'
                    && $changedField($old, $payload, ['saleNumber', 'userId', 'saleType', 'paymentMethod', 'subtotalCents',
                        'discountCents', 'totalCents', 'cashReceivedCents', 'status', 'refundOfSaleId', 'deletedAt']) !== null) {
                    throw new \RuntimeException('A paid sale cannot have its payment or totals changed. Record a refund instead.');
                }
            }
            if (in_array($tableName, ['sale_items', 'payment_records'], true)) {
                // New lines can legitimately arrive in the next sync batch
                // after the sale header. Only an edit to an existing line is
                // checked here; validating complete sale totals is a
                // separate server-side checkout task.
                $latestProtectedRow->execute([$client['shop_id'], $tableName, $rowId]);
                $oldLineJson = $latestProtectedRow->fetchColumn();
                $oldLine = is_string($oldLineJson) ? json_decode($oldLineJson, true) : null;
                $saleId = is_array($oldLine) ? (string) ($oldLine['saleId'] ?? '') : '';
                if ($saleId !== '') {
                    $latestProtectedRow->execute([$client['shop_id'], 'sales', $saleId]);
                    $saleJson = $latestProtectedRow->fetchColumn();
                    $sale = is_string($saleJson) ? json_decode($saleJson, true) : null;
                    if (is_array($sale) && ($sale['status'] ?? '') === 'paid') {
                        if ($tableName === 'sale_items') {
                            if ($changedField($oldLine, $payload, ['saleId', 'productId', 'quantity', 'unitPriceCents', 'costPriceCents',
                                'lineTotalCents', 'refundOfItemId', 'packUnits', 'priceType', 'deletedAt']) !== null) {
                                throw new \RuntimeException('A paid sale cannot have its items changed. Record a refund instead.');
                            }
                        } else {
                            // Online payments legitimately finish after the sale
                            // header has moved to paid. Keep their amount and
                            // method fixed while allowing initiated -> paid and
                            // the payment reference to arrive later.
                            if ($changedField($oldLine, $payload, ['saleId', 'method', 'amountCents', 'deletedAt']) !== null) {
                                throw new \RuntimeException('A paid sale cannot have its payment amount or method changed.');
                            }
                            $oldStatus = (string) ($oldLine['status'] ?? '');
                            $newStatus = (string) ($payload['status'] ?? '');
                            if ($newStatus !== $oldStatus && !($oldStatus === 'initiated' && in_array($newStatus, ['paid', 'failed'], true))) {
                                throw new \RuntimeException('A paid sale cannot have its payment status changed this way.');
                            }
                        }
                    }
                }
            }
            if (ChemistFields::needsCarry($tableName, $payload)) {
                // From a till running an app older than 1.0.100: keep the Chemist features fields it does not know.
                $previousRevision->execute([$client['shop_id'], $tableName, $rowId]);
                $previousJson = $previousRevision->fetchColumn();
                $previous = is_string($previousJson) ? json_decode($previousJson, true) : null;
                $carried = ChemistFields::carryForward($tableName, $payload, is_array($previous) ? $previous : null);
                if ($carried !== $payload) {
                    $encodedPayload = json_encode($carried, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                }
            }
            $insert->execute([
                $client['shop_id'], $tableName, $rowId, $sourceDeviceId, $localRev, $updatedAt,
                $encodedPayload,
            ]);
        }
        $pdo->commit();
    } catch (RevisionClash $e) {
        // The same words as ever (apps up to 1.0.89 look for them), plus what a device needs to renumber past the clash.
        $pdo->rollBack();
        jsonResponse([
            'success' => false,
            'message' => 'Could not record changes: ' . $e->getMessage(),
            'reason' => 'revision_clash',
            'source_device_id' => $e->sourceDeviceId,
            'local_rev' => $e->localRev,
            'max_local_rev' => $e->maxLocalRev,
        ], 422);
    } catch (\RuntimeException $e) {
        // Our own validation message (thrown just above, in this same
        // function) - safe to show verbatim, unlike a raw DB exception.
        $pdo->rollBack();
        jsonResponse(['success' => false, 'message' => 'Could not record changes: ' . $e->getMessage()], 422);
    } catch (\Throwable $e) {
        // Anything else (a constraint violation, a column-too-long
        // value, etc.) - log the real detail server-side, but don't
        // echo it back; a PDO exception message routinely includes
        // column/constraint/table names, which is recon-grade
        // information disclosure to hand an authenticated-but-possibly-
        // malicious caller for free.
        $pdo->rollBack();
        error_log('[nexapos_platform] push_changes failed: ' . $e->getMessage());
        jsonResponse(['success' => false, 'message' => 'Could not record changes.'], 422);
    }

    jsonResponse(['success' => true, 'count' => count($changes), 'recommended_batch_size' => 200]);
}

// Chemist features (app 1.0.100): what the shop knows of the new fields, for a till that ran an older version while
// others used them and so missed them (see ChemistFields::known). Asked once per till after it updates.
if ($action === 'chemist_fields' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    refuseWithoutLicense($pdo, $client, 'sync');
    if ($client['channel'] === 'lite') {
        jsonResponse(['success' => false, 'message' => 'Not for lite tills.'], 403);
    }
    $table = (string) ($_GET['table'] ?? '');
    if (!isset(ChemistFields::FIELDS[$table])) {
        jsonResponse(['success' => false, 'message' => 'Unknown table.'], 422);
    }
    $known = ChemistFields::known($pdo, (int) $client['shop_id'], $table, max(0, (int) ($_GET['after'] ?? 0)));
    jsonResponse(['success' => true, 'table' => $table, 'records' => $known['records'], 'next' => $known['next']]);
}

if ($action === 'lan_sync_credentials' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    if ($client['channel'] !== 'native') {
        jsonResponse(['success' => false, 'message' => 'LAN sync credentials are available only to native clients.'], 403);
    }

    $secret = $client['lan_sync_secret'];
    if (!is_string($secret) || strlen($secret) !== 32) {
        $pdo->beginTransaction();
        try {
            $select = $pdo->prepare('SELECT lan_sync_secret FROM shops WHERE id = ? FOR UPDATE');
            $select->execute([$client['shop_id']]);
            $secret = $select->fetchColumn();
            if (!is_string($secret) || strlen($secret) !== 32) {
                $secret = random_bytes(32);
                $pdo->prepare('UPDATE shops SET lan_sync_secret = ? WHERE id = ?')
                    ->execute([$secret, $client['shop_id']]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[nexapos_platform] LAN key creation failed: ' . $e->getMessage());
            jsonResponse(['success' => false, 'message' => 'Could not prepare LAN synchronization.'], 500);
        }
    }

    jsonResponse([
        'success' => true,
        'shop_id' => (int) $client['shop_id'],
        'device_id' => (string) $client['device_id'],
        'secret' => base64_encode($secret),
    ]);
}

if ($action === 'start_sync_snapshot' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    refuseWithoutLicense($pdo, $client, 'sync');
    $snapshot = SyncSnapshot::start($pdo, $client);
    if (!empty($snapshot['building'])) {
        // Not an error: the app shows this text and asks again in a few seconds.
        jsonResponse(['success' => false, 'building' => true, 'message' => 'The shop download is still being prepared on the server. This can take a minute or two the first time for a shop with a long history - it will keep trying.'], 409);
    }
    jsonResponse(['success' => true] + $snapshot);
}

if ($action === 'discard_sync_snapshot' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    $body = requestBody();
    $delete = $pdo->prepare('DELETE FROM sync_snapshots WHERE id = ? AND client_id = ? AND shop_id = ?');
    $delete->execute([(string) ($body['snapshot_id'] ?? ''), $client['id'], $client['shop_id']]);
    jsonResponse(['success' => true]);
}

if ($action === 'pull_sync_snapshot' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    refuseWithoutLicense($pdo, $client, 'sync');
    $snapshot = SyncSnapshot::page($pdo, $client, (string) ($_GET['snapshot_id'] ?? ''), max(0, (int) ($_GET['after'] ?? 0)));
    if ($snapshot === null) jsonResponse(['success' => false, 'message' => 'Initial sync snapshot expired. Retry to resume with a fresh snapshot.'], 410);
    jsonResponse(['success' => true] + $snapshot);
}

// The shop as the lite till (plain JavaScript on an old iPad) needs it: current products with their
// stock added up, categories, cashiers - worked out here by the app's own rules (see LiteCatalog)
// instead of making the iPad pull and merge the shop's whole sync history.
if ($action === 'lite_catalog' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    refuseWithoutLicense($pdo, $client, 'sync');
    if ($client['channel'] !== 'lite') {
        jsonResponse(['success' => false, 'message' => 'The shop catalog view is only for lite tills.'], 403);
    }
    jsonResponse(array_merge([
        'success' => true,
        'shop_id' => (int) $client['shop_id'],
        'device_id' => (string) $client['device_id'],
        'license' => shopLicenseView($client),
        'server_time' => gmdate('Y-m-d\TH:i:s\Z'),
    ], LiteCatalog::build($pdo, (int) $client['shop_id'])));
}

// ---- The owner dashboard (2026-12-24) ---------------------------------------------------------------------------------
// nexapos.cc/dashboard/: an owner signs in with a dashboard account of their own and sees the reports of every shop they
// linked with an invite code from the shop's primary device (OwnerDashboard: accounts, sessions, links, paid licenses
// only; DashboardReport: the numbers, by the same rules as the apps' Reports). The session token comes as
// "Authorization: Bearer <token>". Every refusal answers {success: false, reason, message} with words the page shows.
if (str_starts_with($action, 'dash_')) {
    $dashboard = new OwnerDashboard($pdo, $platformConfig);
    $dashIp = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    $dashBody = $method === 'POST' ? requestBody() : [];
    $dashText = static fn (string $key): string => is_string($dashBody[$key] ?? null) ? (string) $dashBody[$key] : '';
    $dashWant = static function (string $wanted) use ($method): void {
        if ($method !== $wanted) {
            jsonResponse(['success' => false, 'reason' => 'bad_request', 'message' => 'Use ' . $wanted . ' for this.'], 405);
        }
    };
    // The periods a report covers, chosen by the page in the owner's own local time: `bounds` UTC instants (sales) and
    // `dates` the same edges as plain dates (expenses), ascending, one more edge than periods.
    $dashPeriods = static function (int $maxEdges): array {
        $bounds = array_values(array_filter(explode(',', (string) ($_GET['bounds'] ?? '')), static fn (string $v): bool => $v !== ''));
        $dates = array_values(array_filter(explode(',', (string) ($_GET['dates'] ?? '')), static fn (string $v): bool => $v !== ''));
        $instant = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/';
        $plainDate = '/^\d{4}-\d{2}-\d{2}$/';
        $valid = count($bounds) >= 2 && count($bounds) <= $maxEdges && count($dates) === count($bounds);
        for ($i = 0; $valid && $i < count($bounds); $i++) {
            $valid = preg_match($instant, $bounds[$i]) === 1 && preg_match($plainDate, $dates[$i]) === 1
                && strtotime($bounds[$i]) !== false && strtotime($dates[$i]) !== false
                && ($i === 0 || (strcmp($bounds[$i], $bounds[$i - 1]) > 0 && strcmp($dates[$i], $dates[$i - 1]) > 0));
        }
        if (!$valid) {
            jsonResponse(['success' => false, 'reason' => 'bad_request', 'message' => 'bounds and dates must be 2 to ' . $maxEdges . ' matching, increasing edges (UTC instants like 2026-11-12T00:00:00.000Z and dates like 2026-11-12).'], 422);
        }
        if ((strtotime($dates[count($dates) - 1]) - strtotime($dates[0])) / 86400 > 400) {
            jsonResponse(['success' => false, 'reason' => 'bad_request', 'message' => 'A report covers at most 400 days.'], 422);
        }
        return [$bounds, $dates];
    };
    try {
        // Signing up, in, and resetting a forgotten password: no session yet.
        if ($action === 'dash_sign_up') {
            $dashWant('POST');
            $dashboard->startSignUp($dashText('email'), $dashText('name'), $dashText('password'), $dashIp);
            jsonResponse(['success' => true, 'message' => 'We sent a 6-digit code to your email. Enter it to finish.']);
        }
        if ($action === 'dash_sign_up_finish') {
            $dashWant('POST');
            $made = $dashboard->finishSignUp($dashText('email'), $dashText('code'), $dashIp);
            jsonResponse(['success' => true, 'token' => $made['token'], 'account' => $made['account'], 'shops' => []], 201);
        }
        if ($action === 'dash_sign_in') {
            $dashWant('POST');
            $signedIn = $dashboard->signIn($dashText('email'), $dashText('password'), $dashIp);
            jsonResponse(['success' => true, 'token' => $signedIn['token'], 'account' => $signedIn['account']]);
        }
        if ($action === 'dash_reset') {
            $dashWant('POST');
            $dashboard->startReset($dashText('email'), $dashIp);
            jsonResponse(['success' => true, 'message' => 'If there is a dashboard account for this email, we sent it a 6-digit code.']);
        }
        if ($action === 'dash_reset_finish') {
            $dashWant('POST');
            $reset = $dashboard->finishReset($dashText('email'), $dashText('code'), $dashText('password'), $dashIp);
            jsonResponse(['success' => true, 'token' => $reset['token'], 'account' => $reset['account']]);
        }

        // Everything else needs a signed-in account.
        $dashToken = preg_match('/^Bearer\s+([0-9a-f]{64})$/i', trim(headerValue('Authorization')), $dashMatch) === 1 ? strtolower($dashMatch[1]) : '';
        $dashAccount = $dashToken === '' ? null : $dashboard->session($dashToken);
        if ($dashAccount === null) {
            jsonResponse(['success' => false, 'reason' => 'signed_out', 'message' => 'Please sign in again.'], 401);
        }
        $dashAccountId = (int) $dashAccount['id'];

        if ($action === 'dash_sign_out') {
            $dashWant('POST');
            $dashboard->signOut($dashToken);
            jsonResponse(['success' => true]);
        }
        if ($action === 'dash_me') {
            $dashWant('GET');
            jsonResponse(['success' => true, 'account' => OwnerDashboard::publicAccount($dashAccount), 'shops' => $dashboard->links($dashAccountId)]);
        }
        if ($action === 'dash_link') {
            $dashWant('POST');
            $linked = $dashboard->link($dashAccount, $dashText('code'), $dashIp);
            jsonResponse(['success' => true, 'shop' => $linked, 'shops' => $dashboard->links($dashAccountId)], 201);
        }
        if ($action === 'dash_unlink') {
            $dashWant('POST');
            $dashboard->unlink($dashAccountId, (int) ($dashBody['link_id'] ?? 0));
            jsonResponse(['success' => true, 'shops' => $dashboard->links($dashAccountId)]);
        }
        // Every linked shop side by side: for each, the figures of each period (today, this week...). A shop that cannot
        // be shown says why (removed from the shop's devices, or no paid license) instead of failing the whole page.
        if ($action === 'dash_overview') {
            $dashWant('GET');
            [$bounds, $dates] = $dashPeriods(17);
            $shops = [];
            foreach ($dashboard->links($dashAccountId) as $link) {
                $entry = ['link_id' => $link['link_id'], 'shop_id' => $link['shop_id'], 'name' => $link['name'], 'linked_at' => $link['linked_at']];
                try {
                    $shop = $dashboard->shopFor($dashAccountId, $link['link_id']);
                    $entry['name'] = $shop['name'];
                    $entry['status'] = 'ok';
                    $entry['periods'] = LiteReport::days($pdo, $shop['shop_id'], $bounds, $dates);
                    $entry['presence'] = $dashboard->presence($shop['shop_id']);
                    $entry['viewers'] = $dashboard->viewers($shop['shop_id'], $dashAccountId);
                } catch (DashboardRefusal $why) {
                    $entry['status'] = $why->reason;
                    $entry['message'] = $why->getMessage();
                }
                $shops[] = $entry;
            }
            jsonResponse(['success' => true, 'server_time' => gmdate('Y-m-d\TH:i:s\Z'), 'shops' => $shops]);
        }
        // One shop: totals, the chart (each day, or each month for a long range), top products, cashiers, and the lists.
        if ($action === 'dash_shop') {
            $dashWant('GET');
            [$bounds, $dates] = $dashPeriods(120);
            $shop = $dashboard->shopFor($dashAccountId, (int) ($_GET['link_id'] ?? 0));
            jsonResponse(['success' => true, 'server_time' => gmdate('Y-m-d\TH:i:s\Z'), 'shop' => $shop, 'presence' => $dashboard->presence($shop['shop_id']), 'viewers' => $dashboard->viewers($shop['shop_id'], $dashAccountId), 'business' => DashboardReport::business($pdo, $shop['shop_id'])] + DashboardReport::shop($pdo, $shop['shop_id'], $bounds, $dates));
        }
        // One sale's receipt (the lists link to it): to view, print, save or share.
        if ($action === 'dash_receipt') {
            $dashWant('GET');
            $shop = $dashboard->shopFor($dashAccountId, (int) ($_GET['link_id'] ?? 0));
            $found = DashboardReport::receipt($pdo, $shop['shop_id'], (string) ($_GET['sale_id'] ?? ''));
            if ($found === null) {
                jsonResponse(['success' => false, 'reason' => 'not_found', 'message' => 'That sale was not found in this shop.'], 404);
            }
            jsonResponse(['success' => true, 'shop' => $shop] + $found);
        }
        if ($action === 'dash_stock') {
            $dashWant('GET');
            $shop = $dashboard->shopFor($dashAccountId, (int) ($_GET['link_id'] ?? 0));
            jsonResponse(['success' => true, 'server_time' => gmdate('Y-m-d\TH:i:s\Z'), 'shop' => $shop, 'stock' => DashboardReport::stock($pdo, $shop['shop_id'])]);
        }
    } catch (DashboardRefusal $refusal) {
        jsonResponse(['success' => false, 'reason' => $refusal->reason, 'message' => $refusal->getMessage()], $refusal->status);
    }
    jsonResponse(['success' => false, 'reason' => 'not_found', 'message' => 'Unknown dashboard action.'], 404);
}

// The shop's Reports for the lite till: sales, cash / M-Pesa received, expenses and profit over a period, added up across
// EVERY device of the shop by the apps' own rules (see LiteReport). The till chooses the period in the iPad's own local
// time and sends it as UTC instants (sales) and plain dates (expenses); this only compares.
if ($action === 'lite_report' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    refuseWithoutLicense($pdo, $client, 'sync');
    if ($client['channel'] !== 'lite') {
        jsonResponse(['success' => false, 'message' => 'The shop report view is only for lite tills.'], 403);
    }
    $fromUtc = (string) ($_GET['from_utc'] ?? '');
    $toUtc = (string) ($_GET['to_utc'] ?? '');
    $fromDate = (string) ($_GET['from_date'] ?? '');
    $toDate = (string) ($_GET['to_date'] ?? '');
    $instant = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/';
    $plainDate = '/^\d{4}-\d{2}-\d{2}$/';
    if (!preg_match($instant, $fromUtc) || !preg_match($instant, $toUtc) || !preg_match($plainDate, $fromDate) || !preg_match($plainDate, $toDate)
        || strtotime($fromUtc) === false || strtotime($toUtc) === false || strtotime($fromDate) === false || strtotime($toDate) === false) {
        jsonResponse(['success' => false, 'message' => 'from_utc, to_utc (like 2026-11-12T00:00:00.000Z) and from_date, to_date (like 2026-11-12) are required.'], 422);
    }
    $days = (strtotime($toDate) - strtotime($fromDate)) / 86400;
    if (strcmp($toUtc, $fromUtc) <= 0 || $days < 1 || $days > 400) {
        jsonResponse(['success' => false, 'message' => 'The period must end after it starts and be at most 400 days.'], 422);
    }
    jsonResponse([
        'success' => true,
        'shop_id' => (int) $client['shop_id'],
        'server_time' => gmdate('Y-m-d\TH:i:s\Z'),
        'report' => LiteReport::build($pdo, (int) $client['shop_id'], $fromUtc, $toUtc, $fromDate, $toDate, ($_GET['records'] ?? '') === '1'),
    ]);
}

// One sale of the shop with its lines and what is still left to refund on each (see LiteSale): what the lite till needs to
// offer a refund of a sale that any device of the shop made. Read-only.
if ($action === 'lite_sale' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    refuseWithoutLicense($pdo, $client, 'sync');
    if ($client['channel'] !== 'lite') {
        jsonResponse(['success' => false, 'message' => 'The shop sale view is only for lite tills.'], 403);
    }
    $saleId = (string) ($_GET['id'] ?? '');
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $saleId) !== 1) {
        jsonResponse(['success' => false, 'message' => 'id must be the id of a sale.'], 422);
    }
    $found = LiteSale::find($pdo, (int) $client['shop_id'], $saleId);
    if ($found === null) {
        jsonResponse(['success' => false, 'message' => 'The shop has no such sale.'], 404);
    }
    jsonResponse(array_merge(['success' => true, 'shop_id' => (int) $client['shop_id'], 'server_time' => gmdate('Y-m-d\TH:i:s\Z')], $found));
}

// The lite till's dashboard: sales, transactions, profit and expenses for each of several consecutive periods (today,
// yesterday, the last 7 days...), by the same rules as lite_report. The till chooses the periods in its own local time:
// `bounds` are their edges as UTC instants and `dates` the same edges as plain dates (one more edge than periods).
if ($action === 'lite_dashboard' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    refuseWithoutLicense($pdo, $client, 'sync');
    if ($client['channel'] !== 'lite') {
        jsonResponse(['success' => false, 'message' => 'The shop dashboard view is only for lite tills.'], 403);
    }
    $bounds = array_values(array_filter(explode(',', (string) ($_GET['bounds'] ?? '')), static fn (string $v): bool => $v !== ''));
    $dates = array_values(array_filter(explode(',', (string) ($_GET['dates'] ?? '')), static fn (string $v): bool => $v !== ''));
    $instant = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/';
    $plainDate = '/^\d{4}-\d{2}-\d{2}$/';
    $valid = count($bounds) >= 2 && count($bounds) <= 17 && count($dates) === count($bounds);
    for ($i = 0; $valid && $i < count($bounds); $i++) {
        $valid = preg_match($instant, $bounds[$i]) === 1 && preg_match($plainDate, $dates[$i]) === 1
            && strtotime($bounds[$i]) !== false && strtotime($dates[$i]) !== false
            && ($i === 0 || (strcmp($bounds[$i], $bounds[$i - 1]) > 0 && strcmp($dates[$i], $dates[$i - 1]) > 0));
    }
    if (!$valid) {
        jsonResponse(['success' => false, 'message' => 'bounds and dates must be 2 to 17 matching, increasing edges (UTC instants like 2026-11-12T00:00:00.000Z and dates like 2026-11-12).'], 422);
    }
    $spanDays = (strtotime($dates[count($dates) - 1]) - strtotime($dates[0])) / 86400;
    if ($spanDays > 400) {
        jsonResponse(['success' => false, 'message' => 'The dashboard covers at most 400 days.'], 422);
    }
    jsonResponse([
        'success' => true,
        'shop_id' => (int) $client['shop_id'],
        'server_time' => gmdate('Y-m-d\TH:i:s\Z'),
        'days' => LiteReport::days($pdo, (int) $client['shop_id'], $bounds, $dates),
    ]);
}

if ($action === 'pull_changes' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    refuseWithoutLicense($pdo, $client, 'sync');
    $since = max(0, (int) ($_GET['since'] ?? 0));

    $stmt = $pdo->prepare('
        SELECT id, table_name, row_id, device_id, local_rev, updated_at, payload
        FROM sync_changes
        WHERE shop_id = ? AND id > ?
        ORDER BY id ASC
        LIMIT 500
    ');
    $stmt->execute([$client['shop_id'], $since]);
    $rows = $stmt->fetchAll();

    $changes = array_map(static function (array $row): array {
        return [
            'id' => (int) $row['id'],
            'table_name' => $row['table_name'],
            'row_id' => $row['row_id'],
            'device_id' => $row['device_id'],
            'local_rev' => (int) $row['local_rev'],
            'updated_at' => $row['updated_at'],
            'payload' => json_decode($row['payload'], true),
        ];
    }, $rows);

    $nextCursor = $changes === [] ? $since : end($changes)['id'];

    jsonResponse(['success' => true, 'changes' => $changes, 'next_cursor' => $nextCursor, 'has_more' => count($rows) === 500]);
}

/**
 * Settings > Payment Settings (app 2.1.16): how the shop takes M-Pesa prompts - Paystack, its own Daraja keys, or both
 * with one chosen. Every device of the shop may read it (never the keys: only their last 4 characters).
 */
if ($action === 'payment_options' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    jsonResponse(['success' => true] + DarajaPayments::publicView(DarajaPayments::options($pdo, (int) $client['shop_id'])));
}

/**
 * Changing them is for the shop's main device only, in the installed app (the same rule as the payout details): where the
 * shop's money goes. New Daraja keys are tried with Safaricom before they are kept.
 */
if ($action === 'payment_options_save' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    if (!$client['is_owner']) {
        jsonResponse(['success' => false, 'message' => 'Only the device that originally set up this shop can change the payment settings.'], 403);
    }
    if (in_array($client['channel'], ['browser', 'lite'], true)) {
        jsonResponse(['success' => false, 'message' => 'Payment settings cannot be changed from a browser session. Use the installed app on a phone or PC instead.'], 403);
    }
    refuseWithoutLicense($pdo, $client, 'payments');
    refuseDuringTrial($pdo, $platformConfig, $client, 'payments');
    try {
        $saved = DarajaPayments::save($pdo, (int) $client['shop_id'], (int) $client['id'], requestBody(), darajaVault($platformConfig), darajaClientFor($platformConfig));
    } catch (\InvalidArgumentException $e) {
        jsonResponse(['success' => false, 'message' => $e->getMessage()], 422);
    }
    jsonResponse(['success' => true] + DarajaPayments::publicView($saved));
}

if ($action === 'save_settlement_details' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    refuseWithoutLicense($pdo, $client, 'payments');
    refuseDuringTrial($pdo, $platformConfig, $client, 'payments');
    // Redirecting where a shop's real money gets paid out is far more
    // consequential than the sync access every joined device needs -
    // see clients.is_owner's schema comment for the full story. A
    // non-owner device (anyone who joined via invite code, including a
    // shared/leaked one) can still read settlement status via
    // client_status, just not change it.
    if (!$client['is_owner']) {
        jsonResponse(['success' => false, 'message' => 'Only the device that originally set up this shop can change settlement details.'], 403);
    }
    // Independent of is_owner above, not a replacement for it: a browser
    // build's own first-run setup could otherwise register a brand-new
    // shop and legitimately BE its owner - the channel gate exists
    // specifically so "owner" still isn't enough once the device is a
    // browser tab. See clients.channel's own schema comment.
    if (in_array($client['channel'], ['browser', 'lite'], true)) {
        jsonResponse(['success' => false, 'message' => 'Settlement details cannot be changed from a browser session. Use the installed app on a phone or PC instead.'], 403);
    }

    $body = requestBody();
    $businessName = trim((string) ($body['business_name'] ?? ''));
    $settlementType = trim((string) ($body['settlement_type'] ?? ''));
    $bankCode = trim((string) ($body['bank_code'] ?? ''));
    $accountNumber = trim((string) ($body['account_number'] ?? ''));

    if ($businessName === '' || !in_array($settlementType, ['bank', 'mpesa'], true) || $bankCode === '' || $accountNumber === '') {
        jsonResponse(['success' => false, 'message' => 'business_name, settlement_type, bank_code, and account_number are all required.'], 422);
    }

    $platformConfig = require __DIR__ . '/../config/platform.php';
    $percentageCharge = 0.0;
    $existingSubaccountCode = (string) ($client['subaccount_code'] ?? '');

    try {
        $paystack = new PaystackClient();
        $result = $existingSubaccountCode !== ''
            ? $paystack->updateSubaccount($existingSubaccountCode, $businessName, $bankCode, $accountNumber, $percentageCharge)
            : $paystack->createSubaccount($businessName, $bankCode, $accountNumber, $percentageCharge);
    } catch (\Throwable $e) {
        jsonResponse(['success' => false, 'message' => 'Could not reach Paystack: ' . $e->getMessage()], 502);
    }

    if (($result['body']['status'] ?? false) !== true) {
        jsonResponse(['success' => false, 'message' => (string) ($result['body']['message'] ?? 'Paystack rejected the settlement details.')], 422);
    }

    $data = $result['body']['data'] ?? [];
    $subaccountCode = (string) ($data['subaccount_code'] ?? $existingSubaccountCode);
    $accountName = (string) ($data['account_name'] ?? '');
    $isVerified = (bool) ($data['is_verified'] ?? false);

    // Shop-scoped (not client-scoped): a shop has one settlement account
    // regardless of which device fills this form in, so every other
    // device already in this shop - and any device that joins later via
    // invite code - sees the same settled status immediately.
    $update = $pdo->prepare('
        UPDATE shops
        SET business_name = ?, settlement_type = ?, bank_code = ?, account_number = ?, account_name = ?,
            subaccount_code = ?, percentage_charge = ?, is_verified = ?
        WHERE id = ?
    ');
    $update->execute([
        $businessName, $settlementType, $bankCode, $accountNumber, $accountName,
        $subaccountCode, $percentageCharge, $isVerified ? 1 : 0, $client['shop_id'],
    ]);

    jsonResponse(['success' => true, 'subaccount_code' => $subaccountCode, 'is_verified' => $isVerified, 'account_name' => $accountName]);
}

if ($action === 'client_status' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    // Never refused for the license (the apps read a refusal here as "this device was removed"): it only keeps the
    // shop's license check fresh, briefly, when it is old.
    refreshShopLicenseIfOld($pdo, $platformConfig, $client, 5);
    // A browser client never sees where a shop's money actually goes -
    // not even read-only, not even as the shop's own owner (see
    // save_settlement_details' matching gate and clients.channel's
    // schema comment for why is_owner alone isn't the boundary here).
    // shop_id/status/is_owner stay - every other consumer of this
    // response (sync_service.dart, license_service.dart,
    // shop_safety_service.dart) only ever reads those three fields, never
    // the settlement ones, confirmed by inspection before adding this.
    $isBrowser = in_array($client['channel'], ['browser', 'lite'], true);
    jsonResponse([
        'success' => true,
        'shop_id' => (int) $client['shop_id'],
        'status' => $client['status'],
        'business_name' => $isBrowser ? null : $client['business_name'],
        'settlement_type' => $isBrowser ? null : $client['settlement_type'],
        'bank_code' => $isBrowser ? null : $client['bank_code'],
        'account_number' => $isBrowser ? null : $client['account_number'],
        'account_name' => $isBrowser ? null : $client['account_name'],
        'subaccount_code' => $isBrowser ? null : $client['subaccount_code'],
        'is_verified' => $isBrowser ? false : (bool) $client['is_verified'],
        // Lets the app show/hide or disable the settlement form up
        // front instead of a non-owner device filling it in and only
        // then hitting save_settlement_details' 403.
        'is_owner' => (bool) $client['is_owner'],
        // What the shop's main device last reported about its license (null until
        // it has), and this server's clock to count it against - so a joined
        // device follows the main device's license over the internet too.
        'license' => shopLicenseView($client),
        'server_time' => gmdate('Y-m-d\TH:i:s\Z'),
    ]);
}

/**
 * The shop's license as joined devices see it: {state: active|expired|revoked,
 * valid_until: UTC ISO-8601 or null, never_expires, checked_at: ms}. Null when the
 * shop's main device has never reported one.
 */
function shopLicenseView(array $client): ?array
{
    $state = (string) ($client['license_state'] ?? '');
    if ($state === '') {
        return null;
    }
    $validUntil = $client['license_valid_until'] ?? null;
    return [
        'state' => $state,
        'valid_until' => $validUntil === null
            ? null
            : (new \DateTimeImmutable((string) $validUntil, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
        'never_expires' => $state === 'active' && $validUntil === null,
        'checked_at' => ($client['license_checked_at'] ?? null) === null ? null : (int) $client['license_checked_at'],
    ];
}

/**
 * The shop's MAIN device tells the platform what its license is - what the license
 * server last said about it - so every device that joined the shop can follow it
 * (client_status carries it back). Only the founding, native device may report:
 * it is the one that holds the license. A report older than what is stored is
 * ignored (the newest word from the license server wins), and one dated in the
 * future - a wrong clock - is treated as "now" so it cannot outrank every honest
 * report after it.
 */
if ($action === 'report_shop_license' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    if (!(bool) $client['is_owner'] || in_array($client['channel'], ['browser', 'lite'], true)) {
        jsonResponse(['success' => false, 'message' => "Only the shop's main device can report its license."], 403);
    }
    $body = requestBody();
    $state = (string) ($body['state'] ?? '');
    if (!in_array($state, ['active', 'expired', 'revoked'], true)) {
        jsonResponse(['success' => false, 'message' => 'state must be active, expired or revoked.'], 422);
    }
    $validUntil = null;
    $rawValidUntil = $body['valid_until'] ?? null;
    if ($rawValidUntil !== null && $rawValidUntil !== '') {
        try {
            $validUntil = (new \DateTimeImmutable((string) $rawValidUntil))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            jsonResponse(['success' => false, 'message' => 'valid_until is not a date.'], 422);
        }
    }
    $nowMs = (int) floor(microtime(true) * 1000);
    $checkedAt = isset($body['checked_at']) && is_numeric($body['checked_at']) ? (int) $body['checked_at'] : $nowMs;
    if ($checkedAt <= 0 || $checkedAt > $nowMs + 60000) {
        $checkedAt = $nowMs;
    }
    $update = $pdo->prepare('
        UPDATE shops SET license_state = ?, license_valid_until = ?, license_checked_at = ?
        WHERE id = ? AND (license_checked_at IS NULL OR license_checked_at <= ?)
    ');
    $update->execute([$state, $validUntil, $checkedAt, $client['shop_id'], $checkedAt]);
    // What the main device says is kept for its joined devices; what counts for the platform is asked of the license
    // server itself (LicenseCheck) - at most every few hours per shop.
    refreshShopLicenseIfOld($pdo, $platformConfig, $client, 8);
    jsonResponse(['success' => true]);
}

if ($action === 'list_banks' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    // No legitimate reason a browser client would ever need this list -
    // it only exists to populate save_settlement_details' form, which is
    // already unconditionally blocked for this channel above.
    if (in_array($client['channel'], ['browser', 'lite'], true)) {
        jsonResponse(['success' => false, 'message' => 'Not available from a browser session.'], 403);
    }

    try {
        $result = (new PaystackClient())->listBanks();
    } catch (\Throwable $e) {
        jsonResponse(['success' => false, 'message' => 'Could not reach Paystack: ' . $e->getMessage()], 502);
    }

    // Paystack's own list has duplicate (name, code) entries - dedupe by
    // code so the phone's picker doesn't show the same option twice.
    $seen = [];
    $banks = [];
    foreach ($result['body']['data'] ?? [] as $bank) {
        $code = (string) ($bank['code'] ?? '');
        if ($code === '' || isset($seen[$code])) {
            continue;
        }
        $seen[$code] = true;
        $banks[] = ['name' => (string) ($bank['name'] ?? ''), 'code' => $code, 'type' => (string) ($bank['type'] ?? '')];
    }
    jsonResponse(['success' => true, 'banks' => $banks]);
}

if ($action === 'initialize_transaction' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    refuseWithoutLicense($pdo, $client, 'payments');
    refuseDuringTrial($pdo, $platformConfig, $client, 'payments');
    // $client['status'] is a per-device fact (registration grace window,
    // admin disable - the latter already rejected inside requireClient)
    // and no longer means "settled" now that settlement is shop-scoped -
    // subaccount_code is the only real gate, and it's the same for every
    // device in this shop regardless of which one filled the form in.
    if (!DarajaPayments::options($pdo, (int) $client['shop_id'])['paystack_enabled']) {
        jsonResponse(['status' => false, 'message' => 'Paystack is turned off in Settings > Payment Settings.'], 422);
    }
    if (empty($client['subaccount_code'])) {
        jsonResponse(['status' => false, 'message' => 'Complete payment settings before accepting Paystack payments.'], 422);
    }

    $body = requestBody();
    $amount = (int) ($body['amount'] ?? 0);
    $reference = trim((string) ($body['reference'] ?? ''));
    $email = trim((string) ($body['email'] ?? ''));
    $currency = trim((string) ($body['currency'] ?? '')) ?: 'KES';

    // Upper bound is defense-in-depth for transactions.amount_minor
    // (a 32-bit INT column, max ~2.1 billion) - 100,000,000 minor units
    // (1,000,000 KES) is already far beyond any real single POS sale.
    if ($amount < 1 || $amount > 100_000_000 || $reference === '' || $email === '') {
        jsonResponse(['status' => false, 'message' => 'amount, reference, and email are required.'], 422);
    }

    $metadata = ['client_id' => $client['id'], 'device_label' => $client['device_label'], 'source' => 'NexaPOS'];

    // $email is the shop's shared default (every app sends it). Paystack blocks a business that
    // sends one address for all its payments, so it is replaced by the payment's own:
    // s<shop>-<the payment's number> - never the customer's phone number (owner, 2026-12-05).
    $paystackEmail = PaystackClient::customerEmail((int) $client['shop_id'], nextPaymentNumber($pdo, (int) $client['shop_id'], $reference));

    try {
        $result = (new PaystackClient())->initializeTransaction($amount, $reference, $paystackEmail, $currency, $client['subaccount_code'], $metadata, ($body['return_to_app'] ?? false) === true, ($body['return_to'] ?? '') === 'web', ($body['return_to'] ?? '') === 'lite');
    } catch (\Throwable $e) {
        jsonResponse(['status' => false, 'message' => 'Could not reach Paystack: ' . $e->getMessage()], 502);
    }

    if (($result['body']['status'] ?? false) === true) {
        // Paystack has already created a real, chargeable session by
        // this point - the customer must still get $result['body']'s
        // real authorization URL back regardless of what happens here,
        // so a failed INSERT (duplicate reference, or any other error)
        // is logged, not thrown - losing local tracking of a real
        // transaction is bad, but turning it into a 500 that blocks the
        // customer from paying at all is worse. reference is UNIQUE;
        // this is the same "catch, don't crash" shape as leads.email in
        // nexapos_license.
        try {
            $insert = $pdo->prepare('
                INSERT INTO transactions (client_id, reference, amount_minor, currency, subaccount_code)
                VALUES (?, ?, ?, ?, ?)
            ');
            $insert->execute([$client['id'], $reference, $amount, $currency, $client['subaccount_code']]);
        } catch (\Throwable $e) {
            error_log('[nexapos_platform] Could not record transaction (reference=' . $reference . '): ' . $e->getMessage());
        }
    }

    jsonResponse($result['body'], $result['http_code']);
}

/**
 * "Send an M-Pesa prompt": charges a customer's phone directly (STK push), for devices whose browser cannot open
 * Paystack's payment page (the old iPad's Lite till). Same rules as initialize_transaction - the shop's payout
 * account is required, the amount is bounded, the sale's own number is the reference, Paystack sees a per-payment
 * email - plus a Kenyan mobile number, KES only, and a limit on how many prompts one device can send.
 * The result is read afterwards with verify_transaction by the same reference.
 */
if ($action === 'charge_mobile_money' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    refuseWithoutLicense($pdo, $client, 'payments');
    refuseDuringTrial($pdo, $platformConfig, $client, 'payments');
    // Settings > Payment Settings (app 2.1.16): the prompt goes the way the shop chose - Paystack (as before), or its own
    // Safaricom Daraja keys. Every app and the lite till ask the same way and check it with verify_transaction.
    $paymentOptions = DarajaPayments::options($pdo, (int) $client['shop_id']);
    $promptRoute = DarajaPayments::promptRoute($paymentOptions);
    if ($promptRoute === null) {
        jsonResponse(['status' => false, 'message' => 'M-Pesa prompts are turned off in Settings > Payment Settings.'], 422);
    }
    if ($promptRoute === 'daraja') {
        $body = requestBody();
        $amount = (int) ($body['amount'] ?? 0);
        $reference = trim((string) ($body['reference'] ?? ''));
        $currency = trim((string) ($body['currency'] ?? '')) ?: 'KES';
        $phone = PaystackClient::mpesaPhone((string) ($body['phone'] ?? ''));
        if ($amount < 1 || $amount > 100_000_000 || $reference === '' || strlen($reference) > 60) {
            jsonResponse(['status' => false, 'message' => 'amount and reference are required.'], 422);
        }
        if ($currency !== 'KES') {
            jsonResponse(['status' => false, 'message' => 'M-Pesa prompts are only for payments in KES.'], 422);
        }
        if ($phone === null) {
            jsonResponse(['status' => false, 'message' => 'Enter the customer\'s Kenyan mobile number, like 0712 345 678.'], 422);
        }
        [$httpStatus, $answer] = DarajaPayments::send($pdo, $client, $paymentOptions, darajaVault($platformConfig), darajaClientFor($platformConfig),
            $amount, $reference, $phone, (string) ($platformConfig['public_url'] ?? ''));
        jsonResponse($answer, $httpStatus);
    }
    if (empty($client['subaccount_code'])) {
        jsonResponse(['status' => false, 'message' => 'Complete payment settings before accepting Paystack payments.'], 422);
    }

    $body = requestBody();
    $amount = (int) ($body['amount'] ?? 0);
    $reference = trim((string) ($body['reference'] ?? ''));
    $currency = trim((string) ($body['currency'] ?? '')) ?: 'KES';
    $phone = PaystackClient::mpesaPhone((string) ($body['phone'] ?? ''));

    if ($amount < 1 || $amount > 100_000_000 || $reference === '' || strlen($reference) > 60) {
        jsonResponse(['status' => false, 'message' => 'amount and reference are required.'], 422);
    }
    if ($currency !== 'KES') {
        jsonResponse(['status' => false, 'message' => 'M-Pesa prompts are only for payments in KES.'], 422);
    }
    if ($phone === null) {
        jsonResponse(['status' => false, 'message' => 'Enter the customer\'s Kenyan mobile number, like 0712 345 678.'], 422);
    }

    // Not a way to spam a phone: at most 12 prompts per device in any 10 minutes.
    try {
        $recent = $pdo->prepare('SELECT COUNT(*) FROM transactions WHERE client_id = ? AND created_at > (NOW() - INTERVAL 10 MINUTE)');
        $recent->execute([$client['id']]);
        if ((int) $recent->fetchColumn() >= 12) {
            jsonResponse(['status' => false, 'message' => 'Too many payment requests from this device. Wait a few minutes and try again.'], 429);
        }
    } catch (\Throwable $e) {
        error_log('[nexapos_platform] Could not check the prompt limit: ' . $e->getMessage());
    }

    $metadata = ['client_id' => $client['id'], 'device_label' => $client['device_label'], 'source' => 'NexaPOS'];
    // The payment's own address, s<shop>-<the payment's number> - never the customer's phone number.
    $paystackEmail = PaystackClient::customerEmail((int) $client['shop_id'], nextPaymentNumber($pdo, (int) $client['shop_id'], $reference));

    try {
        $result = (new PaystackClient())->chargeMpesa($amount, $reference, $paystackEmail, $currency, $client['subaccount_code'], $metadata, $phone);
    } catch (\Throwable $e) {
        jsonResponse(['status' => false, 'message' => 'Could not reach Paystack: ' . $e->getMessage()], 502);
    }

    // Only a prompt that really went out (or a payment already made) is kept; anything else sent nothing to the
    // customer, so it is reported as a failure and nothing is recorded.
    $accepted = ($result['body']['status'] ?? false) === true
        && in_array((string) ($result['body']['data']['status'] ?? ''), ['pay_offline', 'pending', 'success'], true);
    if (!$accepted) {
        $why = trim((string) ($result['body']['data']['message'] ?? ($result['body']['message'] ?? '')));
        jsonResponse(['status' => false, 'message' => 'The M-Pesa prompt could not be sent' . ($why !== '' ? ': ' . $why : '.')], $result['http_code'] >= 400 ? $result['http_code'] : 422);
    }

    try {
        $insert = $pdo->prepare('
            INSERT INTO transactions (client_id, reference, amount_minor, currency, subaccount_code)
            VALUES (?, ?, ?, ?, ?)
        ');
        $insert->execute([$client['id'], $reference, $amount, $currency, $client['subaccount_code']]);
    } catch (\Throwable $e) {
        // Like initialize_transaction: the prompt is already with the customer, so losing the local record is
        // logged rather than turned into an error.
        error_log('[nexapos_platform] Could not record transaction (reference=' . $reference . '): ' . $e->getMessage());
    }

    jsonResponse($result['body'], $result['http_code']);
}

if ($action === 'verify_transaction' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    $reference = trim((string) ($_GET['reference'] ?? ''));
    if ($reference === '') {
        jsonResponse(['status' => false, 'message' => 'reference is required.'], 422);
    }
    // A prompt sent on the shop's own Daraja keys: answered in Paystack's words, after asking Safaricom when it is not over.
    $darajaPayment = DarajaPayments::find($pdo, (int) $client['shop_id'], $reference);
    if ($darajaPayment !== null) {
        $darajaPayment = DarajaPayments::refresh($pdo, $darajaPayment, DarajaPayments::options($pdo, (int) $client['shop_id']),
            darajaVault($platformConfig), darajaClientFor($platformConfig));
        jsonResponse(DarajaPayments::verifyAnswer($darajaPayment));
    }

    try {
        $paystack = new PaystackClient();
        $reconciler = new PaymentReconciler($pdo, [$paystack, 'verifyTransaction']);
        $verification = $reconciler->verifyForClient($reference, (int) $client['id']);
    } catch (\Throwable $e) {
        jsonResponse(['status' => false, 'message' => 'Could not reach Paystack: ' . $e->getMessage()], 502);
    }

    if ($verification['outcome'] === 'not_found') {
        jsonResponse(['status' => false, 'message' => 'Transaction not found.'], 404);
    }
    if ($verification['outcome'] === 'mismatch') {
        jsonResponse(['status' => false, 'message' => 'Transaction verification details did not match the original request.'], 409);
    }

    $result = $verification['paystack_result'];
    jsonResponse($result['body'], $result['http_code']);
}

/**
 * IntaSend's sibling of initialize_transaction - deliberately has no
 * subaccount_code-style gate, since collecting into a wallet needs no
 * settlement details (see ensureIntaSendWallet's doc). Every device in
 * every shop can accept an IntaSend payment the moment it's registered.
 */
if ($action === 'intasend_collect' && $method === 'POST') {
    $client = Auth::requireClient($pdo);
    refuseWithoutLicense($pdo, $client, 'payments');
    refuseDuringTrial($pdo, $platformConfig, $client, 'payments');
    $body = requestBody();
    $amount = (int) ($body['amount'] ?? 0);
    $reference = trim((string) ($body['reference'] ?? ''));
    $phone = trim((string) ($body['phone_number'] ?? ''));
    $name = trim((string) ($body['name'] ?? '')) ?: null;
    $email = trim((string) ($body['email'] ?? '')) ?: null;

    // Same upper bound as initialize_transaction, same reasoning.
    if ($amount < 1 || $amount > 100_000_000 || $reference === '') {
        jsonResponse(['status' => false, 'message' => 'amount and reference are required.'], 422);
    }
    // Kenyan MSISDN in international format (2547xxxxxxxx / 2541xxxxxxxx)
    // - the shape IntaSend's M-Pesa STK push expects. The app is
    // expected to have already normalized a local "07xx"/"+254 7xx"
    // entry before this call; this is a server-side safety net, not the
    // primary UX validation.
    if (!preg_match('/^254\d{9}$/', $phone)) {
        jsonResponse(['status' => false, 'message' => 'Enter a valid M-Pesa number, starting with 254.'], 422);
    }

    try {
        $intasend = new IntaSendClient();
        $walletId = ensureIntaSendWallet($pdo, $client, $intasend);
        $result = $intasend->mpesaStkPush($amount, $phone, $reference, $name, $email, $walletId);
    } catch (\Throwable $e) {
        jsonResponse(['status' => false, 'message' => 'Could not reach IntaSend: ' . $e->getMessage()], 502);
    }

    $invoice = (array) ($result['body']['invoice'] ?? []);
    // Both field names seen across IntaSend's own official SDK example
    // (invoice_id) and their prose docs' sample JSON (id) - see
    // IntaSendClient's class doc. Accepting either is cheap insurance
    // against exactly the kind of drift that already happened once.
    $invoiceId = trim((string) ($invoice['invoice_id'] ?? $invoice['id'] ?? ''));
    if ($result['http_code'] >= 400 || $invoiceId === '') {
        $message = (string) ($result['body']['detail'] ?? $result['body']['message'] ?? 'IntaSend did not accept the request.');
        jsonResponse(['status' => false, 'message' => $message], $result['http_code'] >= 400 ? $result['http_code'] : 502);
    }

    // Same "don't turn a real charge attempt into a 500" reasoning as
    // initialize_transaction's own insert - the STK push has already
    // been sent to the customer's phone by this point.
    try {
        $insert = $pdo->prepare('
            INSERT INTO intasend_transactions (client_id, reference, invoice_id, amount_minor, currency, wallet_id)
            VALUES (?, ?, ?, ?, ?, ?)
        ');
        $insert->execute([$client['id'], $reference, $invoiceId, $amount, 'KES', $walletId]);
    } catch (\Throwable $e) {
        error_log('[nexapos_platform] Could not record intasend transaction (reference=' . $reference . '): ' . $e->getMessage());
    }

    jsonResponse(['status' => true, 'data' => ['reference' => $reference, 'invoice_id' => $invoiceId]]);
}

if ($action === 'intasend_status' && $method === 'GET') {
    $client = Auth::requireClient($pdo);
    $reference = trim((string) ($_GET['reference'] ?? ''));
    if ($reference === '') {
        jsonResponse(['status' => false, 'message' => 'reference is required.'], 422);
    }

    try {
        $intasend = new IntaSendClient();
        $reconciler = new IntaSendReconciler($pdo, [$intasend, 'status']);
        $verification = $reconciler->verifyForClient($reference, (int) $client['id']);
    } catch (\Throwable $e) {
        jsonResponse(['status' => false, 'message' => 'Could not reach IntaSend: ' . $e->getMessage()], 502);
    }

    if ($verification['outcome'] === 'not_found') {
        jsonResponse(['status' => false, 'message' => 'Transaction not found.'], 404);
    }

    $response = $verification['response'];
    jsonResponse($response['body'], $response['http_code']);
}

jsonResponse(['success' => false, 'status' => false, 'message' => 'Unknown action.'], 404);
