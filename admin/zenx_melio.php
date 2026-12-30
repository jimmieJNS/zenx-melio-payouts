<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/**
 * Tools > zenX Melio Payouts: pay Zen Books vendor bills through the
 * Melio B2B Payouts API (platform account: entity onboarding, Sonar
 * fraud sessions, accounts, payments).
 *
 * Sandbox sending works with a sandbox key; production is blocked
 * until a live key is saved and Allow live payments is ticked.
 * Instant/fast delivery is OFF by default (Settings) and enforced
 * server-side. Sonar tokens are minted in the browser in the same
 * click and forwarded once — never stored or logged. API key /
 * webhook secret are entered in Settings, never shown back.
 *
 * @license GNU General Public License v2.0
 */
require 'includes/application_top.php';
global $db, $messageStack;
require_once dirname(__DIR__) . '/catalog/includes/classes/ZenxMelioManager.php';
require_once dirname(__DIR__) . '/catalog/includes/classes/ZenxMelioClient.php';
ZenxMelioManager::ensureSchema();

function zm_e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function zm_money($cents) { return '$' . number_format(((int)$cents) / 100, 2); }
function zm_cents($v) { return (int)round(((float)str_replace([',', '$', ' '], '', (string)$v)) * 100); }

$adminName = 'admin';
$aid = (int)($_SESSION['admin_id'] ?? 0);
if ($aid > 0) {
    $r = $db->Execute("SELECT admin_name FROM " . TABLE_ADMIN . " WHERE admin_id = " . $aid . " LIMIT 1");
    if (!$r->EOF) $adminName = (string)$r->fields['admin_name'];
}
$tab = (string)($_GET['tab'] ?? 'dashboard');
if (!in_array($tab, ['dashboard', 'onboarding', 'queue', 'vendors', 'payments', 'settings', 'audit', 'help', 'hosted'], true)) {
    $tab = 'dashboard';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['securityToken'])
        || !hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)$_POST['securityToken'])) {
        $messageStack->add_session('Security token mismatch. Please try again.', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=' . $tab));
    }
    $action = (string)($_POST['zm_action'] ?? '');
    if ($action === 'save_settings') {
        $in = [];
        foreach (array_keys(ZenxMelioManager::defaults()) as $k) {
            if (in_array($k, ['enabled', 'allow_live_payments', 'require_approval', 'allow_instant_delivery'], true)) {
                $in[$k] = !empty($_POST[$k]) ? '1' : '0';
            } elseif (isset($_POST[$k])) {
                $in[$k] = (string)$_POST[$k];
            }
        }
        if (isset($_POST['max_payment_dollars'])) {
            $in['max_payment_cents'] = (string)(int)round(((float)str_replace([',', '$'], '', (string)$_POST['max_payment_dollars'])) * 100);
        }
        foreach (ZenxMelioManager::secretKeys() as $k) {
            if (!empty($_POST['clear_' . $k])) $in['clear_' . $k] = '1';
        }
        ZenxMelioManager::saveSettings($in, $adminName);
        $messageStack->add_session('Melio settings saved. Secrets are never shown back.', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=settings'));
    }
    if ($action === 'test_connection') {
        $client = new ZenxMelioClient(ZenxMelioManager::settings());
        [$ok, $msg] = $client->testConnection();
        ZenxMelioManager::saveSettings([
            'last_test_at' => date('Y-m-d H:i:s'),
            'last_test_result' => ($ok ? 'OK: ' : 'Failed: ') . $msg,
        ], $adminName);
        ZenxMelioManager::audit($adminName, 'test_connection', 0, $ok ? 'OK (read-only)' : 'Failed');
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=settings'));
    }
    if ($action === 'create_draft') {
        [$id, $err] = ZenxMelioManager::createDraftFromBill(
            (int)($_POST['bill_id'] ?? 0), (string)($_POST['rail'] ?? 'counterparty-choice'), $adminName,
            zm_cents($_POST['amount_dollars'] ?? 0));
        $messageStack->add_session($err !== '' ? $err
            : 'Draft #' . $id . ' saved & paused. Approve it, then send from Payments.',
            $err !== '' ? 'error' : 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=' . ($err !== '' ? 'queue' : 'payments')));
    }
    if ($action === 'payment_status') {
        $err = ZenxMelioManager::setPaymentStatus(
            (int)($_POST['payment_id'] ?? 0), (string)($_POST['status'] ?? ''), $adminName);
        $messageStack->add_session($err !== '' ? $err : 'Draft updated.',
            $err !== '' ? 'error' : 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'));
    }
    if ($action === 'update_amount') {
        $err = ZenxMelioManager::updateDraftAmount(
            (int)($_POST['payment_id'] ?? 0), zm_cents($_POST['amount_dollars'] ?? 0), $adminName);
        $messageStack->add_session($err !== '' ? $err
            : 'Amount updated. Approve it (again) before sending.',
            $err !== '' ? 'error' : 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'));
    }
    if ($action === 'send_payment') {
        [$ok, $msg] = ZenxMelioManager::sendPayment((int)($_POST['payment_id'] ?? 0), $_POST, $adminName);
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'));
    }
    if ($action === 'sync_accounts') {
        [$ok, $msg] = ZenxMelioManager::syncAccounts($adminName);
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=' . (in_array(($_POST['return_tab'] ?? 'settings'), ['payments', 'vendors'], true) ? $_POST['return_tab'] : 'settings')));
    }
    if ($action === 'account_link') {
        $client = new ZenxMelioClient(ZenxMelioManager::settings());
        [$ok, $msg, $data] = $client->createAccountLink((string)($_POST['link_type'] ?? 'plaid'),
            (string)($_POST['sonar_token'] ?? ''));
        $url = (string)($data['data']['url'] ?? $data['url'] ?? '');
        if ($ok && $url !== '') {
            ZenxMelioManager::audit($adminName, 'account_link_created', 0, 'Melio hosted pay-from account link opened in framed Melio tab (URL not logged).');
            $_SESSION['zm_hosted'] = ['url' => $url, 'title' => 'Add pay-from account in Melio', 'at' => time()];
            zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=hosted'));
        }
        $messageStack->add_session('Could not create Melio account link: ' . $msg, 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=settings'));
    }
    if ($action === 'sync_vendors') {
        [$ok, $msg] = ZenxMelioManager::syncVendors($adminName, !empty($_POST['create_missing']), ZenxMelioManager::sonarTokens($_POST));
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=vendors'));
    }
    if ($action === 'create_vendor_payee') {
        [$ok, $msg] = ZenxMelioManager::createVendorPayee((int)($_POST['vendor_id'] ?? 0), $adminName, (string)($_POST['sonar_token'] ?? ''));
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=vendors'));
    }
    if ($action === 'save_vendor_contact') {
        $err = ZenxMelioManager::updateVendorContact((int)($_POST['vendor_id'] ?? 0), $_POST, $adminName);
        $messageStack->add_session($err !== '' ? $err
            : 'Vendor email/address saved to Zen Books — it will prefill on Melio payments.',
            $err !== '' ? 'error' : 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=vendors'));
    }
    if ($action === 'archive_vendor' || $action === 'reactivate_vendor') {
        [$ok, $msg] = ZenxMelioManager::setVendorArchived((int)($_POST['vendor_id'] ?? 0),
            $action === 'archive_vendor', $adminName);
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=vendors'));
    }
    if ($action === 'refresh_payment') {
        [$ok, $msg] = ZenxMelioManager::refreshPayment((int)($_POST['payment_id'] ?? 0), $adminName);
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'));
    }
    if ($action === 'cancel_sent') {
        [$ok, $msg] = ZenxMelioManager::cancelSentPayment((int)($_POST['payment_id'] ?? 0), $adminName);
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'));
    }
    if ($action === 'create_entity') {
        [$ok, $msg] = ZenxMelioManager::createEntity($_POST, $adminName);
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=onboarding'));
    }
    if ($action === 'check_limitations') {
        [$ok, $msg, $rows] = ZenxMelioManager::limitationsSummary();
        $_SESSION['zm_limitations'] = ['ok' => $ok, 'msg' => $msg, 'rows' => $rows, 'at' => date('Y-m-d H:i:s')];
        [$eok, $emsg, $erows] = ZenxMelioManager::entitiesSummary();
        $_SESSION['zm_entities'] = ['ok' => $eok, 'msg' => $emsg, 'rows' => $erows];
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=onboarding'));
    }
    if ($action === 'verify_account') {
        $client = new ZenxMelioClient(ZenxMelioManager::settings());
        [$ok, $msg, $data] = $client->verifyAccountLink((string)($_POST['account_id'] ?? ''),
            (string)($_POST['sonar_token'] ?? ''));
        $url = (string)($data['data']['url'] ?? $data['url'] ?? '');
        if ($ok && $url !== '') {
            ZenxMelioManager::audit($adminName, 'account_verify_link_created', 0,
                'Melio hosted pay-from verification link opened in framed Melio tab (URL not logged).');
            $_SESSION['zm_hosted'] = ['url' => $url, 'title' => 'Verify pay-from account in Melio', 'at' => time()];
            zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=hosted'));
        }
        $messageStack->add_session('Could not create Melio verification link: ' . $msg, 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'));
    }
    if ($action === 'replace_vendor_ach') {
        [$ok, $msg] = ZenxMelioManager::replaceVendorAch((int)($_POST['vendor_id'] ?? 0), $_POST, $adminName);
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=vendors'));
    }
    if ($action === 'forget_vendor_account') {
        [$ok, $msg] = ZenxMelioManager::forgetVendorAccount((int)($_POST['vendor_id'] ?? 0), $adminName);
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=vendors'));
    }
    if ($action === 'preview_payment') {
        $pid = (int)($_POST['payment_id'] ?? 0);
        [$ok, $msg, $preview] = ZenxMelioManager::paymentPreview($pid, $_POST);
        $_SESSION['zm_preview'] = ['payment_id' => $pid, 'ok' => $ok, 'msg' => $msg, 'preview' => $preview];
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'));
    }
}

$s = ZenxMelioManager::settings();
$pub = ZenxMelioManager::publicSettings($s);
$counts = ZenxMelioManager::counts();
$zenBooksInstalled = ZenxMelioManager::zenBooksInstalled();
$token = htmlspecialchars((string)($_SESSION['securityToken'] ?? ''), ENT_QUOTES, 'UTF-8');
$webhookUrl = (defined('HTTPS_SERVER') ? HTTPS_SERVER : '') . (defined('DIR_WS_CATALOG') ? DIR_WS_CATALOG : '/')
    . 'index.php?main_page=zenx_melio_webhook';
$zmClient = new ZenxMelioClient($s);
$zmSonarScript = $zmClient->sonarScriptUrl();
$zmPublishableKey = $zmClient->publishableKey();
$zmEntityId = $zmClient->entityId();
$zmInstantOn = ($pub['allow_instant_delivery'] ?? '0') === '1';
?>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.zenx-melio{--zm-card:#fff;--zm-text:#1c2733;--zm-muted:#5b6b7d;--zm-border:#dbe3ec;
 --zm-soft:#f4f6f9;--zm-input:#fff;--zm-accent:#027a48;--zm-accent-text:#027a48;
 --zm-link:#175cd3;--zm-note:#fff4e5;--zm-note-text:#7a2e0e;--zm-note-border:#f0c36d;
 max-width:1400px;padding:18px 22px 90px;color:var(--zm-text)}
body.zenx-admin-skin.zenx-dark .zenx-melio,body.zenx-dark .zenx-melio,
[data-bs-theme="dark"] .zenx-melio,body.dark .zenx-melio{
 --zm-card:#1e242e;--zm-text:#e8edf3;--zm-muted:#9aa7b5;--zm-border:#39424f;
 --zm-soft:#161b22;--zm-input:#161b22;--zm-accent-text:#5fd3a5;--zm-link:#8fc1f0;
 --zm-note:#3a2f14;--zm-note-text:#fcd34d;--zm-note-border:#8a6d1f}
.zenx-melio *{box-sizing:border-box}
.zenx-melio h1{font-weight:700;margin:0;color:var(--zm-text)}
.zenx-melio .zm-head{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap}
.zenx-melio .zm-back{margin-left:auto;white-space:nowrap}
.zenx-melio h2,.zenx-melio h3{color:var(--zm-text)}
.zenx-melio a{color:var(--zm-link)}
.zenx-melio .zm-ver{display:inline-block;vertical-align:4px;margin-left:10px;padding:2px 11px;
 border-radius:999px;background:#e8eef5;color:#1b3a5c;font-size:13px;font-weight:700}
body.zenx-dark .zenx-melio .zm-ver,[data-bs-theme="dark"] .zenx-melio .zm-ver{background:#2c3846;color:#c7d5e4}
.zenx-melio .zm-sub{color:var(--zm-muted);margin:6px 0 12px;max-width:1020px}
.zenx-melio .zm-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin:14px 0 4px}
.zenx-melio .zm-stat{display:block;background:var(--zm-card);border:1px solid var(--zm-border);
 border-top:4px solid #667085;border-radius:12px;padding:12px 16px;text-decoration:none;color:var(--zm-text)}
.zenx-melio .zm-stat .n{display:block;font-size:30px;font-weight:800;line-height:1.1}
.zenx-melio .zm-stat .l{display:block;color:var(--zm-muted);font-weight:700;font-size:13px;text-transform:uppercase;letter-spacing:.04em}
.zenx-melio .zm-tabs{display:flex;flex-wrap:wrap;gap:8px;margin:14px 0;position:sticky;top:0;z-index:30;
 padding:10px 0;background:var(--zm-soft)}
.zenx-melio .zm-tabs a{padding:11px 24px;font-size:16px;font-weight:700;border-radius:999px;
 border:2px solid var(--zm-accent-text);color:var(--zm-accent-text);background:var(--zm-card);text-decoration:none}
.zenx-melio .zm-tabs a.active{background:var(--zm-accent);border-color:var(--zm-accent);color:#fff}
.zenx-melio .zm-card{background:var(--zm-card);border:1px solid var(--zm-border);border-radius:12px;
 padding:16px 18px;margin:14px 0;color:var(--zm-text);box-shadow:0 1px 4px rgba(0,0,0,.06)}
.zenx-melio .zm-card h2{margin-top:0}
.zenx-melio .zm-note{background:var(--zm-note);color:var(--zm-note-text);border:1px solid var(--zm-note-border);
 border-radius:10px;padding:11px 14px;margin:12px 0;font-weight:600}
.zenx-melio .zm-table-wrap{overflow-x:auto}
.zenx-melio table{width:100%;border-collapse:collapse;min-width:760px}
.zenx-melio th,.zenx-melio td{padding:9px 8px;border-bottom:1px solid var(--zm-border);
 text-align:left;vertical-align:top;color:var(--zm-text)}
.zenx-melio th{color:var(--zm-muted);font-size:13px;text-transform:uppercase;letter-spacing:.03em}
.zenx-melio .badge{display:inline-block;padding:2px 11px;border-radius:999px;font-weight:700;color:#fff;white-space:nowrap;background:#667085}
.zenx-melio .b-approved{background:#175cd3}.zenx-melio .b-paid{background:#027a48}
.zenx-melio .b-failed,.zenx-melio .b-cancelled{background:#b42318}
.zenx-melio input[type="text"],.zenx-melio input[type="number"],.zenx-melio input[type="password"],
.zenx-melio select,.zenx-melio textarea{padding:8px 10px;border-radius:8px;
 border:1px solid var(--zm-border);background:var(--zm-input);color:var(--zm-text);max-width:100%}
.zenx-melio input[type="checkbox"]{width:18px;height:18px;vertical-align:-3px;cursor:pointer}
.zenx-melio button,.zenx-melio .zm-btn{padding:9px 18px;border-radius:999px;border:0;font-weight:700;cursor:pointer;
 background:#2b6cb0;color:#fff;margin:2px 0;display:inline-block;text-decoration:none;font-size:14px}
.zenx-melio button.good,.zenx-melio .zm-btn.good{background:#027a48}
.zenx-melio button.danger{background:#b42318}.zenx-melio button.grey{background:#667085}
.zenx-melio button[disabled]{opacity:.45;cursor:not-allowed}
.zenx-melio label{display:block;font-weight:600;margin:10px 0 3px;color:var(--zm-text)}
.zenx-melio label.zm-check{cursor:pointer;margin:8px 0}
.zenx-melio .hint{color:var(--zm-muted);font-size:13px}
.zenx-melio .zm-empty{color:var(--zm-muted);padding:14px 8px;font-weight:600}
.zenx-melio .zm-set-row{display:grid;grid-template-columns:minmax(220px,360px) 1fr;gap:8px 22px;
 padding:11px 0;border-bottom:1px solid var(--zm-border);align-items:start}
.zenx-melio .zm-set-row:last-child{border-bottom:0}
.zenx-melio .zm-set-label label{margin:6px 0 2px}
.zenx-melio .zm-set-label .help{display:block;color:var(--zm-muted);font-size:13px;font-weight:400}
.zenx-melio .zm-set-field input[type="text"],.zenx-melio .zm-set-field input[type="password"]{width:100%;max-width:560px}
.zenx-melio .zm-savebar{position:sticky;bottom:0;z-index:20;display:flex;gap:14px;align-items:center;
 justify-content:space-between;flex-wrap:wrap;background:var(--zm-card);
 border-top:2px solid var(--zm-border);padding:12px 4px;margin-top:14px}
@media (max-width:760px){
 .zenx-melio{padding:12px 10px 70px}
 .zenx-melio .zm-tabs a{padding:9px 15px;font-size:15px}
 .zenx-melio .zm-set-row{grid-template-columns:1fr;gap:2px}
}
@media print{.zenx-melio .zm-tabs,.zenx-melio button{display:none!important}}
.zenx-melio .zm-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:6px 18px}
.zenx-melio .zm-disclosure{border:1px solid var(--zm-border);border-radius:10px;padding:11px 14px;margin:12px 0;background:var(--zm-soft)}
/* v1.3.8 compact onboarding: whole form + terms + CTA in one screenshot */
.zenx-melio .zm-compact{padding:10px 14px;margin:8px 0}
.zenx-melio .zm-compact h2{font-size:19px;margin:0 0 4px}
.zenx-melio .zm-compact h3{font-size:15px;margin:8px 0 2px}
.zenx-melio .zm-compact label{margin:4px 0 1px;font-size:13px}
.zenx-melio .zm-compact input[type="text"],.zenx-melio .zm-compact input[type="password"],
.zenx-melio .zm-compact select{padding:4px 8px;width:100%}
.zenx-melio .zm-compact .zm-grid{grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:2px 14px}
.zenx-melio .zm-compact p{margin:4px 0}
.zenx-melio .zm-cta-bar{position:sticky;bottom:0;z-index:20;background:var(--zm-card);
 border-top:2px solid var(--zm-border);padding:8px 4px;margin-top:8px}
.zenx-melio .zm-cta-bar .zm-disclosure{margin:0 0 6px;padding:7px 11px}
.zenx-melio details.zm-collapse{margin:6px 0}
.zenx-melio details.zm-collapse>summary{cursor:pointer;font-weight:700}
.zenx-melio .zm-fee-lines{font-size:16px;line-height:1.5}
.zenx-melio .zm-fee-lines .zm-total-line{font-weight:800;border-top:1px solid var(--zm-border);padding-top:3px}
.zenx-melio .zm-hosted-frame{width:100%;height:72vh;border:1px solid var(--zm-border);border-radius:10px;background:#fff}
</style>
<?php if ($zmPublishableKey !== '') { ?>
<script src="<?php echo zm_e($zmSonarScript); ?>" async></script>
<script>
window.ZM_SONAR = <?php echo json_encode([
    'publishableKey' => $zmPublishableKey,
    'businessEntityId' => strpos($zmEntityId, 'ent_') === 0 ? $zmEntityId : '',
    'environment' => $pub['environment'],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('form.zm-sonar-form').forEach(function (form) {
    form.addEventListener('submit', function (ev) {
      if (form.dataset.zmSonarDone === '1') return;
      var cm = form.querySelector('input[name="create_missing"]');
      if (cm && !cm.checked) return; // sync-only: read-only, no Sonar write
      ev.preventDefault();
      var btn = form.querySelector('button[type="submit"],input[type="submit"]');
      var orig = btn ? btn.textContent : '';
      if (btn) { btn.disabled = true; btn.textContent = 'Minting Sonar session…'; }
      function fail(msg) {
        if (btn) { btn.disabled = false; btn.textContent = orig; }
        alert('Sonar session could not be minted, so nothing was sent to Melio. ' + msg
          + ' Check the publishable key in Settings, then click again.');
      }
      var sdkWait = 0;
      function sdkReady() {
        if (window.MelioSonar && typeof window.MelioSonar.createSession === 'function') return true;
        if (++sdkWait > 50) { fail('The Melio Sonar SDK did not load.'); return false; }
        setTimeout(function () { if (sdkReady()) mintNext(); }, 100);
        return false;
      }
      var opts = {};
      // Entity creation: the new business has no ID yet. Passing the
      // CURRENT (old) entity ID ties the Sonar session to that old
      // business, so Melio's go-live check sees no session for the
      // latest onboarded business. Mint with no businessEntityId;
      // the token on POST /entities links it to the new entity.
      if (form.dataset.sonarEntity !== 'none' && window.ZM_SONAR.businessEntityId) opts.businessEntityId = window.ZM_SONAR.businessEntityId;
      // Sonar tokens are SINGLE-USE at Melio: mint one fresh token per
      // Melio write this form can make (data-sonar-count, default 1;
      // send = payee + payment = 2, vendor sync-create = up to 10).
      var count = parseInt(form.dataset.sonarCount || '1', 10);
      if (!(count >= 1)) count = 1;
      if (count > 10) count = 10;
      if (btn) btn.textContent = count > 1 ? 'Minting ' + count + ' Sonar sessions…' : 'Minting Sonar session…';
      var tokens = [];
      function mintNext() {
        if (tokens.length >= count) {
          var field = form.querySelector('input[name="sonar_token"]');
          if (!field) {
            field = document.createElement('input');
            field.type = 'hidden'; field.name = 'sonar_token';
            form.appendChild(field);
          }
          field.value = tokens[0];
          tokens.slice(1).forEach(function (tok) {
            var extra = document.createElement('input');
            extra.type = 'hidden'; extra.name = 'sonar_tokens[]'; extra.value = tok;
            form.appendChild(extra);
          });
          form.dataset.zmSonarDone = '1';
          if (btn) { btn.disabled = false; btn.textContent = orig; }
          form.submit();
          return;
        }
        Promise.resolve(window.MelioSonar.createSession(window.ZM_SONAR.publishableKey, opts))
          .then(function (session) {
            var token = session && (session.token || session.sessionToken || '');
            if (!token) { fail('Melio returned no session token.'); return; }
            if (tokens.indexOf(token) === -1) tokens.push(token);
            mintNext();
          })
          .catch(function (err) { fail(err && err.message ? err.message : ''); });
      }
      if (sdkReady()) mintNext();
    });
  });
});
</script>
<?php } ?>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="zenx-melio">
<div class="zm-head"><h1>zenX Melio Payouts<span class="zm-ver"><?php echo ZenxMelioManager::VERSION; ?></span></h1>
<?php if ($zenBooksInstalled) { ?><a class="zm-btn zm-back" href="<?php echo zen_href_link('zenx_checks', 'view=dashboard'); ?>">&larr; Zen Books</a><?php } ?></div>
<p class="zm-sub">Pay Zen Books vendor bills through the <strong>Melio B2B Payouts API</strong>.
Sandbox sending works with a sandbox key. <strong>Production is blocked</strong> until a Melio live key is saved, tested, and Allow live payments is ticked.</p>
<div class="zm-note">Status: <?php echo $pub['enabled'] === '1' ? 'ON' : 'OFF'; ?> ·
Environment: <?php echo zm_e($pub['environment']); ?> ·
API key: <?php echo $pub['api_key_set'] === '1' ? 'saved (hidden)' : 'not added yet'; ?> ·
Webhook secret: <?php echo $pub['webhook_secret_set'] === '1' ? 'saved (hidden)' : 'not added yet'; ?> ·
Live payments: <strong><?php echo ($pub['environment'] === 'production' && $pub['allow_live_payments'] === '1') ? 'allowed (production)' : 'blocked until production key + allow-live'; ?></strong> ·
Sonar: <?php echo $zmPublishableKey !== '' ? 'publishable key saved' : '<strong>publishable key missing</strong>'; ?> ·
Instant delivery: <strong><?php echo $zmInstantOn ? 'ON' : 'OFF (standard only)'; ?></strong></div>
<div class="zm-stats">
<a class="zm-stat" href="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=queue'); ?>"><span class="n"><?php echo (int)$counts['open_bills']; ?></span><span class="l">Open Zen Books bills</span></a>
<a class="zm-stat" href="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'); ?>"><span class="n"><?php echo (int)$counts['draft']; ?></span><span class="l">Local drafts</span></a>
<a class="zm-stat" href="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'); ?>"><span class="n"><?php echo (int)$counts['approved']; ?></span><span class="l">Approved (not sent)</span></a>
<a class="zm-stat" href="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'); ?>"><span class="n"><?php echo (int)$counts['paid']; ?></span><span class="l">Paid via Melio</span></a>
</div>
<nav class="zm-tabs">
<?php foreach (['dashboard' => 'Dashboard', 'onboarding' => 'Onboarding', 'queue' => 'Bill Queue (' . (int)$counts['open_bills'] . ')',
    'vendors' => 'Vendors', 'payments' => 'Payments', 'settings' => 'Settings',
    'audit' => 'Audit Log', 'help' => 'Help'] as $k => $label) { ?>
<a class="<?php echo $tab === $k ? 'active' : ''; ?>" href="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=' . $k); ?>"><?php echo zm_e($label); ?></a>
<?php } ?>
</nav>

<?php if ($tab === 'dashboard') { ?>
<div class="zm-card"><h2>How this works</h2>
<ol>
<li><a href="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=settings'); ?>">Settings</a>: API key + Sonar publishable key + Entity ID, Enabled, Test connection (read-only).</li>
<li><a href="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=onboarding'); ?>">Onboarding</a>: create the business entity through this app (terms accepted on that screen), then Check limitations/entities to confirm eligibility.</li>
<li>Payments tab: <strong>Add pay-from bank in Melio</strong> (Plaid/card hosted page), verify it if Melio asks, then Sync accounts. Unverified pay-from accounts cannot send.</li>
<li><a href="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=vendors'); ?>">Vendors</a>: vendor-chooses by email, or save a vendor's ACH — Melio holds the numbers, we keep only the Melio account reference + last4, and the next payment reuses it automatically.</li>
<li>Bill Queue → approve → preview fee + ETA → send. Delivery is <strong>standard only</strong> while Allow instant delivery is OFF (instant costs the payer extra). Production posts Zen Books; sandbox only simulates.</li>
</ol>
<p class="hint">Sandbox sends move no real money. Production stays blocked until Melio issues a live key and Allow live payments is ticked. Every entity/account/payment write mints a fresh Sonar session in the same click.</p>
<?php if (($pub['last_test_at'] ?? '') !== '') { ?>
<p><strong>Last connection test:</strong> <?php echo zm_e($pub['last_test_at']); ?> —
<?php echo zm_e($pub['last_test_result']); ?></p>
<?php } ?>
</div>
<?php } ?>

<?php if ($tab === 'onboarding') {
$zmLim = $_SESSION['zm_limitations'] ?? null;
$zmEnt = $_SESSION['zm_entities'] ?? null; ?>
<div class="zm-card zm-compact"><h2>Melio entity onboarding (<?php echo zm_e($pub['environment']); ?>)</h2>
<p class="hint">Platform account: create the business entity through this app. The person accepting
Melio's terms must be present and tick the box below — acceptance is sent to Melio with the entity.
Tax ID and owner date of birth go to Melio only; they are <strong>never stored or logged here</strong>.
<?php if ($pub['environment'] === 'sandbox') { ?><strong>Sandbox:</strong> use fictional test data only
(the prefill button fills a clearly fictional business) — do not enter a real EIN/SSN or real date of birth in sandbox.<?php } ?></p>
<p><strong>Current Entity ID in Settings:</strong> <code><?php echo zm_e($pub['entity_id']); ?></code>
<?php if (($pub['entity_name'] ?? '') !== '') { ?> — <?php echo zm_e($pub['entity_name']); ?><?php } ?>
· Sonar publishable key: <?php echo $zmPublishableKey !== '' ? 'saved (SDK loaded on this page)' : '<strong>missing — add it in Settings first</strong>'; ?></p>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=onboarding'); ?>" style="display:inline">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="check_limitations">
<button type="submit">Check limitations &amp; entities (read-only)</button>
<span class="hint">Calls Melio GET /limitations and GET /entities. Creates nothing, moves no money.</span>
</form>
<?php if (is_array($zmEnt)) { ?>
<details class="zm-collapse"><summary>Entities in Melio <?php echo zm_e($pub['environment']); ?></summary>
<p class="hint"><?php echo zm_e($zmEnt['msg'] ?? ''); ?></p>
<?php if (!empty($zmEnt['rows'])) { ?><div class="zm-table-wrap"><table>
<thead><tr><th>Entity ID</th><th>Name</th><th>Legal name</th><th>Type</th></tr></thead><tbody>
<?php foreach ($zmEnt['rows'] as $e) { ?><tr><td><code><?php echo zm_e($e['id']); ?></code></td>
<td><?php echo zm_e($e['name']); ?></td><td><?php echo zm_e($e['legalName']); ?></td>
<td><?php echo zm_e($e['businessType']); ?></td></tr><?php } ?>
</tbody></table></div><?php } ?>
</details>
<?php } ?>
<?php if (is_array($zmLim)) { ?>
<details class="zm-collapse"><summary>Limitations / eligibility<?php if (!empty($zmLim['at'])) { ?> <span class="hint">(checked <?php echo zm_e($zmLim['at']); ?>)</span><?php } ?></summary>
<p class="hint"><?php echo zm_e($zmLim['msg'] ?? ''); ?></p>
<?php if (!empty($zmLim['rows'])) { ?><div class="zm-table-wrap"><table>
<thead><tr><th>Operation</th><th>Allowed?</th><th>Reasons / missing fields</th></tr></thead><tbody>
<?php foreach ($zmLim['rows'] as $r) { ?><tr><td><?php echo zm_e($r['operation']); ?></td>
<td><?php echo !empty($r['allowed']) ? '<span class="badge b-paid">allowed</span>' : '<span class="badge b-failed">blocked</span>'; ?></td>
<td><?php echo zm_e(implode('; ', (array)($r['reasons'] ?? [])) ?: '—'); ?></td></tr><?php } ?>
</tbody></table></div>
<?php } else { ?><p class="hint">No limitation rows returned — if the entity is fully eligible Melio may return an empty list. The raw result above is what Melio answered.</p><?php } ?>
</details>
<?php } ?>
</div>

<div class="zm-card zm-compact"><h2>Create business entity</h2>
<?php if ($pub['environment'] === 'sandbox') { ?>
<p><button type="button" id="zm-prefill-test">Prefill fictional sandbox test data</button>
<span class="hint">Fills every field with Melio's docs example business (fictional, at a verifiable example address) so you can rehearse. Review it, tick terms, then Create.</span></p>
<?php } ?>
<form method="post" class="zm-sonar-form" data-sonar-entity="none" id="zm-entity-form" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=onboarding'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="create_entity">
<input type="hidden" name="sonar_token" value="">
<div class="zm-grid">
<div><label>Business name (DBA)</label><input type="text" name="name" required maxlength="100"></div>
<div><label>Legal name (as on tax return)</label><input type="text" name="legal_name" required maxlength="100"></div>
<div><label>Business phone</label><input type="text" name="phone" required></div>
<div><label>Business type</label><select name="business_type" required>
<?php foreach (['llc' => 'LLC', 'corporation' => 'Corporation', 'sole-proprietorship' => 'Sole proprietorship',
    'partnership' => 'Partnership', 'trust' => 'Trust', 'non-profit' => 'Non-profit',
    'municipality' => 'Municipality'] as $bt => $bl) { ?>
<option value="<?php echo $bt; ?>"><?php echo $bl; ?></option><?php } ?></select></div>
<div><label>Tax ID type</label><select name="tax_type"><option value="ein">EIN</option>
<option value="ssn">SSN (sole-prop/trust only)</option></select></div>
<div><label>Tax ID (9 digits, sent to Melio only)</label>
<input type="password" name="tax_id" required autocomplete="off" inputmode="numeric"></div>
<div><label>Industry NAICS code</label><input type="text" name="naics" required inputmode="numeric"></div>
<div><label>Website (optional)</label><input type="text" name="website"></div>
<div><label>Contact first name</label><input type="text" name="contact_first" required></div>
<div><label>Contact last name</label><input type="text" name="contact_last" required></div>
</div>
<h3>Business address</h3>
<div class="zm-grid">
<div><label>Street</label><input type="text" name="addr_line1" required></div>
<div><label>Line 2</label><input type="text" name="addr_line2"></div>
<div><label>City</label><input type="text" name="addr_city" required></div>
<div><label>State</label><input type="text" name="addr_state" required maxlength="2"></div>
<div><label>ZIP</label><input type="text" name="addr_postal" required></div>
</div>
<details class="zm-collapse"><summary>Legal address <span class="hint">(leave blank if same as business address)</span></summary>
<div class="zm-grid">
<div><label>Street</label><input type="text" name="legal_line1"></div>
<div><label>Line 2</label><input type="text" name="legal_line2"></div>
<div><label>City</label><input type="text" name="legal_city"></div>
<div><label>State</label><input type="text" name="legal_state" maxlength="2"></div>
<div><label>ZIP</label><input type="text" name="legal_postal"></div>
</div></details>
<h3>Owner</h3>
<div class="zm-grid">
<div><label>Owner first name</label><input type="text" name="owner_first" required></div>
<div><label>Owner last name</label><input type="text" name="owner_last" required></div>
<div><label>Owner email</label><input type="text" name="owner_email" required></div>
<div><label>Owner date of birth (YYYY-MM-DD)</label><input type="text" name="owner_dob" required placeholder="1985-04-12"></div>
<div><label>Owner phone (optional)</label><input type="text" name="owner_phone"></div>
</div>
<div class="zm-cta-bar">
<div class="zm-disclosure">
<label class="zm-check"><input type="checkbox" name="terms_accepted" value="1" required>
I accept Melio's terms on behalf of this business.</label>
<p>By continuing, you accept Melio&rsquo;s <a href="https://melio.com/terms-of-service/" target="_blank" rel="noopener">Terms of Service</a> and <a href="https://melio.com/privacy-policy/" target="_blank" rel="noopener">Privacy Policy</a>. Payment services provided by <a href="https://melio.com/licenses/" target="_blank" rel="noopener">Melio Solutions Inc.</a> (NMLS ID 2376858)</p>
</div>
<p><button type="submit" class="good">Create entity in Melio <?php echo zm_e($pub['environment']); ?></button>
<span class="hint">Mints a Sonar session in this click and forwards it to Melio. On success the new
Entity ID is saved in Settings automatically.</span></p>
</div>
</form>
<script>
(function(){var b=document.getElementById('zm-prefill-test');if(!b)return;
b.addEventListener('click',function(){
  // Melio docs Create-an-entity example values: fictional business at a
  // real-format verifiable address (350 5th Ave, New York, NY 10118) for
  // BOTH physical and legal address. A made-up street (123 Test Street)
  // fails Melio address verification: HTTP 400 Legal Address could not
  // be verified. Sandbox only; never a real EIN/SSN/DOB.
  var stamp=new Date().toISOString().slice(0,10).replace(/-/g,'')+Math.floor(Math.random()*900+100); var v={name:'Acme Sandbox Supplies '+stamp,legal_name:'Acme Sandbox Supplies '+stamp+' LLC',
    phone:'+12125551234',business_type:'llc',tax_type:'ein',tax_id:'123456789',
    naics:'424410',website:'https://acmesupplies.com',contact_first:'Jane',contact_last:'Doe',
    addr_line1:'350 5th Ave',addr_line2:'',addr_city:'New York',
    addr_state:'NY',addr_postal:'10118',legal_line1:'350 5th Ave',legal_line2:'',
    legal_city:'New York',legal_state:'NY',legal_postal:'10118',
    owner_first:'Jane',owner_last:'Doe',owner_email:'jane.doe@example.com',
    owner_dob:'1985-04-12',owner_phone:'+12125559876'};
  var f=document.getElementById('zm-entity-form');
  Object.keys(v).forEach(function(k){var el=f.querySelector('[name="'+k+'"]');if(el)el.value=v[k];});
  alert('Fictional sandbox data filled in. Review it, tick the terms box yourself, then Create entity.');
});})();
</script>
</div>
<?php } ?>

<?php if ($tab === 'queue') { $bills = ZenxMelioManager::openBills(); ?>
<div class="zm-card"><h2>Open Zen Books bills</h2>
<p class="hint"><strong>Default: saved bank first, otherwise vendor chooses.</strong> If a vendor already saved ACH with Melio, the rail defaults to that saved account (standard ACH, shown by last4) and the next payment reuses it with no re-entering. Otherwise you only need the vendor's email — Melio emails them to pick standard ACH or check and enter their own bank details. <strong>Instant/fast delivery is <?php echo $zmInstantOn ? 'ON in Settings' : 'OFF — standard speed only, so the vendor cannot pick a paid instant option through this app'; ?>.</strong></p>
<p class="hint"><strong>Pay amount is editable</strong> — less than the balance is a partial payment (bill stays open for the rest); more than the balance sends the extra toward arrears: it applies to this vendor's other open bills oldest first, and anything left over is recorded as vendor credit toward arrears. Save draft &amp; pause, approve it in Payments, then send. Sandbox sends move no real money and do not post Zen Books.</p>
<div class="zm-table-wrap"><table>
<thead><tr><th>Bill</th><th>Vendor</th><th>Invoice</th><th>Due</th><th>Balance</th><th>Pay amount</th><th>Rail</th><th></th></tr></thead>
<tbody>
<?php if (!$bills) { ?><tr><td colspan="8" class="zm-empty"><?php echo $zenBooksInstalled
    ? 'No open bills in Zen Books. Clean.' : 'Zen Books is not installed/enabled, so there is no bill queue.'; ?></td></tr><?php } ?>
<?php foreach ($bills as $b) { ?>
<tr><td><strong>#<?php echo (int)$b['bill_id']; ?></strong></td>
<td><?php echo zm_e($b['vendor_name']); ?></td>
<td><?php echo zm_e($b['invoice_number']); ?></td>
<td><?php echo zm_e($b['due_date'] ?: '—'); ?></td>
<td><?php echo zm_money($b['balance_cents']); ?></td>
<td><form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=queue'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="create_draft">
<input type="hidden" name="bill_id" value="<?php echo (int)$b['bill_id']; ?>">
<input type="text" name="amount_dollars" inputmode="decimal" style="width:110px"
 value="<?php echo number_format(((int)$b['balance_cents']) / 100, 2, '.', ''); ?>">
<div class="hint">Type less for a partial payment, more to send extra toward arrears (e.g. balance $650, type 700).</div></td>
<td>
<?php $zmSaved = ZenxMelioManager::savedVendorAccount((int)$b['vendor_id'], $pub['environment']);
$zmRailDefault = ZenxMelioManager::defaultRailForVendor((int)$b['vendor_id'], $s); ?>
<select name="rail">
<?php foreach (['counterparty-choice' => 'Vendor chooses — email only, standard speed', 'ach' => 'ACH — saved bank or I have their numbers', 'check' => 'Mailed check'] as $rk => $rl) { ?>
<option value="<?php echo $rk; ?>"<?php echo $zmRailDefault === $rk ? ' selected' : ''; ?>><?php echo $rl; ?><?php
if ($rk === 'ach' && $zmSaved && $zmSaved['account_type'] === 'ach') echo ' (saved …' . zm_e($zmSaved['last4']) . ')'; ?></option>
<?php } ?></select>
<?php if ($zmSaved) { ?><div class="hint">Saved in Melio: <?php echo zm_e($zmSaved['account_type']); ?><?php echo $zmSaved['last4'] ? ' …' . zm_e($zmSaved['last4']) : ''; ?> — reused automatically.</div><?php } ?></td>
<td><button type="submit" class="good">Save draft &amp; pause</button></form></td></tr>
<?php } ?>
</tbody></table></div></div>
<?php } ?>


<?php if ($tab === 'vendors') { $vendors = ZenxMelioManager::vendorsWithMelio($pub['environment']);
$withEmail = 0; $syncedCount = 0;
foreach ($vendors as $v) {
    if (filter_var(trim((string)$v['email']), FILTER_VALIDATE_EMAIL)) $withEmail++;
    if (!empty($v['melio_account_id'])) $syncedCount++;
} ?>
<div class="zm-card"><h2>Zen Books vendors &rarr; Melio payees (<?php echo zm_e($pub['environment']); ?>)</h2>
<p class="hint">Vendor name, email and mailing address come from <strong>Zen Books</strong> and prefill every
Melio payment — no retyping. <strong>Bank numbers are never stored here:</strong> a synced payee is
name + email only, and Melio emails the vendor to choose standard ACH or check and enter their own details.
When a vendor saves ACH, Melio holds the routing/account and we keep only the Melio account reference + last4;
the next payment reuses it automatically. Use <strong>Update saved bank</strong> to replace it.
Instant/fast delivery is <?php echo $zmInstantOn ? 'ON in Settings' : '<strong>OFF — standard speed only</strong>'; ?>.</p>
<p><strong><?php echo count($vendors); ?></strong> active vendors ·
<strong><?php echo $withEmail; ?></strong> with an email ·
<strong><?php echo $syncedCount; ?></strong> with a Melio payee in <?php echo zm_e($pub['environment']); ?>.
Vendors with an open bill sort first.</p>
<form method="post" class="zm-sonar-form" data-sonar-count="10" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=vendors'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="sync_vendors">
<input type="hidden" name="sonar_token" value="">
<button type="submit" class="good">Sync vendors with Melio</button>
<label class="zm-check" style="display:inline-block;margin-left:10px">
<input type="checkbox" name="create_missing" value="1">
Also create Melio payees for vendors with an email (Melio emails each vendor to set up how they get paid)</label>
<p class="hint">Without the tick, sync only matches payees already in Melio — nobody is emailed and nothing is created.</p>
</form>
<p><label>Search vendors <input type="text" id="zm-vendor-search" placeholder="Type a vendor name or email"></label></p>
<div class="zm-table-wrap"><table id="zm-vendors">
<thead><tr><th>Vendor</th><th>Email / mailing address (Zen Books)</th><th>Open bills</th><th>Melio payee</th><th></th></tr></thead>
<tbody>
<?php if (!$vendors) { ?><tr><td colspan="5" class="zm-empty"><?php echo $zenBooksInstalled
    ? 'No active vendors in Zen Books yet.' : 'Zen Books is not installed/enabled, so there are no vendors to sync.'; ?></td></tr><?php } ?>
<?php foreach ($vendors as $v) {
    $hasEmail = filter_var(trim((string)$v['email']), FILTER_VALIDATE_EMAIL);
    $addr = trim(implode(', ', array_filter([$v['address1'], $v['address2'], $v['city'],
        trim($v['state'] . ' ' . $v['postcode'])]))); ?>
<tr data-search="<?php echo zm_e(strtolower($v['name'] . ' ' . $v['email'])); ?>">
<td><strong><?php echo zm_e($v['name']); ?></strong>
<?php if (($v['remit_name'] ?? '') !== '' && $v['remit_name'] !== $v['name']) { ?><br><span class="hint">Pay to: <?php echo zm_e($v['remit_name']); ?></span><?php } ?></td>
<td><?php echo $hasEmail ? zm_e($v['email']) : '<span class="badge b-failed">no email</span>'; ?>
<br><span class="hint"><?php echo $addr !== '' ? zm_e($addr) : 'no mailing address'; ?></span>
<details><summary style="cursor:pointer;font-weight:700">Edit email / address</summary>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=vendors'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="save_vendor_contact">
<input type="hidden" name="vendor_id" value="<?php echo (int)$v['vendor_id']; ?>">
<label>Email</label><input type="text" name="email" value="<?php echo zm_e($v['email']); ?>">
<label>Street</label><input type="text" name="address1" value="<?php echo zm_e($v['address1']); ?>">
<label>Line 2</label><input type="text" name="address2" value="<?php echo zm_e($v['address2']); ?>">
<label>City</label><input type="text" name="city" value="<?php echo zm_e($v['city']); ?>">
<label>State</label><input type="text" name="state" value="<?php echo zm_e($v['state']); ?>" maxlength="2">
<label>ZIP</label><input type="text" name="postcode" value="<?php echo zm_e($v['postcode']); ?>">
<p><button type="submit">Save to Zen Books</button></p>
</form></details></td>
<td><?php echo (int)$v['open_cents'] > 0 ? zm_money($v['open_cents']) : '—'; ?></td>
<td><?php if (!empty($v['melio_account_id'])) { ?>
<span class="badge b-paid">synced</span><br><span class="hint"><?php echo zm_e($v['melio_type']); ?><?php echo $v['melio_last4'] ? ' …' . zm_e($v['melio_last4']) : ''; ?>
<?php echo $v['melio_type'] === 'ach' ? '<br>Saved bank — next payment auto-reuses it (standard ACH).' : ''; ?></span>
<?php } elseif ($hasEmail) { ?><span class="badge b-approved">ready to sync</span>
<?php } else { ?><span class="badge">add email first</span><?php } ?></td>
<td><?php if (empty($v['melio_account_id']) && $hasEmail) { ?>
<form method="post" class="zm-sonar-form" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=vendors'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="create_vendor_payee">
<input type="hidden" name="sonar_token" value="">
<input type="hidden" name="vendor_id" value="<?php echo (int)$v['vendor_id']; ?>">
<button type="submit" class="good">Create Melio payee</button>
<div class="hint">Melio emails the vendor to enter their own standard ACH/check details.</div>
</form><?php } ?>
<details><summary style="cursor:pointer;font-weight:700"><?php echo !empty($v['melio_account_id']) && $v['melio_type'] === 'ach' ? 'Update saved bank' : 'Save vendor ACH bank'; ?></summary>
<form method="post" class="zm-sonar-form" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=vendors'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="replace_vendor_ach">
<input type="hidden" name="sonar_token" value="">
<input type="hidden" name="vendor_id" value="<?php echo (int)$v['vendor_id']; ?>">
<label>Vendor email</label><input type="text" name="payee_email" value="<?php echo zm_e($v['email']); ?>">
<label>Routing number</label><input type="text" name="routing_number" autocomplete="off" inputmode="numeric">
<label>Account number</label><input type="password" name="account_number" autocomplete="off">
<div class="hint">Sent to Melio only, never stored here. We keep the Melio account reference + last4; next payments reuse it.</div>
<p><button type="submit" class="good">Save bank in Melio</button></p>
</form></details>
<?php if (!empty($v['melio_account_id'])) { ?>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=vendors'); ?>" onsubmit="return confirm('Remove the saved Melio delivery account for <?php echo zm_e(addslashes($v['name'])); ?>? The next payment will ask how they get paid again.');">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="forget_vendor_account">
<input type="hidden" name="vendor_id" value="<?php echo (int)$v['vendor_id']; ?>">
<button type="submit" class="grey">Remove saved account</button>
</form><?php } ?>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=vendors'); ?>" onsubmit="return confirm('Archive <?php echo zm_e(addslashes($v['name'])); ?>? It disappears from Melio sync and Zen Books pick lists, but bills, payments and history are kept. Blocked if it has open bills or live Melio payments.');">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="archive_vendor">
<input type="hidden" name="vendor_id" value="<?php echo (int)$v['vendor_id']; ?>">
<button type="submit">Archive vendor</button>
<div class="hint">Deactivate only — history kept, reactivatable under Show archived vendors below.</div>
</form></td></tr>
<?php } ?>
</tbody></table></div>
<script>
(function(){var q=document.getElementById('zm-vendor-search');if(!q)return;
q.addEventListener('input',function(){var t=q.value.toLowerCase();
document.querySelectorAll('#zm-vendors tbody tr[data-search]').forEach(function(r){
r.style.display=r.getAttribute('data-search').indexOf(t)===-1?'none':'';});});})();
</script>
<?php $archivedVendors = ZenxMelioManager::vendorsWithMelio($pub['environment'], true); ?>
<h3>Archived vendors (<?php echo count($archivedVendors); ?>)
<?php if ($archivedVendors) { ?><button type="button" id="zm-archived-toggle" aria-expanded="false"
aria-controls="zm-archived-vendors">Show archived vendors</button><?php } ?></h3>
<div id="zm-archived-vendors" hidden>
<p class="hint">Archived vendors are hidden by default. They are off Melio sync, the Bill Queue and Zen Books pick lists.
Bills, payments, reports and their Melio payee mapping are kept. Reactivate to use one again.</p>
<?php if ($archivedVendors) { ?>
<div class="zm-table-wrap"><table>
<thead><tr><th>Vendor</th><th>Email</th><th>Melio payee</th><th></th></tr></thead><tbody>
<?php foreach ($archivedVendors as $av) { ?>
<tr><td><strong><?php echo zm_e($av['name']); ?></strong></td>
<td><?php echo zm_e($av['email']); ?></td>
<td><?php echo !empty($av['melio_account_id']) ? 'kept (synced)' : '—'; ?></td>
<td><form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=vendors'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="reactivate_vendor">
<input type="hidden" name="vendor_id" value="<?php echo (int)$av['vendor_id']; ?>">
<button type="submit" class="good">Reactivate</button>
</form></td></tr>
<?php } ?>
</tbody></table></div>
<?php } ?>
</div>
<script>
(function(){var b=document.getElementById('zm-archived-toggle'),d=document.getElementById('zm-archived-vendors');
if(!b||!d)return;
b.addEventListener('click',function(){var show=d.hidden;d.hidden=!show;
b.textContent=show?'Hide archived vendors':'Show archived vendors';
b.setAttribute('aria-expanded',show?'true':'false');});})();
</script>
</div>
<?php } ?>

<?php if ($tab === 'payments') { $payments = ZenxMelioManager::payments(); ?>
<div class="zm-card"><h2>Melio payment drafts</h2>
<p class="hint"><strong>Saved bank first:</strong> if the vendor saved ACH with Melio, it is preselected (last4 shown) and reused automatically — no re-entering numbers. Otherwise vendor-chooses by email at <strong>standard speed only</strong><?php echo $zmInstantOn ? ' (instant is ON in Settings)' : ' — instant/fast delivery is OFF in Settings, so no paid instant option is offered through this app'; ?>. Preview fee + ETA before sending. Sandbox = test, Zen Books simulated only.</p><form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'); ?>"><input type="hidden" name="securityToken" value="<?php echo $token; ?>"><input type="hidden" name="zm_action" value="sync_accounts"><input type="hidden" name="return_tab" value="payments"><button type="submit">Sync Melio accounts</button> <span class="hint">Pulls pay-from/payee accounts (masked).</span></form>
<form method="post" class="zm-sonar-form" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'); ?>" style="display:inline">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="account_link">
<input type="hidden" name="sonar_token" value="">
<input type="hidden" name="link_type" value="plaid">
<button type="submit" class="good">Add pay-from bank in Melio</button>
<span class="hint">Opens Melio/Plaid hosted page; bank login never touches this store. Sandbox: choose <strong>Continue without phone number</strong> in Plaid Link (Melio docs) — a returning-user test phone re-links the same test bank and Melio answers duplicate. Then Sync accounts.</span></form>
<form method="post" class="zm-sonar-form" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'); ?>" style="display:inline">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="account_link">
<input type="hidden" name="sonar_token" value="">
<input type="hidden" name="link_type" value="card">
<button type="submit">Add pay-from card in Melio</button>
<span class="hint">Hosted card page; card numbers never touch this store.</span></form>
<?php $zmInternalAll = ZenxMelioManager::cachedAccounts('internal');
foreach ($zmInternalAll as $ia) { if ((int)$ia['is_verified'] === 1) continue; ?>
<form method="post" class="zm-sonar-form" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'); ?>" style="display:block;margin:6px 0">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="verify_account">
<input type="hidden" name="sonar_token" value="">
<input type="hidden" name="account_id" value="<?php echo zm_e($ia['melio_account_id']); ?>">
<button type="submit" class="danger">Verify pay-from account <?php echo zm_e(($ia['nickname'] ?: $ia['account_type']) . ($ia['last4'] ? ' …' . $ia['last4'] : '')); ?> in Melio</button>
<span class="hint">NOT verified — payments from it are blocked until verification completes. Opens Melio's hosted verification page.</span></form>
<?php } ?>
<div class="zm-table-wrap"><table>
<thead><tr><th>#</th><th>Vendor / Invoice</th><th>Amount</th><th>Rail</th><th>Status</th><th>Created</th><th></th></tr></thead>
<tbody>
<?php if (!$payments) { ?><tr><td colspan="7" class="zm-empty">No drafts yet — queue one from the Bill Queue tab.</td></tr><?php } ?>
<?php foreach ($payments as $p) { ?>
<tr><td><strong>#<?php echo (int)$p['payment_id']; ?></strong><br><span class="hint">bill #<?php echo (int)$p['bill_id']; ?></span></td>
<td><?php echo zm_e($p['vendor_name']); ?><br><span class="hint"><?php echo zm_e($p['invoice_number']); ?></span></td>
<td><?php echo zm_money($p['amount_cents']); ?>
<?php if (in_array((string)$p['status'], ['draft', 'approved'], true)) {
    [$planLines, $planRemainder] = ZenxMelioManager::allocationPlan($p);
    $billBal = ZenxMelioManager::billBalanceCents((int)$p['bill_id']); ?>
<div class="hint">bill balance <?php echo zm_money($billBal); ?> — <?php
    if ((int)$p['amount_cents'] < $billBal) {
        echo 'partial payment, ' . zm_money($billBal - (int)$p['amount_cents']) . ' stays open';
    } elseif ((int)$p['amount_cents'] > $billBal) {
        echo 'incl. ' . zm_money((int)$p['amount_cents'] - $billBal) . ' extra toward arrears';
    } else { echo 'pays bill in full'; } ?></div>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="update_amount">
<input type="hidden" name="payment_id" value="<?php echo (int)$p['payment_id']; ?>">
<input type="text" name="amount_dollars" inputmode="decimal" style="width:110px"
 value="<?php echo number_format(((int)$p['amount_cents']) / 100, 2, '.', ''); ?>">
<button type="submit" class="grey">Change amount</button>
<div class="hint">Less = partial, more = extra toward arrears. Changing an approved draft sends it back for re-approval.</div>
</form><?php } ?></td>
<td><?php echo zm_e(strtoupper(str_replace('_', ' ', (string)$p['rail']))); ?><br><span class="hint"><?php echo zm_e($p['environment']); ?></span></td>
<td><span class="badge b-<?php echo zm_e($p['status']); ?>"><?php echo zm_e($p['status']); ?></span>
<?php if (($p['melio_payment_id'] ?? '') !== '') { ?><br><span class="hint"><?php echo zm_e($p['melio_payment_id']); ?></span><?php } ?></td>
<td><?php echo zm_e($p['date_added']); ?><br><span class="hint"><?php echo zm_e($p['created_by']); ?></span></td>
<td>
<?php if (in_array((string)$p['status'], ['draft', 'approved'], true)) { ?>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'); ?>" style="display:inline">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="payment_status">
<input type="hidden" name="payment_id" value="<?php echo (int)$p['payment_id']; ?>">
<?php if ($p['status'] === 'draft') { ?><button type="submit" name="status" value="approved">Approve</button><?php } ?>
<button type="submit" name="status" value="cancelled" class="grey">Cancel</button>
</form>
<?php $vend = ZenxMelioManager::vendorRow((int)$p['vendor_id']) ?: [];
$map = ZenxMelioManager::vendorMapping((int)$p['vendor_id'], $pub['environment']);
$internal = ZenxMelioManager::cachedAccounts('internal'); ?>
<details><summary style="cursor:pointer;font-weight:700">Set up &amp; send (<?php echo zm_e($pub['environment']); ?>)</summary>
<?php $zmPreview = $_SESSION['zm_preview'] ?? null;
if (is_array($zmPreview) && (int)($zmPreview['payment_id'] ?? 0) === (int)$p['payment_id']
    && !empty($zmPreview['preview'])) { $pv = $zmPreview['preview']; ?>
<div class="zm-disclosure"><strong>Fee + ETA preview</strong> (<?php echo zm_e($pv['delivery_preference']); ?>,
deduction <?php echo zm_e($pv['deduction_date']); ?>)
<div class="zm-fee-lines">
<div>Payment: <?php echo zm_money($pv['amount_cents']); ?></div>
<div>Fee: <?php echo ($pv['fee_total_cents'] ?? null) !== null ? zm_money($pv['fee_total_cents']) : 'quoted by Melio at send (see below)'; ?></div>
<div class="zm-total-line">Total: <?php echo ($pv['fee_total_cents'] ?? null) !== null ? zm_money((int)$pv['amount_cents'] + (int)$pv['fee_total_cents']) : zm_money($pv['amount_cents']) . ' + fee above'; ?></div>
</div>
<?php foreach ((array)$pv['fees'] as $f) { ?><br><span class="hint">Fee <?php echo zm_e($f['type']); ?>
(<?php echo zm_e($f['chargeTo']); ?>)<?php echo $f['percent'] !== '' ? ' ' . zm_e($f['percent']) . '%' : ''; ?>:
<?php echo $f['amount_cents'] === null ? 'quoted by Melio at send' : zm_money($f['amount_cents']); ?></span><?php } ?>
<?php if (($pv['delivery_preference'] ?? '') === 'counterparty-choice') { ?>
<br><span class="hint">Vendor has not chosen yet: standard ACH fee $0.50 or standard paper check $1.50,
charged once they choose. Delivery is standard speed<?php echo $zmInstantOn ? '' : ' only (instant OFF)'; ?>.</span><?php } ?>
<?php foreach ((array)$pv['estimates'] as $e) { ?><br>Estimated delivery (<?php echo zm_e($e['deliveryPreference']); ?>):
<strong><?php echo zm_e($e['deliveryDate'] ?: 'Melio could not estimate'); ?></strong><?php } ?>
<?php if (!empty($pv['fee_error'])) { ?><br><span class="hint">Fee preview: <?php echo zm_e($pv['fee_error']); ?></span><?php } ?>
<?php if (!empty($pv['eta_error'])) { ?><br><span class="hint">ETA preview: <?php echo zm_e($pv['eta_error']); ?></span><?php } ?>
</div><?php } ?>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="preview_payment">
<input type="hidden" name="payment_id" value="<?php echo (int)$p['payment_id']; ?>">
<label>Preview fee + ETA (creates no payment)</label>
<select name="originating_account_id">
<option value="">— pay-from account from Settings —</option>
<?php foreach ($internal as $ia) { ?>
<option value="<?php echo zm_e($ia['melio_account_id']); ?>"<?php echo $pub['originating_account_id'] === $ia['melio_account_id'] ? ' selected' : ''; ?>><?php echo zm_e(($ia['nickname'] ?: $ia['account_type']) . ' ' . $ia['account_type'] . ($ia['last4'] ? ' …' . $ia['last4'] : '') . ((int)$ia['is_verified'] ? ' verified' : ' NOT verified')); ?></option>
<?php } ?></select>
<input type="text" name="deduction_date" value="<?php echo date('Y-m-d'); ?>" pattern="\d{4}-\d{2}-\d{2}" aria-label="Deduction date">
<button type="submit">Preview fee + ETA</button>
<span class="hint">Uses the vendor's saved Melio delivery account<?php echo $map && $map['last4'] ? ' (…' . zm_e($map['last4']) . ')' : ''; ?>. Standard preferences only<?php echo $zmInstantOn ? '' : ' while instant is OFF'; ?>.</span>
</form>
<form method="post" class="zm-sonar-form" data-sonar-count="2" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="send_payment">
<input type="hidden" name="sonar_token" value="">
<input type="hidden" name="payment_id" value="<?php echo (int)$p['payment_id']; ?>">
<label>Pay from (Melio internal account)</label>
<select name="originating_account_id" required>
<option value="">— sync accounts first —</option>
<?php foreach ($internal as $ia) { ?>
<option value="<?php echo zm_e($ia['melio_account_id']); ?>" data-type="<?php echo zm_e($ia['account_type']); ?>"<?php echo $pub['originating_account_id'] === $ia['melio_account_id'] ? ' selected' : ''; ?><?php echo (int)$ia['is_verified'] === 1 ? '' : ' disabled'; ?>><?php echo zm_e(($ia['nickname'] ?: $ia['account_type']) . ' ' . $ia['account_type'] . ($ia['last4'] ? ' …' . $ia['last4'] : '') . ((int)$ia['is_verified'] ? ' verified' : ' NOT verified — blocked')); ?></option>
<?php } ?></select>
<label>Deduction date</label>
<input type="text" name="deduction_date" value="<?php echo date('Y-m-d'); ?>" pattern="\d{4}-\d{2}-\d{2}">
<label>Vendor email (Melio requires it)</label><span class="hint">Prefilled from the Zen Books vendor; edits save back for next time.</span>
<input type="text" name="payee_email" value="<?php echo zm_e($vend['email'] ?? ''); ?>">
<?php if ($map && $map['melio_account_id'] !== '') { ?>
<label class="zm-check"><input type="checkbox" name="reuse_account" value="1" checked>
Reuse saved Melio <?php echo zm_e($map['account_type']); ?> account<?php echo $map['last4'] ? ' …' . zm_e($map['last4']) : ''; ?> (automatic — no re-entering numbers)</label>
<?php } ?>
<?php $zmSendRail = ZenxMelioManager::defaultRailForVendor((int)$p['vendor_id'], $s);
if (in_array((string)$p['rail'], ['ach','check','counterparty-choice'], true) && $map && (string)$map['account_type'] === 'ach') $zmSendRail = 'ach'; ?>
<label>How does the vendor get paid?</label>
<select name="rail" class="zm-rail-select">
<option value="counterparty-choice"<?php echo $zmSendRail === 'counterparty-choice' ? ' selected' : ''; ?>>Vendor chooses — email only, standard speed</option>
<option value="ach"<?php echo $zmSendRail === 'ach' ? ' selected' : ''; ?>>ACH — <?php echo $map && $map['account_type'] === 'ach' ? 'saved bank …' . zm_e($map['last4']) . ' (standard ACH)' : 'I have their routing/account numbers'; ?></option>
<option value="check"<?php echo $zmSendRail === 'check' ? ' selected' : ''; ?>>Mailed check — I have their mailing address</option>
</select>
<div class="zm-rail-section" data-rail="counterparty-choice">
<p class="hint"><strong>No bank numbers needed.</strong> Melio emails the vendor at the email above. They choose standard ACH or check and enter their own details securely with Melio.<?php echo $zmInstantOn ? '' : ' Instant/fast delivery is OFF in Settings — this app only sends at standard speed.'; ?></p>
</div>
<div class="zm-rail-section" data-rail="ach" style="display:none">
<label>Vendor routing number</label><input type="text" name="routing_number" autocomplete="off" inputmode="numeric">
<label>Vendor account number</label><input type="password" name="account_number" autocomplete="off">
<span class="hint">Only type numbers to save/replace the vendor's bank in Melio. Sent to Melio only, never stored here — we keep the Melio account reference + last4 and reuse it next time. Leave blank to reuse the saved account.</span>
</div>
<div class="zm-rail-section" data-rail="check" style="display:none">
<label>Check mailing street</label><input type="text" name="addr_line1" value="<?php echo zm_e($vend['address1'] ?? ''); ?>">
<label>Line 2</label><input type="text" name="addr_line2" value="<?php echo zm_e($vend['address2'] ?? ''); ?>">
<label>City</label><input type="text" name="addr_city" value="<?php echo zm_e($vend['city'] ?? ''); ?>">
<label>State</label><input type="text" name="addr_state" value="<?php echo zm_e($vend['state'] ?? ''); ?>" maxlength="2">
<label>ZIP</label><input type="text" name="addr_postal" value="<?php echo zm_e($vend['postcode'] ?? ''); ?>">
</div>
<div class="zm-card-fields" data-amount-cents="<?php echo (int)$p['amount_cents']; ?>" style="display:none">
<label>Vendor MCC (4 digits, card-funded only)</label>
<input type="text" name="merchant_category_code" maxlength="4" inputmode="numeric">
<label class="zm-check zm-goods-check" style="display:none"><input type="checkbox" name="goods_received" value="1">
Goods/services received (required for card-funded payments over $3,000.00)</label>
<span class="hint">Card-funded only: Melio also needs the vendor business address (check-address fields above / Zen Books vendor address).</span>
</div>
<div class="zm-disclosure">
<?php $zmPv = (is_array($_SESSION['zm_preview'] ?? null)
    && (int)($_SESSION['zm_preview']['payment_id'] ?? 0) === (int)$p['payment_id'])
    ? ($_SESSION['zm_preview']['preview'] ?? null) : null;
$zmFee = is_array($zmPv) ? ($zmPv['fee_total_cents'] ?? null) : null; ?>
<div class="zm-fee-lines">
<div>Payment: <?php echo zm_money($p['amount_cents']); ?></div>
<div>Fee: <?php echo $zmFee !== null ? zm_money($zmFee) : 'preview fee + ETA above to see the Melio fee'; ?></div>
<div class="zm-total-line">Total: <?php echo $zmFee !== null ? zm_money((int)$p['amount_cents'] + (int)$zmFee) : zm_money($p['amount_cents']) . ' + fee'; ?></div>
</div>
<p>Payment services provided by <a href="https://melio.com/licenses/" target="_blank" rel="noopener">Melio Solutions Inc.</a> (NMLS ID 2376858). <a href="https://melio.com/terms-of-service/" target="_blank" rel="noopener">Terms of Service</a> | <a href="https://melio.com/privacy-policy/" target="_blank" rel="noopener">Privacy Policy</a></p>
<p class="hint">Delivery: standard speed<?php echo $zmInstantOn ? '' : ' only — instant/fast is OFF'; ?>. Estimated delivery date is in the fee + ETA preview above.</p></div>
<p><button type="submit" class="good"<?php echo $p['status'] !== 'approved' ? ' disabled title="Approve first"' : ''; ?>>Send to Melio <?php echo zm_e($pub['environment']); ?> — <?php echo zm_money($p['amount_cents']); ?></button>
<span class="hint">Mints fresh Sonar sessions in this click (one per Melio write: payee setup + payment).</span></p>
</form></details>
<?php } ?>
<?php if (($p['melio_payment_id'] ?? '') !== '') { ?>
<div class="hint">Melio: <?php echo zm_e($p['delivery_preference'] ?? ''); ?>
<?php echo !empty($p['delivery_date']) ? ' · est. ' . zm_e($p['delivery_date']) : ''; ?>
<?php echo !empty($p['posting_state']) ? ' · books: ' . zm_e($p['posting_state']) : ''; ?>
<?php echo !empty($p['failure_reason']) ? '<br>' . zm_e($p['failure_reason']) : ''; ?></div>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'); ?>" style="display:inline">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="payment_id" value="<?php echo (int)$p['payment_id']; ?>">
<button type="submit" name="zm_action" value="refresh_payment" class="grey">Refresh status</button>
<?php if (in_array((string)$p['status'], ['sent','processing'], true)) { ?>
<button type="submit" name="zm_action" value="cancel_sent" class="danger">Cancel / void</button>
<?php } ?></form>
<?php } ?>
</td></tr>
<?php } ?>
</tbody></table></div></div>
<?php } ?>

<script>
document.querySelectorAll('form').forEach(function(form){
  var origin=form.querySelector('select[name="originating_account_id"]');
  var cardFields=form.querySelector('.zm-card-fields');
  if(!origin||!cardFields)return;
  function syncCard(){
    var opt=origin.options[origin.selectedIndex];
    var isCard=opt&&opt.getAttribute('data-type')==='card';
    cardFields.style.display=isCard?'':'none';
    var goods=cardFields.querySelector('.zm-goods-check');
    if(goods){
      var show=isCard&&parseInt(cardFields.getAttribute('data-amount-cents')||'0',10)>300000;
      goods.style.display=show?'':'none';
      if(!show){var cb=goods.querySelector('input[name="goods_received"]');if(cb)cb.checked=false;}
    }
  }
  origin.addEventListener('change',syncCard);syncCard();
});
document.querySelectorAll('.zm-rail-select').forEach(function(sel){
  function sync(){var form=sel.closest('form');form.querySelectorAll('.zm-rail-section').forEach(function(sec){
    sec.style.display=sec.getAttribute('data-rail')===sel.value?'':'none';});}
  sel.addEventListener('change',sync);sync();
});
</script>
<?php if ($tab === 'hosted') { $zmHosted = $_SESSION['zm_hosted'] ?? null; ?>
<div class="zm-card"><h2><?php echo zm_e(is_array($zmHosted) ? ($zmHosted['title'] ?? 'Melio hosted page') : 'Melio hosted page'); ?></h2>
<?php if (is_array($zmHosted) && !empty($zmHosted['url']) && time() - (int)($zmHosted['at'] ?? 0) < 3600) { ?>
<p class="hint">Melio's hosted page is framed inside zenX Melio Payouts below so you stay in this
product's navigation. If Melio/Plaid refuses to load inside a frame, use the button to open the
same hosted page in a new tab, finish there, then come back and Sync accounts.</p>
<p><a class="zm-btn good" href="<?php echo zm_e($zmHosted['url']); ?>" target="_blank" rel="noopener">Open Melio hosted page</a>
<a class="zm-btn" href="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'); ?>">Back to Payments</a></p>
<iframe class="zm-hosted-frame" src="<?php echo zm_e($zmHosted['url']); ?>"
 title="Melio hosted page" allow="camera; microphone; payment"></iframe>
<p class="hint">Bank/card details are entered on Melio's hosted page only — they never touch this store.
After finishing, return to Payments and Sync accounts.</p>
<?php } else { ?>
<p class="zm-empty">No Melio hosted page is waiting (links expire after an hour). Start again from
<a href="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=payments'); ?>">Payments</a>:
Add pay-from bank/card, or Verify pay-from account.</p>
<?php } ?>
</div>
<?php } ?>

<?php if ($tab === 'settings') { ?>
<div class="zm-card"><h2>Settings</h2>
<p class="hint">Add credentials here when Melio issues them — never send them in chat or email.
Saved secrets are never shown back; leave a secret field blank to keep the saved one.</p>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=settings'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="save_settings">
<div class="zm-set-row"><div class="zm-set-label"><label>Melio enabled</label>
<span class="help">Master switch. OFF by default. Sandbox sending works when ON with a sandbox key; production also needs a live key + Allow live payments.</span></div>
<div class="zm-set-field"><label class="zm-check"><input type="checkbox" name="enabled" value="1"<?php echo $pub['enabled'] === '1' ? ' checked' : ''; ?>> Enabled</label></div></div>
<div class="zm-set-row"><div class="zm-set-label"><label>Environment</label>
<span class="help">Sandbox until Melio approves production. Keys are environment-specific.</span></div>
<div class="zm-set-field"><select name="environment">
<option value="sandbox"<?php echo $pub['environment'] === 'sandbox' ? ' selected' : ''; ?>>Sandbox (test)</option>
<option value="production"<?php echo $pub['environment'] === 'production' ? ' selected' : ''; ?>>Production (live money)</option>
</select></div></div>
<div class="zm-set-row"><div class="zm-set-label"><label>API key</label>
<span class="help"><?php echo $pub['api_key_set'] === '1' ? 'Saved (hidden). Type a new one to replace it.' : 'Not added yet — paste it here when Melio issues it.'; ?></span></div>
<div class="zm-set-field"><input type="password" name="api_key" value="" autocomplete="new-password" placeholder="<?php echo $pub['api_key_set'] === '1' ? '•••••••• saved' : 'Paste API key'; ?>">
<?php if ($pub['api_key_set'] === '1') { ?><label class="zm-check"><input type="checkbox" name="clear_api_key" value="1"> Remove saved API key</label><?php } ?></div></div>
<div class="zm-set-row"><div class="zm-set-label"><label>Entity ID</label>
<span class="help">Melio-Entity-Id header. Platform account: the <code>ent_…</code> id from the Onboarding tab (saved there automatically).<?php if (($pub['entity_name'] ?? '') !== '') { ?> Entity: <?php echo zm_e($pub['entity_name']); ?>.<?php } ?></span></div>
<div class="zm-set-field"><input type="text" name="entity_id" value="<?php echo zm_e($pub['entity_id']); ?>"></div></div>
<div class="zm-set-row"><div class="zm-set-label"><label>Sonar publishable key</label>
<span class="help">Client-side Sonar fraud-session key (publishable, not secret). Required: every entity/account/payment write mints a Sonar session with it in the same click. Sandbox and production keys differ.</span></div>
<div class="zm-set-field"><input type="text" name="publishable_key" value="<?php echo zm_e($pub['publishable_key']); ?>"></div></div>
<div class="zm-set-row"><div class="zm-set-label"><label>Webhook secret</label>
<span class="help"><?php echo $pub['webhook_secret_set'] === '1' ? 'Saved (hidden).' : 'Not added yet.'; ?>
From Melio Developers → Webhooks (shown once). <strong>Not registered yet?</strong> In the Melio developers portal open Developers → Webhooks, add this endpoint, subscribe to payment/account/entity/limitation events, then paste the signing secret here:<br><code><?php echo zm_e($webhookUrl); ?></code><br>Until a secret is saved the receiver answers 503 and accepts nothing.</span></div>
<div class="zm-set-field"><input type="password" name="webhook_secret" value="" autocomplete="new-password" placeholder="<?php echo $pub['webhook_secret_set'] === '1' ? '•••••••• saved' : 'whsec_…'; ?>">
<?php if ($pub['webhook_secret_set'] === '1') { ?><label class="zm-check"><input type="checkbox" name="clear_webhook_secret" value="1"> Remove saved webhook secret</label><?php } ?></div></div>
<div class="zm-set-row"><div class="zm-set-label"><label>Default rail</label>
<span class="help">Vendor chooses is the default: Melio emails the vendor to enter their own ACH/check details, so you never need their bank numbers. Only default to ACH if you already have them.</span></div>
<div class="zm-set-field"><select name="default_rail">
<?php foreach (['counterparty-choice' => 'Vendor chooses — email only (recommended)', 'ach' => 'ACH — I have their bank numbers', 'check' => 'Mailed check'] as $rk => $rl) { ?>
<option value="<?php echo $rk; ?>"<?php echo $pub['default_rail'] === $rk ? ' selected' : ''; ?>><?php echo $rl; ?></option>
<?php } ?></select></div></div>
<div class="zm-set-row"><div class="zm-set-label"><label>Require approval</label>
<span class="help">A draft must be Approved before it can ever be sent.</span></div>
<div class="zm-set-field"><label class="zm-check"><input type="checkbox" name="require_approval" value="1"<?php echo $pub['require_approval'] === '1' ? ' checked' : ''; ?>> Require approval</label></div></div>
<div class="zm-set-row"><div class="zm-set-label"><label>Max payment ($)</label>
<span class="help">Local safety cap per draft. 0 = no cap set.</span></div>
<div class="zm-set-field"><input type="text" name="max_payment_dollars" value="<?php echo zm_e(number_format(((int)$pub['max_payment_cents']) / 100, 2, '.', '')); ?>"></div></div>
<div class="zm-set-row"><div class="zm-set-label"><label>Allow live payments</label>
<span class="help">Production only: also needs a saved Melio live key. Sandbox sending ignores this tick.</span></div>
<div class="zm-set-field"><label class="zm-check"><input type="checkbox" name="allow_live_payments" value="1"<?php echo $pub['allow_live_payments'] === '1' ? ' checked' : ''; ?>> Allow live (production) payments</label></div></div>
<div class="zm-set-row"><div class="zm-set-label"><label>Allow instant delivery</label>
<span class="help">OFF by default: vendor-chooses and payments use standard speed only (standard ACH / mailed check). Instant/fast options cost the payer extra, so they are not offered and are rejected server-side while this is OFF. Tick only if you deliberately want to pay for fast delivery.</span></div>
<div class="zm-set-field"><label class="zm-check"><input type="checkbox" name="allow_instant_delivery" value="1"<?php echo ($pub['allow_instant_delivery'] ?? '0') === '1' ? ' checked' : ''; ?>> Allow instant/fast delivery</label></div></div>
<div class="zm-set-row"><div class="zm-set-label"><label>Pay-from Melio account</label>
<span class="help">Sync accounts, then pick the internal (funding) account. Add/verify it in Melio first.</span></div>
<div class="zm-set-field"><select name="originating_account_id"><option value="">— none picked —</option>
<?php foreach (ZenxMelioManager::cachedAccounts('internal') as $ia) { ?>
<option value="<?php echo zm_e($ia['melio_account_id']); ?>"<?php echo $pub['originating_account_id'] === $ia['melio_account_id'] ? ' selected' : ''; ?><?php echo (int)$ia['is_verified'] === 1 ? '' : ' disabled'; ?>><?php echo zm_e(($ia['nickname'] ?: $ia['account_type']) . ' ' . $ia['account_type'] . ($ia['last4'] ? ' …' . $ia['last4'] : '') . ((int)$ia['is_verified'] ? ' verified' : ' NOT verified — blocked')); ?></option>
<?php } ?></select></div></div>
<div class="zm-set-row"><div class="zm-set-label"><label>Zen Books account</label>
<span class="help">Register account production Melio payments post from. Sandbox never posts.</span></div>
<div class="zm-set-field"><select name="zenbooks_account_id"><option value="0">First bank account</option>
<?php try { $zbr = $zenBooksInstalled ? $db->Execute("SELECT account_id, name FROM " . (defined('DB_PREFIX') ? DB_PREFIX : '') . "zenx_checks_bank_accounts WHERE active = 1 ORDER BY sort_order, account_id") : null;
while ($zbr !== null && !$zbr->EOF) { ?><option value="<?php echo (int)$zbr->fields['account_id']; ?>"<?php echo (int)$pub['zenbooks_account_id'] === (int)$zbr->fields['account_id'] ? ' selected' : ''; ?>><?php echo zm_e($zbr->fields['name']); ?></option><?php $zbr->MoveNext(); } } catch (Throwable $e) {} ?>
</select></div></div>
<div class="zm-savebar"><span class="hint">Secrets save masked and are never logged.</span>
<button type="submit" class="good">Save settings</button></div>
</form>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_MELIO, 'tab=settings'); ?>" style="margin-top:14px">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="zm_action" value="test_connection">
<button type="submit">Test connection (read-only)</button>
<span class="hint">Calls Melio GET /limitations. Moves no money.
<?php if (($pub['last_test_at'] ?? '') !== '') { ?>Last test <?php echo zm_e($pub['last_test_at']); ?>: <?php echo zm_e($pub['last_test_result']); ?><?php } ?></span>
</form>
</div>
<div class="zm-card"><h2>Admin security (MFA, passwords, bot protection)</h2>
<?php $zmMfaOn = defined('MFA_ENABLED') && MFA_ENABLED === 'True';
$zmMyMfa = 'none';
try { require_once dirname(__DIR__) . '/catalog/includes/classes/ZenxMelioSecurity.php';
    $zmMyMfa = ZenxMelioSecurity::mfaState($aid); } catch (Throwable $e) {} ?>
<p><strong>MFA for this store:</strong> <?php echo $zmMfaOn ? 'ON — authenticator app required for every admin, every login' : 'NOT switched on yet'; ?> ·
<strong>Your MFA:</strong> <?php echo $zmMyMfa === 'totp' ? 'authenticator app enrolled' : zm_e($zmMyMfa) . ' (not enrolled)'; ?></p>
<p class="hint">Rules in force: authenticator-app (TOTP) MFA only — email codes and exemptions are
removed and enrollment is forced with no skip once MFA is on; Zen Cart challenges at every login
(stricter than every 30 days / new device). Admin passwords: 12+ characters, no forced symbols/
numbers, screened against known-breached and common passwords, no 90-day expiry, always typed by
the user. Admin login has honeypot + timing + per-IP rate-limit bot protection (no captcha keys).</p>
<?php if (!$zmMfaOn) { ?>
<p><strong>Safe enrollment sequence (do not flip MFA on blindly):</strong></p>
<ol>
<li>Each admin (Jimmie, Gina, and every other admin account) installs an authenticator app
(Google Authenticator, Microsoft Authenticator, Authy, or 1Password) on their phone.</li>
<li>One admin at a time, while still logged in: flip MFA on in
Configuration &rarr; My Store &rarr; Enable MFA (or ask JP), then log out and back in —
the setup screen forces authenticator enrollment (scan QR, enter the 6-digit code).
There is no skip and no email option.</li>
<li>Confirm that admin can log out and back in with password + app code, and that the
register/POS still works, <em>before</em> the next admin enrolls. Keep one already-enrolled
admin session open during the flip so nobody is locked out.</li>
<li>Service accounts that cannot use an app must be removed or converted — there are no
exempt accounts.</li>
</ol>
<?php } ?>
</div>
<?php } ?>

<?php if ($tab === 'audit') { $rows = ZenxMelioManager::auditRows(); ?>
<div class="zm-card"><h2>Audit Log</h2>
<div class="zm-table-wrap"><table>
<thead><tr><th>When</th><th>Admin</th><th>Action</th><th>Payment</th><th>Detail</th></tr></thead>
<tbody>
<?php if (!$rows) { ?><tr><td colspan="5" class="zm-empty">Nothing yet.</td></tr><?php } ?>
<?php foreach ($rows as $r) { ?>
<tr><td><?php echo zm_e($r['created_at']); ?></td><td><?php echo zm_e($r['admin_name']); ?></td>
<td><?php echo zm_e($r['action']); ?></td><td><?php echo (int)$r['payment_id'] ?: '—'; ?></td>
<td><?php echo zm_e($r['detail']); ?></td></tr>
<?php } ?>
</tbody></table></div></div>
<?php } ?>

<?php if ($tab === 'help') { ?>
<div class="zm-card"><h2>Help — Melio sandbox onboarding &amp; payments (<?php echo ZenxMelioManager::VERSION; ?>)</h2>
<ol>
<li><strong>Settings:</strong> sandbox API key, Sonar publishable key, Entity ID, Enabled, Environment = Sandbox, Test connection (read-only GET /limitations).</li>
<li><strong>Onboarding tab:</strong> Check limitations &amp; entities first (read-only). To create an entity, fill the form — in sandbox use the <em>Prefill fictional sandbox test data</em> button, review it, tick the terms box yourself, then Create entity. The new Entity ID saves to Settings automatically. Check limitations again to see eligibility / missing fields.</li>
<li><strong>Pay-from account:</strong> Payments tab → Add pay-from bank (Plaid) or card in Melio, complete Melio's hosted page, Sync accounts. If it shows NOT verified, use Verify pay-from account; unverified accounts cannot send.</li>
<li><strong>Vendors:</strong> vendor-chooses by email (standard speed), or Save vendor ACH bank. Melio holds routing/account numbers; we store only the Melio account reference + last4, show the last4, and reuse it automatically next payment. Update saved bank replaces it; Remove saved account forgets the reference.</li>
<li><strong>Pay:</strong> Bill Queue → Save draft &amp; pause → Approve → Set up &amp; send → Preview fee + ETA → Send. Every write mints a Sonar session in the same click; if Sonar fails nothing is sent — fix the publishable key and click again, never resubmit without Sonar.</li>
<li><strong>Instant delivery is OFF</strong> (Settings → Allow instant delivery): standard ACH / mailed check / vendor-chooses at standard speed only, enforced server-side. Turn it on only if you deliberately want to pay the fast-delivery cost.</li>
<li><strong>Webhooks (not registered automatically):</strong> Melio developers portal → Developers → Webhooks → add <code><?php echo zm_e($webhookUrl); ?></code>, subscribe to payment/account/entity/limitation events, paste the signing secret in Settings. Until then the receiver answers 503.</li>
<li><strong>Production:</strong> only after Melio approves production — live API key + production publishable key + production entity, Environment = Production, test, sync, verify pay-from, then tick Allow live payments. Sandbox never posts Zen Books; production posts and reverses on failure/cancel.</li>
</ol>
<p class="hint">Vendor bank details and entity tax/DOB are collected and held by Melio — this plugin never
stores routing/account numbers, tax ids, or dates of birth. Amounts are sent to Melio in cents with an
idempotency key on every payment.</p>
</div>
<?php } ?>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
