<?php
/** zenX Melio Payouts: filenames + tables. */
if (!defined('FILENAME_ZENX_MELIO')) define('FILENAME_ZENX_MELIO', 'zenx_melio');
if (!defined('FILENAME_ZENX_MELIO_WEBHOOK')) define('FILENAME_ZENX_MELIO_WEBHOOK', 'zenx_melio_webhook');
if (!defined('TABLE_ZENX_MELIO_SETTINGS')) define('TABLE_ZENX_MELIO_SETTINGS', DB_PREFIX . 'zenx_melio_settings');
if (!defined('TABLE_ZENX_MELIO_PAYMENTS')) define('TABLE_ZENX_MELIO_PAYMENTS', DB_PREFIX . 'zenx_melio_payments');
if (!defined('TABLE_ZENX_MELIO_VENDORS')) define('TABLE_ZENX_MELIO_VENDORS', DB_PREFIX . 'zenx_melio_vendors');
if (!defined('TABLE_ZENX_MELIO_AUDIT')) define('TABLE_ZENX_MELIO_AUDIT', DB_PREFIX . 'zenx_melio_audit');
