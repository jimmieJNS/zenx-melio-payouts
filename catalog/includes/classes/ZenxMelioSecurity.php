<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Melio Payouts admin-security compliance (Melio UI requirements
 * sections 2 and 3): NIST-style admin passwords, bot protection on the
 * admin login, and mandatory authenticator-app MFA enforcement.
 *
 * Passwords: minimum 12 characters, NO forced character classes, NO
 * periodic (90-day) expiry, screened against known-breached passwords
 * (Have I Been Pwned k-anonymity range API — only the first 5 chars of
 * the SHA-1 hash ever leave this server) plus a local common-password
 * list. The user always types their own new password; nothing is
 * prefilled or generated for them.
 *
 * MFA: Zen Cart's native TOTP (authenticator app) MFA is the method.
 * Email codes and per-user exemptions are NOT accepted: the observer
 * strips them and forces authenticator enrollment. Native Zen Cart
 * challenges on every login, which is stricter than the required
 * 30-day / new-device re-challenge, so no trusted-device cookie is
 * issued. Enrollment is forced at login (setup screen, no skip) once
 * MFA_ENABLED is True; this class never flips that switch by itself —
 * see INSTRUCTIONS.md for the safe enrollment sequence.
 *
 * @license GNU General Public License v2.0
 */
class ZenxMelioSecurity
{
    public const MIN_PASSWORD_LENGTH = 12;
    public const LOGIN_RATE_LIMIT = 30;      // login POSTs per IP …
    public const LOGIN_RATE_WINDOW = 600;    // … per 10 minutes
    public const LOGIN_MIN_FORM_SECONDS = 2; // human timing floor

    public static function passwordRulesText(): string
    {
        return 'Password rules: at least ' . self::MIN_PASSWORD_LENGTH
            . ' characters (a passphrase is fine — no required symbols, capitals or numbers). '
            . 'It must not be a known-breached or common password, and not your current password. '
            . 'Passwords do not expire on a schedule; change yours if you think it was exposed.';
    }

    /** Local common-password screen (lowercase comparison). */
    public static function isCommonPassword(string $password): bool
    {
        static $common = null;
        if ($common === null) {
            $common = array_flip([
                'password','password1','password123','123456','12345678','123456789','1234567890',
                'qwerty','qwerty123','letmein','welcome','welcome1','admin','administrator',
                'iloveyou','monkey','dragon','football','baseball','sunshine','master','shadow',
                'superman','batman','trustno1','starwars','whatever','freedom','hello123',
                'world123','computer','internet','samsung','killer','hunter','charlie','aa123456',
                'donald','password1234','qwertyuiop','1q2w3e4r','1qaz2wsx','zxcvbnm','abcd1234',
                'company123','changeme','changeme123','default','secret','secret123','login123',
                'passw0rd','p@ssw0rd','p@ssword','p@ssword1','Password1','Password123',
                'flooring','flooring123','jnsflooring','zenx123456','store12345','shop123456',
            ]);
        }
        if (isset($common[strtolower($password)]) || isset($common[$password])) return true;
        // Pattern screen so protection holds even if HIBP is unreachable:
        // dictionary word + trailing digits/symbols, repeats, sequences.
        if (preg_match('/^(password|qwerty|letmein|welcome|admin|changeme|secret|login|company|flooring|store|shop)[0-9!@#$%]*$/i', $password)) return true;
        if (preg_match('/^(.)\1{7,}$/', $password)) return true;
        if (preg_match('/^(0123456789|1234567890|abcdefghij|qwertyuiop)/i', $password)) return true;
        return false;
    }

    /**
     * Breached-password screen via HIBP k-anonymity. Returns true if
     * breached, false if clean, null if the check could not run
     * (network failure — caller falls back to the local list and
     * does not block the user from changing their password).
     */
    public static function isBreachedPassword(string $password): ?bool
    {
        $sha1 = strtoupper(sha1($password));
        $prefix = substr($sha1, 0, 5);
        $suffix = substr($sha1, 5);
        $url = 'https://api.pwnedpasswords.com/range/' . $prefix;
        $body = null;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 4,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_HTTPHEADER => ['Add-Padding: true', 'User-Agent: zenX-Melio-Payouts'],
            ]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($body === false || $code !== 200) $body = null;
        }
        if ($body === null) return null;
        foreach (preg_split('/\r?\n/', (string)$body) as $line) {
            $parts = explode(':', trim($line));
            if (count($parts) === 2 && strtoupper($parts[0]) === $suffix && (int)$parts[1] > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Validate a user-chosen new admin password. Returns error string
     * or '' when acceptable. $currentHash (optional) rejects reuse of
     * the current password. No character-class requirements.
     */
    public static function validateNewPassword(string $password, string $confirm, string $currentHash = ''): string
    {
        if ($password === '') return 'Type your new password yourself — it is never prefilled for you.';
        if ($password !== $confirm) return 'The new password and confirmation do not match.';
        if ((function_exists('mb_strlen') ? mb_strlen($password) : strlen($password)) < self::MIN_PASSWORD_LENGTH) {
            return 'Password must be at least ' . self::MIN_PASSWORD_LENGTH . ' characters. '
                . 'A passphrase of a few words works — no symbols or numbers are required.';
        }
        if (self::isCommonPassword($password)) {
            return 'That is a common password. Pick something only you would choose.';
        }
        if ($currentHash !== '' && function_exists('zen_validate_password')
            && zen_validate_password($password, $currentHash)) {
            return 'That is your current password. Choose a different one.';
        }
        if (self::isBreachedPassword($password) === true) {
            return 'That password appears in known data breaches. Choose a different one.';
        }
        return '';
    }

    /**
     * Set an admin password with the compliance rules above, bypassing
     * Zen Cart core's forced letter+number composition rule (which has
     * no plugin hook). Rotates password history like core, stamps the
     * change date, clears lockout. Returns error string or ''.
     */
    public static function resetAdminPassword(int $adminId, string $password, string $confirm): string
    {
        global $db;
        if ($adminId <= 0) return 'Unknown admin account.';
        $currentHash = '';
        try {
            $r = $db->Execute("SELECT admin_pass FROM " . TABLE_ADMIN
                . " WHERE admin_id = " . $adminId . " LIMIT 1");
            if (!$r->EOF) $currentHash = (string)$r->fields['admin_pass'];
        } catch (Throwable $e) {
        }
        $err = self::validateNewPassword($password, $confirm, $currentHash);
        if ($err !== '') return $err;
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $sql = "UPDATE " . TABLE_ADMIN . " SET prev_pass3 = prev_pass2, prev_pass2 = prev_pass1,"
            . " prev_pass1 = admin_pass, admin_pass = :newpwd:, failed_logins = 0,"
            . " lockout_expires = 0, reset_token = '', pwd_last_change_date = now()"
            . " WHERE admin_id = :adminID:";
        $sql = $db->bindVars($sql, ':adminID:', $adminId, 'integer');
        $sql = $db->bindVars($sql, ':newpwd:', $hash, 'string');
        $db->Execute($sql, 1);
        if (function_exists('zen_record_admin_activity')) {
            zen_record_admin_activity('Account password change saved (zenX Melio security rules).', 'warning');
        }
        if (isset($_SESSION['admin_id']) && (int)$_SESSION['admin_id'] === $adminId
            && function_exists('zen_session_recreate')) {
            zen_session_recreate();
        }
        return '';
    }

    /** Create the login-guard table if missing (idempotent). */
    public static function ensureGuardTable(): void
    {
        global $db;
        try {
            $db->Execute("CREATE TABLE IF NOT EXISTS " . DB_PREFIX . "zenx_melio_login_guard ("
                . "ip_hash CHAR(64) NOT NULL, window_start INT NOT NULL DEFAULT 0,"
                . " attempts INT NOT NULL DEFAULT 0, PRIMARY KEY (ip_hash)) ENGINE=MyISAM");
        } catch (Throwable $e) {
        }
    }

    /**
     * Count a login POST from this IP; returns true when the rate
     * limit is exceeded and the attempt must be refused.
     */
    public static function loginRateExceeded(string $ip): bool
    {
        global $db;
        self::ensureGuardTable();
        $hash = hash('sha256', $ip);
        $now = time();
        try {
            $r = $db->Execute("SELECT window_start, attempts FROM " . DB_PREFIX
                . "zenx_melio_login_guard WHERE ip_hash = '" . $hash . "' LIMIT 1");
            if ($r->EOF || $now - (int)$r->fields['window_start'] >= self::LOGIN_RATE_WINDOW) {
                $db->Execute("REPLACE INTO " . DB_PREFIX . "zenx_melio_login_guard"
                    . " (ip_hash, window_start, attempts) VALUES ('" . $hash . "', " . $now . ", 1)");
                return false;
            }
            $attempts = (int)$r->fields['attempts'] + 1;
            $db->Execute("UPDATE " . DB_PREFIX . "zenx_melio_login_guard SET attempts = " . $attempts
                . " WHERE ip_hash = '" . $hash . "'");
            return $attempts > self::LOGIN_RATE_LIMIT;
        } catch (Throwable $e) {
            return false; // never lock everyone out on a guard-table fault
        }
    }

    /** Current admin's MFA state: 'totp' | 'email' | 'exempt' | 'none'. */
    public static function mfaState(int $adminId): string
    {
        global $db;
        try {
            $r = $db->Execute("SELECT mfa FROM " . TABLE_ADMIN
                . " WHERE admin_id = " . $adminId . " LIMIT 1");
            if ($r->EOF) return 'none';
            $data = json_decode((string)($r->fields['mfa'] ?? ''), true);
            if (!is_array($data)) return 'none';
            if (!empty($data['secret'])) return 'totp';
            if (!empty($data['via_email'])) return 'email';
            if (!empty($data['exempt'])) return 'exempt';
        } catch (Throwable $e) {
        }
        return 'none';
    }

    /** Strip email/exempt MFA so authenticator enrollment is forced. */
    public static function clearNonTotpMfa(int $adminId): void
    {
        global $db;
        try {
            $db->Execute("UPDATE " . TABLE_ADMIN . " SET mfa = NULL WHERE admin_id = " . $adminId);
            if (function_exists('zen_record_admin_activity')) {
                zen_record_admin_activity(
                    'zenX Melio security: email/exempt MFA removed for admin #' . $adminId
                    . '; authenticator-app enrollment required.', 'warning');
            }
        } catch (Throwable $e) {
        }
    }
}
