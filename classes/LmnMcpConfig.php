<?php
/**
 * LMN MCP connector
 *
 * @author    Roman Pospíšilík
 * @license   PolyForm-Shield-1.0.0 https://polyformproject.org/licenses/shield/1.0.0
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Global (shop-independent) module settings.
 */
class LmnMcpConfig
{
    const DEFAULT_MASK_COLUMNS = 'email,passwd,password,secure_key,reset_password_token,phone,phone_mobile,address1,address2,postcode,firstname,lastname,company,vat_number,dni,siret,ape,birthday,ip_address,ip_registration_newsletter,api_key,token,secret,customer_email,address.city,address.other,customer.note,customer.website,orders.note,order_invoice.note,customer_message.message,customer_message.user_agent,message.message';

    /** Entries added to DEFAULT_MASK_COLUMNS in 0.3.0 (merged into existing settings on upgrade). */
    const MASK_COLUMNS_0_3_0 = 'customer_email,address.city,address.other,customer.note,customer.website,orders.note,order_invoice.note,customer_message.message,customer_message.user_agent,message.message';

    /** Hard cap for one session window, in minutes. */
    const MAX_DURATION = 480;

    public static function defaults()
    {
        return [
            'LMN_MCP_DURATION' => 30,
            'LMN_MCP_IP_WHITELIST' => '',
            'LMN_MCP_REQUIRE_HTTPS' => 1,
            // Accept the token as ?token= in the URL (clients that cannot send headers, e.g. claude.ai connectors)
            'LMN_MCP_URL_TOKEN' => 0,
            'LMN_MCP_MASK_PII' => 1,
            'LMN_MCP_MASK_SECRETS' => 1,
            'LMN_MCP_MASK_COLUMNS' => self::DEFAULT_MASK_COLUMNS,
            'LMN_MCP_MAX_ROWS' => 500,
            'LMN_MCP_QUERY_TIMEOUT' => 10,
            'LMN_MCP_RATE_LIMIT' => 120,
            'LMN_MCP_RO_USER' => '',
            'LMN_MCP_RO_PASS' => '',
            // Phase 2: write proposals approved in the back office
            'LMN_MCP_ALLOW_WRITES' => 0,
            'LMN_MCP_WRITE_MAX_ROWS' => 1000,
            // Phase 3: database dump for a local copy
            'LMN_MCP_ALLOW_DUMP' => 0,
            // Phase 4: module ZIP uploads approved in the back office
            'LMN_MCP_MODULE_INSTALL' => 0,
            'LMN_MCP_MODULE_UPGRADE' => 0,
            'LMN_MCP_MODULE_PATTERN' => '',
            // Reading module / theme / override files
            'LMN_MCP_ALLOW_FILES' => 1,
            'LMN_MCP_TICKETS' => '',
            'LMN_MCP_TOKEN_HASH' => '',
            'LMN_MCP_TOKEN_HINT' => '',
            'LMN_MCP_TOKEN_CREATED' => 0,
            'LMN_MCP_EXPIRES' => 0,
            'LMN_MCP_STARTED' => 0,
            'LMN_MCP_LOG_FROM' => 0,
        ];
    }

    public static function get($key)
    {
        $value = Configuration::getGlobalValue($key);
        if ($value === false || $value === null) {
            $defaults = self::defaults();

            return isset($defaults[$key]) ? $defaults[$key] : false;
        }

        return $value;
    }

    public static function getInt($key, $min, $max)
    {
        return max($min, min($max, (int) self::get($key)));
    }

    public static function set($key, $value)
    {
        return Configuration::updateGlobalValue($key, $value);
    }

    public static function installDefaults()
    {
        foreach (self::defaults() as $key => $value) {
            if (Configuration::getGlobalValue($key) === false) {
                self::set($key, $value);
            }
        }

        return true;
    }

    public static function uninstall()
    {
        foreach (array_keys(self::defaults()) as $key) {
            Configuration::deleteByName($key);
        }

        return true;
    }

    /**
     * Module name patterns allowed for uploads ("*" wildcard); empty list = any module.
     *
     * @return string[]
     */
    public static function modulePatterns()
    {
        $parts = preg_split('/[\s,;]+/', strtolower((string) self::get('LMN_MCP_MODULE_PATTERN')), -1, PREG_SPLIT_NO_EMPTY);

        return $parts ?: [];
    }

    public static function moduleAllowed($name)
    {
        $name = strtolower((string) $name);
        if ($name === 'lmn_mcp') {
            return false; // the connector never replaces itself
        }
        $patterns = self::modulePatterns();
        if (!$patterns) {
            return true;
        }
        foreach ($patterns as $pattern) {
            if ($pattern === $name || fnmatch($pattern, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return string[]
     */
    public static function ipWhitelist()
    {
        $raw = (string) self::get('LMN_MCP_IP_WHITELIST');
        $parts = preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY);

        return $parts ?: [];
    }

    /**
     * Supports exact IPv4/IPv6 addresses and IPv4 CIDR ranges (e.g. 192.168.0.0/24).
     */
    public static function ipAllowed($ip)
    {
        $list = self::ipWhitelist();
        if (!$list) {
            return true;
        }
        foreach ($list as $entry) {
            if (strpos($entry, '/') === false) {
                if (strcasecmp($entry, $ip) === 0) {
                    return true;
                }
                continue;
            }
            list($subnet, $bits) = explode('/', $entry, 2);
            $ipLong = ip2long($ip);
            $subnetLong = ip2long($subnet);
            $bits = (int) $bits;
            if ($ipLong === false || $subnetLong === false || $bits < 0 || $bits > 32) {
                continue;
            }
            $mask = $bits === 0 ? 0 : (~0 << (32 - $bits)) & 0xFFFFFFFF;
            if (($ipLong & $mask) === ($subnetLong & $mask)) {
                return true;
            }
        }

        return false;
    }
}
