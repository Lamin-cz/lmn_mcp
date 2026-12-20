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
 * Time-limited access window plus a long-lived token.
 *
 * The token and the window are independent: activating or deactivating only
 * opens or closes the window, the token stays the same until it is generated
 * again by hand (a client such as a claude.ai custom connector keeps working
 * across sessions). Only a SHA-256 hash of the token is stored; the plain
 * token is shown once in the back office right after it is generated.
 */
class LmnMcpSession
{
    /**
     * Opens the access window. Creates a token only when none exists yet.
     *
     * @return string|null the plain token when a new one was created, null otherwise
     */
    public static function activate($minutes)
    {
        $token = self::hasToken() ? null : self::generateToken();
        LmnMcpConfig::set('LMN_MCP_EXPIRES', time() + self::clampMinutes($minutes) * 60);
        LmnMcpConfig::set('LMN_MCP_STARTED', time());
        // Requests of this session are the audit rows above this id (timezone-independent).
        LmnMcpConfig::set('LMN_MCP_LOG_FROM', LmnMcpAudit::lastId());

        return $token;
    }

    /**
     * Replaces the token (the old one stops working at once); the window is left as it is.
     *
     * @return string the plain token
     */
    public static function generateToken()
    {
        $token = 'lmn_' . bin2hex(random_bytes(32));
        LmnMcpConfig::set('LMN_MCP_TOKEN_HASH', hash('sha256', $token));
        LmnMcpConfig::set('LMN_MCP_TOKEN_HINT', substr($token, -4));
        LmnMcpConfig::set('LMN_MCP_TOKEN_CREATED', time());

        return $token;
    }

    public static function hasToken()
    {
        return (string) LmnMcpConfig::get('LMN_MCP_TOKEN_HASH') !== '';
    }

    public static function tokenCreatedAt()
    {
        return (int) LmnMcpConfig::get('LMN_MCP_TOKEN_CREATED');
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

    /**
     * Closes the window; the token is kept for the next activation.
     */
    public static function deactivate()
    {
        return LmnMcpConfig::set('LMN_MCP_EXPIRES', 0);
    }

    public static function expiresAt()
    {
        return (int) LmnMcpConfig::get('LMN_MCP_EXPIRES');
    }

    public static function isActive()
    {
        return self::hasToken() && self::expiresAt() > time();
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
