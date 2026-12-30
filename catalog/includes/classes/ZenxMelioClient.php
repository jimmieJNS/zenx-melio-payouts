<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/** Melio B2B Payouts API client (v1.3.8).
 * Production hard-blocked unless environment=production,
 * allow_live_payments=1, and saved key is a live key.
 * Sonar: browser mints a session token in the same user action and
 * posts it as sonar_token; we forward it as Melio-Sonar-Token on the
 * write calls Melio requires it on (POST/PATCH /entities,
 * POST /accounts, POST /accounts/link, POST /accounts/{id}/verify/link,
 * POST /payments). The token is never stored or logged.
 * Bank numbers / tax ids pass in memory only. */
class ZenxMelioClient
{
    private array $s;
    public function __construct(array $settings) { $this->s = $settings; }
    public function baseUrl(): string { return $this->environment() === 'production' ? 'https://api.melio.com/v2' : 'https://api.staging01.melio.com/v2'; }
    public function sonarScriptUrl(): string { return $this->environment() === 'production' ? 'https://sonar.melio.com/v1/sonar-sdk.js' : 'https://sonar.staging01.melio.com/v1/sonar-sdk.js'; }
    public function environment(): string { return ($this->s['environment'] ?? 'sandbox') === 'production' ? 'production' : 'sandbox'; }
    public function entityId(): string { return trim((string)($this->s['entity_id'] ?? '')) ?: 'me'; }
    public function publishableKey(): string { return trim((string)($this->s['publishable_key'] ?? '')); }
    public function ready(): array
    {
        if (($this->s['enabled'] ?? '0') !== '1') return [false, 'Melio is turned off in Settings.'];
        $key = trim((string)($this->s['api_key'] ?? ''));
        if ($key === '') return [false, 'No Melio API key saved yet. Add it in Settings.'];
        if ($this->environment() === 'production' && strpos($key, 'melio_sk_live_') !== 0) {
            return [false, 'Production is blocked: the saved key is not a Melio live key. Save the production key Melio issues first.'];
        }
        if ($this->environment() === 'sandbox' && strpos($key, 'melio_sk_live_') === 0) {
            return [false, 'Sandbox is blocked: the saved key is a live key. Use the sandbox key for testing.'];
        }
        return [true, ''];
    }
    public function sendReady(): array
    {
        [$ok, $err] = $this->ready();
        if (!$ok) return [false, $err];
        if ($this->environment() === 'production' && ($this->s['allow_live_payments'] ?? '0') !== '1') {
            return [false, 'Production sending is blocked: tick Allow live payments in Settings only after the production key is saved and tested.'];
        }
        return [true, ''];
    }
    public function sonarReady(string $token): array
    {
        if ($this->publishableKey() === '') {
            return [false, 'No Sonar publishable key saved in Settings yet — Melio requires a Sonar session on this action. Add the publishable key, then try again.'];
        }
        if (!self::validSonarToken($token)) {
            return [false, 'Sonar session token missing or malformed. Reload this page and click the button again so a fresh Sonar session is minted in the same action (nothing was sent to Melio).'];
        }
        return [true, ''];
    }
    public static function validSonarToken(string $token): bool
    {
        $token = trim($token);
        return strlen($token) >= 20 && strlen($token) <= 8192
            && (bool)preg_match('/^[A-Za-z0-9._~+\/=:-]+$/', $token);
    }
    public function testConnection(): array
    {
        [$ok, $err] = $this->ready();
        if (!$ok) return [false, $err, null, 0];
        [$ok, $msg, $data, $code] = $this->request('GET', '/limitations');
        if ($ok) $msg = 'Connected to Melio ' . $this->environment() . ' (HTTP ' . $code . '). Read-only test; no money moved.';
        return [$ok, $msg, $data, $code];
    }
    public function limitations(): array { [$ok,$err]=$this->ready(); return $ok ? $this->request('GET','/limitations') : [false,$err,null,0]; }
    public function listEntities(): array { [$ok,$err]=$this->ready(); return $ok ? $this->request('GET','/entities?limit=50') : [false,$err,null,0]; }
    public function getEntity(string $id): array { [$ok,$err]=$this->ready(); return $ok ? $this->request('GET','/entities/'.rawurlencode($id)) : [false,$err,null,0]; }
    public function createEntity(array $body, string $idem, string $sonar): array
    {
        [$ok,$err]=$this->ready(); if (!$ok) return [false,$err,null,0];
        [$ok,$err]=$this->sonarReady($sonar); if (!$ok) return [false,$err,null,0];
        // Business creation must NOT carry Melio-Entity-Id: Melio
        // answers HTTP 400 VALIDATION_ERROR ("A business can only
        // add user entities (type: user); send a business without
        // Melio-Entity-Id") when the header names an existing entity.
        return $this->request('POST','/entities',$body,$idem,$sonar,false);
    }
    public function updateEntity(string $id, array $body, string $sonar): array
    {
        [$ok,$err]=$this->ready(); if (!$ok) return [false,$err,null,0];
        [$ok,$err]=$this->sonarReady($sonar); if (!$ok) return [false,$err,null,0];
        return $this->request('PATCH','/entities/'.rawurlencode($id),$body,null,$sonar);
    }
    public function listAccountsPage(string $cursor = ''): array
    {
        [$ok,$err]=$this->ready(); if (!$ok) return [false,$err,null,0];
        $path = '/accounts?limit=50' . ($cursor !== '' ? '&startingAfter=' . rawurlencode($cursor) : '');
        return $this->request('GET',$path);
    }
    public function listAccounts(): array { return $this->listAccountsPage(''); }
    public function getAccount(string $id): array { [$ok,$err]=$this->ready(); return $ok ? $this->request('GET','/accounts/'.rawurlencode($id)) : [false,$err,null,0]; }
    public function createAccountLink(string $type, string $sonar): array
    {
        [$ok,$err]=$this->ready(); if (!$ok) return [false,$err,null,0];
        [$ok,$err]=$this->sonarReady($sonar); if (!$ok) return [false,$err,null,0];
        return $this->request('POST','/accounts/link',['type'=>$type==='card'?'card':'plaid'],null,$sonar);
    }
    public function verifyAccountLink(string $accountId, string $sonar): array
    {
        [$ok,$err]=$this->ready(); if (!$ok) return [false,$err,null,0];
        [$ok,$err]=$this->sonarReady($sonar); if (!$ok) return [false,$err,null,0];
        return $this->request('POST','/accounts/'.rawurlencode($accountId).'/verify/link',new stdClass(),null,$sonar);
    }
    public function createExternalAccount(array $body, string $idem, string $sonar = ''): array
    {
        [$ok,$err]=$this->ready(); if (!$ok) return [false,$err,null,0];
        [$ok,$err]=$this->sonarReady($sonar); if (!$ok) return [false,$err,null,0];
        return $this->request('POST','/accounts',$body,$idem,$sonar);
    }
    public function feeCalculator(array $body): array { [$ok,$err]=$this->ready(); return $ok ? $this->request('POST','/tools/fee-calculator',$body) : [false,$err,null,0]; }
    public function deliveryEta(array $body): array { [$ok,$err]=$this->ready(); return $ok ? $this->request('POST','/tools/delivery-eta',$body) : [false,$err,null,0]; }
    public function createPayment(array $body, string $idem, string $sonar = ''): array
    {
        [$ok,$err]=$this->sendReady(); if (!$ok) return [false,$err,null,0];
        [$ok,$err]=$this->sonarReady($sonar); if (!$ok) return [false,$err,null,0];
        return $this->request('POST','/payments',$body,$idem,$sonar);
    }
    public function getPayment(string $id): array { [$ok,$err]=$this->ready(); return $ok ? $this->request('GET','/payments/'.rawurlencode($id)) : [false,$err,null,0]; }
    public function cancelPayment(string $id): array { [$ok,$err]=$this->sendReady(); return $ok ? $this->request('POST','/payments/'.rawurlencode($id).'/cancel',new stdClass()) : [false,$err,null,0]; }
    private function request(string $method, string $path, $body = null, ?string $idem = null, string $sonar = '', bool $entityHeader = true): array
    {
        $headers = ['api-key: ' . trim((string)$this->s['api_key']),
            'Accept: application/json', 'User-Agent: zenX-Melio-Payouts/1.3.7 (Zen Cart)'];
        if ($entityHeader) $headers[] = 'Melio-Entity-Id: ' . $this->entityId();
        if ($body !== null) $headers[] = 'Content-Type: application/json';
        if ($idem) $headers[] = 'Idempotency-Key: ' . $idem;
        if ($sonar !== '' && self::validSonarToken($sonar)) $headers[] = 'Melio-Sonar-Token: ' . trim($sonar);
        $ch = curl_init($this->baseUrl() . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlErr = curl_error($ch); curl_close($ch);
        if ($raw === false) return [false, 'Connection failed: ' . $curlErr, null, 0];
        $json = json_decode((string)$raw, true);
        if ($code >= 200 && $code < 300) return [true, 'OK (HTTP ' . $code . ')', $json, $code];
        $msg = ''; $errCode = '';
        if (is_array($json)) {
            $msg = (string)($json['message'] ?? '');
            $errCode = (string)($json['code'] ?? '');
            if (isset($json['error']) && is_array($json['error'])) {
                if ($msg === '') $msg = (string)($json['error']['message'] ?? '');
                if ($errCode === '') $errCode = (string)($json['error']['code'] ?? '');
            } elseif ($msg === '' && isset($json['error']) && is_string($json['error'])) $msg = $json['error'];
            $details = $json['details'] ?? ($json['error']['details'] ?? null);
            if (is_array($details)) {
                $bits = [];
                foreach ($details as $d) {
                    if (is_array($d)) $bits[] = trim((string)($d['field'] ?? $d['path'] ?? '') . ' ' . (string)($d['message'] ?? $d['code'] ?? ''));
                    elseif (is_string($d)) $bits[] = $d;
                    if (count($bits) >= 4) break;
                }
                $bits = array_filter(array_map('trim', $bits));
                if ($bits) $msg .= ($msg !== '' ? ' — ' : '') . implode('; ', $bits);
            }
        }
        $hint = $code === 401 ? ' Sandbox and production keys are different; check Environment matches the key Melio issued.' : '';
        if ($errCode === 'SONAR_TOKEN_ALREADY_USED') {
            $hint = ' Sonar sessions are single-use — click again so fresh sessions are minted for each Melio write in this action.';
        }
        if ($errCode === 'INVALID_SONAR_TOKEN') {
            $hint = ' The Sonar session was invalid or expired — reload the page and click again so a fresh Sonar session is minted in the same action. Do not resubmit without Sonar.';
        }
        return [false, 'Melio answered HTTP ' . $code . ($errCode !== '' ? ' ' . $errCode : '')
            . ($msg !== '' ? ': ' . $msg : '') . '.' . $hint, $json, $code];
    }
}
