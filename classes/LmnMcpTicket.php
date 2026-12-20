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
 * Short-lived, single-use tickets for the transfers that do not fit into a JSON-RPC
 * call: database dump download and module ZIP upload. The assistant gets a URL with
 * the ticket and runs curl; the MCP token itself is never put into these links.
 * Only a SHA-256 hash of each ticket is stored.
 */
class LmnMcpTicket
{
    const TTL = 600;
    const MAX_OPEN = 10;
    const KEY = 'LMN_MCP_TICKETS';

    /**
     * @return string the plain ticket (put it into the URL)
     */
    public static function create($purpose, array $params, $ttl = self::TTL)
    {
        $ticket = bin2hex(random_bytes(24));
        $list = self::load();
        $list[hash('sha256', $ticket)] = [
            'purpose' => (string) $purpose,
            'params' => $params,
            'expires' => time() + max(60, (int) $ttl),
        ];
        // Keep only the newest tickets.
        uasort($list, function ($a, $b) {
            return $b['expires'] - $a['expires'];
        });
        self::save(array_slice($list, 0, self::MAX_OPEN, true));

        return $ticket;
    }

    /**
     * Validates and burns a ticket.
     *
     * @return array|null its params, or null when unknown, expired or for another purpose
     */
    public static function consume($ticket, $purpose)
    {
        if (!is_string($ticket) || !preg_match('/^[a-f0-9]{48}$/', $ticket)) {
            return null;
        }
        $hash = hash('sha256', $ticket);
        $list = self::load();
        $found = null;
        foreach ($list as $key => $entry) {
            if (hash_equals($key, $hash)) {
                $found = $entry;
                unset($list[$key]);
                break;
            }
        }
        if ($found === null) {
            return null;
        }
        self::save($list);

        return $found['purpose'] === $purpose ? $found['params'] : null;
    }

    public static function clear()
    {
        return LmnMcpConfig::set(self::KEY, '');
    }

    private static function load()
    {
        $list = json_decode((string) LmnMcpConfig::get(self::KEY), true);
        if (!is_array($list)) {
            return [];
        }
        $now = time();
        foreach ($list as $key => $entry) {
            if (!is_array($entry) || !isset($entry['expires'], $entry['purpose']) || $entry['expires'] < $now) {
                unset($list[$key]);
            }
        }

        return $list;
    }

    private static function save(array $list)
    {
        return LmnMcpConfig::set(self::KEY, $list ? json_encode($list) : '');
    }
}
