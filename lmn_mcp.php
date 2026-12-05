<?php
/**
 * LMN MCP connector
 *
 * Time-limited, read-only MCP (Model Context Protocol) endpoint that lets an
 * AI coding assistant inspect a PrestaShop shop during module development.
 *
 * @author    Roman Pospíšilík
 * @license   PolyForm-Shield-1.0.0 https://polyformproject.org/licenses/shield/1.0.0
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/classes/LmnMcpConfig.php';
require_once __DIR__ . '/classes/LmnMcpSession.php';
require_once __DIR__ . '/classes/LmnMcpAudit.php';
require_once __DIR__ . '/classes/LmnMcpSqlGuard.php';
require_once __DIR__ . '/classes/LmnMcpMasker.php';
require_once __DIR__ . '/classes/LmnMcpPiiGuard.php';
require_once __DIR__ . '/classes/LmnMcpDb.php';
require_once __DIR__ . '/classes/LmnMcpTools.php';
require_once __DIR__ . '/classes/LmnMcpServer.php';
require_once __DIR__ . '/classes/LmnMcpHttp.php';

class Lmn_Mcp extends Module
{
    const MIN_PHP = '7.1.0';

    public function __construct()
    {
        $this->name = 'lmn_mcp';
        $this->tab = 'administration';
        $this->version = '0.3.0';
        $this->author = 'Roman Pospíšilík';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '1.7.0.0', 'max' => _PS_VERSION_];

        parent::__construct();

        $this->displayName = $this->l('LMN MCP connector');
        $this->description = $this->l('Time-limited, read-only connection for an AI assistant: database queries, logs, modules and cache during development.');
        $this->confirmUninstall = $this->l('Uninstall the connector and delete its audit log?');
    }

    public function install()
    {
        if (version_compare(PHP_VERSION, self::MIN_PHP, '<')) {
            $this->_errors[] = sprintf($this->l('PHP %s or newer is required.'), self::MIN_PHP);

            return false;
        }

        return parent::install()
            && LmnMcpAudit::install()
            && LmnMcpConfig::installDefaults()
            && $this->installStatusTab()
            && $this->registerHook('displayBackOfficeHeader');
    }

    public function uninstall()
    {
        return $this->uninstallStatusTab()
            && LmnMcpAudit::uninstall()
            && LmnMcpConfig::uninstall()
            && parent::uninstall();
    }

    /**
     * Hidden admin controller that serves the live status of the header indicator.
     */
    public function installStatusTab()
    {
        if (Tab::getIdFromClassName('AdminLmnMcpStatus')) {
            return true;
        }
        $tab = new Tab();
        $tab->class_name = 'AdminLmnMcpStatus';
        $tab->module = $this->name;
        $tab->active = true;
        $tab->id_parent = -1;
        $tab->name = [];
        foreach (Language::getLanguages(false) as $lang) {
            $tab->name[(int) $lang['id_lang']] = 'LMN MCP status';
        }

        return (bool) $tab->add();
    }

    public function uninstallStatusTab()
    {
        $idTab = (int) Tab::getIdFromClassName('AdminLmnMcpStatus');
        if (!$idTab) {
            return true;
        }
        $tab = new Tab($idTab);

        return (bool) $tab->delete();
    }

    // ------------------------------------------------------- header indicator

    /**
     * Adds the "AI connected" indicator next to the search box in the back office header
     * while a session is active.
     */
    public function hookDisplayBackOfficeHeader()
    {
        if (!LmnMcpSession::isActive()
            || empty($this->context->employee)
            || !$this->context->employee->isLoggedBack()
        ) {
            return '';
        }

        $data = $this->getIndicatorData();
        $data['config_url'] = $this->context->link->getAdminLink('AdminModules', true, [], ['configure' => $this->name]);
        $data['status_url'] = $this->context->link->getAdminLink('AdminLmnMcpStatus') . '&ajax=1&action=status';
        $data['i18n'] = [
            'title' => $this->l('AI assistant connected'),
            'expired_title' => $this->l('MCP session ended'),
            'token' => $this->l('token'),
            'valid_until' => $this->l('Valid until'),
            'remaining' => $this->l('Remaining'),
            'queries' => $this->l('Queries in this session'),
            'errors' => $this->l('errors'),
            'last_query' => $this->l('Last query'),
            'no_query' => $this->l('none yet'),
            'ago' => $this->l('%s ago'),
            'client' => $this->l('Client'),
            'denied' => $this->l('Refused requests'),
            'manage' => $this->l('Click to manage the connector'),
            'expired' => $this->l('ended'),
        ];

        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
        return '<link rel="stylesheet" href="' . htmlspecialchars($this->assetUrl('css/indicator.css')) . '">'
            . '<script>window.lmnMcpIndicator = ' . json_encode($data, $flags) . ';</script>'
            . '<script src="' . htmlspecialchars($this->assetUrl('js/indicator.js')) . '" defer></script>';
    }

    /** URL of a file in views/, with ?v= changing whenever the file changes (busts the browser cache). */
    private function assetUrl($file)
    {
        return $this->_path . 'views/' . $file . '?v=' . (int) @filemtime(__DIR__ . '/views/' . $file);
    }

    /**
     * Current session state for the header indicator (also served by AdminLmnMcpStatus).
     *
     * @return array
     */
    public function getIndicatorData()
    {
        $active = LmnMcpSession::isActive();
        $expires = LmnMcpSession::expiresAt();
        $started = LmnMcpSession::startedAt();
        $remaining = LmnMcpSession::remainingSeconds();
        $stats = $active ? LmnMcpAudit::sessionStats((int) LmnMcpConfig::get('LMN_MCP_LOG_FROM')) : [];

        return array_merge([
            'active' => $active,
            'remaining' => $remaining,
            // Length of the whole window, for the progress bar; extending prolongs it.
            'total' => $active && $started > 0 && $expires > $started ? $expires - $started : max($remaining, 1),
            'expires_time' => $active ? date('H:i', $expires) : '',
            'expires_date' => $active ? date('j. n.', $expires) : '',
            'expires_today' => $active && date('Y-m-d', $expires) === date('Y-m-d'),
            'token_hint' => $active ? (string) LmnMcpConfig::get('LMN_MCP_TOKEN_HINT') : '',
        ], $stats);
    }

    // ------------------------------------------------------------ back office

    public function getContent()
    {
        $output = '';
        $newToken = null;

        if (Tools::isSubmit('submitLmnMcpActivate')) {
            $newToken = LmnMcpSession::activate((int) LmnMcpConfig::get('LMN_MCP_DURATION'));
            LmnMcpAudit::prune();
            LmnMcpAudit::log(Tools::getRemoteAddr(), 'admin', '', null, 'ok', 'Activated by employee #' . (int) $this->context->employee->id, 0);
            $output .= $this->displayConfirmation($this->l('Connector activated. Copy the token now, it will not be shown again.'));
        } elseif (Tools::isSubmit('submitLmnMcpExtend')) {
            if (LmnMcpSession::extend((int) LmnMcpConfig::get('LMN_MCP_DURATION'))) {
                $output .= $this->displayConfirmation($this->l('Session extended.'));
            } else {
                $output .= $this->displayError($this->l('The connector is not active.'));
            }
        } elseif (Tools::isSubmit('submitLmnMcpDeactivate')) {
            LmnMcpSession::deactivate();
            LmnMcpAudit::log(Tools::getRemoteAddr(), 'admin', '', null, 'ok', 'Deactivated by employee #' . (int) $this->context->employee->id, 0);
            $output .= $this->displayConfirmation($this->l('Connector deactivated.'));
        } elseif (Tools::isSubmit('submitLmnMcpSettings')) {
            $output .= $this->saveSettings();
        } elseif (Tools::isSubmit('submitLmnMcpClearLog')) {
            LmnMcpAudit::clear();
            $output .= $this->displayConfirmation($this->l('Audit log cleared.'));
        }

        return $output . $this->renderPage($newToken);
    }

    private function saveSettings()
    {
        $errors = [];
        $ips = (string) Tools::getValue('LMN_MCP_IP_WHITELIST');
        foreach (preg_split('/[\s,;]+/', $ips, -1, PREG_SPLIT_NO_EMPTY) as $entry) {
            $ip = strpos($entry, '/') !== false ? explode('/', $entry, 2)[0] : $entry;
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                $errors[] = sprintf($this->l('Invalid IP address: %s'), $entry);
            }
        }
        $columns = (string) Tools::getValue('LMN_MCP_MASK_COLUMNS');
        if (!preg_match('/^[A-Za-z0-9_*.,\s]*$/', $columns)) {
            $errors[] = $this->l('Masked columns may contain only letters, digits, underscores, asterisks, dots and commas.');
        }
        $roUser = trim((string) Tools::getValue('LMN_MCP_RO_USER'));
        $roPass = (string) Tools::getValue('LMN_MCP_RO_PASS');
        if ($roPass === '' && $roUser === (string) LmnMcpConfig::get('LMN_MCP_RO_USER')) {
            $roPass = (string) LmnMcpConfig::get('LMN_MCP_RO_PASS'); // keep stored password
        }
        if ($roUser !== '') {
            try {
                $db = new LmnMcpDb(5, $roUser, $roPass);
                unset($db);
            } catch (Exception $e) {
                $errors[] = $this->l('Cannot connect with the read-only database user:') . ' ' . $e->getMessage();
            }
        }
        if ($errors) {
            return $this->displayError(implode('<br>', array_map('htmlspecialchars', $errors)));
        }

        LmnMcpConfig::set('LMN_MCP_DURATION', max(1, min(LmnMcpConfig::MAX_DURATION, (int) Tools::getValue('LMN_MCP_DURATION'))));
        LmnMcpConfig::set('LMN_MCP_IP_WHITELIST', implode(', ', preg_split('/[\s,;]+/', $ips, -1, PREG_SPLIT_NO_EMPTY)));
        LmnMcpConfig::set('LMN_MCP_REQUIRE_HTTPS', (int) (bool) Tools::getValue('LMN_MCP_REQUIRE_HTTPS'));
        LmnMcpConfig::set('LMN_MCP_MASK_PII', (int) (bool) Tools::getValue('LMN_MCP_MASK_PII'));
        LmnMcpConfig::set('LMN_MCP_MASK_SECRETS', (int) (bool) Tools::getValue('LMN_MCP_MASK_SECRETS'));
        LmnMcpConfig::set('LMN_MCP_MASK_COLUMNS', implode(',', preg_split('/[\s,]+/', strtolower($columns), -1, PREG_SPLIT_NO_EMPTY)));
        LmnMcpConfig::set('LMN_MCP_MAX_ROWS', max(1, min(10000, (int) Tools::getValue('LMN_MCP_MAX_ROWS'))));
        LmnMcpConfig::set('LMN_MCP_QUERY_TIMEOUT', max(1, min(300, (int) Tools::getValue('LMN_MCP_QUERY_TIMEOUT'))));
        LmnMcpConfig::set('LMN_MCP_RATE_LIMIT', max(0, min(10000, (int) Tools::getValue('LMN_MCP_RATE_LIMIT'))));
        LmnMcpConfig::set('LMN_MCP_RO_USER', $roUser);
        LmnMcpConfig::set('LMN_MCP_RO_PASS', $roUser === '' ? '' : $roPass);

        return $this->displayConfirmation($this->l('Settings saved.'));
    }

    private function renderPage($newToken)
    {
        $endpoint = $this->context->link->getModuleLink($this->name, 'api', [], true);
        $serverName = 'lmn-' . trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string) Configuration::get('PS_SHOP_DOMAIN'))), '-');
        $tokenForCommand = $newToken ?: '<TOKEN>';

        $mcpJson = LmnMcpServer::json(['mcpServers' => [$serverName => [
            'type' => 'http',
            'url' => $endpoint,
            'headers' => ['X-Lmn-Token' => '${LMN_MCP_TOKEN}'],
        ]]]);

        $dbStatus = null;
        try {
            $db = new LmnMcpDb(5);
            $dbStatus = $db->safety();
        } catch (Exception $e) {
            $dbStatus = ['error' => $e->getMessage()];
        }

        $this->context->smarty->assign([
            'lmn' => [
                'form_action' => $this->context->link->getAdminLink('AdminModules', false)
                    . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name
                    . '&token=' . Tools::getAdminTokenLite('AdminModules'),
                'active' => LmnMcpSession::isActive(),
                'remaining' => LmnMcpSession::remainingSeconds(),
                'expires_at' => LmnMcpSession::isActive() ? date('Y-m-d H:i:s', LmnMcpSession::expiresAt()) : '',
                'token_hint' => (string) LmnMcpConfig::get('LMN_MCP_TOKEN_HINT'),
                'new_token' => $newToken,
                'endpoint' => $endpoint,
                'is_https' => strpos($endpoint, 'https://') === 0,
                'cli_command' => 'claude mcp add --transport http ' . $serverName . ' "' . $endpoint . '" --header "X-Lmn-Token: ' . $tokenForCommand . '"',
                'mcp_json' => $mcpJson,
                'server_name' => $serverName,
                'db_status' => $dbStatus,
                'db_name' => _DB_NAME_,
                'settings' => [
                    'LMN_MCP_DURATION' => (int) LmnMcpConfig::get('LMN_MCP_DURATION'),
                    'LMN_MCP_IP_WHITELIST' => (string) LmnMcpConfig::get('LMN_MCP_IP_WHITELIST'),
                    'LMN_MCP_REQUIRE_HTTPS' => (int) LmnMcpConfig::get('LMN_MCP_REQUIRE_HTTPS'),
                    'LMN_MCP_MASK_PII' => (int) LmnMcpConfig::get('LMN_MCP_MASK_PII'),
                    'LMN_MCP_MASK_SECRETS' => (int) LmnMcpConfig::get('LMN_MCP_MASK_SECRETS'),
                    'LMN_MCP_MASK_COLUMNS' => (string) LmnMcpConfig::get('LMN_MCP_MASK_COLUMNS'),
                    'LMN_MCP_MAX_ROWS' => (int) LmnMcpConfig::get('LMN_MCP_MAX_ROWS'),
                    'LMN_MCP_QUERY_TIMEOUT' => (int) LmnMcpConfig::get('LMN_MCP_QUERY_TIMEOUT'),
                    'LMN_MCP_RATE_LIMIT' => (int) LmnMcpConfig::get('LMN_MCP_RATE_LIMIT'),
                    'LMN_MCP_RO_USER' => (string) LmnMcpConfig::get('LMN_MCP_RO_USER'),
                    'has_ro_pass' => (string) LmnMcpConfig::get('LMN_MCP_RO_PASS') !== '',
                ],
                'my_ip' => Tools::getRemoteAddr(),
                'log' => LmnMcpAudit::latest(50),
                'max_duration' => LmnMcpConfig::MAX_DURATION,
            ],
        ]);

        return $this->display(__FILE__, 'views/templates/admin/configure.tpl');
    }
}
