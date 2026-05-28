<?php

namespace App\Core;

/**
 * Minimal JSON-backed database fallback used only when a real PDO database is
 * unavailable. It must never bootstrap credentials by itself.
 */
class FileDatabase
{
    private static $instance = null;
    private string $dataDir;

    private function __construct()
    {
        $this->dataDir = __DIR__ . '/../../storage/database';
        if (!is_dir($this->dataDir)) {
            mkdir($this->dataDir, 0755, true);
        }
        $this->ensureTables();
    }

    public static function getInstance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function ensureTables(): void
    {
        foreach (['users', 'images', 'rate_limits'] as $table) {
            $file = $this->dataDir . '/' . $table . '.json';
            if (!file_exists($file)) {
                $result = @file_put_contents($file, json_encode([]));
                if ($result === false) {
                    Logger::error("ensureTables: cannot create table file $file");
                }
            }
        }
    }

    private function loadTable(string $table): array
    {
        $file = $this->dataDir . '/' . $table . '.json';
        if (!file_exists($file)) {
            return [];
        }

        $content = @file_get_contents($file);
        if ($content === false) {
            Logger::error("loadTable: cannot read table file $file");
            return [];
        }

        $data = json_decode($content, true);
        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            Logger::error("loadTable: invalid JSON $file - " . json_last_error_msg());
            return [];
        }

        return is_array($data) ? $data : [];
    }

    private function saveTable(string $table, array $data): bool
    {
        $file = $this->dataDir . '/' . $table . '.json';
        $json = json_encode($data, JSON_PRETTY_PRINT);
        if ($json === false) {
            Logger::error("saveTable: JSON encode failed $table - " . json_last_error_msg());
            return false;
        }

        $result = @file_put_contents($file, $json);
        if ($result === false) {
            Logger::error("saveTable: cannot write table file $file");
            return false;
        }

        return true;
    }

    public function query($sql, $params = [])
    {
        $sql = trim($sql);

        if (preg_match('/^SELECT\s+(.+?)\s+FROM\s+(\w+)(?:\s+WHERE\s+(.+?))?(?:\s+ORDER\s+BY\s+(.+?))?(?:\s+LIMIT\s+(\d+)(?:\s+OFFSET\s+(\d+))?)?$/i', $sql, $matches)) {
            return $this->handleSelect($matches, $params);
        }

        if (preg_match('/^INSERT\s+INTO\s+(\w+)\s*\(([^)]+)\)\s*VALUES\s*\(([^)]+)\)$/i', $sql, $matches)) {
            return $this->handleInsert($matches, $params);
        }

        if (preg_match('/^UPDATE\s+(\w+)\s+SET\s+(.+?)(?:\s+WHERE\s+(.+?))?$/i', $sql, $matches)) {
            return $this->handleUpdate($matches, $params);
        }

        if (preg_match('/^DELETE\s+FROM\s+(\w+)(?:\s+WHERE\s+(.+?))?$/i', $sql, $matches)) {
            return $this->handleDelete($matches, $params);
        }

        throw new \Exception("Unsupported SQL: $sql");
    }

    public function exec($sql)
    {
        if (preg_match('/^CREATE\s+TABLE/i', trim($sql))) {
            return true;
        }

        try {
            $this->query($sql);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function prepare($sql)
    {
        return new FilePreparedStatement($this, $sql);
    }

    private function handleSelect(array $matches, array $params)
    {
        $fields = trim($matches[1]);
        $table = trim($matches[2]);
        $where = isset($matches[3]) ? trim($matches[3]) : null;
        $orderBy = isset($matches[4]) ? trim($matches[4]) : null;
        $limit = isset($matches[5]) ? (int)$matches[5] : null;
        $offset = isset($matches[6]) ? (int)$matches[6] : 0;

        $data = $this->loadTable($table);

        if ($where) {
            $data = array_filter($data, function ($row) use ($where, $params) {
                return $this->evaluateWhere($row, $where, $params);
            });
        }

        if ($orderBy) {
            $this->applyOrderBy($data, $orderBy);
        }

        if ($limit !== null) {
            $data = array_slice($data, $offset, $limit);
        }

        if ($fields !== '*') {
            $fieldList = array_map('trim', explode(',', $fields));
            $hasAggregates = false;
            $result = [];

            foreach ($fieldList as $field) {
                if (preg_match('/COUNT\s*\(\s*\*?\s*\)\s*(?:as\s+(\w+))?/i', $field, $m)) {
                    $alias = $m[1] ?? 'count';
                    $result[$alias] = count($data);
                    $hasAggregates = true;
                } elseif (preg_match('/SUM\s*\(\s*(\w+)\s*\)\s*(?:as\s+(\w+))?/i', $field, $m)) {
                    $sumField = $m[1];
                    $alias = $m[2] ?? $sumField;
                    $sum = 0;
                    foreach ($data as $row) {
                        $sum += (int)($row[$sumField] ?? 0);
                    }
                    $result[$alias] = $sum;
                    $hasAggregates = true;
                }
            }

            if ($hasAggregates) {
                return new FileResultSet([$result]);
            }

            $data = array_map(function ($row) use ($fieldList) {
                $result = [];
                foreach ($fieldList as $field) {
                    $result[$field] = $row[$field] ?? null;
                }
                return $result;
            }, $data);
        }

        return new FileResultSet($data);
    }

    private function handleInsert(array $matches, array $params)
    {
        $table = trim($matches[1]);
        $fields = array_map('trim', explode(',', $matches[2]));
        $data = $this->loadTable($table);

        $maxId = 0;
        foreach ($data as $row) {
            if (isset($row['id']) && $row['id'] > $maxId) {
                $maxId = $row['id'];
            }
        }

        $newRow = ['id' => $maxId + 1];
        foreach ($fields as $index => $field) {
            $newRow[$field] = $params[$index] ?? null;
        }

        $data[] = $newRow;
        $this->saveTable($table, $data);

        return new FileResultSet([]);
    }

    private function handleUpdate(array $matches, array $params)
    {
        return new FileResultSet([]);
    }

    private function handleDelete(array $matches, array $params)
    {
        return new FileResultSet([]);
    }

    public function insert($table, $row)
    {
        $data = $this->loadTable($table);

        if (!isset($row['id'])) {
            $maxId = 0;
            foreach ($data as $existingRow) {
                if (isset($existingRow['id']) && $existingRow['id'] > $maxId) {
                    $maxId = $existingRow['id'];
                }
            }
            $row['id'] = $maxId + 1;
        }

        $data[] = $row;
        $this->saveTable($table, $data);
        return $row['id'];
    }

    private function evaluateWhere($row, $where, $params)
    {
        if (strpos($where, '=') !== false) {
            [$field, $value] = explode('=', $where, 2);
            $field = trim($field);
            $value = trim($value);

            if ($value === '?') {
                $value = array_shift($params);
            } else {
                $value = trim($value, '"\'');
            }

            return isset($row[$field]) && $row[$field] == $value;
        }

        return true;
    }

    private function applyOrderBy(&$data, $orderBy): void
    {
        if (preg_match('/(\w+)\s+(ASC|DESC)/i', $orderBy, $matches)) {
            $field = $matches[1];
            $direction = strtoupper($matches[2]);

            usort($data, function ($a, $b) use ($field, $direction) {
                $aVal = $a[$field] ?? '';
                $bVal = $b[$field] ?? '';
                return $direction === 'DESC' ? ($bVal <=> $aVal) : ($aVal <=> $bVal);
            });
        }
    }
}

class FileResultSet
{
    private array $data;
    private int $index = 0;

    public function __construct($data)
    {
        $this->data = array_values($data);
    }

    public function fetch()
    {
        if ($this->index < count($this->data)) {
            return $this->data[$this->index++];
        }
        return false;
    }

    public function fetchAll()
    {
        return $this->data;
    }

    public function fetchColumn($column = 0)
    {
        if ($this->index < count($this->data)) {
            $row = $this->data[$this->index++];
            if (is_numeric($column)) {
                $values = array_values($row);
                return $values[$column] ?? null;
            }
            return $row[$column] ?? null;
        }
        return false;
    }
}

class FilePreparedStatement
{
    private FileDatabase $db;
    private string $sql;
    private array $params = [];

    public function __construct($db, $sql)
    {
        $this->db = $db;
        $this->sql = $sql;
    }

    public function bindValue($param, $value, $type = null)
    {
        if (is_int($param)) {
            $this->params[$param - 1] = $value;
        } else {
            $this->params[$param] = $value;
        }
        return true;
    }

    public function execute($params = [])
    {
        $executeParams = $params ?: $this->params;
        return $this->db->query($this->sql, $executeParams);
    }

    public function fetch()
    {
        return $this->execute()->fetch();
    }

    public function fetchAll()
    {
        return $this->execute()->fetchAll();
    }

    public function fetchColumn()
    {
        return $this->execute()->fetchColumn();
    }
}
