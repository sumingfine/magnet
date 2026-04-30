<?php
/**
 * SQLite 数据库操作类
 * 兼容 PHP 5.6 - 8.5
 */

class sqlite {
    private $db = null;
    private $connected = false;
    private $db_file = '';
    
    /**
     * 构造函数
     */
    public function __construct($db_file = null) {
        if ($db_file === null) {
            $db_file = DB_FILE;
        }
        $this->db_file = $db_file;
        $this->connect();
    }
    
    /**
     * 连接数据库
     */
    private function connect() {
        // 确保数据目录存在
        $data_dir = dirname($this->db_file);
        if (!is_dir($data_dir)) {
            mkdir($data_dir, 0755, true);
        }
        
        try {
            $this->db = new SQLite3($this->db_file);
            $this->db->enableExceptions(true);
            
            // 设置PRAGMA优化
            $this->db->exec('PRAGMA journal_mode = WAL');
            $this->db->exec('PRAGMA synchronous = NORMAL');
            $this->db->exec('PRAGMA cache_size = 10000');
            $this->db->exec('PRAGMA temp_store = MEMORY');
            
            $this->connected = true;
        } catch (Exception $e) {
            $this->connected = false;
            error_log("SQLite连接失败: " . $e->getMessage());
            die("数据库连接失败: " . $e->getMessage());
        }
    }
    
    /**
     * 检查连接是否有效
     */
    private function check_connection() {
        if (!$this->connected || $this->db === null) {
            $this->connect();
        }
    }
    
    /**
     * 转义字符串
     */
    public function escape_string($string) {
        $this->check_connection();
        return SQLite3::escapeString($string);
    }
    
    /**
     * 执行SQL语句
     */
    public function query($sql) {
        $this->check_connection();
        try {
            return $this->db->query($sql);
        } catch (Exception $e) {
            error_log("SQLite查询失败: " . $e->getMessage() . " SQL: " . $sql);
            return false;
        }
    }
    
    /**
     * 执行SQL并返回影响行数
     */
    public function exec($sql) {
        $this->check_connection();
        try {
            return $this->db->exec($sql);
        } catch (Exception $e) {
            error_log("SQLite执行失败: " . $e->getMessage() . " SQL: " . $sql);
            return false;
        }
    }
    
    /**
     * 获取单条记录
     */
    public function fetch_one($sql) {
        $result = $this->query($sql);
        if ($result) {
            $row = $result->fetchArray(SQLITE3_ASSOC);
            $result->finalize();
            return $row ? $row : null;
        }
        return null;
    }
    
    /**
     * 获取所有记录
     */
    public function fetch_all($sql) {
        $result = $this->query($sql);
        $rows = array();
        if ($result) {
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $rows[] = $row;
            }
            $result->finalize();
        }
        return $rows;
    }
    
    /**
     * 获取单条记录的单个字段值
     */
    public function fetch_one_field($sql) {
        $result = $this->query($sql);
        if ($result) {
            $row = $result->fetchArray(SQLITE3_NUM);
            $result->finalize();
            return $row ? $row[0] : null;
        }
        return null;
    }
    
    /**
     * 插入记录
     */
    public function insert($table, $data) {
        $this->check_connection();
        
        $fields = array();
        $placeholders = array();
        $values = array();
        
        foreach ($data as $key => $value) {
            $fields[] = '"' . $this->escape_string($key) . '"';
            $placeholders[] = '?';
            $values[] = $value;
        }
        
        $sql = 'INSERT INTO "' . $this->escape_string($table) . '" (' . implode(', ', $fields) . ') VALUES (' . implode(', ', $placeholders) . ')';
        
        try {
            $stmt = $this->db->prepare($sql);
            if ($stmt) {
                foreach ($values as $i => $value) {
                    $param_type = is_int($value) ? SQLITE3_INTEGER : (is_float($value) ? SQLITE3_FLOAT : SQLITE3_TEXT);
                    $stmt->bindValue($i + 1, $value, $param_type);
                }
                $result = $stmt->execute();
                $last_id = $this->db->lastInsertRowID();
                $stmt->close();
                return $last_id;
            }
        } catch (Exception $e) {
            error_log("SQLite插入失败: " . $e->getMessage());
        }
        return false;
    }
    
    /**
     * 批量插入
     */
    public function insert_batch($table, $data_list) {
        if (empty($data_list)) {
            return 0;
        }
        
        $this->check_connection();
        $inserted = 0;
        
        // 开始事务
        $this->db->exec('BEGIN TRANSACTION');
        
        try {
            foreach ($data_list as $data) {
                $result = $this->insert($table, $data);
                if ($result !== false) {
                    $inserted++;
                }
            }
            $this->db->exec('COMMIT');
        } catch (Exception $e) {
            $this->db->exec('ROLLBACK');
            error_log("批量插入失败: " . $e->getMessage());
        }
        
        return $inserted;
    }
    
    /**
     * 更新记录
     */
    public function update($table, $data, $where) {
        $this->check_connection();
        
        $sets = array();
        $values = array();
        
        foreach ($data as $key => $value) {
            $sets[] = '"' . $this->escape_string($key) . '" = ?';
            $values[] = $value;
        }
        
        $sql = 'UPDATE "' . $this->escape_string($table) . '" SET ' . implode(', ', $sets) . ' WHERE ' . $where;
        
        try {
            $stmt = $this->db->prepare($sql);
            if ($stmt) {
                foreach ($values as $i => $value) {
                    $param_type = is_int($value) ? SQLITE3_INTEGER : (is_float($value) ? SQLITE3_FLOAT : SQLITE3_TEXT);
                    $stmt->bindValue($i + 1, $value, $param_type);
                }
                $result = $stmt->execute();
                $changes = $this->db->changes();
                $stmt->close();
                return $changes;
            }
        } catch (Exception $e) {
            error_log("SQLite更新失败: " . $e->getMessage());
        }
        return false;
    }
    
    /**
     * 删除记录
     */
    public function delete($table, $where) {
        $this->check_connection();
        $sql = 'DELETE FROM "' . $this->escape_string($table) . '" WHERE ' . $where;
        return $this->exec($sql);
    }
    
    /**
     * 统计记录数
     */
    public function count($table, $where = '') {
        $sql = 'SELECT COUNT(*) as count FROM "' . $this->escape_string($table) . '"';
        if ($where) {
            $sql .= ' WHERE ' . $where;
        }
        $result = $this->fetch_one($sql);
        return $result ? intval($result['count']) : 0;
    }
    
    /**
     * 获取最后插入的ID
     */
    public function lastInsertId() {
        $this->check_connection();
        return $this->db->lastInsertRowID();
    }
    
    /**
     * 获取影响行数
     */
    public function affectedRows() {
        $this->check_connection();
        return $this->db->changes();
    }
    
    /**
     * 关闭数据库连接
     */
    public function close() {
        if ($this->db !== null) {
            $this->db->close();
            $this->db = null;
            $this->connected = false;
        }
    }
    
    /**
     * 析构函数
     */
    public function __destruct() {
        $this->close();
    }
    
    /**
     * 创建磁力表
     */
    public function create_magnet_table() {
        $sql = "
        CREATE TABLE IF NOT EXISTS 'magnet' (
            'id' INTEGER PRIMARY KEY AUTOINCREMENT,
            'hash' TEXT NOT NULL UNIQUE,
            'name' TEXT NOT NULL DEFAULT '',
            'total_size' INTEGER NOT NULL DEFAULT 0,
            'file_count' INTEGER NOT NULL DEFAULT 0,
            'file_list' TEXT NOT NULL DEFAULT '[]',
            'spider_time' INTEGER NOT NULL DEFAULT 0
        )";
        
        $this->exec($sql);
        
        // 创建索引
        $this->exec('CREATE INDEX IF NOT EXISTS idx_hash ON magnet(hash)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_name ON magnet(name)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_spider_time ON magnet(spider_time)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_total_size ON magnet(total_size)');
        
        return true;
    }
}
?>