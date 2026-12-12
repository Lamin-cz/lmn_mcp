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
 * Phase 4: module ZIP uploaded by the assistant, installed or upgraded only after an
 * employee approves it in the back office.
 *
 * Which modules may be installed or upgraded is configured in the module settings
 * (separate switches for install and upgrade, optional list of allowed names).
 *
 * The ZIP is stored outside the modules directory and never extracted before
 * approval. Applying it is done in two back office requests: first the current
 * module folder is backed up and the files are replaced, then (in a fresh request,
 * so the new class is loaded) the module is installed or its upgrade scripts run.
 * Rollback restores the backed-up folder and the previous version number.
 */
class LmnMcpModules
{
    const TABLE = 'lmn_mcp_upload';
    const MAX_ZIP_BYTES = 33554432;        // 32 MB
    const MAX_UNPACKED_BYTES = 104857600;  // 100 MB
    const MAX_FILES = 5000;
    const DIFF_MAX_BYTES = 524288;
    const TEXT_EXT = ['php', 'tpl', 'twig', 'js', 'css', 'scss', 'less', 'json', 'xml', 'yml', 'yaml', 'md', 'txt', 'html', 'htm', 'svg', 'csv', 'ini', 'neon', 'sql', 'po', 'xlf', 'htaccess', 'dist', 'lock', 'gitignore'];

    // ------------------------------------------------------------- storage

    private static function table()
    {
        return '`' . _DB_PREFIX_ . self::TABLE . '`';
    }

    public static function install()
    {
        return Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS ' . self::table() . ' (
            `id_lmn_mcp_upload` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `date_add` DATETIME NOT NULL,
            `date_upd` DATETIME NOT NULL,
            `status` VARCHAR(16) NOT NULL DEFAULT \'pending\',
            `module_name` VARCHAR(64) NOT NULL,
            `action` VARCHAR(8) NOT NULL,
            `version_old` VARCHAR(32) NOT NULL DEFAULT \'\',
            `version_new` VARCHAR(32) NOT NULL DEFAULT \'\',
            `zip_file` VARCHAR(128) NOT NULL DEFAULT \'\',
            `backup_file` VARCHAR(128) NOT NULL DEFAULT \'\',
            `had_folder` TINYINT(1) NOT NULL DEFAULT 0,
            `sha256` CHAR(64) NOT NULL DEFAULT \'\',
            `size` INT UNSIGNED NOT NULL DEFAULT 0,
            `summary` MEDIUMTEXT NULL,
            `ip` VARCHAR(45) NOT NULL DEFAULT \'\',
            `id_employee` INT UNSIGNED NOT NULL DEFAULT 0,
            `message` TEXT NULL,
            PRIMARY KEY (`id_lmn_mcp_upload`),
            KEY `status` (`status`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4');
    }

    /** Backups in var/lmn_mcp are kept on purpose: they may be the only copy of an older module version. */
    public static function uninstall()
    {
        return Db::getInstance()->execute('DROP TABLE IF EXISTS ' . self::table());
    }

    public static function get($id)
    {
        $row = Db::getInstance()->getRow('SELECT * FROM ' . self::table() . ' WHERE `id_lmn_mcp_upload` = ' . (int) $id);
        if ($row) {
            $row['summary'] = json_decode((string) $row['summary'], true) ?: [];
        }

        return $row ?: null;
    }

    public static function latest($limit = 20)
    {
        $rows = Db::getInstance()->executeS('SELECT * FROM ' . self::table() . ' ORDER BY `id_lmn_mcp_upload` DESC LIMIT ' . (int) $limit);
        if (!is_array($rows)) {
            return [];
        }
        foreach ($rows as &$row) {
            $row['summary'] = json_decode((string) $row['summary'], true) ?: [];
            foreach (['added', 'changed', 'only_on_server'] as $k) {
                $row['n_' . $k] = isset($row['summary'][$k]) ? count($row['summary'][$k]) : 0;
            }
        }

        return $rows;
    }

    public static function countPending()
    {
        return (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM ' . self::table() . ' WHERE `status` IN (\'pending\', \'files_replaced\')');
    }

    private static function update($id, array $fields)
    {
        $set = ['`date_upd` = NOW()'];
        foreach ($fields as $name => $value) {
            $set[] = '`' . $name . '` = ' . (is_int($value) ? (int) $value : '\'' . pSQL((string) $value, true) . '\'');
        }

        return Db::getInstance()->execute('UPDATE ' . self::table() . ' SET ' . implode(', ', $set) . ' WHERE `id_lmn_mcp_upload` = ' . (int) $id);
    }

    /**
     * Folder for uploaded ZIPs and backups, outside modules/ and closed to the web.
     */
    public static function storageDir($create = true)
    {
        $candidates = [_PS_ROOT_DIR_ . '/var', _PS_ROOT_DIR_ . '/app'];
        foreach ($candidates as $base) {
            if (is_dir($base) && is_writable($base)) {
                $dir = $base . '/lmn_mcp';
                if ($create && !is_dir($dir)) {
                    @mkdir($dir, 0750, true);
                }
                if ($create && is_dir($dir)) {
                    if (!is_file($dir . '/.htaccess')) {
                        @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order deny,allow\n  Deny from all\n</IfModule>\n");
                    }
                    if (!is_file($dir . '/index.php')) {
                        @file_put_contents($dir . '/index.php', "<?php\nheader('Location: ../');\nexit;\n");
                    }
                }

                return $dir;
            }
        }

        return null;
    }

    // ----------------------------------------------------------- settings

    public static function installAllowed()
    {
        return (bool) (int) LmnMcpConfig::get('LMN_MCP_MODULE_INSTALL');
    }

    public static function upgradeAllowed()
    {
        return (bool) (int) LmnMcpConfig::get('LMN_MCP_MODULE_UPGRADE');
    }

    public static function enabled()
    {
        return self::installAllowed() || self::upgradeAllowed();
    }

    /**
     * @return string|null error why $name cannot be installed/upgraded right now
     */
    public static function permissionError($name, $action)
    {
        if (!preg_match('/^[A-Za-z0-9_\-]+$/', (string) $name)) {
            return 'Invalid module name.';
        }
        if (!LmnMcpConfig::moduleAllowed($name)) {
            return strtolower($name) === 'lmn_mcp'
                ? 'The connector cannot replace itself; upgrade it through the Module Manager.'
                : 'Module ' . $name . ' is not in the list of modules allowed for uploads (module settings).';
        }
        if ($action === 'install' && !self::installAllowed()) {
            return 'Installing new modules is disabled in the connector settings.';
        }
        if ($action === 'upgrade' && !self::upgradeAllowed()) {
            return 'Upgrading modules is disabled in the connector settings.';
        }

        return null;
    }

    public static function installedVersion($name)
    {
        $v = Db::getInstance()->getValue('SELECT `version` FROM `' . _DB_PREFIX_ . 'module` WHERE `name` = \'' . pSQL($name) . '\'');

        return $v === false ? null : (string) $v;
    }

    // -------------------------------------------------------------- upload

    /**
     * Stores and validates an uploaded ZIP (upload endpoint).
     *
     * @param string $tmpFile ZIP received from the client
     * @param string|null $expected module name the ticket was issued for
     *
     * @return array summary for the client
     *
     * @throws RuntimeException
     */
    public static function receive($tmpFile, $expected, $ip)
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('The PHP zip extension is not available on the server.');
        }
        $info = self::inspectZip($tmpFile);
        if ($expected !== null && strtolower($expected) !== strtolower($info['module'])) {
            throw new RuntimeException('The ZIP contains module ' . $info['module'] . ', but the upload URL was issued for ' . $expected . '.');
        }
        $name = $info['module'];
        $dbVersion = self::installedVersion($name);
        $action = $dbVersion === null ? 'install' : 'upgrade';
        $error = self::permissionError($name, $action);
        if ($error !== null) {
            throw new RuntimeException($error);
        }

        $dir = self::storageDir();
        if ($dir === null) {
            throw new RuntimeException('No writable folder for uploads (var/ or app/).');
        }
        $zipName = 'upload-' . $name . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.zip';
        if (!@copy($tmpFile, $dir . '/' . $zipName)) {
            throw new RuntimeException('Cannot store the uploaded ZIP.');
        }

        $summary = self::compare($dir . '/' . $zipName, $name);
        $warnings = [];
        if ($action === 'upgrade' && $info['version'] !== '' && version_compare($info['version'], $dbVersion, '<=')) {
            $warnings[] = version_compare($info['version'], $dbVersion, '<')
                ? 'The ZIP has an OLDER version (' . $info['version'] . ') than the installed one (' . $dbVersion . ').'
                : 'The version is the same as installed (' . $dbVersion . '): files are replaced, no upgrade scripts run.';
        }
        if ($action === 'install' && is_dir(_PS_MODULE_DIR_ . $name)) {
            $warnings[] = 'A folder of this (not installed) module already exists; its files are backed up and overwritten.';
        }
        $summary['warnings'] = $warnings;

        Db::getInstance()->execute('INSERT INTO ' . self::table() . '
            (`date_add`, `date_upd`, `status`, `module_name`, `action`, `version_old`, `version_new`, `zip_file`, `sha256`, `size`, `summary`, `ip`, `message`)
            VALUES (NOW(), NOW(), \'pending\', \'' . pSQL($name) . '\', \'' . pSQL($action) . '\',
                \'' . pSQL((string) $dbVersion) . '\', \'' . pSQL($info['version']) . '\', \'' . pSQL($zipName) . '\',
                \'' . pSQL(hash_file('sha256', $tmpFile)) . '\', ' . (int) filesize($tmpFile) . ',
                \'' . pSQL(json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), true) . '\',
                \'' . pSQL(substr((string) $ip, 0, 45)) . '\', \'\')');
        $id = (int) Db::getInstance()->Insert_ID();

        return [
            'id' => $id,
            'status' => 'pending',
            'module' => $name,
            'action' => $action,
            'installed_version' => $dbVersion,
            'new_version' => $info['version'],
            'files' => [
                'added' => count($summary['added']),
                'changed' => count($summary['changed']),
                'unchanged' => $summary['unchanged'],
                'only_on_server_kept' => count($summary['only_on_server']),
            ],
            'changed_files' => array_slice($summary['changed'], 0, 50),
            'added_files' => array_slice($summary['added'], 0, 50),
            'warnings' => $warnings,
            'next_step' => 'Nothing was installed yet. Ask the user to review the diff and approve upload #' . $id
                . ' in the back office: Modules > LMN MCP connector > Module uploads. Check the result with module_upload_list.',
        ];
    }

    /**
     * Validates the archive structure without extracting anything.
     *
     * @return array{module: string, version: string}
     */
    public static function inspectZip($file)
    {
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) {
            throw new RuntimeException('The upload is not a valid ZIP file.');
        }
        try {
            if ($zip->numFiles === 0) {
                throw new RuntimeException('The ZIP is empty.');
            }
            if ($zip->numFiles > self::MAX_FILES) {
                throw new RuntimeException('The ZIP has more than ' . self::MAX_FILES . ' entries.');
            }
            $top = null;
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $stat = $zip->statIndex($i);
                $path = self::entryPath($stat['name']);
                if ($path === null) {
                    continue; // __MACOSX, .DS_Store
                }
                if ($path === false) {
                    throw new RuntimeException('Unsafe path in the ZIP: ' . $stat['name']);
                }
                if (method_exists($zip, 'getExternalAttributesIndex') && $zip->getExternalAttributesIndex($i, $opsys, $attr)
                    && $opsys === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
                    throw new RuntimeException('Symbolic links are not allowed in the ZIP: ' . $stat['name']);
                }
                $first = explode('/', $path, 2)[0];
                if ($top === null) {
                    $top = $first;
                } elseif ($top !== $first) {
                    throw new RuntimeException('The ZIP must contain exactly one top-level folder named after the module (found "' . $top . '" and "' . $first . '").');
                }
                if (strpos($path, '/') === false && substr($stat['name'], -1) !== '/') {
                    throw new RuntimeException('Files must be inside the module folder, e.g. ' . $path . ' -> mymodule/' . $path . '.');
                }
                $total += (int) $stat['size'];
            }
            if ($total > self::MAX_UNPACKED_BYTES) {
                throw new RuntimeException('The unpacked module is larger than 100 MB.');
            }
            if ($top === null || !preg_match('/^[A-Za-z0-9_\-]+$/', $top)) {
                throw new RuntimeException('Invalid module folder name in the ZIP.');
            }
            $main = $zip->getFromName($top . '/' . $top . '.php');
            if ($main === false) {
                throw new RuntimeException('Main file ' . $top . '/' . $top . '.php is missing in the ZIP.');
            }
            $version = preg_match('/\$this->version\s*=\s*[\'"]([^\'"]+)[\'"]/', $main, $m) ? $m[1] : '';

            return ['module' => $top, 'version' => $version];
        } finally {
            $zip->close();
        }
    }

    /**
     * @return string|false|null normalised relative path, false when unsafe, null when ignored
     */
    private static function entryPath($name)
    {
        if ($name === '' || strpos($name, "\0") !== false || strpos($name, '\\') !== false || strpos($name, ':') !== false || $name[0] === '/') {
            return false;
        }
        $name = preg_replace('#^(\./)+#', '', $name);
        $parts = explode('/', rtrim($name, '/'));
        foreach ($parts as $p) {
            if ($p === '..' || $p === '.' || $p === '') {
                return false;
            }
        }
        if ($parts[0] === '__MACOSX' || end($parts) === '.DS_Store') {
            return null;
        }

        return implode('/', $parts);
    }

    /**
     * Compares the ZIP with the module folder on disk.
     *
     * @return array{added: string[], changed: string[], unchanged: int, only_on_server: string[]}
     */
    public static function compare($zipFile, $name)
    {
        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            throw new RuntimeException('Cannot open the stored ZIP.');
        }
        $added = [];
        $changed = [];
        $unchanged = 0;
        $inZip = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $stat = $zip->statIndex($i);
            $path = self::entryPath($stat['name']);
            if (!is_string($path) || substr($stat['name'], -1) === '/') {
                continue;
            }
            $inZip[$path] = true;
            $disk = _PS_MODULE_DIR_ . $path;
            if (!is_file($disk)) {
                $added[] = $path;
            } elseif (filesize($disk) !== (int) $stat['size'] || sprintf('%u', crc32((string) file_get_contents($disk))) !== sprintf('%u', $stat['crc'])) {
                $changed[] = $path;
            } else {
                ++$unchanged;
            }
        }
        $zip->close();

        $onlyServer = [];
        $root = _PS_MODULE_DIR_ . $name;
        if (is_dir($root)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                /** @var SplFileInfo $f */
                if (!$f->isFile()) {
                    continue;
                }
                $rel = $name . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
                if (!isset($inZip[$rel])) {
                    $onlyServer[] = $rel;
                    if (count($onlyServer) >= 500) {
                        break;
                    }
                }
            }
        }
        sort($added);
        sort($changed);
        sort($onlyServer);

        return ['added' => $added, 'changed' => $changed, 'unchanged' => $unchanged, 'only_on_server' => $onlyServer];
    }

    /**
     * Unified diffs of the changed text files (back office review).
     *
     * @return array[] path, status, diff (LmnMcpDiff result) or note
     */
    public static function diffs($id)
    {
        $upload = self::get($id);
        if (!$upload) {
            return [];
        }
        $file = self::storageDir(false) . '/' . $upload['zip_file'];
        $zip = new ZipArchive();
        if (!is_file($file) || $zip->open($file) !== true) {
            return [['path' => '', 'status' => 'error', 'note' => 'The stored ZIP is missing.']];
        }
        $summary = self::compare($file, $upload['module_name']);
        $out = [];
        foreach (['changed', 'added'] as $status) {
            foreach ($summary[$status] as $path) {
                $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION) ?: basename($path));
                $stat = $zip->statName($path);
                if (!in_array($ext, self::TEXT_EXT, true)) {
                    $out[] = ['path' => $path, 'status' => $status, 'note' => 'binary file, ' . (int) $stat['size'] . ' B'];
                    continue;
                }
                $diskSize = is_file(_PS_MODULE_DIR_ . $path) ? filesize(_PS_MODULE_DIR_ . $path) : 0;
                if ($stat['size'] > self::DIFF_MAX_BYTES || $diskSize > self::DIFF_MAX_BYTES) {
                    $out[] = ['path' => $path, 'status' => $status, 'note' => 'file too large to show'];
                    continue;
                }
                $new = (string) $zip->getFromName($path);
                $old = $status === 'changed' ? (string) file_get_contents(_PS_MODULE_DIR_ . $path) : '';
                $out[] = ['path' => $path, 'status' => $status, 'diff' => LmnMcpDiff::unified($old, $new)];
            }
        }
        $zip->close();
        foreach ($summary['only_on_server'] as $path) {
            $out[] = ['path' => $path, 'status' => 'only_on_server', 'note' => 'not in the ZIP, kept on the server'];
        }

        return $out;
    }

    // ---------------------------------------------------------- apply / rollback

    /**
     * Step 1 (back office): backup, then replace the files.
     */
    public static function applyFiles($id, $idEmployee)
    {
        $upload = self::get($id);
        if (!$upload || $upload['status'] !== 'pending') {
            return ['ok' => false, 'message' => 'The upload is not pending.'];
        }
        $name = $upload['module_name'];
        $dbVersion = self::installedVersion($name);
        $action = $dbVersion === null ? 'install' : 'upgrade';
        if ($action !== $upload['action']) {
            return ['ok' => false, 'message' => 'The module was ' . ($action === 'install' ? 'uninstalled' : 'installed') . ' in the meantime. Upload it again.'];
        }
        $error = self::permissionError($name, $action);
        if ($error !== null) {
            return ['ok' => false, 'message' => $error];
        }
        Db::getInstance()->execute('UPDATE ' . self::table() . ' SET `status` = \'applying\', `date_upd` = NOW()
            WHERE `id_lmn_mcp_upload` = ' . (int) $id . ' AND `status` = \'pending\'');
        if ((int) Db::getInstance()->Affected_Rows() !== 1) {
            return ['ok' => false, 'message' => 'The upload is already being processed.'];
        }

        $dir = self::storageDir();
        $zipFile = $dir . '/' . $upload['zip_file'];
        $touched = false;
        try {
            if (!is_file($zipFile) || hash_file('sha256', $zipFile) !== $upload['sha256']) {
                throw new RuntimeException('The stored ZIP is missing or was modified.');
            }
            self::inspectZip($zipFile);
            $target = _PS_MODULE_DIR_ . $name;
            $hadFolder = is_dir($target);
            $backup = '';
            if ($hadFolder) {
                $backup = 'backup-' . $name . '-' . ($dbVersion !== null ? $dbVersion : 'files') . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.zip';
                self::zipFolder($target, $name, $dir . '/' . $backup);
            }
            self::update($id, ['backup_file' => $backup, 'had_folder' => (int) $hadFolder, 'id_employee' => (int) $idEmployee]);
            $touched = true;
            self::extract($zipFile, $name);
        } catch (Exception $e) {
            // "error": nothing on disk changed; "failed": partly extracted, can be rolled back.
            self::update($id, $touched
                ? ['status' => 'failed', 'message' => 'Extraction failed, roll back: ' . $e->getMessage()]
                : ['status' => 'error', 'message' => 'Files not changed: ' . $e->getMessage()]);

            return ['ok' => false, 'message' => $e->getMessage()];
        }
        self::update($id, ['status' => 'files_replaced', 'message' => 'Files replaced by employee #' . (int) $idEmployee . '.']);

        return ['ok' => true, 'message' => 'Files replaced.'];
    }

    /**
     * Step 2 (back office, a new request so the new module class is loaded): install or upgrade.
     */
    public static function finish($id)
    {
        $upload = self::get($id);
        if (!$upload || $upload['status'] !== 'files_replaced') {
            return ['ok' => false, 'message' => 'The files of this upload have not been replaced.'];
        }
        $name = $upload['module_name'];
        $log = [];
        try {
            if ($upload['action'] === 'install') {
                $ok = self::installModule($name, $log);
            } else {
                $ok = self::upgradeModule($name, $upload['version_new'], $log);
            }
        } catch (Exception $e) {
            $ok = false;
            $log[] = get_class($e) . ': ' . $e->getMessage();
        } catch (Throwable $e) {
            $ok = false;
            $log[] = get_class($e) . ': ' . $e->getMessage();
        }
        self::clearCaches();
        $message = implode(' ', $log);
        self::update($id, ['status' => $ok ? 'applied' : 'failed', 'message' => $message]);

        return ['ok' => $ok, 'message' => $message];
    }

    private static function installModule($name, array &$log)
    {
        // The core Module Manager also registers the module's admin tabs ($tabs); fall back to
        // the legacy install() when it is not reachable from this context.
        $manager = self::coreModuleManager();
        if ($manager !== null && method_exists($manager, 'install')) {
            try {
                $ok = (bool) $manager->install($name);
                if (!$ok && method_exists($manager, 'getError')) {
                    $log[] = strip_tags((string) $manager->getError($name));
                }
                $log[] = $ok ? 'Module installed.' : 'Installation failed.';

                return $ok;
            } catch (Exception $e) {
                if (self::installedVersion($name) !== null) {
                    throw $e;
                }
                $log[] = 'Module Manager: ' . $e->getMessage() . ' Trying the legacy installer.';
            }
        }
        $module = Module::getInstanceByName($name);
        if (!$module) {
            $log[] = 'The module class cannot be loaded.';

            return false;
        }
        $ok = (bool) $module->install();
        if (!$ok && !empty($module->getErrors())) {
            $log[] = implode(' ', array_map('strip_tags', $module->getErrors()));
        }
        $log[] = $ok ? 'Module installed.' : 'Installation failed.';

        return $ok;
    }

    /**
     * Runs upgrade/upgrade-X.Y.Z.php scripts like the Module Manager does.
     */
    private static function upgradeModule($name, $newVersion, array &$log)
    {
        $module = Module::getInstanceByName($name);
        if (!$module) {
            $log[] = 'The module class cannot be loaded.';

            return false;
        }
        // Set like the Module Manager does before an upgrade (the constructor does not load them).
        $module->installed = true;
        $module->database_version = (string) self::installedVersion($name);
        if (Module::initUpgradeModule($module)) {
            $result = $module->runUpgradeModule();
            if (empty($result['success']) || !empty($result['number_upgrade_left'])) {
                $log[] = 'Upgrade failed at version ' . (isset($result['version_fail']) ? $result['version_fail'] : '?') . ' (the Module Manager disables a module whose upgrade fails).';
                if (!empty($module->getErrors())) {
                    $log[] = implode(' ', array_map('strip_tags', $module->getErrors()));
                }

                return false;
            }
            $log[] = sprintf('%d upgrade script(s) run.', (int) $result['number_upgraded']);
        } else {
            $log[] = 'No upgrade scripts to run.';
        }
        $version = $newVersion !== '' ? $newVersion : $module->version;
        if ($version !== '' && version_compare($version, (string) self::installedVersion($name), '>')) {
            Module::upgradeModuleVersion($name, $version);
        }
        $log[] = 'Module is at version ' . self::installedVersion($name) . '.';

        return true;
    }

    /**
     * Restores the files from before the upload and the previous version number.
     * Database changes made by install or upgrade scripts are NOT reverted.
     */
    public static function rollback($id, $idEmployee)
    {
        $upload = self::get($id);
        if (!$upload || !in_array($upload['status'], ['files_replaced', 'applied', 'failed'], true)) {
            return ['ok' => false, 'message' => 'This upload cannot be rolled back.'];
        }
        $name = $upload['module_name'];
        if (!preg_match('/^[A-Za-z0-9_\-]+$/', $name) || strtolower($name) === 'lmn_mcp') {
            return ['ok' => false, 'message' => 'Invalid module name.'];
        }
        $log = [];
        try {
            if ($upload['action'] === 'install' && self::installedVersion($name) !== null) {
                $module = Module::getInstanceByName($name);
                if ($module && $module->uninstall()) {
                    $log[] = 'Module uninstalled.';
                } else {
                    $log[] = 'Uninstall failed, files restored anyway.';
                }
            }
            $target = _PS_MODULE_DIR_ . $name;
            if ((int) $upload['had_folder']) {
                $backup = self::storageDir(false) . '/' . $upload['backup_file'];
                if ($upload['backup_file'] === '' || !is_file($backup)) {
                    throw new RuntimeException('The backup ZIP is missing.');
                }
                if (is_dir($target)) {
                    self::removeTree($target);
                }
                self::extract($backup, $name);
                $log[] = 'Files restored from ' . $upload['backup_file'] . '.';
            } elseif (is_dir($target)) {
                self::removeTree($target);
                $log[] = 'Module folder removed.';
            }
            if ($upload['action'] === 'upgrade' && $upload['version_old'] !== '' && self::installedVersion($name) !== null) {
                Module::upgradeModuleVersion($name, $upload['version_old']);
                $log[] = 'Version set back to ' . $upload['version_old'] . ' (database changes of upgrade scripts are not reverted).';
            }
        } catch (Exception $e) {
            $log[] = 'Rollback failed: ' . $e->getMessage();
            self::update($id, ['message' => implode(' ', $log)]);

            return ['ok' => false, 'message' => implode(' ', $log)];
        }
        self::clearCaches();
        self::update($id, ['status' => 'rolled_back', 'id_employee' => (int) $idEmployee, 'message' => implode(' ', $log)]);

        return ['ok' => true, 'message' => implode(' ', $log)];
    }

    public static function reject($id, $idEmployee)
    {
        $upload = self::get($id);
        if (!$upload || $upload['status'] !== 'pending') {
            return ['ok' => false, 'message' => 'The upload is not pending.'];
        }
        $file = self::storageDir(false) . '/' . $upload['zip_file'];
        if ($upload['zip_file'] !== '' && is_file($file)) {
            @unlink($file);
        }
        self::update($id, ['status' => 'rejected', 'id_employee' => (int) $idEmployee, 'message' => 'Rejected by employee #' . (int) $idEmployee . '.']);

        return ['ok' => true, 'message' => 'Rejected.'];
    }

    // ------------------------------------------------------------- helpers

    /**
     * Extracts entries of $zipFile (all under "$name/") into the modules folder.
     */
    private static function extract($zipFile, $name)
    {
        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            throw new RuntimeException('Cannot open ' . basename($zipFile) . '.');
        }
        $root = rtrim(str_replace('\\', '/', _PS_MODULE_DIR_), '/') . '/';
        try {
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $stat = $zip->statIndex($i);
                $path = self::entryPath($stat['name']);
                if ($path === null) {
                    continue;
                }
                if ($path === false || strpos($path . '/', $name . '/') !== 0) {
                    throw new RuntimeException('Unsafe path in the ZIP: ' . $stat['name']);
                }
                $dest = $root . $path;
                if (substr($stat['name'], -1) === '/') {
                    if (!is_dir($dest) && !@mkdir($dest, 0755, true)) {
                        throw new RuntimeException('Cannot create folder ' . $path . '.');
                    }
                    continue;
                }
                if (!is_dir(dirname($dest)) && !@mkdir(dirname($dest), 0755, true)) {
                    throw new RuntimeException('Cannot create folder ' . dirname($path) . '.');
                }
                $in = $zip->getStream($stat['name']);
                $out = @fopen($dest, 'wb');
                if (!$in || !$out) {
                    throw new RuntimeException('Cannot write ' . $path . '.');
                }
                stream_copy_to_stream($in, $out);
                fclose($in);
                fclose($out);
                if (function_exists('opcache_invalidate') && substr($dest, -4) === '.php') {
                    @opcache_invalidate($dest, true);
                }
            }
        } finally {
            $zip->close();
        }
    }

    private static function zipFolder($dir, $name, $zipFile)
    {
        $zip = new ZipArchive();
        if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create the backup ZIP.');
        }
        $zip->addEmptyDir($name);
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            /** @var SplFileInfo $f */
            if ($f->isLink()) {
                continue;
            }
            $rel = $name . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
            if ($f->isDir()) {
                $zip->addEmptyDir($rel);
            } elseif (!$zip->addFile($f->getPathname(), $rel)) {
                $zip->close();
                throw new RuntimeException('Cannot back up ' . $rel . '.');
            }
        }
        if (!$zip->close()) {
            throw new RuntimeException('Cannot write the backup ZIP.');
        }
    }

    /**
     * Deletes a module folder; refuses anything that is not a direct child of modules/.
     */
    private static function removeTree($dir)
    {
        $real = realpath($dir);
        $modules = realpath(_PS_MODULE_DIR_);
        if ($real === false || $modules === false || dirname($real) !== $modules || basename($real) === 'lmn_mcp') {
            throw new RuntimeException('Refusing to delete ' . $dir . '.');
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            /** @var SplFileInfo $f */
            if ($f->isDir() && !$f->isLink()) {
                @rmdir($f->getPathname());
            } else {
                @unlink($f->getPathname());
            }
        }
        @rmdir($real);
    }

    private static function coreModuleManager()
    {
        if (!class_exists('PrestaShop\PrestaShop\Adapter\SymfonyContainer')) {
            return null;
        }
        try {
            $container = call_user_func(['PrestaShop\PrestaShop\Adapter\SymfonyContainer', 'getInstance']);
            if ($container !== null && $container->has('prestashop.module.manager')) {
                return $container->get('prestashop.module.manager');
            }
        } catch (Exception $e) {
            return null;
        }

        return null;
    }

    private static function clearCaches()
    {
        foreach ([['Tools', 'clearSmartyCache'], ['Media', 'clearCache']] as $c) {
            if (is_callable($c)) {
                try {
                    call_user_func($c);
                } catch (Exception $e) {
                    // cache clearing is best effort
                }
            }
        }
        if (class_exists('Cache')) {
            Cache::clean('Module::*');
        }
    }
}
