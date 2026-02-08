<?php

namespace App\Core;

/**
 * Simple file-based database using JSON
 * This is a temporary solution when SQLite/MySQL is not available
 */
class FileDatabase
{
    private static $instance = null;
    private $dataDir;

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

    /**
     * 确保数据表文件存在
     * 创建必要的表文件和默认管理员账户
     */
    private function ensureTables(): void
    {
        $tables = ['users', 'images', 'rate_limits'];
        foreach ($tables as $table) {
            $file = $this->dataDir . '/' . $table . '.json';
            if (!file_exists($file)) {
                $result = @file_put_contents($file, json_encode([]));
                if ($result === false) {
                    Logger::error("ensureTables: 无法创建表文件 $file");
                }
            }
        }
        
        // Create default admin user if none exists
        $users = $this->loadTable('users');
        $adminExists = false;
        foreach ($users as $user) {
            if (isset($user['username']) && $user['username'] === 'admin') {
                $adminExists = true;
                break;
            }
        }
        
        if (!$adminExists) {
            $this->insert('users', [
                'id' => 1,
                'username' => 'admin',
                'password' => password_hash('admin', PASSWORD_DEFAULT),
                'role' => 'admin',
                'created_at' => date('Y-m-d H:i:s')
            ]);
            Logger::info('Created default admin user (admin/admin)');
        }
    }

    /**
     * 加载数据表
     * @param string $table 表名
     * @return array 表数据
     */
    private function loadTable(string $table): array
    {
        $file = $this->dataDir . '/' . $table . '.json';
        if (!file_exists($file)) {
            return [];
        }
        
        $content = @file_get_contents($file);
        if ($content === false) {
            Logger::error("loadTable: 无法读取表文件 $file");
            return [];
        }
        
        $data = json_decode($content, true);
        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            Logger::error("loadTable: JSON解析失败 $file - " . json_last_error_msg());
            return [];
        }
        
        return is_array($data) ? $data : [];
    }

    /**
     * 保存数据表
     * @param string $table 表名
     * @param array $data 表数据
     * @return bool 是否成功
     */
    private function saveTable(string $table, array $data): bool
    {
        $file = $this->dataDir . '/' . $table . '.json';
        
        $json = json_encode($data, JSON_PRETTY_PRINT);
        if ($json === false) {
            Logger::error("saveTable: JSON编码失败 $table - " . json_last_error_msg());
            return false;
        }
        
        $result = @file_put_contents($file, $json);
        if ($result === false) {
            Logger::error("saveTable: 无法写入表文件 $file");
            return false;
        }
        
        return true;
    }

    public function query($sql, $params = [])
    {
        // Simple SQL parser for basic operations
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
        // Handle CREATE TABLE and other DDL statements
        if (preg_match('/^CREATE\s+TABLE/i', $sql)) {
            // For file database, tables are created automatically
            return true;
        }
        
        // For other exec statements, try to parse as query
        try {
            $result = $this->query($sql);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function prepare($sql)
    {
        return new FilePreparedStatement($this, $sql);
    }

    private function handleSelect($matches, $params)
    {
        $fields = trim($matches[1]);
        $table = trim($matches[2]);
        $where = isset($matches[3]) ? trim($matches[3]) : null;
        $orderBy = isset($matches[4]) ? trim($matches[4]) : null;
        $limit = isset($matches[5]) ? (int)$matches[5] : null;
        $offset = isset($matches[6]) ? (int)$matches[6] : 0;
        
        $data = $this->loadTable($table);
        
        // Apply WHERE clause
        if ($where) {
            $data = array_filter($data, function($row) use ($where, $params) {
                return $this->evaluateWhere($row, $where, $params);
            });
        }
        
        // Apply ORDER BY
        if ($orderBy) {
            $this->applyOrderBy($data, $orderBy);
        }
        
        // Apply LIMIT and OFFSET
        if ($limit !== null) {
            $data = array_slice($data, $offset, $limit);
        }
        
        // Select fields
        if ($fields !== '*') {
            $fieldList = array_map('trim', explode(',', $fields));
            
            // Check for aggregate functions
            $hasAggregates = false;
            $result = [];
            
            foreach ($fieldList as $field) {
                if (preg_match('/COUNT\s*\(\s*\*?\s*\)\s*(?:as\s+(\w+))?/i', $field, $m)) {
                    $alias = isset($m[1]) ? $m[1] : 'count';
                    $result[$alias] = count($data);
                    $hasAggregates = true;
                } elseif (preg_match('/SUM\s*\(\s*(\w+)\s*\)\s*(?:as\s+(\w+))?/i', $field, $m)) {
                    $sumField = $m[1];
                    $alias = isset($m[2]) ? $m[2] : $sumField;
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
            
            $data = array_map(function($row) use ($fieldList) {
                $result = [];
                foreach ($fieldList as $field) {
                    $result[$field] = $row[$field] ?? null;
                }
                return $result;
            }, $data);
        }
        
        return new FileResultSet($data);
    }

    private function handleInsert($matches, $params)
    {
        $table = trim($matches[1]);
        $fields = array_map('trim', explode(',', $matches[2]));
        $values = $matches[3];
        
        $data = $this->loadTable($table);
        
        // Generate new ID
        $maxId = 0;
        foreach ($data as $row) {
            if (isset($row['id']) && $row['id'] > $maxId) {
                $maxId = $row['id'];
            }
        }
        
        $newRow = ['id' => $maxId + 1];
        $paramIndex = 0;
        foreach ($fields as $field) {
            $newRow[$field] = $params[$paramIndex] ?? null;
            $paramIndex++;
        }
        
        $data[] = $newRow;
        $this->saveTable($table, $data);
        
        return new FileResultSet([]);
    }

    private function handleUpdate($matches, $params)
    {
        // TODO: Implement UPDATE if needed
        return new FileResultSet([]);
    }

    private function handleDelete($matches, $params)
    {
        // TODO: Implement DELETE if needed
        return new FileResultSet([]);
    }

    public function insert($table, $row)
    {
        $data = $this->loadTable($table);
        
        if (!isset($row['id'])) {
            // Generate new ID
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
        // Simple WHERE evaluation - just handle basic cases
        if (strpos($where, '=') !== false) {
            list($field, $value) = explode('=', $where, 2);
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

    private function applyOrderBy(&$data, $orderBy)
    {
        if (preg_match('/(\w+)\s+(ASC|DESC)/i', $orderBy, $matches)) {
            $field = $matches[1];
            $direction = strtoupper($matches[2]);
            
            usort($data, function($a, $b) use ($field, $direction) {
                $aVal = $a[$field] ?? '';
                $bVal = $b[$field] ?? '';
                
                if ($direction === 'DESC') {
                    return $bVal <=> $aVal;
                } else {
                    return $aVal <=> $bVal;
                }
            });
        }
    }
}

class FileResultSet
{
    private $data;
    private $index = 0;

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
            } else {
                return $row[$column] ?? null;
            }
        }
        return false;
    }
}

class FilePreparedStatement
{
    private $db;
    private $sql;
    private $params = [];

    public function __construct($db, $sql)
    {
        $this->db = $db;
        $this->sql = $sql;
    }

    public function bindValue($param, $value, $type = null)
    {
        if (is_int($param)) {
            // 1-based index to 0-based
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
        $result = $this->execute();
        return $result->fetch();
    }

    public function fetchAll()
    {
        $result = $this->execute();
        return $result->fetchAll();
    }

    public function fetchColumn()
    {
        $result = $this->execute();
        return $result->fetchColumn();
    }
}