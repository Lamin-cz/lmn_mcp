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
 * Time-limited access window. Only a SHA-256 hash of the token is stored;
 * the plain token is shown once in the back office right after activation.
 */
class LmnMcpSession
{
    public static function activate($minutes)
    {
        $token = 'lmn_' . bin2hex(random_bytes(32));
        LmnMcpConfig::set('LMN_MCP_TOKEN_HASH', hash('sha256', $token));
        LmnMcpConfig::set('LMN_MCP_TOKEN_HINT', substr($token, -4));
        LmnMcpConfig::set('LMN_MCP_EXPIRES', time() + self::clampMinutes($minutes) * 60);
        LmnMcpConfig::set('LMN_MCP_STARTED', time());
        // Requests of this session are the audit rows above this id (timezone-independent).
        LmnMcpConfig::set('LMN_MCP_LOG_FROM', LmnMcpAudit::lastId());

        return $token;
    }

    public static function extend($minutes)
    {
        if (!self::isActive()) {
            return false;
        }
        $expires = self::expiresAt() + self::clampMinutes($minutes) * 60;
        $expires = min($expires, time() + LmnMcpConfig::MAX_DURATION * 60);

        return LmnMcpConfig::set('LMN_MCP_EXPIRES', $expires);
    }

    public static function deactivate()
    {
        LmnMcpConfig::set('LMN_MCP_EXPIRES', 0);
        LmnMcpConfig::set('LMN_MCP_TOKEN_HASH', '');
        LmnMcpConfig::set('LMN_MCP_TOKEN_HINT', '');

        return true;
    }

    public static function expiresAt()
    {
        return (int) LmnMcpConfig::get('LMN_MCP_EXPIRES');
    }

    public static function isActive()
    {
        return LmnMcpConfig::get('LMN_MCP_TOKEN_HASH') !== '' && self::expiresAt() > time();
    }

    public static function remainingSeconds()
    {
        return self::isActive() ? self::expiresAt() - time() : 0;
    }

    public static function startedAt()
    {
        return (int) LmnMcpConfig::get('LMN_MCP_STARTED');
    }

    public static function verifyToken($token)
    {
        $hash = (string) LmnMcpConfig::get('LMN_MCP_TOKEN_HASH');
        if ($hash === '' || !is_string($token) || $token === '') {
            return false;
        }

        return hash_equals($hash, hash('sha256', $token));
    }

    public static function clampMinutes($minutes)
    {
        return max(1, min(LmnMcpConfig::MAX_DURATION, (int) $minutes));
    }
}
