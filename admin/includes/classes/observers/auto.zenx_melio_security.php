<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Melio Payouts admin security observer (Melio UI requirements
 * 2.1-2.5 passwords/bot protection, 3.1-3.3 MFA).
 *
 * Runs on every admin page load (encapsulated-plugin observer, no core
 * files edited):
 *  - Login bot protection: honeypot field + form-timing check injected
 *    into the login form, plus a per-IP login-POST rate limit. No
 *    external captcha keys or third-party calls.
 *  - Password changes (My Account reset + expired-password reset on
 *    the login screen) use ZenxMelioSecurity rules: 12+ characters,
 *    no forced character classes, breached/common screening, rules
 *    shown on the form, new password always typed by the user.
 *  - MFA: when Zen Cart MFA is enabled for the store, every admin must
 *    be enrolled in authenticator-app (TOTP) MFA. Email codes and
 *    exemptions are stripped and enrollment is forced — no skip, no
 *    off switch, no exempt users. Zen Cart challenges at every login
 *    (stricter than 30-day/new-device re-challenge).
 *
 * @license GNU General Public License v2.0
 */
class zcObserverZenxMelioSecurity extends base
{
    private string $script = '';
    private string $cmd = '';

    public function __construct()
    {
        if (!defined('IS_ADMIN_FLAG') || !IS_ADMIN_FLAG) return;
        $this->script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
        $this->cmd = (string)($_GET['cmd'] ?? '');
        $root = dirname(__DIR__, 4);
        $secFile = $root . '/catalog/includes/classes/ZenxMelioSecurity.php';
        if (!class_exists('ZenxMelioSecurity') && is_file($secFile)) {
            require_once $secFile;
        }
        if (!class_exists('ZenxMelioSecurity')) return;
        $this->attach($this, ['NOTIFY_ADMIN_FOOTER_END']);
        try {
            $this->handle();
        } catch (Throwable $e) {
            // Security observer must never white-screen the admin.
        }
    }

    private function isPage(string $name): bool
    {
        return $this->script === $name . '.php' || $this->cmd === $name;
    }

    private function handle(): void
    {
        $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if ($this->isPage('users')
            && in_array((string)($_GET['action'] ?? $_POST['action'] ?? ''),
                ['exemptmfa', 'exemptmfa_confirm'], true)) {
            global $messageStack;
            if (isset($messageStack)) {
                $messageStack->add_session(
                    'MFA exemptions are not allowed: every admin must use an authenticator app.', 'error');
            }
            header('Location: users.php');
            exit;
        }
        if ($method === 'POST') {
            if ($this->isPage('login')) $this->handleLoginPost();
            if ($this->isPage('admin_account')) $this->handleAccountPasswordPost();
            if ($this->isPage('users')) $this->handleUsersPasswordPost();
            if ($this->isPage('mfa')) $this->handleMfaPost();
        }
        $this->enforceMfaEnrollment();
        if ($method === 'GET' && ($this->isPage('login') || $this->isPage('admin_account')
            || $this->isPage('users') || $this->isPage('mfa'))) {
            ob_start([$this, 'injectFormExtras']);
        }
    }

    /* ---------------- bot protection + login ---------------- */

    private function blockLogin(string $why, int $status = 403): void
    {
        if (function_exists('zen_record_admin_activity')) {
            zen_record_admin_activity('zenX Melio security: admin login blocked (' . $why . ').', 'warning');
        }
        http_response_code($status);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Login</title></head><body>'
            . '<p>That login attempt could not be accepted. '
            . 'Please go back, wait a moment, and try again.</p>'
            . '<p><a href="login.php">Back to admin login</a></p></body></html>';
        exit;
    }

    private function handleLoginPost(): void
    {
        $action = (string)($_POST['action'] ?? '');
        $isLogin = str_starts_with($action, 'do');
        $isReset = str_starts_with($action, 'rs');
        if (!$isLogin && !$isReset) return;
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if (ZenxMelioSecurity::loginRateExceeded($ip)) {
            $this->blockLogin('rate limit', 429);
        }
        if (!empty($_POST['zm_website_url'])) {
            $this->blockLogin('honeypot');
        }
        $form = $_SESSION['zm_login_form'] ?? null;
        if (is_array($form) && isset($_POST['zm_form_token'])
            && hash_equals((string)$form['token'], (string)$_POST['zm_form_token'])) {
            $age = time() - (int)$form['at'];
            if ($age < ZenxMelioSecurity::LOGIN_MIN_FORM_SECONDS) {
                $this->blockLogin('form submitted too fast');
            }
            unset($_SESSION['zm_login_form']);
        }
        if ($isReset) $this->handleExpiredPasswordReset();
    }

    /* ---------------- password changes ---------------- */

    private function handleExpiredPasswordReset(): void
    {
        global $db;
        $token = (string)($_SESSION['securityToken'] ?? '');
        if ($token === '' || !hash_equals($token, (string)($_POST['securityToken'] ?? ''))) return;
        $name = (string)($_POST['admin_name-' . $token] ?? '');
        $old = (string)($_POST['oldpwd-' . $token] ?? '');
        $new = (string)($_POST['newpwd-' . $token] ?? '');
        $conf = (string)($_POST['confpwd-' . $token] ?? '');
        if ($name === '' || $old === '') return; // core handles errors/lockout
        $r = $db->Execute("SELECT admin_id, admin_pass, lockout_expires FROM " . TABLE_ADMIN
            . " WHERE admin_name = '" . zen_db_input($name) . "' LIMIT 1");
        if ($r->EOF) return;
        if ((int)$r->fields['lockout_expires'] > time()) return;
        if (!function_exists('zen_validate_password')
            || !zen_validate_password($old, (string)$r->fields['admin_pass'])) {
            return; // wrong current password: core counts the failure
        }
        $err = ZenxMelioSecurity::resetAdminPassword((int)$r->fields['admin_id'], $new, $conf);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Password</title></head><body>';
        if ($err !== '') {
            echo '<p><strong>' . htmlspecialchars($err, ENT_QUOTES, 'UTF-8') . '</strong></p>'
                . '<p>' . htmlspecialchars(ZenxMelioSecurity::passwordRulesText(), ENT_QUOTES, 'UTF-8') . '</p>'
                . '<p><a href="login.php">Back to admin login to try again</a></p>';
        } else {
            echo '<p><strong>Password updated.</strong> Log in with your new password.</p>'
                . '<p><a href="login.php">Go to admin login</a></p>';
        }
        echo '</body></html>';
        exit;
    }

    private function handleAccountPasswordPost(): void
    {
        global $messageStack;
        if ((string)($_POST['action'] ?? '') !== 'reset') return;
        $token = (string)($_SESSION['securityToken'] ?? '');
        if ($token === '' || !hash_equals($token, (string)($_POST['securityToken'] ?? ''))) return;
        $adminId = (int)($_SESSION['admin_id'] ?? 0);
        if ($adminId <= 0) return;
        $err = ZenxMelioSecurity::resetAdminPassword(
            $adminId, (string)($_POST['password'] ?? ''), (string)($_POST['confirm'] ?? ''));
        if (isset($messageStack)) {
            $messageStack->add_session(
                $err !== '' ? $err : 'Password updated. ' . ZenxMelioSecurity::passwordRulesText(),
                $err !== '' ? 'error' : 'success');
        }
        $url = function_exists('zen_href_link')
            ? zen_href_link('admin_account', $err !== '' ? 'action=password' : '')
            : 'admin_account.php';
        header('Location: ' . $url);
        exit;
    }

    private function handleUsersPasswordPost(): void
    {
        global $messageStack;
        $action = (string)($_POST['action'] ?? '');
        if (!in_array($action, ['insert', 'reset'], true)) return;
        $token = (string)($_SESSION['securityToken'] ?? '');
        if ($token === '' || !hash_equals($token, (string)($_POST['securityToken'] ?? ''))) return;
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['confirm'] ?? '');
        if ($action === 'reset') {
            $err = ZenxMelioSecurity::resetAdminPassword((int)($_POST['user'] ?? 0), $password, $confirm);
            if (isset($messageStack)) {
                $messageStack->add_session($err !== '' ? $err : 'Password updated.',
                    $err !== '' ? 'error' : 'success');
            }
            header('Location: users.php');
            exit;
        }
        // insert: validate with compliance rules (incl. breached screen,
        // which core zen_check_for_password_problems lacks), then let
        // core create the user with a temporary core-compliant password
        // and swap in the chosen password's hash at footer time. This
        // removes core's forced letter+number rule for new admins too.
        $err = ZenxMelioSecurity::validateNewPassword($password, $confirm);
        if ($err !== '') {
            if (isset($messageStack)) $messageStack->add_session($err, 'error');
            header('Location: users.php?action=add');
            exit;
        }
        $_SESSION['zm_new_admin'] = [
            'name' => (string)($_POST['name'] ?? ''),
            'hash' => password_hash($password, PASSWORD_DEFAULT),
        ];
        $temp = 'Zm' . bin2hex(random_bytes(9)) . '9';
        $_POST['password'] = $temp;
        $_POST['confirm'] = $temp;
    }

    /* ---------------- MFA ---------------- */

    private function handleMfaPost(): void
    {
        if ((string)($_POST['selected'] ?? '') === 'email') {
            $_SESSION['zm_mfa_msg'] = 'Email codes are not accepted. '
                . 'Set up an authenticator app (TOTP) to continue.';
            header('Location: mfa.php?action=setup');
            exit;
        }
    }

    private function enforceMfaEnrollment(): void
    {
        if (!defined('MFA_ENABLED') || MFA_ENABLED !== 'True') return;
        $adminId = (int)($_SESSION['admin_id'] ?? 0);
        if ($adminId <= 0) return;
        foreach (['mfa', 'logoff', 'login', 'keepalive', 'ajax', 'password_forgotten'] as $exemptPage) {
            if ($this->isPage($exemptPage)) return;
        }
        $state = ZenxMelioSecurity::mfaState($adminId);
        if ($state === 'totp') return;
        if ($state === 'email' || $state === 'exempt') {
            ZenxMelioSecurity::clearNonTotpMfa($adminId);
        }
        $_SESSION['mfa']['setup_required'] = true;
        header('Location: mfa.php?action=setup');
        exit;
    }

    /* ---------------- form injection ---------------- */

    public function injectFormExtras(string $html): string
    {
        try {
            if ($this->isPage('login')) {
                $token = bin2hex(random_bytes(16));
                $_SESSION['zm_login_form'] = ['token' => $token, 'at' => time()];
                $extra = '<div aria-hidden="true" style="position:absolute;left:-9999px;top:-9999px;height:1px;overflow:hidden">'
                    . '<label>Website<input type="text" name="zm_website_url" value="" tabindex="-1" autocomplete="off"></label></div>'
                    . '<input type="hidden" name="zm_form_token" value="' . $token . '">';
                if (str_contains($html, 'newpwd-')) {
                    $extra .= '<p class="zm-password-rules" style="margin:10px 0">'
                        . htmlspecialchars(ZenxMelioSecurity::passwordRulesText(), ENT_QUOTES, 'UTF-8')
                        . '</p>';
                }
                $pos = strrpos($html, '</form>');
                if ($pos !== false) $html = substr_replace($html, $extra, $pos, 0);
            } elseif ($this->isPage('admin_account') || $this->isPage('users')) {
                $extra = '<p class="zm-password-rules" style="margin:10px 0"><strong>'
                    . htmlspecialchars(ZenxMelioSecurity::passwordRulesText(), ENT_QUOTES, 'UTF-8')
                    . '</strong></p>'
                    . '<script>document.querySelectorAll(\'input[name="password"],input[name="confirm"]\')'
                    . '.forEach(function(i){i.value="";i.setAttribute("autocomplete","new-password");});</script>';
                $pos = strrpos($html, '</form>');
                if ($pos !== false) $html = substr_replace($html, $extra, $pos, 0);
            } elseif ($this->isPage('mfa')) {
                // Remove external QR-code fallback: core falls back to
                // api.qrserver.com/qrickit with the TOTP secret in the
                // image URL. Manual secret entry (shown on the page)
                // or a locally-rendered QR only.
                $html = preg_replace('/<img[^>]+src="https?:\/\/(api\.qrserver\.com|qrickit\.com)[^"]*"[^>]*>/i',
                    '<p><strong>QR image hidden for security</strong> (it would send your secret to a third-party QR service). '
                    . 'In your authenticator app choose &quot;Enter a setup key&quot; and type the secret shown below.</p>',
                    $html) ?? $html;
                // Authenticator app only: remove the email-code choice.
                $html = preg_replace('/<option[^>]*value="email"[^>]*>.*?<\/option>/s', '', $html) ?? $html;
                $msg = (string)($_SESSION['zm_mfa_msg'] ?? '');
                unset($_SESSION['zm_mfa_msg']);
                $notice = '<p class="zm-mfa-notice" style="margin:10px 0"><strong>'
                    . htmlspecialchars($msg !== '' ? $msg
                        : 'Authenticator-app MFA is required for every admin. There is no skip or email option.',
                        ENT_QUOTES, 'UTF-8')
                    . '</strong></p>';
                $pos = stripos($html, '</h2>');
                if ($pos !== false) $html = substr_replace($html, $notice, $pos + 5, 0);
            }
        } catch (Throwable $e) {
        }
        return $html;
    }

    public function updateNotifyAdminFooterEnd(&$callingClass, $notifier): void
    {
        if (!empty($_SESSION['zm_new_admin']['name']) && !empty($_SESSION['zm_new_admin']['hash'])) {
            global $db;
            try {
                $db->Execute("UPDATE " . TABLE_ADMIN . " SET admin_pass = '"
                    . zen_db_input((string)$_SESSION['zm_new_admin']['hash'])
                    . "' WHERE admin_name = '"
                    . zen_db_input((string)$_SESSION['zm_new_admin']['name']) . "'");
            } catch (Throwable $e) {
            }
            unset($_SESSION['zm_new_admin']);
        }
        // Pre-flip enrollment warning on the Melio + My Account screens.
        if (defined('MFA_ENABLED') && MFA_ENABLED === 'True') return;
        if (!$this->isPage('zenx_melio') && !$this->isPage('admin_account')) return;
        if (empty($_SESSION['admin_id'])) return;
        echo '<div style="background:#fff4e5;color:#7a2e0e;border:1px solid #f0c36d;'
            . 'border-radius:10px;padding:11px 14px;margin:14px 22px;font-weight:600">'
            . 'MFA is not yet switched on for this store. Every admin must enroll an '
            . 'authenticator app before it is flipped on — see zenX Melio Payouts &gt; '
            . 'Settings &gt; Admin security (MFA) for the exact enrollment steps. '
            . 'Do not flip it on until Jimmie and Gina have each enrolled and tested.</div>';
    }
}
