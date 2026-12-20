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
require_once __DIR__ . '/classes/LmnMcpTicket.php';
require_once __DIR__ . '/classes/LmnMcpWriteGuard.php';
require_once __DIR__ . '/classes/LmnMcpChanges.php';
require_once __DIR__ . '/classes/LmnMcpDump.php';
require_once __DIR__ . '/classes/LmnMcpDiff.php';
require_once __DIR__ . '/classes/LmnMcpModules.php';
require_once __DIR__ . '/classes/LmnMcpFiles.php';

class Lmn_Mcp extends Module
{
    const MIN_PHP = '7.1.0';

    public function __construct()
    {
        $this->name = 'lmn_mcp';
        $this->tab = 'administration';
        $this->version = '0.5.0';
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
            && LmnMcpChanges::install()
            && LmnMcpModules::install()
            && LmnMcpConfig::installDefaults()
            && $this->installStatusTab()
            && $this->registerHook('displayBackOfficeHeader');
    }

    public function uninstall()
    {
        return $this->uninstallStatusTab()
            && LmnMcpAudit::uninstall()
            && LmnMcpChanges::uninstall()
            && LmnMcpModules::uninstall()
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
        $idEmployee = (int) $this->context->employee->id;

        if (Tools::isSubmit('submitLmnMcpDump')) {
            $this->downloadDump(); // streams the file and exits
        }

        // Second step of a module upload: a fresh request, so the new module class is loaded.
        $finish = LmnMcpModules::get((int) Tools::getValue('lmnMcpFinishUpload'));
        if ($finish && $finish['status'] === 'files_replaced') { // not again on a page reload
            $res = LmnMcpModules::finish((int) $finish['id_lmn_mcp_upload']);
            $output .= $res['ok']
                ? $this->displayConfirmation($this->l('Module updated.') . ' ' . htmlspecialchars($res['message']))
                : $this->displayError($this->l('Module installation/upgrade failed. You can roll it back below.') . ' ' . htmlspecialchars($res['message']));
        }

        if (Tools::isSubmit('submitLmnMcpChange')) {
            $id = (int) Tools::getValue('id_change');
            $changes = new LmnMcpChanges();
            switch ((string) Tools::getValue('change_action')) {
                case 'execute':
                    $res = $changes->execute($id, $idEmployee);
                    break;
                case 'dryrun':
                    $res = $changes->redryRun($id);
                    break;
                case 'reject':
                    $res = LmnMcpChanges::reject($id, $idEmployee);
                    break;
                case 'undo':
                    $res = $changes->undo($id, $idEmployee);
                    break;
                default:
                    $res = ['ok' => false, 'message' => 'Unknown action.'];
            }
            LmnMcpAudit::log(Tools::getRemoteAddr(), 'admin', 'change #' . $id, null, $res['ok'] ? 'ok' : 'error', Tools::getValue('change_action') . ' by employee #' . $idEmployee . ': ' . $res['message'], 0);
            $output .= $res['ok'] ? $this->displayConfirmation(htmlspecialchars($res['message'])) : $this->displayError(htmlspecialchars($res['message']));
        } elseif (Tools::isSubmit('submitLmnMcpUpload')) {
            $id = (int) Tools::getValue('id_upload');
            $action = (string) Tools::getValue('upload_action');
            switch ($action) {
                case 'apply':
                    $res = LmnMcpModules::applyFiles($id, $idEmployee);
                    break;
                case 'reject':
                    $res = LmnMcpModules::reject($id, $idEmployee);
                    break;
                case 'rollback':
                    $res = LmnMcpModules::rollback($id, $idEmployee);
                    break;
                default:
                    $res = ['ok' => false, 'message' => 'Unknown action.'];
            }
            LmnMcpAudit::log(Tools::getRemoteAddr(), 'admin', 'upload #' . $id, null, $res['ok'] ? 'ok' : 'error', $action . ' by employee #' . $idEmployee . ': ' . $res['message'], 0);
            if ($action === 'apply' && $res['ok']) {
                Tools::redirectAdmin($this->configUrl() . '&lmnMcpFinishUpload=' . $id . '#lmn-uploads');
            }
            $output .= $res['ok'] ? $this->displayConfirmation(htmlspecialchars($res['message'])) : $this->displayError(htmlspecialchars($res['message']));
        } elseif (Tools::isSubmit('submitLmnMcpActivate')) {
            LmnMcpTicket::clear();
            $newToken = LmnMcpSession::activate((int) LmnMcpConfig::get('LMN_MCP_DURATION'));
            LmnMcpAudit::prune();
            LmnMcpAudit::log(Tools::getRemoteAddr(), 'admin', '', null, 'ok', 'Activated by employee #' . $idEmployee . ($newToken ? ' (new token)' : ''), 0);
            $output .= $this->displayConfirmation($newToken
                ? $this->l('Connector activated. Copy the token now, it will not be shown again.')
                : $this->l('Connector activated. The token is unchanged, connected clients keep working.'));
        } elseif (Tools::isSubmit('submitLmnMcpNewToken')) {
            LmnMcpTicket::clear();
            $newToken = LmnMcpSession::generateToken();
            LmnMcpAudit::log(Tools::getRemoteAddr(), 'admin', '', null, 'ok', 'New token generated by employee #' . $idEmployee, 0);
            $output .= $this->displayConfirmation($this->l('New token generated, the previous one no longer works. Copy it now, it will not be shown again.'));
        } elseif (Tools::isSubmit('submitLmnMcpExtend')) {
            if (LmnMcpSession::extend((int) LmnMcpConfig::get('LMN_MCP_DURATION'))) {
                $output .= $this->displayConfirmation($this->l('Session extended.'));
            } else {
                $output .= $this->displayError($this->l('The connector is not active.'));
            }
        } elseif (Tools::isSubmit('submitLmnMcpDeactivate')) {
            LmnMcpSession::deactivate();
            LmnMcpTicket::clear();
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
        $modulePattern = (string) Tools::getValue('LMN_MCP_MODULE_PATTERN');
        if (!preg_match('/^[A-Za-z0-9_*\-,;\s]*$/', $modulePattern)) {
            $errors[] = $this->l('Allowed modules may contain only module names, the * wildcard and commas.');
        }
        if ($errors) {
            return $this->displayError(implode('<br>', array_map('htmlspecialchars', $errors)));
        }
        LmnMcpConfig::set('LMN_MCP_ALLOW_WRITES', (int) (bool) Tools::getValue('LMN_MCP_ALLOW_WRITES'));
        LmnMcpConfig::set('LMN_MCP_WRITE_MAX_ROWS', max(1, min(100000, (int) Tools::getValue('LMN_MCP_WRITE_MAX_ROWS'))));
        LmnMcpConfig::set('LMN_MCP_ALLOW_DUMP', (int) (bool) Tools::getValue('LMN_MCP_ALLOW_DUMP'));
        LmnMcpConfig::set('LMN_MCP_ALLOW_FILES', (int) (bool) Tools::getValue('LMN_MCP_ALLOW_FILES'));
        LmnMcpConfig::set('LMN_MCP_MODULE_INSTALL', (int) (bool) Tools::getValue('LMN_MCP_MODULE_INSTALL'));
        LmnMcpConfig::set('LMN_MCP_MODULE_UPGRADE', (int) (bool) Tools::getValue('LMN_MCP_MODULE_UPGRADE'));
        LmnMcpConfig::set('LMN_MCP_MODULE_PATTERN', implode(', ', preg_split('/[\s,;]+/', strtolower($modulePattern), -1, PREG_SPLIT_NO_EMPTY)));

        LmnMcpConfig::set('LMN_MCP_DURATION', max(1, min(LmnMcpConfig::MAX_DURATION, (int) Tools::getValue('LMN_MCP_DURATION'))));
        LmnMcpConfig::set('LMN_MCP_IP_WHITELIST', implode(', ', preg_split('/[\s,;]+/', $ips, -1, PREG_SPLIT_NO_EMPTY)));
        LmnMcpConfig::set('LMN_MCP_REQUIRE_HTTPS', (int) (bool) Tools::getValue('LMN_MCP_REQUIRE_HTTPS'));
        LmnMcpConfig::set('LMN_MCP_URL_TOKEN', (int) (bool) Tools::getValue('LMN_MCP_URL_TOKEN'));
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

    /** Legacy configure URL with token (also works where AdminModules is a Symfony page). */
    private function configUrl()
    {
        return $this->context->link->getAdminLink('AdminModules', false)
            . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name
            . '&token=' . Tools::getAdminTokenLite('AdminModules');
    }

    /**
     * Dump download from the back office (the employee may switch anonymisation off).
     */
    private function downloadDump()
    {
        $options = [
            'profile' => (string) Tools::getValue('dump_profile', 'catalog'),
            'exclude' => preg_split('/[\s,;]+/', (string) Tools::getValue('dump_exclude'), -1, PREG_SPLIT_NO_EMPTY),
            'max_table_mb' => (int) Tools::getValue('dump_max_table_mb'),
            'anonymize' => (bool) Tools::getValue('dump_anonymize'),
            'local_domain' => (string) Tools::getValue('dump_local_domain'),
            'disable_mail' => (bool) Tools::getValue('dump_disable_mail'),
        ];
        LmnMcpAudit::log(Tools::getRemoteAddr(), 'admin', 'dump', $options, 'ok', 'Dump downloaded by employee #' . (int) $this->context->employee->id, 0);
        try {
            LmnMcpDump::validateOptions($options);
            $dump = new LmnMcpDump($options, LmnMcpMasker::fromConfig(), _DB_PREFIX_);
            LmnMcpHttp::streamDump($dump, preg_replace('/[^a-z0-9]+/', '-', strtolower(_DB_NAME_)) . '-' . $options['profile'] . '-' . date('Ymd-His'));
        } catch (Exception $e) {
            if (!headers_sent()) {
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Dump failed: ' . $e->getMessage();
            }
        }
        exit;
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

        $diffUpload = null;
        $diffs = [];
        if ((int) Tools::getValue('lmnMcpDiff')) {
            $diffUpload = LmnMcpModules::get((int) Tools::getValue('lmnMcpDiff'));
            if ($diffUpload) {
                $diffs = LmnMcpModules::diffs((int) $diffUpload['id_lmn_mcp_upload']);
            }
        }

        $this->context->smarty->assign([
            'lmn' => [
                'form_action' => $this->configUrl(),
                'active' => LmnMcpSession::isActive(),
                'remaining' => LmnMcpSession::remainingSeconds(),
                'expires_at' => LmnMcpSession::isActive() ? date('Y-m-d H:i:s', LmnMcpSession::expiresAt()) : '',
                'token_hint' => (string) LmnMcpConfig::get('LMN_MCP_TOKEN_HINT'),
                'new_token' => $newToken,
                'endpoint' => $endpoint,
                'is_https' => strpos($endpoint, 'https://') === 0,
                'has_token' => LmnMcpSession::hasToken(),
                'token_created' => LmnMcpSession::tokenCreatedAt() ? date('Y-m-d H:i', LmnMcpSession::tokenCreatedAt()) : '',
                'connector_url' => $endpoint . (strpos($endpoint, '?') === false ? '?' : '&') . 'token=' . ($newToken ?: '<TOKEN>'),
                'anthropic_ips' => '160.79.104.0/21, 153.61.216.0/21',
                'cli_command' => 'claude mcp add --transport http ' . $serverName . ' "' . $endpoint . '" --header "X-Lmn-Token: ' . $tokenForCommand . '"',
                'mcp_json' => $mcpJson,
                'server_name' => $serverName,
                'db_status' => $dbStatus,
                'db_name' => _DB_NAME_,
                'settings' => [
                    'LMN_MCP_DURATION' => (int) LmnMcpConfig::get('LMN_MCP_DURATION'),
                    'LMN_MCP_IP_WHITELIST' => (string) LmnMcpConfig::get('LMN_MCP_IP_WHITELIST'),
                    'LMN_MCP_REQUIRE_HTTPS' => (int) LmnMcpConfig::get('LMN_MCP_REQUIRE_HTTPS'),
                    'LMN_MCP_URL_TOKEN' => (int) LmnMcpConfig::get('LMN_MCP_URL_TOKEN'),
                    'LMN_MCP_MASK_PII' => (int) LmnMcpConfig::get('LMN_MCP_MASK_PII'),
                    'LMN_MCP_MASK_SECRETS' => (int) LmnMcpConfig::get('LMN_MCP_MASK_SECRETS'),
                    'LMN_MCP_MASK_COLUMNS' => (string) LmnMcpConfig::get('LMN_MCP_MASK_COLUMNS'),
                    'LMN_MCP_MAX_ROWS' => (int) LmnMcpConfig::get('LMN_MCP_MAX_ROWS'),
                    'LMN_MCP_QUERY_TIMEOUT' => (int) LmnMcpConfig::get('LMN_MCP_QUERY_TIMEOUT'),
                    'LMN_MCP_RATE_LIMIT' => (int) LmnMcpConfig::get('LMN_MCP_RATE_LIMIT'),
                    'LMN_MCP_RO_USER' => (string) LmnMcpConfig::get('LMN_MCP_RO_USER'),
                    'has_ro_pass' => (string) LmnMcpConfig::get('LMN_MCP_RO_PASS') !== '',
                    'LMN_MCP_ALLOW_WRITES' => (int) LmnMcpConfig::get('LMN_MCP_ALLOW_WRITES'),
                    'LMN_MCP_WRITE_MAX_ROWS' => (int) LmnMcpConfig::get('LMN_MCP_WRITE_MAX_ROWS'),
                    'LMN_MCP_ALLOW_DUMP' => (int) LmnMcpConfig::get('LMN_MCP_ALLOW_DUMP'),
                    'LMN_MCP_ALLOW_FILES' => (int) LmnMcpConfig::get('LMN_MCP_ALLOW_FILES'),
                    'LMN_MCP_MODULE_INSTALL' => (int) LmnMcpConfig::get('LMN_MCP_MODULE_INSTALL'),
                    'LMN_MCP_MODULE_UPGRADE' => (int) LmnMcpConfig::get('LMN_MCP_MODULE_UPGRADE'),
                    'LMN_MCP_MODULE_PATTERN' => (string) LmnMcpConfig::get('LMN_MCP_MODULE_PATTERN'),
                ],
                'changes' => LmnMcpChanges::latest(30),
                'uploads' => LmnMcpModules::latest(20),
                'diff_upload' => $diffUpload,
                'diffs' => $diffs,
                'storage_dir' => LmnMcpModules::storageDir(false),
                'zip_available' => class_exists('ZipArchive'),
                'dump_profiles' => LmnMcpDump::PROFILES,
                'my_ip' => Tools::getRemoteAddr(),
                'log' => LmnMcpAudit::latest(50),
                'max_duration' => LmnMcpConfig::MAX_DURATION,
            ],
        ]);

        return $this->display(__FILE__, 'views/templates/admin/configure.tpl');
    }
}
