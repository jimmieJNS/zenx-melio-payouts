<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

class ScriptedInstaller extends ScriptedInstallBase
{
    protected function executeInstall()
    {
        global $db;
        if (!defined('IS_ADMIN_FLAG')) define('IS_ADMIN_FLAG', true);
        require_once dirname(__DIR__) . '/catalog/includes/classes/ZenxMelioManager.php';
        ZenxMelioManager::ensureSchema();
        // Melio security: no periodic (90-day) admin password expiry.
        // Breached/common screening + 12-char minimum replace it
        // (ZenxMelioSecurity). Reversible in Configuration.
        // MFA is deliberately NOT flipped here: admins must enroll an
        // authenticator app first (see INSTRUCTIONS.md) so nobody is
        // locked out by an install/upgrade.
        try {
            $db->Execute("UPDATE " . TABLE_CONFIGURATION
                . " SET configuration_value = '0'"
                . " WHERE configuration_key = 'PADSS_PWD_EXPIRY_ENFORCED'");
        } catch (Throwable $e) {
        }
        zen_deregister_admin_pages(['toolsZenxMelio']);
        zen_register_admin_page('toolsZenxMelio', 'BOX_TOOLS_ZENX_MELIO',
            'FILENAME_ZENX_MELIO', '', 'tools', 'Y', 25);
        $db->Execute("INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES . " (profile_id, page_key)"
            . " VALUES (1, 'toolsZenxMelio')");
        parent::executeInstall();
    }
    protected function executeUpgrade($oldVersion = null)
    {
        $this->executeInstall();
        parent::executeUpgrade($oldVersion);
    }
    protected function executeUninstall()
    {
        // Payment/audit/settings data kept on uninstall (financial records).
        zen_deregister_admin_pages(['toolsZenxMelio']);
        parent::executeUninstall();
    }
}
