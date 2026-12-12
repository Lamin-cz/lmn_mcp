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
 * Phase 2: data changes proposed by the assistant.
 *
 * - propose(): the statement is parsed (LmnMcpWriteGuard), run once inside a transaction
 *   that is always rolled back (dry run) to get the exact number of rows, and stored as
 *   "pending". This is the only part reachable over MCP.
 * - execute() / undo() / reject(): back office only, by an employee. Execution backs up
 *   the affected rows first (in the same transaction) so the change can be undone.
 *
 * Writes use the shop's own database user on a separate connection; dry runs need a
 * transactional (InnoDB) table without triggers, otherwise the proposal is refused.
 */
class LmnMcpChanges
{
    const TABLE = 'lmn_mcp_change';
    const PREVIEW_ROWS = 5;
    const PREVIEW_VALUE_LENGTH = 200;

    /** @var PDO|null */
    private $pdo;
    private $maxRows;
    private $timeout;

    public function __construct($maxRows = null, $timeout = null)
    {
        $this->maxRows = $maxRows === null ? LmnMcpConfig::getInt('LMN_MCP_WRITE_MAX_ROWS', 1, 100000) : max(1, (int) $maxRows);
        $this->timeout = $timeout === null ? LmnMcpConfig::getInt('LMN_MCP_QUERY_TIMEOUT', 1, 300) : max(1, (int) $timeout);
    }

    // ------------------------------------------------------------- storage

    private static function table()
    {
        return '`' . _DB_PREFIX_ . self::TABLE . '`';
    }

    public static function install()
    {
        return Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS ' . self::table() . ' (
            `id_lmn_mcp_change` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `date_add` DATETIME NOT NULL,
            `date_upd` DATETIME NOT NULL,
            `status` VARCHAR(16) NOT NULL DEFAULT \'pending\',
            `description` TEXT NULL,
            `sql_text` MEDIUMTEXT NOT NULL,
            `stmt_type` VARCHAR(8) NOT NULL DEFAULT \'\',
            `table_name` VARCHAR(128) NOT NULL DEFAULT \'\',
            `matched_rows` INT NULL,
            `affected_rows` INT NULL,
            `undo_available` TINYINT(1) NOT NULL DEFAULT 0,
            `undo_note` VARCHAR(255) NOT NULL DEFAULT \'\',
            `warnings` TEXT NULL,
            `preview` MEDIUMTEXT NULL,
            `backup` LONGTEXT NULL,
            `ip` VARCHAR(45) NOT NULL DEFAULT \'\',
            `id_employee` INT UNSIGNED NOT NULL DEFAULT 0,
            `message` VARCHAR(255) NOT NULL DEFAULT \'\',
            PRIMARY KEY (`id_lmn_mcp_change`),
            KEY `status` (`status`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4');
    }

    public static function uninstall()
    {
        return Db::getInstance()->execute('DROP TABLE IF EXISTS ' . self::table());
    }

    public static function get($id)
    {
        $row = Db::getInstance()->getRow('SELECT * FROM ' . self::table() . ' WHERE `id_lmn_mcp_change` = ' . (int) $id);

        return $row ?: null;
    }

    /**
     * @return array[] newest first, without the (possibly large) backup
     */
    public static function latest($limit = 30, $status = null)
    {
        $rows = Db::getInstance()->executeS('SELECT `id_lmn_mcp_change`, `date_add`, `date_upd`, `status`, `description`, `sql_text`,
                `stmt_type`, `table_name`, `matched_rows`, `affected_rows`, `undo_available`, `undo_note`, `warnings`, `preview`,
                `ip`, `id_employee`, `message`
            FROM ' . self::table() . '
            ' . ($status !== null ? 'WHERE `status` = \'' . pSQL($status) . '\'' : '') . '
            ORDER BY `id_lmn_mcp_change` DESC LIMIT ' . (int) $limit);
        if (!is_array($rows)) {
            return [];
        }
        foreach ($rows as &$row) {
            $row['warnings'] = json_decode((string) $row['warnings'], true) ?: [];
            $row['preview'] = json_decode((string) $row['preview'], true) ?: null;
        }

        return $rows;
    }

    public static function countPending()
    {
        return (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM ' . self::table() . ' WHERE `status` = \'pending\'');
    }

    private static function update($id, array $fields)
    {
        $set = ['`date_upd` = NOW()'];
        foreach ($fields as $name => $value) {
            if ($value === null) {
                $set[] = '`' . $name . '` = NULL';
            } elseif (is_int($value) || is_bool($value)) {
                $set[] = '`' . $name . '` = ' . (int) $value;
            } else {
                $set[] = '`' . $name . '` = \'' . pSQL((string) $value, true) . '\'';
            }
        }

        return Db::getInstance()->execute('UPDATE ' . self::table() . ' SET ' . implode(', ', $set) . ' WHERE `id_lmn_mcp_change` = ' . (int) $id);
    }

    // ------------------------------------------------------------- propose

    /**
     * Dry-runs a statement and stores it as pending. Called over MCP.
     *
     * @return array summary for the assistant (no row data)
     *
     * @throws LmnMcpToolException
     */
    public function propose($sql, $description, $ip)
    {
        $description = trim((string) $description);
        if ($description === '') {
            throw new LmnMcpToolException('Describe what the change does and why ("description"); the user reads it before approving.');
        }
        try {
            $parsed = LmnMcpWriteGuard::parse($sql);
        } catch (LmnMcpSqlException $e) {
            throw new LmnMcpToolException('Rejected: ' . $e->getMessage());
        }
        $meta = $this->tableMeta($parsed['table']);
        $run = $this->run($parsed, $meta, false);

        Db::getInstance()->execute('INSERT INTO ' . self::table() . '
            (`date_add`, `date_upd`, `status`, `description`, `sql_text`, `stmt_type`, `table_name`, `matched_rows`, `affected_rows`,
             `undo_available`, `undo_note`, `warnings`, `preview`, `ip`)
            VALUES (NOW(), NOW(), \'pending\',
                \'' . pSQL(mb_substr($description, 0, 4000), true) . '\',
                \'' . pSQL($parsed['sql'], true) . '\',
                \'' . pSQL($parsed['type']) . '\',
                \'' . pSQL($parsed['table']) . '\',
                ' . (int) $run['matched'] . ',
                ' . (int) $run['affected'] . ',
                ' . (int) $run['undo'] . ',
                \'' . pSQL(self::cut($run['undo_note'], 255)) . '\',
                \'' . pSQL(json_encode($run['warnings'], JSON_UNESCAPED_UNICODE), true) . '\',
                \'' . pSQL(json_encode($run['preview'], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), true) . '\',
                \'' . pSQL(self::cut((string) $ip, 45)) . '\')');
        $id = (int) Db::getInstance()->Insert_ID();

        return [
            'id' => $id,
            'status' => 'pending',
            'type' => $parsed['type'],
            'table' => $parsed['table'],
            'matched_rows' => $run['matched'],
            'affected_rows' => $run['affected'],
            'undo_available' => $run['undo'],
            'undo_note' => $run['undo_note'] !== '' ? $run['undo_note'] : null,
            'warnings' => $run['warnings'],
            'next_step' => 'Nothing was changed yet (dry run rolled back). Ask the user to review and approve change #' . $id
                . ' in the back office: Modules > LMN MCP connector > Proposed changes. Check the result later with change_list.',
        ];
    }

    // ----------------------------------------------- back office operations

    /**
     * Executes a pending change (back office only).
     *
     * @return array{ok: bool, message: string}
     */
    public function execute($id, $idEmployee)
    {
        $change = self::get($id);
        if (!$change || $change['status'] !== 'pending') {
            return ['ok' => false, 'message' => 'The change is not pending.'];
        }
        // Claim it, so a double click cannot run it twice.
        Db::getInstance()->execute('UPDATE ' . self::table() . ' SET `status` = \'running\', `date_upd` = NOW()
            WHERE `id_lmn_mcp_change` = ' . (int) $id . ' AND `status` = \'pending\'');
        if ((int) Db::getInstance()->Affected_Rows() !== 1) {
            return ['ok' => false, 'message' => 'The change is already being processed.'];
        }

        try {
            $parsed = LmnMcpWriteGuard::parse($change['sql_text']);
            $meta = $this->tableMeta($parsed['table']);
            $run = $this->run($parsed, $meta, true, (int) $change['affected_rows'], (bool) $change['undo_available']);
        } catch (LmnMcpChangedException $e) {
            self::update($id, [
                'status' => 'pending',
                'matched_rows' => $e->run['matched'],
                'affected_rows' => $e->run['affected'],
                'undo_available' => (int) $e->run['undo'],
                'undo_note' => self::cut($e->run['undo_note'], 255),
                'warnings' => json_encode($e->run['warnings'], JSON_UNESCAPED_UNICODE),
                'preview' => json_encode($e->run['preview'], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
                'message' => self::cut($e->getMessage(), 255),
            ]);

            return ['ok' => false, 'message' => $e->getMessage()];
        } catch (Exception $e) {
            self::update($id, ['status' => 'failed', 'id_employee' => (int) $idEmployee, 'message' => self::cut($e->getMessage(), 255)]);

            return ['ok' => false, 'message' => $e->getMessage()];
        }

        self::update($id, [
            'status' => 'executed',
            'affected_rows' => $run['affected'],
            'backup' => json_encode($run['backup'], JSON_UNESCAPED_UNICODE),
            'id_employee' => (int) $idEmployee,
            'message' => 'Executed by employee #' . (int) $idEmployee,
        ]);

        return ['ok' => true, 'message' => sprintf('%d row(s) changed.', $run['affected'])];
    }

    /**
     * Repeats the dry run of a pending change (back office), e.g. after the data changed.
     */
    public function redryRun($id)
    {
        $change = self::get($id);
        if (!$change || $change['status'] !== 'pending') {
            return ['ok' => false, 'message' => 'The change is not pending.'];
        }
        try {
            $parsed = LmnMcpWriteGuard::parse($change['sql_text']);
            $run = $this->run($parsed, $this->tableMeta($parsed['table']), false);
        } catch (Exception $e) {
            self::update($id, ['message' => self::cut($e->getMessage(), 255)]);

            return ['ok' => false, 'message' => $e->getMessage()];
        }
        self::update($id, [
            'matched_rows' => $run['matched'],
            'affected_rows' => $run['affected'],
            'undo_available' => (int) $run['undo'],
            'undo_note' => self::cut($run['undo_note'], 255),
            'warnings' => json_encode($run['warnings'], JSON_UNESCAPED_UNICODE),
            'preview' => json_encode($run['preview'], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            'message' => '',
        ]);

        return ['ok' => true, 'message' => sprintf('Dry run: %d row(s) would change.', $run['affected'])];
    }

    public static function reject($id, $idEmployee)
    {
        $change = self::get($id);
        if (!$change || $change['status'] !== 'pending') {
            return ['ok' => false, 'message' => 'The change is not pending.'];
        }
        self::update($id, ['status' => 'rejected', 'id_employee' => (int) $idEmployee, 'message' => 'Rejected by employee #' . (int) $idEmployee]);

        return ['ok' => true, 'message' => 'Rejected.'];
    }

    /**
     * Restores the backed-up rows of an executed change (back office only).
     */
    public function undo($id, $idEmployee)
    {
        $change = self::get($id);
        if (!$change || $change['status'] !== 'executed' || !(int) $change['undo_available']) {
            return ['ok' => false, 'message' => 'This change cannot be undone.'];
        }
        $backup = json_decode((string) $change['backup'], true);
        if (!is_array($backup) || empty($backup['pk'])) {
            return ['ok' => false, 'message' => 'The backup of this change is missing.'];
        }
        $pdo = $this->pdo();
        $table = '`' . str_replace('`', '', $change['table_name']) . '`';
        $restored = 0;
        try {
            $pdo->beginTransaction();
            if ($change['stmt_type'] === 'INSERT') {
                $pk = $backup['pk'][0];
                foreach (array_chunk($backup['inserted_ids'], 500) as $ids) {
                    $restored += $pdo->exec('DELETE FROM ' . $table . ' WHERE `' . $pk . '` IN (' . implode(',', array_map('intval', $ids)) . ')');
                }
            } else {
                $columns = $backup['columns'];
                $writable = array_values(array_intersect($columns, $backup['writable']));
                foreach ($backup['rows'] as $row) {
                    $values = array_combine($columns, array_map([__CLASS__, 'decodeValue'], $row));
                    if ($change['stmt_type'] === 'UPDATE') {
                        $sql = 'UPDATE ' . $table . ' SET ' . implode(', ', array_map(function ($c) {
                            return '`' . $c . '` = ?';
                        }, $writable)) . ' WHERE ' . implode(' AND ', array_map(function ($c) {
                            return '`' . $c . '` <=> ?';
                        }, $backup['pk']));
                        $params = [];
                        foreach ($writable as $c) {
                            $params[] = $values[$c];
                        }
                        foreach ($backup['pk'] as $c) {
                            $params[] = $values[$c];
                        }
                    } else { // DELETE: insert the rows back
                        $sql = 'INSERT INTO ' . $table . ' (`' . implode('`, `', $writable) . '`) VALUES ('
                            . implode(', ', array_fill(0, count($writable), '?')) . ')';
                        $params = [];
                        foreach ($writable as $c) {
                            $params[] = $values[$c];
                        }
                    }
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    $restored += $stmt->rowCount();
                }
            }
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            return ['ok' => false, 'message' => 'Undo failed, nothing was changed: ' . $e->getMessage()];
        }
        self::update($id, ['status' => 'undone', 'message' => 'Undone by employee #' . (int) $idEmployee . ' (' . $restored . ' row(s))']);

        return ['ok' => true, 'message' => sprintf('Undone, %d row(s) restored.', $restored)];
    }

    // --------------------------------------------------------------- engine

    private function pdo()
    {
        if ($this->pdo === null) {
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 5,
            ];
            if (defined('PDO::MYSQL_ATTR_MULTI_STATEMENTS')) {
                $options[PDO::MYSQL_ATTR_MULTI_STATEMENTS] = false;
            }
            $this->pdo = new PDO(LmnMcpDb::dsn(_DB_SERVER_, _DB_NAME_), _DB_USER_, _DB_PASSWD_, $options);
            // A consistent snapshot is needed to find the rows an INSERT created.
            $this->pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            // Do not block the shop: give up quickly when rows are locked.
            foreach (['SET SESSION innodb_lock_wait_timeout = 5', 'SET SESSION lock_wait_timeout = 5'] as $sql) {
                try {
                    $this->pdo->exec($sql);
                } catch (PDOException $e) {
                    // not supported by this server
                }
            }
            try {
                $this->pdo->exec('SET SESSION max_execution_time = ' . ($this->timeout * 1000));
            } catch (PDOException $e) {
                try {
                    $this->pdo->exec('SET SESSION max_statement_time = ' . $this->timeout);
                } catch (PDOException $e2) {
                    // no statement timeout
                }
            }
        }

        return $this->pdo;
    }

    /**
     * @throws LmnMcpToolException
     */
    private function tableMeta($table)
    {
        $pdo = $this->pdo();
        if (stripos($table, _DB_PREFIX_ . 'lmn_mcp_') === 0) {
            throw new LmnMcpToolException('Tables of the connector itself cannot be changed.');
        }
        $stmt = $pdo->prepare('SELECT `ENGINE`, `TABLE_TYPE` FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        $info = $stmt->fetch();
        $stmt->closeCursor();
        if (!$info) {
            throw new LmnMcpToolException('Table not found: ' . $table . ' (use the full name including the prefix "' . _DB_PREFIX_ . '").');
        }
        if ($info['TABLE_TYPE'] !== 'BASE TABLE') {
            throw new LmnMcpToolException('Only base tables can be changed, not views.');
        }
        if (strtolower((string) $info['ENGINE']) !== 'innodb') {
            throw new LmnMcpToolException('Table ' . $table . ' uses ' . $info['ENGINE'] . ', which has no transactions, so the change cannot be tried out safely. Give the user the SQL instead.');
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = ?');
        $stmt->execute([$table]);
        if ((int) $stmt->fetchColumn() > 0) {
            throw new LmnMcpToolException('Table ' . $table . ' has triggers, so the change cannot be tried out safely. Give the user the SQL instead.');
        }
        $stmt->closeCursor();

        $stmt = $pdo->prepare('SELECT `COLUMN_NAME`, `EXTRA` FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION');
        $stmt->execute([$table]);
        $writable = [];
        $autoInc = null;
        foreach ($stmt->fetchAll() as $col) {
            $extra = strtolower((string) $col['EXTRA']);
            if (strpos($extra, 'generated') === false && strpos($extra, 'virtual') === false && strpos($extra, 'stored') === false) {
                $writable[] = $col['COLUMN_NAME'];
            }
            if (strpos($extra, 'auto_increment') !== false) {
                $autoInc = $col['COLUMN_NAME'];
            }
        }
        $stmt = $pdo->prepare('SELECT `COLUMN_NAME` FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = \'PRIMARY\' ORDER BY ORDINAL_POSITION');
        $stmt->execute([$table]);
        $pk = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return ['table' => $table, 'writable' => $writable, 'pk' => $pk, 'auto_increment' => $autoInc];
    }

    /**
     * Runs the statement inside a transaction. Dry run ($commit = false) always rolls back.
     *
     * @return array{matched: int, affected: int, undo: bool, undo_note: string, warnings: string[], preview: array, backup: array|null}
     *
     * @throws LmnMcpToolException|LmnMcpChangedException
     */
    private function run(array $p, array $meta, $commit, $expectedAffected = null, $expectedUndo = null)
    {
        $pdo = $this->pdo();
        $table = '`' . $meta['table'] . '`';
        $warnings = [];
        $undo = true;
        $undoNote = '';
        if (!$meta['pk']) {
            $undo = false;
            $undoNote = 'The table has no primary key, so the rows cannot be restored automatically.';
        } elseif ($p['type'] === 'UPDATE' && array_intersect(array_map('strtolower', $meta['pk']), $p['set_columns'])) {
            $undo = false;
            $undoNote = 'The statement changes primary key values, so the rows cannot be restored automatically.';
        } elseif ($p['type'] === 'INSERT' && ($meta['auto_increment'] === null || count($meta['pk']) !== 1 || $meta['pk'][0] !== $meta['auto_increment'])) {
            $undo = false;
            $undoNote = 'Inserted rows can be removed automatically only in tables with an auto-increment primary key.';
        }
        if (($p['type'] === 'UPDATE' || $p['type'] === 'DELETE') && !$p['has_where']) {
            $warnings[] = 'No WHERE clause: the statement applies to every row of the table.';
        }

        $backupRows = [];
        $columns = [];
        $insertedIds = [];
        $preview = ['columns' => [], 'before' => [], 'after' => []];

        try {
            $pdo->beginTransaction();

            if ($p['type'] === 'UPDATE' || $p['type'] === 'DELETE') {
                $select = 'SELECT ' . ($p['alias'] !== null ? '`' . $p['alias'] . '`.*' : '*') . ' FROM ' . $p['table_ref'] . ' ' . $p['tail'];
                $count = (int) $this->value('SELECT COUNT(*) FROM (' . $select . ') AS `lmn_mcp_c`');
                if ($count > $this->maxRows) {
                    throw new LmnMcpToolException(sprintf('The statement matches %d rows, the limit for one change is %d. Split it into smaller changes.', $count, $this->maxRows));
                }
                $stmt = $pdo->query($select . ($commit ? ' FOR UPDATE' : ''));
                $columns = self::columnsOf($stmt);
                $backupRows = $stmt->fetchAll(PDO::FETCH_NUM);
                $stmt->closeCursor();
                $preview['columns'] = $columns;
                $preview['before'] = self::previewRows(array_slice($backupRows, 0, self::PREVIEW_ROWS));
            } elseif ($p['insert_select'] !== null) {
                $count = (int) $this->value('SELECT COUNT(*) FROM (' . $p['insert_select'] . ') AS `lmn_mcp_c`');
                if ($count > $this->maxRows) {
                    throw new LmnMcpToolException(sprintf('The statement inserts %d rows, the limit for one change is %d.', $count, $this->maxRows));
                }
            }
            if ($p['type'] === 'INSERT') {
                // Establishes the transaction snapshot before the insert (REPEATABLE READ).
                $this->value('SELECT COUNT(*) FROM ' . $table . ' WHERE 1 = 0');
            }

            $affected = (int) $pdo->exec($p['sql']);
            $matched = $p['type'] === 'INSERT' ? $affected : count($backupRows);

            if ($p['type'] === 'INSERT') {
                if ($affected > $this->maxRows) {
                    throw new LmnMcpToolException(sprintf('The statement inserts %d rows, the limit for one change is %d.', $affected, $this->maxRows));
                }
                if ($undo) {
                    $first = (int) $pdo->lastInsertId();
                    if ($first > 0 && $affected > 0) {
                        $col = '`' . $meta['auto_increment'] . '`';
                        $insertedIds = array_map('intval', $pdo->query('SELECT ' . $col . ' FROM ' . $table . ' WHERE ' . $col . ' >= ' . $first . ' ORDER BY ' . $col . ' LIMIT ' . ($affected + 1))->fetchAll(PDO::FETCH_COLUMN));
                    }
                    if ($affected > 0 && count($insertedIds) !== $affected) {
                        $undo = false;
                        $undoNote = 'The new rows could not be identified (explicit key values?), so they cannot be removed automatically.';
                        $insertedIds = [];
                    }
                }
                if ($insertedIds) {
                    $stmt = $pdo->query('SELECT * FROM ' . $table . ' WHERE `' . $meta['auto_increment'] . '` IN (' . implode(',', array_slice($insertedIds, 0, self::PREVIEW_ROWS)) . ')');
                    $preview['columns'] = self::columnsOf($stmt);
                    $preview['after'] = self::previewRows($stmt->fetchAll(PDO::FETCH_NUM));
                    $stmt->closeCursor();
                }
            } elseif ($p['type'] === 'UPDATE' && $meta['pk'] && $backupRows) {
                $preview['after'] = self::previewRows($this->rowsByPk($table, $meta['pk'], $columns, array_slice($backupRows, 0, self::PREVIEW_ROWS), $p['alias']));
            } elseif ($p['type'] === 'DELETE' && $affected !== count($backupRows)) {
                $undo = false;
                $undoNote = sprintf('The statement deleted %d rows but %d were backed up, so the restore would not be exact.', $affected, count($backupRows));
            }

            $this->guardOwnConfiguration($meta, $columns, $backupRows, $insertedIds);

            if ($p['type'] === 'UPDATE' && $affected === 0) {
                $warnings[] = 'No row would actually change (values are already the same or nothing matches).';
            }

            $result = [
                'matched' => $matched,
                'affected' => $affected,
                'undo' => $undo,
                'undo_note' => $undoNote,
                'warnings' => $warnings,
                'preview' => $preview,
                'backup' => null,
            ];

            if (!$commit) {
                $pdo->rollBack();

                return $result;
            }
            if ($expectedAffected !== null && ($affected !== $expectedAffected || $undo !== $expectedUndo)) {
                $pdo->rollBack();
                throw new LmnMcpChangedException(
                    sprintf('Nothing was changed: the data changed since the dry run (%d row(s) now instead of %d). Review the new numbers and approve again.', $affected, $expectedAffected),
                    $result
                );
            }
            $result['backup'] = [
                'pk' => $meta['pk'],
                'writable' => $meta['writable'],
                'columns' => $columns,
                'rows' => $p['type'] === 'INSERT' ? [] : array_map(function ($row) {
                    return array_map([__CLASS__, 'encodeValue'], $row);
                }, $backupRows),
                'inserted_ids' => $insertedIds,
            ];
            $pdo->commit();

            return $result;
        } catch (LmnMcpChangedException $e) {
            throw $e;
        } catch (LmnMcpToolException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new LmnMcpToolException('Database error (nothing was changed): ' . $e->getMessage());
        }
    }

    /**
     * Writes to the connector's own settings (token, switches) are never allowed.
     */
    private function guardOwnConfiguration(array $meta, array $columns, array $backupRows, array $insertedIds)
    {
        if (strcasecmp($meta['table'], _DB_PREFIX_ . 'configuration') !== 0) {
            return;
        }
        $names = [];
        $idx = array_search('name', $columns, true);
        if ($idx !== false) {
            foreach ($backupRows as $row) {
                $names[] = (string) $row[$idx];
            }
        }
        if ($insertedIds) {
            $names = array_merge($names, $this->pdo()->query('SELECT `name` FROM `' . $meta['table'] . '` WHERE `id_configuration` IN (' . implode(',', $insertedIds) . ')')->fetchAll(PDO::FETCH_COLUMN));
        }
        // An UPDATE could also rename a row to LMN_MCP_*: check the state after the statement.
        $after = (int) $this->value('SELECT COUNT(*) FROM `' . $meta['table'] . '` WHERE `name` LIKE \'LMN\\_MCP\\_%\'');
        $before = (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'configuration` WHERE `name` LIKE \'LMN\\_MCP\\_%\'');
        foreach ($names as $name) {
            if (stripos($name, 'LMN_MCP_') === 0) {
                throw new LmnMcpToolException('Settings of the connector itself (LMN_MCP_*) cannot be changed.');
            }
        }
        if ($after !== $before) {
            throw new LmnMcpToolException('Settings of the connector itself (LMN_MCP_*) cannot be changed.');
        }
    }

    private function rowsByPk($table, array $pk, array $columns, array $rows, $alias)
    {
        $out = [];
        $where = implode(' AND ', array_map(function ($c) {
            return '`' . $c . '` <=> ?';
        }, $pk));
        $stmt = $this->pdo()->prepare('SELECT * FROM ' . $table . ' WHERE ' . $where);
        foreach ($rows as $row) {
            $assoc = array_combine($columns, $row);
            $params = [];
            foreach ($pk as $c) {
                $params[] = isset($assoc[$c]) ? $assoc[$c] : null;
            }
            $stmt->execute($params);
            $after = $stmt->fetch(PDO::FETCH_NUM);
            $stmt->closeCursor();
            $out[] = $after ?: array_fill(0, count($columns), null);
        }

        return $out;
    }

    private static function columnsOf(PDOStatement $stmt)
    {
        $cols = [];
        for ($i = 0, $n = $stmt->columnCount(); $i < $n; ++$i) {
            $m = $stmt->getColumnMeta($i);
            $cols[] = $m['name'];
        }

        return $cols;
    }

    private function value($sql)
    {
        $stmt = $this->pdo()->query($sql);
        $v = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $v;
    }

    private static function previewRows(array $rows)
    {
        foreach ($rows as &$row) {
            foreach ($row as &$v) {
                if (is_string($v)) {
                    if (!preg_match('//u', $v)) {
                        $v = '[binary ' . strlen($v) . ' B]';
                    } elseif (mb_strlen($v, 'UTF-8') > self::PREVIEW_VALUE_LENGTH) {
                        $v = mb_substr($v, 0, self::PREVIEW_VALUE_LENGTH, 'UTF-8') . '…';
                    }
                }
            }
            unset($v);
        }

        return $rows;
    }

    public static function encodeValue($v)
    {
        if (is_string($v) && !preg_match('//u', $v)) {
            return ['b64' => base64_encode($v)];
        }

        return $v;
    }

    public static function decodeValue($v)
    {
        return is_array($v) && isset($v['b64']) ? base64_decode($v['b64']) : $v;
    }

    private static function cut($s, $len)
    {
        $s = (string) $s;

        return mb_strlen($s, 'UTF-8') > $len ? mb_substr($s, 0, $len - 1, 'UTF-8') . '…' : $s;
    }
}

class LmnMcpChangedException extends Exception
{
    public $run;

    public function __construct($message, array $run)
    {
        parent::__construct($message);
        $this->run = $run;
    }
}
