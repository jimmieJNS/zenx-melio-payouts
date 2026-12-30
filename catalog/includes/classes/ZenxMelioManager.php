<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Melio Payouts manager: settings, local payment-intent records,
 * vendor mapping and audit for the Melio B2B Payouts API integration
 * with zenX Zen Books.
 *
 * SAFETY RULES (v1.3.8):
 * - Disabled by default (enabled=0, environment=sandbox).
 * - Production sending needs a live key + allow_live_payments=1.
 * - Instant/fast delivery is OFF by default (allow_instant_delivery=0)
 *   and enforced server-side; vendor-chooses uses standard speed only.
 * - Sonar token required on entity/account/payment writes (browser
 *   mints it in the same action; forwarded, never stored/logged).
 * - Saved vendor ACH: only the Melio account id + last4 are stored
 *   here; routing/account numbers live in Melio only.
 * - API key / webhook secret are entered later in admin Settings only
 *   (never in chat/email), are never displayed back (masked status
 *   only), never logged, never put in audit detail or filenames.
 * - Vendor bank account/routing numbers are NEVER stored here; Melio
 *   collects/holds them. We keep only Melio IDs and status.
 *
 * @license GNU General Public License v2.0
 */
class ZenxMelioManager
{
    public const VERSION = 'v1.3.9';

    public static function tables(): array
    {
        $p = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        return [
            'settings' => $p . 'zenx_melio_settings',
            'payments' => $p . 'zenx_melio_payments',
            'vendors'  => $p . 'zenx_melio_vendors',
            'accounts' => $p . 'zenx_melio_accounts',
            'audit'    => $p . 'zenx_melio_audit',
        ];
    }

    public static function defaults(): array
    {
        return [
            'enabled' => '0',                 // master switch, OFF by default
            'environment' => 'sandbox',       // sandbox|production
            'api_key' => '',                  // secret: admin Settings only
            'publishable_key' => '',          // Sonar publishable key (not secret)
            'webhook_secret' => '',           // secret: whsec_... from Melio portal
            'entity_id' => 'me',              // Melio-Entity-Id header
            'allow_live_payments' => '0',     // hard gate, OFF
            'allow_instant_delivery' => '0',  // OFF: no instant/fast vendor delivery (costs the payer)
            'entity_name' => '',              // display name of onboarded entity (no tax data)
            'require_approval' => '1',        // second-person approval before send
            'default_rail' => 'counterparty-choice', // vendor chooses ACH/check; no bank numbers needed
            'max_payment_cents' => '0',       // 0 = no local cap set yet
            'last_test_at' => '',
            'last_test_result' => '',
            'originating_account_id' => '',
            'zenbooks_account_id' => '0',
        ];
    }

    public static function secretKeys(): array
    {
        return ['api_key', 'webhook_secret'];
    }

    public static function ensureSchema(): void
    {
        global $db;
        $t = self::tables();
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $t['settings'] . " (
            setting_key VARCHAR(100) NOT NULL,
            setting_value TEXT,
            PRIMARY KEY (setting_key)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $t['payments'] . " (
            payment_id INT(11) NOT NULL AUTO_INCREMENT,
            bill_id INT(11) NOT NULL DEFAULT 0,
            vendor_id INT(11) NOT NULL DEFAULT 0,
            vendor_name VARCHAR(150) NOT NULL DEFAULT '',
            invoice_number VARCHAR(100) NOT NULL DEFAULT '',
            amount_cents BIGINT NOT NULL DEFAULT 0,
            rail VARCHAR(20) NOT NULL DEFAULT 'counterparty-choice',
            status VARCHAR(24) NOT NULL DEFAULT 'draft',
            environment VARCHAR(12) NOT NULL DEFAULT 'sandbox',
            melio_payment_id VARCHAR(128) NOT NULL DEFAULT '',
            idempotency_key VARCHAR(64) NOT NULL DEFAULT '',
            memo VARCHAR(255) NOT NULL DEFAULT '',
            created_by VARCHAR(100) NOT NULL DEFAULT '',
            approved_by VARCHAR(100) NOT NULL DEFAULT '',
            approved_at DATETIME DEFAULT NULL,
            sent_at DATETIME DEFAULT NULL,
            last_event VARCHAR(100) NOT NULL DEFAULT '',
            last_event_at DATETIME DEFAULT NULL,
            date_added DATETIME NOT NULL,
            last_modified DATETIME DEFAULT NULL,
            PRIMARY KEY (payment_id),
            UNIQUE KEY idempotency_key (idempotency_key),
            KEY bill_id (bill_id),
            KEY status (status),
            KEY melio_payment_id (melio_payment_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $t['vendors'] . " (
            vendor_id INT(11) NOT NULL,
            melio_payee_id VARCHAR(128) NOT NULL DEFAULT '',
            melio_account_id VARCHAR(128) NOT NULL DEFAULT '',
            bank_on_file VARCHAR(12) NOT NULL DEFAULT 'unknown',
            last_synced_at DATETIME DEFAULT NULL,
            PRIMARY KEY (vendor_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $t['audit'] . " (
            audit_id INT(11) NOT NULL AUTO_INCREMENT,
            admin_name VARCHAR(100) NOT NULL DEFAULT '',
            action VARCHAR(60) NOT NULL DEFAULT '',
            payment_id INT(11) NOT NULL DEFAULT 0,
            detail VARCHAR(255) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            PRIMARY KEY (audit_id),
            KEY created_at (created_at)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $t['accounts'] . " (
            melio_account_id VARCHAR(128) NOT NULL,
            environment VARCHAR(12) NOT NULL DEFAULT 'sandbox',
            ownership_type VARCHAR(20) NOT NULL DEFAULT '',
            account_type VARCHAR(40) NOT NULL DEFAULT '',
            nickname VARCHAR(150) NOT NULL DEFAULT '',
            counterparty_name VARCHAR(150) NOT NULL DEFAULT '',
            last4 VARCHAR(8) NOT NULL DEFAULT '',
            is_verified TINYINT NOT NULL DEFAULT 0,
            last_synced_at DATETIME DEFAULT NULL,
            PRIMARY KEY (melio_account_id, environment),
            KEY ownership_type (ownership_type)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $cols = [
            'payments' => [
                'deduction_date' => "DATE DEFAULT NULL",
                'delivery_date' => "DATE DEFAULT NULL",
                'delivery_preference' => "VARCHAR(40) NOT NULL DEFAULT ''",
                'fee_cents' => "BIGINT NOT NULL DEFAULT 0",
                'originating_account_id' => "VARCHAR(128) NOT NULL DEFAULT ''",
                'receiving_account_id' => "VARCHAR(128) NOT NULL DEFAULT ''",
                'zenbooks_payment_id' => "INT(11) NOT NULL DEFAULT 0",
                'register_entry_id' => "INT(11) NOT NULL DEFAULT 0",
                'posting_state' => "VARCHAR(20) NOT NULL DEFAULT ''",
                'failure_reason' => "VARCHAR(255) NOT NULL DEFAULT ''",
            ],
            'vendors' => [
                'account_type' => "VARCHAR(40) NOT NULL DEFAULT ''",
                'environment' => "VARCHAR(12) NOT NULL DEFAULT 'sandbox'",
                'last4' => "VARCHAR(8) NOT NULL DEFAULT ''",
                'entity_id' => "VARCHAR(128) NOT NULL DEFAULT ''",
            ],
            'accounts' => [
                'counterparty_email' => "VARCHAR(150) NOT NULL DEFAULT ''",
                'external_id' => "VARCHAR(255) NOT NULL DEFAULT ''",
                'entity_id' => "VARCHAR(128) NOT NULL DEFAULT ''",
            ],
        ];
        foreach ($cols as $tk => $defs) {
            $have = [];
            $r = $db->Execute("SHOW COLUMNS FROM " . $t[$tk]);
            while (!$r->EOF) { $have[(string)$r->fields['Field']] = true; $r->MoveNext(); }
            foreach ($defs as $col => $def) {
                if (!isset($have[$col])) $db->Execute("ALTER TABLE " . $t[$tk] . " ADD COLUMN " . $col . " " . $def);
            }
        }
        // Admin-login bot-protection rate guard (ZenxMelioSecurity).
        $db->Execute("CREATE TABLE IF NOT EXISTS " . (defined('DB_PREFIX') ? DB_PREFIX : '')
            . "zenx_melio_login_guard (ip_hash CHAR(64) NOT NULL,"
            . " window_start INT NOT NULL DEFAULT 0, attempts INT NOT NULL DEFAULT 0,"
            . " PRIMARY KEY (ip_hash)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        // Vendor mapping keyed per environment AND entity: a payee
        // account created under one Melio business does not exist
        // under another (HTTP 404 Account not found on send), so the
        // same vendor keeps a separate mapping per entity.
        $pk = [];
        $r = $db->Execute("SHOW KEYS FROM " . $t['vendors'] . " WHERE Key_name = 'PRIMARY'");
        while (!$r->EOF) { $pk[] = (string)$r->fields['Column_name']; $r->MoveNext(); }
        if ($pk === ['vendor_id'] || $pk === ['vendor_id', 'environment']) {
            $db->Execute("ALTER TABLE " . $t['vendors']
                . " DROP PRIMARY KEY, ADD PRIMARY KEY (vendor_id, environment, entity_id)");
        }
    }

    public static function settings(): array
    {
        global $db;
        $s = self::defaults();
        try {
            $r = $db->ExecuteNoCache("SELECT setting_key, setting_value FROM " . self::tables()['settings']);
            while (!$r->EOF) {
                $s[(string)$r->fields['setting_key']] = (string)$r->fields['setting_value'];
                $r->MoveNext();
            }
        } catch (Throwable $e) {
        }
        return $s;
    }

    /** Public-safe view: secrets replaced by set/not-set flags. */
    public static function publicSettings(array $s): array
    {
        foreach (self::secretKeys() as $k) {
            $s[$k . '_set'] = trim((string)($s[$k] ?? '')) !== '' ? '1' : '0';
            unset($s[$k]);
        }
        return $s;
    }

    public static function saveSettings(array $in, string $admin): void
    {
        global $db;
        $cur = self::settings();
        $allowed = array_keys(self::defaults());
        foreach ($allowed as $k) {
            if (!array_key_exists($k, $in)) continue;
            $v = trim((string)$in[$k]);
            if (in_array($k, self::secretKeys(), true)) {
                if (!empty($in['clear_' . $k])) {
                    $v = '';
                } elseif ($v === '') {
                    continue; // blank = keep existing secret
                }
            }
            if ($k === 'environment' && !in_array($v, ['sandbox', 'production'], true)) $v = 'sandbox';
            if ($k === 'default_rail' && !in_array($v, ['ach', 'check', 'counterparty-choice'], true)) $v = 'counterparty-choice';
            if (in_array($k, ['enabled', 'allow_live_payments', 'require_approval', 'allow_instant_delivery'], true)) {
                $v = $v === '1' ? '1' : '0';
            }
            if ($k === 'max_payment_cents') $v = (string)max(0, (int)$v);
            if ($k === 'entity_id' && $v === '') $v = 'me';
            $db->Execute("INSERT INTO " . self::tables()['settings']
                . " (setting_key, setting_value) VALUES ('" . self::esc($k) . "', '"
                . self::esc($v) . "') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            if (($cur[$k] ?? '') !== $v) {
                // Never audit secret values, only that they changed.
                self::audit($admin, 'settings_saved', 0,
                    in_array($k, self::secretKeys(), true) ? $k . ' updated (value not logged)' : $k . '=' . $v);
            }
        }
    }

    public static function audit(string $admin, string $action, int $paymentId, string $detail): void
    {
        global $db;
        // Scrub long digit runs / key-like strings from free text.
        $detail = preg_replace('/\b\d{7,}\b/', '[redacted]', $detail);
        $detail = preg_replace('/\b(whsec_|sk_|pk_(test|live)_|api[_-]?key\s*[:=]\s*)\S+/i', '$1[redacted]', $detail);
        $detail = preg_replace('/(sonar[_-]?token\s*[:=]\s*)\S+/i', '$1[redacted]', $detail);
        try {
            $db->Execute("INSERT INTO " . self::tables()['audit']
                . " (admin_name, action, payment_id, detail, created_at) VALUES ('"
                . self::esc($admin) . "', '" . self::esc($action) . "', " . $paymentId
                . ", '" . self::esc(substr($detail, 0, 255)) . "', NOW())");
        } catch (Throwable $e) {
        }
    }

    public static function esc($v): string
    {
        global $db;
        return $db->prepare_input((string)$v);
    }

    public static function zenBooksInstalled(): bool
    {
        global $db;
        // NOTE: a missing-table query is NOT catchable here - Zen Cart's
        // queryFactory dieOnErrors raises a fatal error, not an
        // exception - so existence must be checked before querying
        // Zen Books tables (openBills() below relies on this).
        $p = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $chk = $db->Execute("SELECT COUNT(*) AS n FROM information_schema.TABLES"
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('"
            . $p . "zenx_checks_bills', '" . $p . "zenx_checks_vendors', '"
            . $p . "zenx_checks_bank_accounts')");
        if ((int)($chk->fields['n'] ?? 0) < 3) {
            return false;
        }
        $r = $db->Execute("SELECT status FROM plugin_control WHERE unique_key = 'ZenxChecks' LIMIT 1");
        return !$r->EOF && (int)$r->fields['status'] === 1;
    }

    /** Open Zen Books bills (read-only; empty if Zen Books absent). */
    public static function openBills(): array
    {
        global $db;
        $p = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $out = [];
        if (!self::zenBooksInstalled()) {
            return $out;
        }
        try {
            $r = $db->Execute("SELECT b.bill_id, b.vendor_id, b.invoice_number, b.due_date,"
                . " (b.amount_cents - b.amount_paid_cents) AS balance_cents, v.name AS vendor_name, v.remit_name, v.email AS vendor_email, v.address1, v.address2, v.city, v.state, v.postcode"
                . " FROM " . $p . "zenx_checks_bills b"
                . " JOIN " . $p . "zenx_checks_vendors v ON v.vendor_id = b.vendor_id"
                . " WHERE b.status IN ('open','partial') AND v.active = 1"
                . " ORDER BY b.due_date, b.bill_id LIMIT 200");
            while (!$r->EOF) {
                $out[] = $r->fields;
                $r->MoveNext();
            }
        } catch (Throwable $e) {
        }
        return $out;
    }

    public static function payments(string $status = ''): array
    {
        global $db;
        $out = [];
        $where = $status !== '' ? " WHERE status = '" . self::esc($status) . "'" : '';
        try {
            $r = $db->Execute("SELECT * FROM " . self::tables()['payments'] . $where
                . " ORDER BY payment_id DESC LIMIT 200");
            while (!$r->EOF) {
                $out[] = $r->fields;
                $r->MoveNext();
            }
        } catch (Throwable $e) {
        }
        return $out;
    }

    /**
     * Create a LOCAL draft payment intent from a Zen Books bill.
     * Sends nothing to Melio. Returns [payment_id, error].
     */
    public static function createDraftFromBill(int $billId, string $rail, string $admin, int $amountCents = 0): array
    {
        global $db;
        $s = self::settings();
        $bill = null;
        foreach (self::openBills() as $b) {
            if ((int)$b['bill_id'] === $billId) { $bill = $b; break; }
        }
        if (!$bill) return [0, 'Open bill #' . $billId . ' not found in Zen Books.'];
        $balance = (int)$bill['balance_cents'];
        if ($balance <= 0) return [0, 'Bill balance is $0.'];
        // Editable amount: less than balance = partial payment; more than
        // balance = extra toward arrears/other open bills (see posting).
        $amount = $amountCents > 0 ? $amountCents : $balance;
        if ($amount <= 0) return [0, 'Enter a payment amount above $0.'];
        $cap = (int)$s['max_payment_cents'];
        if ($cap > 0 && $amount > $cap) return [0, 'Amount is over the local Melio cap in Settings.'];
        // One live draft per bill.
        $r = $db->Execute("SELECT payment_id FROM " . self::tables()['payments']
            . " WHERE bill_id = " . $billId . " AND status IN ('draft','approved','sent','processing') LIMIT 1");
        if (!$r->EOF) return [0, 'Bill already has Melio draft #' . (int)$r->fields['payment_id'] . '.'];
        if (!in_array($rail, ['ach', 'check', 'counterparty-choice'], true)) {
            $rail = self::defaultRailForVendor((int)$bill['vendor_id'], $s);
        }
        $idem = bin2hex(random_bytes(16));
        $db->Execute("INSERT INTO " . self::tables()['payments']
            . " (bill_id, vendor_id, vendor_name, invoice_number, amount_cents, rail, status,"
            . " environment, idempotency_key, created_by, date_added)"
            . " VALUES (" . $billId . ", " . (int)$bill['vendor_id'] . ", '"
            . self::esc($bill['vendor_name']) . "', '" . self::esc($bill['invoice_number'])
            . "', " . $amount . ", '" . self::esc($rail) . "', 'draft', '"
            . self::esc($s['environment']) . "', '" . $idem . "', '" . self::esc($admin) . "', NOW())");
        $id = (int)$db->Insert_ID();
        self::audit($admin, 'draft_created', $id,
            'Local draft only, nothing sent. Bill #' . $billId . ' ' . $bill['vendor_name']
            . ' amount $' . number_format($amount / 100, 2)
            . ' (bill balance $' . number_format($balance / 100, 2) . ')'
            . ($amount < $balance ? ' partial' : ($amount > $balance ? ' extra toward arrears' : '')) . '.');
        return [$id, ''];
    }

    /**
     * Change the amount on a draft/approved payment before it is sent.
     * Editing an approved draft sends it back to draft for re-approval.
     * Less than the bill balance = partial; more = extra toward arrears.
     */
    public static function updateDraftAmount(int $id, int $amountCents, string $admin): string
    {
        global $db;
        if ($amountCents <= 0) return 'Enter a payment amount above $0.';
        $cap = (int)self::settings()['max_payment_cents'];
        if ($cap > 0 && $amountCents > $cap) return 'Amount is over the local Melio cap in Settings.';
        $pay = self::paymentById($id);
        if (!$pay) return 'Payment not found.';
        if (!in_array((string)$pay['status'], ['draft', 'approved'], true)) {
            return 'Already sent to Melio; the amount can no longer be changed.';
        }
        $wasApproved = (string)$pay['status'] === 'approved';
        $db->Execute("UPDATE " . self::tables()['payments'] . " SET amount_cents = " . $amountCents
            . ($wasApproved ? ", status = 'draft', approved_by = '', approved_at = NULL" : '')
            . ", last_modified = NOW() WHERE payment_id = " . $id);
        self::audit($admin, 'amount_changed', $id,
            'Amount $' . number_format((int)$pay['amount_cents'] / 100, 2) . ' -> $'
            . number_format($amountCents / 100, 2)
            . ($wasApproved ? '; approved draft returned to draft for re-approval.' : '.'));
        return '';
    }

    /**
     * How a payment amount lands on Zen Books bills at posting time:
     * main bill first (up to its balance), extra to the vendor's other
     * open bills oldest-due first (arrears), any remainder unallocated
     * vendor credit toward arrears. Returns [lines, remainderCents]
     * where lines = [['bill_id'=>, 'invoice_number'=>, 'amount_cents'=>], ...].
     */
    public static function allocationPlan(array $pay): array
    {
        global $db;
        $p = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $remaining = (int)$pay['amount_cents'];
        $lines = [];
        try {
            $r = $db->Execute("SELECT bill_id, invoice_number,"
                . " (amount_cents - amount_paid_cents) AS balance_cents"
                . " FROM " . $p . "zenx_checks_bills"
                . " WHERE vendor_id = " . (int)$pay['vendor_id']
                . " AND status IN ('open','partial')"
                . " ORDER BY CASE WHEN bill_id = " . (int)$pay['bill_id'] . " THEN 0 ELSE 1 END,"
                . " due_date, bill_id");
            while (!$r->EOF && $remaining > 0) {
                $bal = (int)$r->fields['balance_cents'];
                if ($bal > 0) {
                    $take = min($bal, $remaining);
                    $lines[] = ['bill_id' => (int)$r->fields['bill_id'],
                        'invoice_number' => (string)$r->fields['invoice_number'],
                        'amount_cents' => $take];
                    $remaining -= $take;
                }
                $r->MoveNext();
            }
        } catch (Throwable $e) {
        }
        return [$lines, max(0, $remaining)];
    }

    public static function billBalanceCents(int $billId): int
    {
        global $db;
        $p = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        try {
            $r = $db->ExecuteNoCache("SELECT (amount_cents - amount_paid_cents) AS bal FROM "
                . $p . "zenx_checks_bills WHERE bill_id = " . $billId . " LIMIT 1");
            return $r->EOF ? 0 : (int)$r->fields['bal'];
        } catch (Throwable $e) { return 0; }
    }

    public static function setPaymentStatus(int $id, string $status, string $admin): string
    {
        global $db;
        if (!in_array($status, ['draft', 'approved', 'cancelled'], true)) {
            return 'That status cannot be set by hand.';
        }
        $r = $db->Execute("SELECT status FROM " . self::tables()['payments']
            . " WHERE payment_id = " . $id . " LIMIT 1");
        if ($r->EOF) return 'Payment not found.';
        if (in_array((string)$r->fields['status'], ['sent','processing','paid','completed','failed','cancelled'], true)) {
            return 'Already sent to Melio; status comes from webhooks.';
        }
        $extra = $status === 'approved'
            ? ", approved_by = '" . self::esc($admin) . "', approved_at = NOW()" : '';
        $db->Execute("UPDATE " . self::tables()['payments'] . " SET status = '"
            . self::esc($status) . "'" . $extra . ", last_modified = NOW() WHERE payment_id = " . $id);
        self::audit($admin, 'status_' . $status, $id, 'Local status change; nothing sent to Melio.');
        return '';
    }

    public static function counts(): array
    {
        global $db;
        $c = ['draft'=>0,'approved'=>0,'sent'=>0,'processing'=>0,'paid'=>0,'completed'=>0,'failed'=>0,'cancelled'=>0];
        try {
            $r = $db->Execute("SELECT status, COUNT(*) AS n FROM " . self::tables()['payments']
                . " GROUP BY status");
            while (!$r->EOF) {
                $c[(string)$r->fields['status']] = (int)$r->fields['n'];
                $r->MoveNext();
            }
        } catch (Throwable $e) {
        }
        $c['open_bills'] = count(self::openBills());
        return $c;
    }

    public static function auditRows(): array
    {
        global $db;
        $out = [];
        try {
            $r = $db->Execute("SELECT * FROM " . self::tables()['audit']
                . " ORDER BY audit_id DESC LIMIT 100");
            while (!$r->EOF) {
                $out[] = $r->fields;
                $r->MoveNext();
            }
        } catch (Throwable $e) {
        }
        return $out;
    }

    public static function paymentById(int $id): ?array
    {
        global $db;
        $r = $db->ExecuteNoCache("SELECT * FROM " . self::tables()['payments'] . " WHERE payment_id = " . $id . " LIMIT 1");
        return $r->EOF ? null : $r->fields;
    }

    public static function vendorRow(int $vendorId): ?array
    {
        global $db;
        $p = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        try {
            $r = $db->Execute("SELECT * FROM " . $p . "zenx_checks_vendors WHERE vendor_id = " . $vendorId . " LIMIT 1");
            return $r->EOF ? null : $r->fields;
        } catch (Throwable $e) { return null; }
    }

    /** Current Melio Entity ID from Settings ('' when unset/me). */
    public static function currentEntityId(): string
    {
        $ent = trim((string)(self::settings()['entity_id'] ?? ''));
        return ($ent === 'me') ? '' : $ent;
    }

    /**
     * True when $accountId is among the current entity's synced
     * external accounts. When no external accounts are synced for
     * this entity yet, trust the entity-keyed mapping row (it was
     * created under this entity); a stale previous-entity account
     * can only arrive via a legacy row, which vendorMapping()
     * already filters against this same cache.
     */
    public static function accountBelongsToCurrentEntity(string $accountId): bool
    {
        $ext = self::cachedAccounts('external');
        if (!$ext) return true;
        foreach ($ext as $a) {
            if ((string)$a['melio_account_id'] === $accountId) return true;
        }
        return false;
    }

    /** Short entity tag for externalId/idempotency uniqueness. */
    public static function entitySuffix(): string
    {
        $ent = self::currentEntityId();
        return $ent === '' ? '' : '-' . substr(md5($ent), 0, 8);
    }

    /**
     * Vendor payee mapping for the CURRENT entity only. A mapping made
     * under a previous business is invisible here (its account does
     * not exist under this entity). Legacy rows (entity_id='', from
     * before v1.3.4) are adopted only when their account is in the
     * current entity's synced external accounts; otherwise ignored,
     * so the next send creates a fresh payee under this entity.
     */
    public static function vendorMapping(int $vendorId, string $env): ?array
    {
        global $db;
        $ent = self::currentEntityId();
        $r = $db->Execute("SELECT * FROM " . self::tables()['vendors']
            . " WHERE vendor_id = " . $vendorId . " AND environment = '" . self::esc($env) . "'"
            . " AND entity_id = '" . self::esc($ent) . "' LIMIT 1");
        if (!$r->EOF) return $r->fields;
        if ($ent === '') return null;
        $r = $db->Execute("SELECT * FROM " . self::tables()['vendors']
            . " WHERE vendor_id = " . $vendorId . " AND environment = '" . self::esc($env) . "'"
            . " AND entity_id = '' LIMIT 1");
        if ($r->EOF) return null;
        $legacy = $r->fields;
        foreach (self::cachedAccounts('external') as $a) {
            if ((string)$a['melio_account_id'] === (string)$legacy['melio_account_id']) {
                $db->Execute("UPDATE " . self::tables()['vendors']
                    . " SET entity_id = '" . self::esc($ent) . "' WHERE vendor_id = " . $vendorId
                    . " AND environment = '" . self::esc($env) . "' AND entity_id = ''");
                $legacy['entity_id'] = $ent;
                return $legacy;
            }
        }
        return null;
    }


    /** Fast/instant delivery preferences (never offered when instant is OFF). */
    public static function fastPreferences(): array
    {
        return ['same-day-ach', 'rtp', 'express-check', 'overnight-check',
            'instant-domestic-wire', 'instant-virtual-card', 'fast-international-fx'];
    }
    public static function isFastPreference(string $pref): bool
    {
        $pref = strtolower(trim($pref));
        if (in_array($pref, self::fastPreferences(), true)) return true;
        return (bool)preg_match('/instant|same[-_ ]?day|rtp|express|overnight|fast/', $pref);
    }
    /** Server-side instant guard. Returns error string or ''. */
    public static function instantGuard(string $pref, array $s): string
    {
        if (($s['allow_instant_delivery'] ?? '0') === '1') return '';
        if (self::isFastPreference($pref)) {
            return 'Instant/fast delivery (' . $pref . ') is turned OFF in Melio Settings '
                . '(Allow instant delivery) because it costs the payer extra. '
                . 'Use standard ACH (1-3 business days), mailed check, or vendor-chooses at standard speed.';
        }
        return '';
    }
    /** Saved vendor delivery account (Melio id + last4 only), or null. */
    public static function savedVendorAccount(int $vendorId, string $env): ?array
    {
        $map = self::vendorMapping($vendorId, $env);
        if (!$map || trim((string)$map['melio_account_id']) === '') return null;
        return $map;
    }
    /** Default rail for a vendor: saved ACH wins, then saved type, then setting. */
    public static function defaultRailForVendor(int $vendorId, array $s): string
    {
        $map = self::savedVendorAccount($vendorId, (string)($s['environment'] ?? 'sandbox'));
        if ($map) {
            $t = (string)$map['account_type'];
            if (in_array($t, ['ach', 'check', 'counterparty-choice'], true)) return $t;
            if ($t !== '') return 'counterparty-choice';
        }
        $d = (string)($s['default_rail'] ?? 'counterparty-choice');
        return in_array($d, ['ach', 'check', 'counterparty-choice'], true) ? $d : 'counterparty-choice';
    }
    /**
     * Replace a vendor's saved Melio delivery account with new ACH
     * details (admin/vendor update). Routing/account go to Melio only;
     * we store the new Melio account id + last4. Sonar required.
     * Returns [ok, message].
     */
    public static function replaceVendorAch(int $vendorId, array $in, string $admin): array
    {
        self::ensureSchema();
        $s = self::settings();
        $client = new ZenxMelioClient($s);
        [$ok, $err] = $client->ready();
        if (!$ok) return [false, $err];
        $vendor = self::vendorRow($vendorId);
        if (!$vendor) return [false, 'Vendor not found in Zen Books.'];
        if ((int)($vendor['active'] ?? 1) !== 1) return [false, $vendor['name'] . ' is archived — reactivate it first.'];
        $email = trim((string)($in['payee_email'] ?? $vendor['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return [false, 'Vendor email is required by Melio.'];
        $routing = preg_replace('/\D/', '', (string)($in['routing_number'] ?? ''));
        $account = preg_replace('/\s/', '', (string)($in['account_number'] ?? ''));
        if (strlen($routing) !== 9 || $account === '') {
            return [false, 'ACH needs the vendor routing (9 digits) and account number. They are sent to Melio only and never stored here.'];
        }
        $env = $client->environment();
        $body = ['ownershipType' => 'external', 'type' => 'ach',
            'counterPartyName' => self::cleanCounterpartyName((string)($vendor['remit_name'] ?: $vendor['name'])),
            'counterPartyEmail' => $email,
            'externalId' => 'zenx-vendor-' . $vendorId . '-' . $env . '-ach-' . bin2hex(random_bytes(4)),
            'bankAccount' => ['accountNumber' => $account, 'routingNumber' => $routing]];
        [$ok, $msg, $data] = $client->createExternalAccount($body,
            'zenx-vendor-ach-' . $vendorId . '-' . bin2hex(random_bytes(6)),
            (string)($in['sonar_token'] ?? ''));
        if (!$ok || empty($data['id'])) return [false, 'Melio saved-ACH setup failed for ' . $vendor['name'] . ': ' . $msg];
        $last4 = (string)($data['bankAccount']['accountNumberLast4'] ?? substr($account, -4));
        self::saveVendorMapping($vendorId, $env, (string)$data['id'], 'ach', $last4);
        self::audit($admin, 'vendor_ach_saved', 0,
            'Saved Melio ACH delivery account for ' . $vendor['name'] . ' (' . $env . ') ending '
            . substr($last4, -4) . '; only Melio account id + last4 stored here.');
        return [true, $vendor['name'] . ' saved bank account ending ' . substr($last4, -4)
            . ' in Melio (' . $env . '). Next payments reuse it automatically — no re-entering numbers.'];
    }
    /** Forget the saved vendor account reference locally (Melio account itself is not deleted). */
    public static function forgetVendorAccount(int $vendorId, string $admin): array
    {
        global $db;
        $s = self::settings();
        $vendor = self::vendorRow($vendorId);
        if (!$vendor) return [false, 'Vendor not found in Zen Books.'];
        $db->Execute("DELETE FROM " . self::tables()['vendors'] . " WHERE vendor_id = " . $vendorId
            . " AND environment = '" . self::esc($s['environment']) . "'"
            . " AND entity_id IN ('" . self::esc(self::currentEntityId()) . "', '')");
        self::audit($admin, 'vendor_account_forgotten', 0,
            'Saved Melio delivery account reference removed for ' . $vendor['name']
            . ' (' . $s['environment'] . '); Melio account itself not deleted.');
        return [true, 'Saved delivery account removed for ' . $vendor['name']
            . '. The next payment will ask how they get paid again.'];
    }
    /**
     * Entity onboarding (platform): create the business entity in Melio.
     * Terms must be accepted by the user on this screen (checkbox);
     * acceptedAt is stamped server-side at submit. Tax id / DOB pass
     * through to Melio only — never stored or logged here.
     * Returns [ok, message].
     */
    public static function createEntity(array $in, string $admin): array
    {
        self::ensureSchema();
        $s = self::settings();
        $client = new ZenxMelioClient($s);
        [$ok, $err] = $client->ready();
        if (!$ok) return [false, $err];
        if (empty($in['terms_accepted'])) {
            return [false, 'Tick the terms acceptance box first — the business must accept '
                . "Melio's Terms of Service and Privacy Policy on this screen before the entity can be created."];
        }
        $req = ['name' => 'Business name', 'legal_name' => 'Legal name', 'phone' => 'Business phone',
            'business_type' => 'Business type', 'tax_type' => 'Tax ID type', 'tax_id' => 'Tax ID',
            'naics' => 'NAICS code', 'contact_first' => 'Contact first name', 'contact_last' => 'Contact last name',
            'addr_line1' => 'Street address', 'addr_city' => 'City', 'addr_state' => 'State',
            'addr_postal' => 'ZIP', 'owner_first' => 'Owner first name', 'owner_last' => 'Owner last name',
            'owner_email' => 'Owner email', 'owner_dob' => 'Owner date of birth'];
        foreach ($req as $k => $label) {
            if (trim((string)($in[$k] ?? '')) === '') return [false, $label . ' is required for Melio onboarding.'];
        }
        if (!in_array((string)$in['business_type'],
            ['partnership','sole-proprietorship','llc','corporation','trust','non-profit','municipality'], true)) {
            return [false, 'Pick a valid business type.'];
        }
        $taxType = (string)$in['tax_type'];
        if (!in_array($taxType, ['ein', 'ssn'], true)) return [false, 'Tax ID type must be EIN or SSN.'];
        if ($taxType === 'ssn' && !in_array((string)$in['business_type'], ['sole-proprietorship', 'trust'], true)) {
            return [false, 'SSN is only accepted for sole-proprietorship or trust. Use the EIN.'];
        }
        $taxDigits = preg_replace('/\D/', '', (string)$in['tax_id']);
        if (strlen($taxDigits) !== 9) return [false, 'Tax ID must be 9 digits.'];
        if (!filter_var(trim((string)$in['owner_email']), FILTER_VALIDATE_EMAIL)) return [false, 'Owner email does not look valid.'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)$in['owner_dob']))) return [false, 'Owner date of birth must be YYYY-MM-DD.'];
        $state = strtoupper(trim((string)$in['addr_state']));
        if (strlen($state) !== 2) return [false, 'State must be 2 letters (e.g. FL).'];
        $legalState = strtoupper(trim((string)($in['legal_state'] ?? $state)));
        $addr = static function (array $in, string $prefix, string $state): array {
            $a = ['line1' => trim((string)($in[$prefix . 'line1'] ?? '')),
                'city' => trim((string)($in[$prefix . 'city'] ?? '')),
                'state' => $state,
                'postalCode' => trim((string)($in[$prefix . 'postal'] ?? '')),
                'countryCode' => 'US'];
            $line2 = trim((string)($in[$prefix . 'line2'] ?? ''));
            if ($line2 !== '') $a['line2'] = $line2;
            return $a;
        };
        $legal = $addr($in, 'legal_', $legalState);
        if ($legal['line1'] === '' || $legal['city'] === '' || $legal['postalCode'] === '') {
            $legal = $addr($in, 'addr_', $state); // same as physical when legal fields left blank
        }
        $body = [
            'type' => 'business',
            'name' => trim((string)$in['name']),
            'legalName' => trim((string)$in['legal_name']),
            'phoneNumber' => trim((string)$in['phone']),
            'businessType' => (string)$in['business_type'],
            'taxInfo' => ['type' => $taxType, 'identifier' => $taxDigits],
            'industry' => ['naicsCode' => preg_replace('/\D/', '', (string)$in['naics'])],
            'contact' => ['firstName' => trim((string)$in['contact_first']),
                'lastName' => trim((string)$in['contact_last'])],
            'address' => $addr($in, 'addr_', $state),
            'legalAddress' => $legal,
            'owner' => ['firstName' => trim((string)$in['owner_first']),
                'lastName' => trim((string)$in['owner_last']),
                'email' => trim((string)$in['owner_email']),
                'dateOfBirth' => trim((string)$in['owner_dob'])],
            'termsAcceptance' => ['accepted' => true,
                'acceptedAt' => gmdate('Y-m-d\TH:i:s\Z')],
            'externalId' => 'zenx-entity-' . $client->environment() . '-' . substr(hash('sha256', strtolower(trim((string)$in['legal_name'])) . '|' . substr($taxDigits, -4)), 0, 16),
        ];
        $ownerPhone = trim((string)($in['owner_phone'] ?? ''));
        if ($ownerPhone !== '') $body['owner']['phoneNumber'] = $ownerPhone;
        $website = trim((string)($in['website'] ?? ''));
        if ($website !== '') $body['website'] = $website;
        [$ok, $msg, $data] = $client->createEntity($body,
            'zenx-entity-' . hash('sha256', $body['externalId']), (string)($in['sonar_token'] ?? ''));
        if (!$ok || empty($data['id'])) {
            self::audit($admin, 'entity_create_failed', 0,
                'Melio entity onboarding failed (' . $client->environment() . '): ' . substr($msg, 0, 180));
            return [false, 'Melio entity creation failed: ' . $msg];
        }
        $entityId = (string)$data['id'];
        self::saveSettings(['entity_id' => $entityId,
            'entity_name' => (string)($data['name'] ?? $body['name'])], $admin);
        self::audit($admin, 'entity_created', 0,
            'Melio entity created (' . $client->environment() . ') ' . $entityId
            . ' for ' . $body['name'] . '; terms accepted on onboarding screen. Tax/DOB not stored.');
        return [true, 'Melio entity created (' . $client->environment() . '): ' . $entityId
            . ' — saved as the Entity ID in Settings. Now check Limitations below, then add/verify the pay-from bank account.'];
    }
    /** Limitations / eligibility, flattened for display. Returns [ok, message, rows]. */
    public static function limitationsSummary(): array
    {
        $client = new ZenxMelioClient(self::settings());
        [$ok, $msg, $data] = $client->limitations();
        if (!$ok) return [false, $msg, []];
        $rows = [];
        $walk = static function ($node, string $prefix) use (&$walk, &$rows): void {
            if (!is_array($node)) return;
            if (array_key_exists('allowed', $node)) {
                $reasons = [];
                foreach ((array)($node['reasons'] ?? []) as $r) {
                    if (is_array($r)) {
                        $bit = (string)($r['code'] ?? $r['message'] ?? '');
                        if (!empty($r['missingFields']) && is_array($r['missingFields'])) {
                            $bit .= ' (missing: ' . implode(', ', array_map('strval', $r['missingFields'])) . ')';
                        }
                        if ($bit !== '') $reasons[] = $bit;
                    } elseif (is_string($r)) $reasons[] = $r;
                }
                $rows[] = ['operation' => (string)($node['operation'] ?? ($prefix !== '' ? $prefix : 'operation')),
                    'allowed' => !empty($node['allowed']), 'reasons' => $reasons];
                return;
            }
            foreach ($node as $k => $v) {
                if (is_array($v)) $walk($v, is_string($k) && $k !== 'data' ? ($prefix !== '' ? $prefix . ' / ' . $k : $k) : $prefix);
            }
        };
        $walk(is_array($data) ? $data : [], '');
        return [true, 'Limitations loaded from Melio ' . $client->environment() . '.', $rows];
    }
    /** Entity list (id/name only) for display. Returns [ok, message, rows]. */
    public static function entitiesSummary(): array
    {
        $client = new ZenxMelioClient(self::settings());
        [$ok, $msg, $data] = $client->listEntities();
        if (!$ok) return [false, $msg, []];
        $rows = [];
        foreach ((array)($data['data'] ?? []) as $e) {
            if (!is_array($e) || empty($e['id'])) continue;
            $rows[] = ['id' => (string)$e['id'], 'name' => (string)($e['name'] ?? ''),
                'legalName' => (string)($e['legalName'] ?? ''),
                'businessType' => (string)($e['businessType'] ?? '')];
        }
        if (!$rows && strpos($client->entityId(), 'ent_') === 0) {
            // Pre-provisioned entity may not appear in the list; fetch it directly.
            [$gok, $gmsg, $gdata] = $client->getEntity($client->entityId());
            if ($gok && !empty($gdata['id'])) {
                $rows[] = ['id' => (string)$gdata['id'], 'name' => (string)($gdata['name'] ?? ''),
                    'legalName' => (string)($gdata['legalName'] ?? ''),
                    'businessType' => (string)($gdata['businessType'] ?? '')];
                return [true, 'Entity list was empty, but the configured entity was found by ID in Melio '
                    . $client->environment() . '.', $rows];
            }
        }
        return [true, count($rows) . ' entit' . (count($rows) === 1 ? 'y' : 'ies')
            . ' in Melio ' . $client->environment() . '.', $rows];
    }
    /**
     * Fee + ETA preview for a draft, using its saved/mapped receiving
     * account when one exists. Standard preferences only when instant
     * is OFF. Returns [ok, message, previewArray].
     */
    public static function paymentPreview(int $id, array $in): array
    {
        $s = self::settings();
        $pay = self::paymentById($id);
        if (!$pay) return [false, 'Payment not found.', []];
        $client = new ZenxMelioClient($s);
        [$ok, $err] = $client->ready();
        if (!$ok) return [false, $err, []];
        $originating = trim((string)($in['originating_account_id'] ?? $s['originating_account_id'] ?? ''));
        if ($originating === '') return [false, 'Pick/sync a pay-from account first, then preview fee + ETA.', []];
        $origRow = null;
        foreach (self::cachedAccounts('internal') as $a) {
            if ((string)$a['melio_account_id'] === $originating) { $origRow = $a; break; }
        }
        if ($origRow && (int)$origRow['is_verified'] !== 1) {
            return [false, 'That pay-from account is NOT verified in Melio yet — verify it before previewing or sending.', []];
        }
        $rail = (string)($in['rail'] ?? $pay['rail']);
        if (!in_array($rail, ['ach', 'check', 'counterparty-choice'], true)) {
            $rail = self::defaultRailForVendor((int)$pay['vendor_id'], $s);
        }
        $map = self::savedVendorAccount((int)$pay['vendor_id'], $client->environment());
        if ($map && !self::accountBelongsToCurrentEntity((string)$map['melio_account_id'])) $map = null;
        $receiving = trim((string)($in['receiving_account_id'] ?? ''));
        $receivingType = '';
        if ($receiving === '' && $map) { $receiving = (string)$map['melio_account_id']; $receivingType = (string)$map['account_type']; }
        if ($receiving === '') {
            return [false, 'No saved Melio delivery account for this vendor yet, so Melio cannot price/estimate '
                . 'this payment. Send once with vendor-chooses (or save their ACH in Vendors), then preview works. '
                . 'Standard fees: ACH $0.50, paper check $1.50; vendor-chooses delivery is standard speed only'
                . (($s['allow_instant_delivery'] ?? '0') === '1' ? '.' : ' (instant OFF).'), []];
        }
        if ($receivingType === '') {
            foreach (self::cachedAccounts('external') as $a) {
                if ((string)$a['melio_account_id'] === $receiving) { $receivingType = (string)$a['account_type']; break; }
            }
        }
        $pref = ['ach' => 'standard-ach', 'check' => 'standard-check',
            'counterparty-choice' => 'counterparty-choice'][$receivingType] ?? null;
        if ($pref === null) {
            $pref = ['ach' => 'standard-ach', 'check' => 'standard-check',
                'counterparty-choice' => 'counterparty-choice'][$rail];
        }
        $guard = self::instantGuard($pref, $s);
        if ($guard !== '') return [false, $guard, []];
        $amount = (int)$pay['amount_cents'];
        $deduction = trim((string)($in['deduction_date'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $deduction)) $deduction = date('Y-m-d');
        [$fok, $fmsg, $fdata] = $client->feeCalculator([
            'originatingAccountId' => $originating, 'receivingAccountId' => $receiving,
            'deliveryPreference' => $pref, 'amount' => $amount, 'currency' => 'USD']);
        [$eok, $emsg, $edata] = $client->deliveryEta([
            'originatingAccountId' => $originating, 'receivingAccountId' => $receiving,
            'amount' => $amount, 'deductionDate' => $deduction, 'currency' => 'USD']);
        $fees = [];
        $feeTotal = 0; $feeKnown = false;
        $feeRows = is_array($fdata['data'] ?? null) ? $fdata['data'] : (is_array($fdata) ? $fdata : []);
        foreach ((array)$feeRows as $f) {
            if (!is_array($f)) continue;
            $amt = isset($f['amount']) ? (int)$f['amount'] : null;
            $fees[] = ['type' => (string)($f['type'] ?? ''), 'chargeTo' => (string)($f['chargeTo'] ?? 'originator'),
                'amount_cents' => $amt,
                'percent' => isset($f['percent']['rate']) ? (string)$f['percent']['rate'] : ''];
            if ($amt !== null && ($f['chargeTo'] ?? 'originator') === 'originator') { $feeTotal += $amt; $feeKnown = true; }
        }
        $estimates = [];
        foreach ((array)($edata['estimates'] ?? $edata['data']['estimates'] ?? []) as $e) {
            if (!is_array($e)) continue;
            $p2 = (string)($e['deliveryPreference'] ?? '');
            if (($s['allow_instant_delivery'] ?? '0') !== '1' && self::isFastPreference($p2)) continue;
            $estimates[] = ['deliveryPreference' => $p2, 'deliveryDate' => (string)($e['deliveryDate'] ?? '')];
        }
        $preview = ['amount_cents' => $amount, 'delivery_preference' => $pref,
            'fee_total_cents' => $feeKnown ? $feeTotal : null, 'fees' => $fees,
            'estimates' => $estimates, 'deduction_date' => $deduction,
            'fee_error' => $fok ? '' : $fmsg, 'eta_error' => $eok ? '' : $emsg,
            'receiving_type' => $receivingType,
            'saved_last4' => $map ? (string)($map['last4'] ?? '') : ''];
        if (!$fok && !$eok) return [false, 'Melio preview failed. Fee: ' . $fmsg . ' ETA: ' . $emsg, $preview];
        return [true, 'Fee + ETA preview from Melio ' . $client->environment() . ' (no payment created).', $preview];
    }

    public static function cachedAccounts(string $ownership = ''): array
    {
        global $db;
        $s = self::settings();
        $where = "environment = '" . self::esc($s['environment']) . "'";
        if ($ownership !== '') $where .= " AND ownership_type = '" . self::esc($ownership) . "'";
        // Entity-scope: accounts synced under another entity (e.g. after
        // onboarding a new sandbox business) must not show as pay-from
        // choices or verify buttons for the current entity. Rows synced
        // before v1.3.3 have entity_id='' and reappear after one Sync.
        $ent = trim((string)($s['entity_id'] ?? ''));
        if ($ent !== '' && $ent !== 'me') {
            try {
                $c = $db->Execute("SHOW COLUMNS FROM " . self::tables()['accounts'] . " LIKE 'entity_id'");
                if (!$c->EOF) $where .= " AND entity_id = '" . self::esc($ent) . "'";
            } catch (Throwable $e) {}
        }
        $out = [];
        try {
            $r = $db->Execute("SELECT * FROM " . self::tables()['accounts'] . " WHERE " . $where
                . " ORDER BY ownership_type, nickname, counterparty_name");
            while (!$r->EOF) { $out[] = $r->fields; $r->MoveNext(); }
        } catch (Throwable $e) {}
        return $out;
    }

    /** Sync Melio accounts (masked: id/type/nickname/last4 only). */
    public static function syncAccounts(string $admin): array
    {
        global $db;
        self::ensureSchema();
        $s = self::settings();
        $client = new ZenxMelioClient($s);
        // Cursor pagination: limit=50 + startingAfter=<last id>, until hasMore=false.
        $rows = []; $cursor = ''; $pages = 0;
        do {
            [$ok, $msg, $data] = $client->listAccountsPage($cursor);
            if (!$ok) return [false, $msg];
            $page = is_array($data['data'] ?? null) ? $data['data'] : [];
            foreach ($page as $row) $rows[] = $row;
            $pages++;
            $hasMore = !empty($data['hasMore']) || !empty($data['pagination']['hasMore']);
            $last = $page ? end($page) : null;
            $cursor = is_array($last) ? (string)($last['id'] ?? '') : '';
        } while ($hasMore && $cursor !== '' && $pages < 40);
        $n = 0;
        foreach ($rows as $a) {
            if (!is_array($a) || empty($a['id'])) continue;
            $last4 = (string)($a['bankAccount']['accountNumberLast4'] ?? $a['card']['lastFourDigits'] ?? '');
            $db->Execute("INSERT INTO " . self::tables()['accounts']
                . " (melio_account_id, environment, ownership_type, account_type, nickname,"
                . " counterparty_name, counterparty_email, external_id, last4, is_verified, entity_id, last_synced_at) VALUES ('"
                . self::esc($a['id']) . "', '" . self::esc($s['environment']) . "', '"
                . self::esc($a['ownershipType'] ?? '') . "', '" . self::esc($a['type'] ?? '') . "', '"
                . self::esc($a['nickname'] ?? '') . "', '" . self::esc($a['counterPartyName'] ?? '') . "', '"
                . self::esc($a['counterPartyEmail'] ?? '') . "', '" . self::esc($a['externalId'] ?? '') . "', '"
                . self::esc(substr($last4, -4)) . "', " . (!empty($a['isVerified']) ? 1 : 0) . ", '"
                . self::esc(trim((string)($s['entity_id'] ?? ''))) . "', NOW())"
                . " ON DUPLICATE KEY UPDATE ownership_type=VALUES(ownership_type), entity_id=VALUES(entity_id),"
                . " account_type=VALUES(account_type), nickname=VALUES(nickname),"
                . " counterparty_name=VALUES(counterparty_name), counterparty_email=VALUES(counterparty_email),"
                . " external_id=VALUES(external_id), last4=VALUES(last4),"
                . " is_verified=VALUES(is_verified), last_synced_at=NOW()");
            $n++;
        }
        // If the saved pay-from is not a verified internal account of the
        // CURRENT entity (stale after onboarding a new business), point it
        // at the first verified internal account just synced.
        $verifiedInternal = [];
        foreach ($rows as $a) {
            if (is_array($a) && ($a['ownershipType'] ?? '') === 'internal' && !empty($a['isVerified']) && !empty($a['id'])) {
                $verifiedInternal[] = (string)$a['id'];
            }
        }
        $curOrig = trim((string)($s['originating_account_id'] ?? ''));
        if ($verifiedInternal && !in_array($curOrig, $verifiedInternal, true)) {
            self::saveSettings(['originating_account_id' => $verifiedInternal[0]], $admin);
        }
        $matched = self::matchExternalAccountsToVendors((string)$s['environment']);
        self::audit($admin, 'accounts_synced', 0, $n . ' Melio accounts synced (' . $s['environment']
            . '), masked; ' . $matched . ' vendor payee(s) matched.');
        return [true, $n . ' Melio account(s) synced (' . $pages . ' page(s)), ' . $matched
            . ' vendor payee(s) matched to Zen Books vendors. Pick the pay-from account in Settings / on the payment.'];
    }


    /** All Zen Books vendors with Melio mapping + open balance for $env. */
    public static function vendorsWithMelio(string $env, bool $archived = false): array
    {
        global $db;
        $p = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $out = [];
        try {
            $r = $db->Execute("SELECT v.vendor_id, v.name, v.remit_name, v.email, v.address1, v.address2,"
                . " v.city, v.state, v.postcode, v.phone, v.active,"
                . " m.melio_account_id, m.account_type AS melio_type, m.last4 AS melio_last4,"
                . " m.last_synced_at AS melio_synced_at,"
                . " COALESCE((SELECT SUM(b.amount_cents - b.amount_paid_cents) FROM " . $p . "zenx_checks_bills b"
                . " WHERE b.vendor_id = v.vendor_id AND b.status IN ('open','partial')), 0) AS open_cents"
                . " FROM " . $p . "zenx_checks_vendors v"
                . " LEFT JOIN " . self::tables()['vendors'] . " m"
                . " ON m.vendor_id = v.vendor_id AND m.environment = '" . self::esc($env) . "'"
                . " AND m.entity_id = '" . self::esc(self::currentEntityId()) . "'"
                . " WHERE v.active = " . ($archived ? 0 : 1) . " ORDER BY open_cents DESC, v.name LIMIT 500");
            while (!$r->EOF) { $out[] = $r->fields; $r->MoveNext(); }
        } catch (Throwable $e) {}
        return $out;
    }

    /** Save vendor email/mailing address back to Zen Books (never bank numbers). */
    public static function updateVendorContact(int $vendorId, array $in, string $admin): string
    {
        global $db;
        $p = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $vendor = self::vendorRow($vendorId);
        if (!$vendor) return 'Vendor not found in Zen Books.';
        $email = trim((string)($in['email'] ?? $vendor['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'That email does not look valid; nothing saved.';
        }
        $state = strtoupper(trim((string)($in['state'] ?? $vendor['state'] ?? '')));
        if ($state !== '' && strlen($state) !== 2) return 'State must be 2 letters (e.g. FL); nothing saved.';
        $db->Execute("UPDATE " . $p . "zenx_checks_vendors SET email = '" . self::esc($email) . "',"
            . " address1 = '" . self::esc(trim((string)($in['address1'] ?? $vendor['address1'] ?? ''))) . "',"
            . " address2 = '" . self::esc(trim((string)($in['address2'] ?? $vendor['address2'] ?? ''))) . "',"
            . " city = '" . self::esc(trim((string)($in['city'] ?? $vendor['city'] ?? ''))) . "',"
            . " state = '" . self::esc($state) . "',"
            . " postcode = '" . self::esc(trim((string)($in['postcode'] ?? $vendor['postcode'] ?? ''))) . "',"
            . " last_modified = NOW() WHERE vendor_id = " . $vendorId);
        self::audit($admin, 'vendor_contact_saved', 0,
            'Vendor #' . $vendorId . ' email/address saved to Zen Books for Melio prefill.');
        return '';
    }


    /**
     * Archive (deactivate) or reactivate a Zen Books vendor from Melio.
     * Archive NEVER deletes: active=0 hides the vendor from Melio/Zen Books
     * pick lists and sync, while bills, payments, reports, 1099 totals and
     * the Melio payee mapping all stay for history. Blocked while the vendor
     * has open/partial bills or a live Melio draft/sent payment.
     * Returns [ok, message].
     */
    public static function setVendorArchived(int $vendorId, bool $archive, string $admin): array
    {
        global $db;
        $p = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $vendor = self::vendorRow($vendorId);
        if (!$vendor) return [false, 'Vendor not found in Zen Books.'];
        $name = (string)$vendor['name'];
        if (!$archive) {
            if ((int)($vendor['active'] ?? 1) === 1) return [true, $name . ' is already active.'];
            $db->Execute("UPDATE " . $p . "zenx_checks_vendors SET active = 1, last_modified = NOW()"
                . " WHERE vendor_id = " . $vendorId);
            self::audit($admin, 'vendor_reactivated', 0,
                'Vendor #' . $vendorId . ' ' . $name . ' reactivated from Melio; back on pick lists and sync.');
            return [true, $name . ' reactivated — back on the Melio and Zen Books vendor lists.'];
        }
        if ((int)($vendor['active'] ?? 1) === 0) return [true, $name . ' is already archived.'];
        $open = 0; $live = 0;
        try {
            $r = $db->Execute("SELECT COUNT(*) AS n FROM " . $p . "zenx_checks_bills"
                . " WHERE vendor_id = " . $vendorId . " AND status IN ('open','partial')");
            $open = (int)$r->fields['n'];
        } catch (Throwable $e) {}
        if ($open > 0) {
            return [false, $name . ' still has ' . $open . ' open bill' . ($open === 1 ? '' : 's')
                . ' in Zen Books — pay or void those first, then archive. Nothing was changed.'];
        }
        try {
            $r = $db->Execute("SELECT COUNT(*) AS n FROM " . self::tables()['payments']
                . " WHERE vendor_id = " . $vendorId
                . " AND status IN ('draft','approved','sent','processing')");
            $live = (int)$r->fields['n'];
        } catch (Throwable $e) {}
        if ($live > 0) {
            return [false, $name . ' still has ' . $live . ' live Melio payment'
                . ($live === 1 ? '' : 's') . ' (draft/approved/sent) — finish or cancel those first,'
                . ' then archive. Nothing was changed.'];
        }
        $db->Execute("UPDATE " . $p . "zenx_checks_vendors SET active = 0, last_modified = NOW()"
            . " WHERE vendor_id = " . $vendorId);
        self::audit($admin, 'vendor_archived', 0,
            'Vendor #' . $vendorId . ' ' . $name . ' archived (deactivated) from Melio;'
            . ' history and Melio payee mapping kept, hidden from pick lists/sync.');
        return [true, $name . ' archived. Bills, payments and history stay in Zen Books;'
            . ' reactivate any time with Show archived vendors at the bottom of the Vendors tab.'];
    }

    private static function saveVendorMapping(int $vendorId, string $env, string $accountId,
                                              string $type, string $last4 = ''): void
    {
        global $db;
        $db->Execute("INSERT INTO " . self::tables()['vendors']
            . " (vendor_id, melio_payee_id, melio_account_id, bank_on_file, account_type, environment, last4, entity_id, last_synced_at)"
            . " VALUES (" . $vendorId . ", '', '" . self::esc($accountId) . "', '"
            . ($type === 'ach' ? 'yes' : 'unknown') . "', '" . self::esc($type) . "', '"
            . self::esc($env) . "', '" . self::esc(substr($last4, -4)) . "', '"
            . self::esc(self::currentEntityId()) . "', NOW())"
            . " ON DUPLICATE KEY UPDATE melio_account_id=VALUES(melio_account_id),"
            . " account_type=VALUES(account_type), last4=VALUES(last4), last_synced_at=NOW()");
    }

    /**
     * Match cached Melio external accounts to Zen Books vendors by our
     * externalId (zenx-vendor-<id>-...) or exact email. No bank numbers.
     */
    public static function matchExternalAccountsToVendors(string $env): int
    {
        global $db;
        $p = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $matched = 0;
        try {
            // Current entity only: stale external accounts cached from
            // a previous business must not re-match vendors here.
            $accounts = self::cachedAccounts('external');
            foreach ($accounts as $a) {
                $vendorId = 0;
                if (preg_match('/^zenx-vendor-(\d+)-/', (string)($a['external_id'] ?? ''), $m)) {
                    $vendorId = (int)$m[1];
                } elseif (trim((string)($a['counterparty_email'] ?? '')) !== '') {
                    $vr = $db->Execute("SELECT vendor_id FROM " . $p . "zenx_checks_vendors"
                        . " WHERE LOWER(email) = '" . self::esc(strtolower(trim((string)$a['counterparty_email']))) . "'"
                        . " AND active = 1 LIMIT 2");
                    $ids = [];
                    while (!$vr->EOF) { $ids[] = (int)$vr->fields['vendor_id']; $vr->MoveNext(); }
                    if (count($ids) === 1) $vendorId = $ids[0]; // exact unique email only
                }
                if ($vendorId > 0 && self::vendorRow($vendorId)) {
                    self::saveVendorMapping($vendorId, $env, (string)$a['melio_account_id'],
                        (string)$a['account_type'], (string)($a['last4'] ?? ''));
                    $matched++;
                }
            }
        } catch (Throwable $e) {}
        return $matched;
    }

    /**
     * Create a Melio counterparty-choice payee for one vendor: name +
     * email only, NO bank numbers. Melio emails the vendor to choose
     * ACH/check and enter their own details. Returns [ok, message].
     */
    public static function createVendorPayee(int $vendorId, string $admin, string $sonarToken = ''): array
    {
        self::ensureSchema();
        $s = self::settings();
        $client = new ZenxMelioClient($s);
        [$ok, $err] = $client->ready();
        if (!$ok) return [false, $err];
        $env = $client->environment();
        $vendor = self::vendorRow($vendorId);
        if (!$vendor) return [false, 'Vendor not found in Zen Books.'];
        if ((int)($vendor['active'] ?? 1) !== 1) return [false, $vendor['name']
            . ' is archived — reactivate it in the Vendors tab before creating a Melio payee.'];
        $map = self::vendorMapping($vendorId, $env);
        if (!$map || (string)$map['melio_account_id'] === '') {
            // Payee may exist at Melio without a local mapping: sync +
            // match before creating, so no duplicate invite is emailed.
            self::syncAccounts($admin);
            $map = self::vendorMapping($vendorId, $env);
        }
        if ($map && (string)$map['melio_account_id'] !== '') {
            return [true, $vendor['name'] . ' already has a Melio ' . $map['account_type']
                . ' payee in ' . $env . '; nothing created, no invite re-sent.'];
        }
        $email = trim((string)($vendor['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [false, $vendor['name'] . ' has no email in Zen Books. Add it in the Vendors tab first'
                . ' (Melio needs it to invite the vendor).'];
        }
        $name = self::cleanCounterpartyName((string)($vendor['remit_name'] ?: $vendor['name']));
        $body = ['ownershipType' => 'external', 'type' => 'counterparty-choice',
                 'counterPartyName' => $name, 'counterPartyEmail' => $email,
                 'externalId' => 'zenx-vendor-' . $vendorId . '-' . $env . '-counterparty-choice'
                     . self::entitySuffix(),
                 'metadata' => ['vendorId' => (string)$vendorId]];
        [$ok, $msg, $data] = $client->createExternalAccount($body,
            'zenx-vendor-sync-' . $vendorId . '-' . $env . self::entitySuffix(), $sonarToken);
        if ((!$ok || empty($data['id'])) && strpos($msg, '409') !== false) {
            // Already created in Melio earlier: pull accounts and match it back.
            self::syncAccounts($admin);
            $map = self::vendorMapping($vendorId, $env);
            if ($map && (string)$map['melio_account_id'] !== '') {
                return [true, $vendor['name'] . ' payee already existed in Melio; matched and saved.'];
            }
        }
        if (!$ok || empty($data['id'])) return [false, 'Melio payee setup failed for ' . $vendor['name'] . ': ' . $msg];
        self::saveVendorMapping($vendorId, $env, (string)$data['id'], 'counterparty-choice');
        self::audit($admin, 'vendor_payee_created', 0,
            'Melio counterparty-choice payee created for ' . $vendor['name'] . ' (' . $env
            . '); name+email only, no bank numbers stored.');
        return [true, $vendor['name'] . ' synced to Melio ' . $env
            . '. Melio emails them to choose ACH/check and enter their own details.'];
    }

    /**
     * Sync vendors: match existing Melio payees, then optionally create
     * counterparty-choice payees for vendors with an email. Creating
     * emails each vendor, so $createMissing needs the admin's explicit
     * tick in the Vendors tab. Returns [ok, message].
     */
    public static function syncVendors(string $admin, bool $createMissing, $sonarToken = ''): array
    {
        // Sonar tokens are single-use: one fresh token per payee created.
        $sonarQueue = self::sonarTokens(is_array($sonarToken) ? $sonarToken : [$sonarToken]);
        [$ok, $msg] = self::syncAccounts($admin);
        if (!$ok) return [false, $msg];
        $s = self::settings();
        $env = (new ZenxMelioClient($s))->environment();
        $vendors = self::vendorsWithMelio($env);
        $synced = 0; $noEmail = 0; $created = 0; $failed = [];
        foreach ($vendors as $v) {
            if (!empty($v['melio_account_id'])) { $synced++; continue; }
            if (!filter_var(trim((string)$v['email']), FILTER_VALIDATE_EMAIL)) { $noEmail++; continue; }
            if (!$createMissing) continue;
            if (!$sonarQueue) { $failed[] = 'Ran out of fresh Sonar sessions for this click (one per payee) — tick create again to continue with the rest.'; break; }
            [$cok, $cmsg] = self::createVendorPayee((int)$v['vendor_id'], $admin, array_shift($sonarQueue));
            if ($cok) { $created++; $synced++; } else { $failed[] = $cmsg; }
        }
        $out = $synced . ' of ' . count($vendors) . ' Zen Books vendors have a Melio payee in ' . $env
            . ($created ? ' (' . $created . ' just created)' : '') . '. '
            . $noEmail . ' vendor(s) have no email in Zen Books yet — add it in the Vendors tab, then sync again.';
        if (!$createMissing) {
            $out .= ' No new payees were created and no vendor was emailed.';
        }
        if ($failed) $out .= ' Failed: ' . implode(' ', array_slice($failed, 0, 3));
        self::audit($admin, 'vendors_synced', 0, substr($out, 0, 240));
        return [$failed === [], $out];
    }

    private static function cleanCounterpartyName(string $name): string
    {
        $name = strtr($name, ['’' => "'", '–' => '-', '—' => '-', '#' => 'No. ']);
        $name = preg_replace('/[^A-Za-z0-9 !"$%&\'()*+,\-.\/:;=?@]/', ' ', $name);
        return trim(preg_replace('/\s+/', ' ', $name));
    }

    /**
     * Fresh Sonar tokens posted by the browser, in order, de-duplicated.
     * Accepts sonar_tokens[] plus legacy sonar_token. Each token is
     * single-use at Melio, so callers shift one per write.
     */
    public static function sonarTokens($in): array
    {
        $raw = [];
        if (is_array($in)) {
            if (!empty($in['sonar_tokens']) && is_array($in['sonar_tokens'])) $raw = $in['sonar_tokens'];
            if (!empty($in['sonar_token'])) array_unshift($raw, $in['sonar_token']);
            if (!empty($in['sonar_token_2'])) $raw[] = $in['sonar_token_2'];
        } elseif (is_string($in) && $in !== '') {
            $raw = [$in];
        }
        $out = [];
        foreach ($raw as $tok) {
            $tok = trim((string)$tok);
            if ($tok !== '' && ZenxMelioClient::validSonarToken($tok) && !in_array($tok, $out, true)) $out[] = $tok;
        }
        return $out;
    }

    /**
     * Send an approved draft to Melio (sandbox or gated production).
     * $in: originating_account_id, deduction_date, payee_email,
     * routing_number, account_number (ACH, transient), address fields
     * (check), reuse_account=1 to reuse mapped vendor account.
     * Returns [ok, message].
     */
    public static function sendPayment(int $id, array $in, string $admin): array
    {
        global $db;
        self::ensureSchema();
        $s = self::settings();
        $pay = self::paymentById($id);
        if (!$pay) return [false, 'Payment not found.'];
        if (!in_array((string)$pay['status'], ['draft', 'approved'], true)) {
            return [false, 'Payment is ' . $pay['status'] . '; it cannot be sent again.'];
        }
        $sendVendor = self::vendorRow((int)$pay['vendor_id']);
        if ($sendVendor && (int)($sendVendor['active'] ?? 1) !== 1) {
            return [false, $sendVendor['name'] . ' is archived — reactivate the vendor before sending.'];
        }
        if (($s['require_approval'] ?? '1') === '1' && (string)$pay['status'] !== 'approved') {
            return [false, 'Approve the draft first, then send.'];
        }
        $client = new ZenxMelioClient($s);
        [$ok, $err] = $client->sendReady();
        if (!$ok) return [false, $err];
        $env = $client->environment();
        if ((string)$pay['environment'] !== $env) {
            return [false, 'Draft was created for ' . $pay['environment'] . ' but Settings are ' . $env
                . '. Cancel it and create a fresh draft in the right environment.'];
        }
        $originating = trim((string)($in['originating_account_id'] ?? $s['originating_account_id'] ?? ''));
        if ($originating === '') return [false, 'Sync accounts and pick a pay-from (internal) Melio account first.'];
        // Block unverified originating account (refresh from Melio first).
        $origRow = null;
        foreach (self::cachedAccounts('internal') as $a) {
            if ((string)$a['melio_account_id'] === $originating) { $origRow = $a; break; }
        }
        if (!$origRow) {
            self::syncAccounts($admin);
            foreach (self::cachedAccounts('internal') as $a) {
                if ((string)$a['melio_account_id'] === $originating) { $origRow = $a; break; }
            }
        }
        if (!$origRow) return [false, 'That pay-from account is not in the synced Melio internal accounts. Sync accounts and pick a verified pay-from account.'];
        if ((int)$origRow['is_verified'] !== 1) {
            // One refresh: Plaid verification status is refreshed by Melio on list/get.
            [$gok, $gmsg, $gdata] = $client->getAccount($originating);
            if ($gok && !empty($gdata['isVerified'])) {
                self::syncAccounts($admin);
            } else {
                return [false, 'Pay-from account is NOT verified in Melio yet — complete verification '
                    . '(Settings: Verify pay-from account) before sending. Nothing was sent.'];
            }
        }
        $originatingType = (string)($origRow['account_type'] ?? '');
        // Instant/fast guard: any explicit preference in the request.
        foreach (['delivery_preference', 'deliveryPreference', 'speed'] as $pk) {
            if (!empty($in[$pk])) {
                $guard = self::instantGuard((string)$in[$pk], $s);
                if ($guard !== '') return [false, $guard];
            }
        }
        if (!empty($in['instant']) || !empty($in['allow_instant'])) {
            $guard = self::instantGuard('instant', $s);
            if ($guard !== '') return [false, $guard];
        }
        $deduction = trim((string)($in['deduction_date'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $deduction)) $deduction = date('Y-m-d');
        $rail = (string)($in['rail'] ?? $pay['rail']);
        if (!in_array($rail, ['ach', 'check', 'counterparty-choice'], true)) $rail = 'counterparty-choice';
        if ($rail !== (string)$pay['rail']) {
            $db->Execute("UPDATE " . self::tables()['payments'] . " SET rail = '" . self::esc($rail)
                . "', last_modified = NOW() WHERE payment_id = " . $id);
            self::audit($admin, 'rail_changed', $id, 'Payment method changed to ' . $rail . ' before send.');
            $pay['rail'] = $rail;
        }
        $pref = ['ach' => 'standard-ach', 'check' => 'standard-check',
                 'counterparty-choice' => 'counterparty-choice'][$rail] ?? 'counterparty-choice';
        $vendor = self::vendorRow((int)$pay['vendor_id']) ?: [];
        $name = self::cleanCounterpartyName((string)($vendor['remit_name'] ?: $pay['vendor_name']));
        $email = trim((string)($in['payee_email'] ?? $vendor['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [false, 'Vendor email is required by Melio. Add it on the payment form.'];
        }
        // Remember typed contact details on the Zen Books vendor so the
        // next payment prefills. Email/address only, never bank numbers.
        self::updateVendorContact((int)$pay['vendor_id'], [
            'email' => $email,
            'address1' => $in['addr_line1'] ?? $vendor['address1'] ?? '',
            'address2' => $in['addr_line2'] ?? $vendor['address2'] ?? '',
            'city' => $in['addr_city'] ?? $vendor['city'] ?? '',
            'state' => $in['addr_state'] ?? $vendor['state'] ?? '',
            'postcode' => $in['addr_postal'] ?? $vendor['postcode'] ?? '',
        ], $admin);
        // Sonar tokens are SINGLE-USE (Melio: SONAR_TOKEN_ALREADY_USED).
        // The browser mints one fresh token per Melio write in this
        // click: payee-account creation consumes the first, payment
        // creation the next. Reusing a saved account = one write.
        $sonarQueue = self::sonarTokens($in);
        // Receiving account: reuse mapping or create (details transient).
        $receiving = '';
        $map = self::vendorMapping((int)$pay['vendor_id'], $env);
        // Saved-account auto-reuse: a saved ACH/check/vendor-choice account
        // is reused unless the admin unticked reuse or typed new details.
        $typedNew = trim((string)($in['routing_number'] ?? '')) !== ''
            || trim((string)($in['account_number'] ?? '')) !== '';
        $reuseWanted = !isset($in['reuse_account']) || !empty($in['reuse_account']);
        if ($typedNew && $rail === 'ach') $reuseWanted = false;
        // vendorMapping() is already scoped to the CURRENT entity, so a
        // mapped account is trusted even if the account cache has not
        // synced it yet (just-created payee). Requiring cache presence
        // here created a SECOND payee + invite email on retry.
        if ($reuseWanted && $map && (string)$map['melio_account_id'] !== ''
            && ((string)$map['account_type'] === $rail
                || ($rail === 'counterparty-choice' && (string)$map['account_type'] !== ''))) {
            $receiving = (string)$map['melio_account_id'];
            if ((string)$map['account_type'] === 'ach') $pref = 'standard-ach';
            if ((string)$map['account_type'] === 'check') $pref = 'standard-check';
            if ((string)$map['account_type'] === 'counterparty-choice') $pref = 'counterparty-choice';
        } else {
            // Dedupe: a payee may already exist in Melio for this
            // entity+vendor (created on an earlier attempt whose local
            // mapping was lost, or via Vendors sync). Sync + match
            // first so the vendor is never invited twice.
            if (!$typedNew) {
                self::syncAccounts($admin);
                $map2 = self::vendorMapping((int)$pay['vendor_id'], $env);
                if ($map2 && (string)$map2['melio_account_id'] !== ''
                    && ((string)$map2['account_type'] === $rail
                        || ($rail === 'counterparty-choice' && (string)$map2['account_type'] !== ''))) {
                    $receiving = (string)$map2['melio_account_id'];
                    if ((string)$map2['account_type'] === 'ach') $pref = 'standard-ach';
                    if ((string)$map2['account_type'] === 'check') $pref = 'standard-check';
                    if ((string)$map2['account_type'] === 'counterparty-choice') $pref = 'counterparty-choice';
                }
            }
          if ($receiving === '') {
            // Deterministic externalId/idempotency per entity+vendor+rail
            // (NOT per draft, NOT random): a retry replays the same
            // create at Melio instead of minting a second payee/invite.
            // ACH/check detail changes hash into the key so replacing
            // bank/address still creates the updated account.
            $detailTag = '';
            if ($rail === 'ach') $detailTag = '-' . substr(hash('sha256',
                preg_replace('/\D/', '', (string)($in['routing_number'] ?? '')) . '|'
                . preg_replace('/\s/', '', (string)($in['account_number'] ?? ''))), 0, 10);
            if ($rail === 'check') $detailTag = '-' . substr(hash('sha256', strtolower(
                trim((string)($in['addr_line1'] ?? $vendor['address1'] ?? '')) . '|'
                . trim((string)($in['addr_postal'] ?? $vendor['postcode'] ?? '')))), 0, 10);
            $payeeKey = 'zenx-vendor-' . (int)$pay['vendor_id'] . '-' . $env . '-' . $rail
                . self::entitySuffix() . $detailTag;
            $body = ['ownershipType' => 'external', 'type' => $rail,
                     'counterPartyName' => $name, 'counterPartyEmail' => $email,
                     'externalId' => $payeeKey];
            if ($rail === 'ach') {
                $routing = preg_replace('/\D/', '', (string)($in['routing_number'] ?? ''));
                $account = preg_replace('/\s/', '', (string)($in['account_number'] ?? ''));
                if (strlen($routing) !== 9 || $account === '') {
                    return [false, 'ACH needs the vendor routing (9 digits) and account number. If you do not have them, choose Vendor chooses instead — Melio emails the vendor to enter their own bank details.'];
                }
                $body['bankAccount'] = ['accountNumber' => $account, 'routingNumber' => $routing];
            } elseif ($rail === 'check') {
                $addr = [
                    'line1' => trim((string)($in['addr_line1'] ?? $vendor['address1'] ?? '')),
                    'line2' => trim((string)($in['addr_line2'] ?? $vendor['address2'] ?? '')),
                    'city' => trim((string)($in['addr_city'] ?? $vendor['city'] ?? '')),
                    'state' => strtoupper(trim((string)($in['addr_state'] ?? $vendor['state'] ?? ''))),
                    'postalCode' => trim((string)($in['addr_postal'] ?? $vendor['postcode'] ?? '')),
                    'countryCode' => 'US',
                ];
                if ($addr['line1'] === '' || $addr['city'] === '' || strlen($addr['state']) !== 2 || $addr['postalCode'] === '') {
                    return [false, 'Check mailing address needs street, city, 2-letter state and ZIP.'];
                }
                if ($addr['line2'] === '') unset($addr['line2']);
                $body['paperCheck'] = ['address' => $addr];
            }
            [$ok, $msg, $data] = $client->createExternalAccount($body,
                'zenx-acct-' . $payeeKey, (string)array_shift($sonarQueue));
            if ((!$ok || empty($data['id'])) && strpos($msg, '409') !== false) {
                // Already exists at Melio: sync, match, reuse — no
                // second invite email.
                self::syncAccounts($admin);
                $map3 = self::vendorMapping((int)$pay['vendor_id'], $env);
                if ($map3 && (string)$map3['melio_account_id'] !== '') {
                    $receiving = (string)$map3['melio_account_id'];
                    $data = ['id' => $receiving];
                    $ok = true;
                }
            }
            if (!$ok || empty($data['id'])) return [false, 'Melio payee setup failed: ' . $msg];
            $receiving = (string)$data['id'];
            $last4 = (string)($data['bankAccount']['accountNumberLast4'] ?? '');
            if ($last4 === '' && $rail === 'ach') $last4 = substr(preg_replace('/\s/', '', (string)($in['account_number'] ?? '')), -4);
            $db->Execute("INSERT INTO " . self::tables()['vendors']
                . " (vendor_id, melio_payee_id, melio_account_id, bank_on_file, account_type, environment, last4, entity_id, last_synced_at)"
                . " VALUES (" . (int)$pay['vendor_id'] . ", '', '" . self::esc($receiving) . "', '"
                . ($rail === 'ach' ? 'yes' : 'unknown') . "', '" . self::esc($rail) . "', '"
                . self::esc($env) . "', '" . self::esc(substr($last4, -4)) . "', '"
                . self::esc(self::currentEntityId()) . "', NOW())"
                . " ON DUPLICATE KEY UPDATE melio_account_id=VALUES(melio_account_id),"
                . " account_type=VALUES(account_type), environment=VALUES(environment),"
                . " last4=VALUES(last4), last_synced_at=NOW()");
            self::audit($admin, 'payee_account_created', $id,
                'Melio external ' . $rail . ' account created for ' . $pay['vendor_name'] . ' (' . $env . ').');
          }
        }
        $guard = self::instantGuard($pref, $s);
        if ($guard !== '') return [false, $guard];
        // Card-funded: Melio requires MCC + payee address; >$3,000 also
        // goods-received. Card collect is immediate, so Melio expects the
        // fast preference names for ACH/wire — that conflicts with
        // instant OFF, so card funding is blocked while instant is OFF.
        $compliance = ['type' => 'goods-and-services'];
        if ($originatingType === 'card') {
            if (($s['allow_instant_delivery'] ?? '0') !== '1' && in_array($pref, ['standard-ach'], true)) {
                return [false, 'Card-funded ACH delivers at fast speed in Melio, and instant/fast delivery '
                    . 'is OFF in Settings. Pay from a verified bank account instead, or turn on Allow instant delivery.'];
            }
            $mcc = preg_replace('/\D/', '', (string)($in['merchant_category_code'] ?? ''));
            if (strlen($mcc) !== 4) return [false, 'Card-funded payments need the vendor 4-digit MCC (merchant category code).'];
            $mAddr = ['line1' => trim((string)($in['addr_line1'] ?? $vendor['address1'] ?? '')),
                'city' => trim((string)($in['addr_city'] ?? $vendor['city'] ?? '')),
                'state' => strtoupper(trim((string)($in['addr_state'] ?? $vendor['state'] ?? ''))),
                'postalCode' => trim((string)($in['addr_postal'] ?? $vendor['postcode'] ?? '')),
                'countryCode' => 'US'];
            if ($mAddr['line1'] === '' || $mAddr['city'] === '' || strlen($mAddr['state']) !== 2 || $mAddr['postalCode'] === '') {
                return [false, 'Card-funded payments need the vendor business address (street, city, state, ZIP).'];
            }
            $compliance['card'] = ['merchantCategoryCode' => $mcc, 'merchantAddress' => $mAddr];
            if ((int)$pay['amount_cents'] > 300000) {
                if (empty($in['goods_received'])) {
                    return [false, 'Card-funded payments over $3,000 need the goods/services-received checkbox ticked.'];
                }
                $compliance['goodsReceived'] = true;
            }
            if ($pref === 'standard-ach') $pref = 'same-day-ach';
        }
        $body = [
            'amount' => (int)$pay['amount_cents'],
            'currency' => 'USD',
            'originatingAccountId' => $originating,
            'receivingAccountId' => $receiving,
            'deductionDate' => $deduction,
            'deliveryPreference' => $pref,
            'compliance' => $compliance,
            'externalId' => 'zenx-melio-' . $id . '-' . $env,
            'noteToRecipient' => substr('Invoice ' . $pay['invoice_number'], 0, 200),
            'metadata' => ['billId' => (string)$pay['bill_id'], 'vendorId' => (string)$pay['vendor_id']],
        ];
        if (!$sonarQueue) {
            // Payee was just created (that consumed the only token) but
            // no fresh token remains for the payment write. Nothing
            // duplicate: the payee mapping is saved, so clicking Send
            // again reuses it and needs only the payment token.
            self::audit($admin, 'send_failed', $id, 'Payee created; no fresh Sonar token left for payment write — click Send again (payee is saved and reused).');
            return [false, 'Melio payee setup done and saved, but that used the Sonar session. '
                . 'Click Send again — the saved payee is reused and the payment goes with a fresh session. No payment was created yet.'];
        }
        [$ok, $msg, $data] = $client->createPayment($body, (string)$pay['idempotency_key'], (string)array_shift($sonarQueue));
        if (!$ok || empty($data['id'])) {
            self::audit($admin, 'send_failed', $id, 'Melio rejected send (' . $env . '): ' . substr($msg, 0, 160));
            return [false, 'Melio payment failed: ' . $msg];
        }
        self::applyMelioPayment($id, $data, $admin, $originating, $receiving);
        $note = $env === 'sandbox'
            ? ' Sandbox only: Zen Books was NOT posted (simulated posting recorded).'
            : ' Zen Books bill/register posted.';
        return [true, 'Sent to Melio ' . $env . ': ' . ($data['status'] ?? 'scheduled')
            . ', delivery est. ' . ($data['deliveryDate'] ?? 'pending') . '.' . $note];
    }

    /** Store Melio payment state; post/reverse Zen Books in production only. */
    public static function applyMelioPayment(int $id, array $data, string $admin,
                                             string $originating = '', string $receiving = ''): void
    {
        global $db;
        $pay = self::paymentById($id);
        if (!$pay) return;
        $melioStatus = (string)($data['status'] ?? 'scheduled');
        $local = ['scheduled' => 'sent', 'in-progress' => 'processing', 'completed' => 'completed',
                  'failed' => 'failed', 'canceled' => 'cancelled'][$melioStatus] ?? 'sent';
        $fee = 0;
        foreach ((array)($data['fees'] ?? []) as $f) {
            if (($f['chargeTo'] ?? 'originator') === 'originator' && isset($f['amount'])) $fee += (int)$f['amount'];
        }
        $fail = '';
        if (isset($data['failureReason']) && is_array($data['failureReason'])) {
            $fail = substr((string)($data['failureReason']['code'] ?? '') . ' '
                . (string)($data['failureReason']['message'] ?? ''), 0, 255);
        }
        $db->Execute("UPDATE " . self::tables()['payments'] . " SET status = '" . self::esc($local) . "',"
            . " melio_payment_id = '" . self::esc($data['id'] ?? $pay['melio_payment_id']) . "',"
            . " delivery_preference = '" . self::esc($data['deliveryPreference'] ?? $pay['delivery_preference'] ?? '') . "',"
            . " deduction_date = " . (!empty($data['deductionDate']) ? "'" . self::esc($data['deductionDate']) . "'" : 'deduction_date') . ","
            . " delivery_date = " . (!empty($data['deliveryDate']) ? "'" . self::esc($data['deliveryDate']) . "'" : 'NULL') . ","
            . " fee_cents = " . $fee . ", failure_reason = '" . self::esc($fail) . "',"
            . ($originating !== '' ? " originating_account_id = '" . self::esc($originating) . "'," : '')
            . ($receiving !== '' ? " receiving_account_id = '" . self::esc($receiving) . "'," : '')
            . " sent_at = COALESCE(sent_at, NOW()), last_event = 'api.payment." . self::esc($melioStatus) . "',"
            . " last_event_at = NOW(), last_modified = NOW() WHERE payment_id = " . $id);
        $pay = self::paymentById($id);
        if ((string)$pay['environment'] !== 'production') {
            if ((string)($pay['posting_state'] ?? '') === '') {
                $db->Execute("UPDATE " . self::tables()['payments']
                    . " SET posting_state = 'simulated' WHERE payment_id = " . $id);
            }
            self::audit($admin, 'sandbox_status', $id, 'Melio sandbox status ' . $melioStatus . '; Zen Books not posted.');
            return;
        }
        if (in_array($local, ['sent', 'processing', 'completed'], true)) self::postToZenBooks($pay, $admin);
        if (in_array($local, ['failed', 'cancelled'], true)) self::reverseZenBooks($pay, $admin, $local);
    }

    /** Production posting: Zen Books payment + allocation + register withdrawal. Idempotent. */
    public static function postToZenBooks(array $pay, string $admin): void
    {
        global $db;
        if ((int)($pay['zenbooks_payment_id'] ?? 0) > 0) return;
        $s = self::settings();
        $accountId = (int)($s['zenbooks_account_id'] ?? 0);
        if ($accountId <= 0) {
            $p0 = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
            $r = $db->Execute("SELECT account_id FROM " . $p0 . "zenx_checks_bank_accounts"
                . " WHERE account_type = 'bank' AND active = 1 ORDER BY sort_order, account_id LIMIT 1");
            $accountId = $r->EOF ? 0 : (int)$r->fields['account_id'];
        }
        if ($accountId <= 0) return;
        $p = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $method = (string)$pay['rail'] === 'check' ? 'check' : 'ach';
        $date = (string)($pay['deduction_date'] ?: date('Y-m-d'));
        [$allocLines, $remainder] = self::allocationPlan($pay);
        $memo = substr('Melio ' . $pay['rail'] . ' invoice ' . $pay['invoice_number']
            . ' ' . $pay['melio_payment_id']
            . ($remainder > 0 ? ' incl. $' . number_format($remainder / 100, 2)
                . ' extra toward arrears (vendor credit)' : ''), 0, 255);
        $db->Execute("INSERT INTO " . $p . "zenx_checks_payments"
            . " (account_id, vendor_id, payment_date, method, amount_cents, memo, status, run_token, date_added)"
            . " VALUES (" . $accountId . ", " . (int)$pay['vendor_id'] . ", '" . self::esc($date)
            . "', '" . $method . "', " . (int)$pay['amount_cents'] . ", '" . self::esc($memo)
            . "', 'recorded', 'melio-" . (int)$pay['payment_id'] . "', NOW())");
        $zbPayId = (int)$db->Insert_ID();
        foreach ($allocLines as $line) {
            $db->Execute("INSERT INTO " . $p . "zenx_checks_payment_allocations"
                . " (payment_id, bill_id, amount_cents) VALUES (" . $zbPayId . ", "
                . (int)$line['bill_id'] . ", " . (int)$line['amount_cents'] . ")");
            $db->Execute("UPDATE " . $p . "zenx_checks_bills SET amount_paid_cents = amount_paid_cents + "
                . (int)$line['amount_cents'] . ", status = CASE WHEN amount_paid_cents + " . (int)$line['amount_cents']
                . " >= amount_cents THEN 'paid' ELSE 'partial' END, last_modified = NOW() WHERE bill_id = " . (int)$line['bill_id']);
        }
        $db->Execute("INSERT INTO " . $p . "zenx_checks_register_entries"
            . " (account_id, entry_date, type, payee_or_source, memo, amount_cents, payment_id, source_ref, status, date_added)"
            . " VALUES (" . $accountId . ", '" . self::esc($date) . "', 'withdrawal', '"
            . self::esc(substr((string)$pay['vendor_name'], 0, 200)) . "', '" . self::esc($memo) . "', "
            . (-(int)$pay['amount_cents']) . ", " . $zbPayId . ", 'melio:" . self::esc($pay['melio_payment_id'])
            . "', 'uncleared', NOW())");
        $entryId = (int)$db->Insert_ID();
        $db->Execute("UPDATE " . self::tables()['payments'] . " SET zenbooks_payment_id = " . $zbPayId
            . ", register_entry_id = " . $entryId . ", posting_state = 'posted' WHERE payment_id = " . (int)$pay['payment_id']);
        self::audit($admin, 'zenbooks_posted', (int)$pay['payment_id'],
            'Zen Books payment #' . $zbPayId . ' + register withdrawal posted (production). Allocated: '
            . implode(', ', array_map(function ($l) {
                return $l['invoice_number'] . ' $' . number_format($l['amount_cents'] / 100, 2);
            }, $allocLines))
            . ($remainder > 0 ? '; $' . number_format($remainder / 100, 2)
                . ' unallocated extra toward arrears' : '') . '.');
    }

    public static function reverseZenBooks(array $pay, string $admin, string $why): void
    {
        global $db;
        if ((int)($pay['zenbooks_payment_id'] ?? 0) <= 0
            || (string)($pay['posting_state'] ?? '') === 'reversed') return;
        $p = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $db->Execute("UPDATE " . $p . "zenx_checks_payments SET status = 'void', void_reason = 'Melio "
            . self::esc($why) . "', voided_at = NOW() WHERE payment_id = " . (int)$pay['zenbooks_payment_id']);
        if ((int)($pay['register_entry_id'] ?? 0) > 0) {
            $db->Execute("UPDATE " . $p . "zenx_checks_register_entries SET status = 'void'"
                . " WHERE entry_id = " . (int)$pay['register_entry_id']);
        }
        $allocs = [];
        try {
            $r = $db->Execute("SELECT bill_id, amount_cents FROM " . $p
                . "zenx_checks_payment_allocations WHERE payment_id = " . (int)$pay['zenbooks_payment_id']);
            while (!$r->EOF) { $allocs[] = $r->fields; $r->MoveNext(); }
        } catch (Throwable $e) {}
        if (!$allocs) $allocs = [['bill_id' => (int)$pay['bill_id'], 'amount_cents' => (int)$pay['amount_cents']]];
        foreach ($allocs as $al) {
            $db->Execute("UPDATE " . $p . "zenx_checks_bills SET amount_paid_cents = GREATEST(0, amount_paid_cents - "
                . (int)$al['amount_cents'] . "), status = CASE WHEN GREATEST(0, amount_paid_cents - "
                . (int)$al['amount_cents'] . ") <= 0 THEN 'open' ELSE 'partial' END, last_modified = NOW()"
                . " WHERE bill_id = " . (int)$al['bill_id']);
        }
        $db->Execute("DELETE FROM " . $p . "zenx_checks_payment_allocations WHERE payment_id = "
            . (int)$pay['zenbooks_payment_id']);
        $db->Execute("UPDATE " . self::tables()['payments']
            . " SET posting_state = 'reversed' WHERE payment_id = " . (int)$pay['payment_id']);
        self::audit($admin, 'zenbooks_reversed', (int)$pay['payment_id'],
            'Zen Books posting reversed: Melio payment ' . $why . '.');
    }

    public static function refreshPayment(int $id, string $admin): array
    {
        $pay = self::paymentById($id);
        if (!$pay || (string)$pay['melio_payment_id'] === '') return [false, 'No Melio payment id yet.'];
        $client = new ZenxMelioClient(self::settings());
        [$ok, $msg, $data] = $client->getPayment((string)$pay['melio_payment_id']);
        if (!$ok) return [false, $msg];
        self::applyMelioPayment($id, $data, $admin);
        return [true, 'Melio status: ' . ($data['status'] ?? 'unknown')
            . ', delivery est. ' . ($data['deliveryDate'] ?? 'pending') . '.'];
    }

    public static function cancelSentPayment(int $id, string $admin): array
    {
        $pay = self::paymentById($id);
        if (!$pay || (string)$pay['melio_payment_id'] === '') return [false, 'No Melio payment id yet.'];
        $client = new ZenxMelioClient(self::settings());
        [$ok, $msg, $data] = $client->cancelPayment((string)$pay['melio_payment_id']);
        if (!$ok) return [false, $msg];
        self::applyMelioPayment($id, $data, $admin);
        return [true, 'Melio payment cancelled/void requested.'];
    }

    /** Verify a Standard Webhooks delivery. Returns true/false. */
    public static function verifyWebhook(string $secret, string $id, string $timestamp, string $body, string $signatureHeader): bool
    {
        if ($secret === '' || $id === '' || $timestamp === '' || $signatureHeader === '') return false;
        if (abs(time() - (int)$timestamp) > 300) return false;
        $key = $secret;
        if (strpos($secret, 'whsec_') === 0) {
            $decoded = base64_decode(substr($secret, 6), true);
            if ($decoded !== false && $decoded !== '') $key = $decoded;
        }
        $expected = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, $key, true));
        foreach (preg_split('/\s+/', trim($signatureHeader)) as $part) {
            $sig = preg_replace('/^v1,/', '', $part);
            if (hash_equals($expected, $sig)) return true;
        }
        return false;
    }
}
