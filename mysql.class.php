<?php
/**
 * MySQL操作类 - 移除全文搜索相关方法
 * 兼容 PHP 5.6 - 8.5
 */

class mysql {
    private $connection;
    private $last_query;
    private $error;
    private $host;
    private $user;
    private $pass;
    private $dbname;
    private $port;
    private $charset;
    private $persistent;
    
    /**
     * 构造函数
     */
    public function __construct($host = null, $user = null, $pass = null, $dbname = null, $port = null, $charset = null) {
        $this->host = $host === null ? DB_HOST : $host;
        $this->user = $user === null ? DB_USER : $user;
        $this->pass = $pass === null ? DB_PASS : $pass;
        $this->dbname = $dbname === null ? DB_NAME : $dbname;
        $this->port = $port === null ? DB_PORT : $port;
        $this->charset = $charset === null ? DB_CHARSET : $charset;
        $this->persistent = DB_PERSISTENT;
        
        $this->connect();
    }
    
    /**
     * 连接数据库
     */
    private function connect() {
        $hostname = $this->host;
        if ($this->persistent) {
            $hostname = 'p:' . $hostname;
        }
        
        $this->connection = @new mysqli($hostname, $this->user, $this->pass, $this->dbname, $this->port);
        
        if ($this->connection->connect_error) {
            $this->error = "连接失败: " . $this->connection->connect_error;
            if (DEBUG_MODE) {
                die($this->error);
            }
            return false;
        }
        
        $this->connection->set_charset($this->charset);
        
        return true;
    }
    
    /**
     * 执行查询
     */
    public function query($sql) {
        $this->last_query = $sql;
        $result = $this->connection->query($sql);
        
        if (!$result) {
            $this->error = $this->connection->error;
            if (DEBUG_MODE) {
                echo "SQL错误: " . $this->error . "<br>\n";
                echo "SQL语句: " . $sql . "<br>\n";
            }
            error_log("SQL Error: " . $this->error . " | SQL: " . $sql . "\n", 3, LOG_PATH . 'sql_errors.log');
            return false;
        }
        
        return $result;
    }
    
    /**
     * 获取单条记录
     */
    public function fetch_one($sql) {
        $result = $this->query($sql);
        if ($result && $result->num_rows > 0) {
            return $result->fetch_assoc();
        }
        return false;
    }
    
    /**
     * 获取多条记录
     */
    public function fetch_all($sql) {
        $result = $this->query($sql);
        $data = array();
        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $data[] = $row;
            }
        }
        return $data;
    }
    
    /**
     * 插入数据
     */
    public function insert($table, $data) {
        $fields = array();
        $values = array();
        
        foreach ($data as $key => $value) {
            $fields[] = "`$key`";
            $values[] = "'" . $this->escape_string($value) . "'";
        }
        
        $sql = "INSERT INTO `$table` (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $values) . ")";
        $this->query($sql);
        
        return $this->connection->insert_id;
    }
    
    /**
     * 批量插入数据
     */
    public function insert_batch($table, $data_array) {
        if (empty($data_array)) {
            return 0;
        }
        
        $fields = array_keys($data_array[0]);
        $fields_sql = "`" . implode("`, `", $fields) . "`";
        
        $values_sql = array();
        foreach ($data_array as $data) {
            $escaped_values = array();
            foreach ($fields as $field) {
                $escaped_values[] = "'" . $this->escape_string($data[$field]) . "'";
            }
            $values_sql[] = "(" . implode(", ", $escaped_values) . ")";
        }
        
        $sql = "INSERT INTO `$table` ($fields_sql) VALUES " . implode(", ", $values_sql);
        $this->query($sql);
        
        return $this->connection->affected_rows;
    }
    
    /**
     * 更新数据
     */
    public function update($table, $data, $where) {
        $sets = array();
        foreach ($data as $key => $value) {
            $sets[] = "`$key` = '" . $this->escape_string($value) . "'";
        }
        
        $sql = "UPDATE `$table` SET " . implode(', ', $sets) . " WHERE $where";
        $this->query($sql);
        
        return $this->connection->affected_rows;
    }
    
    /**
     * 删除数据
     */
    public function delete($table, $where) {
        $sql = "DELETE FROM `$table` WHERE $where";
        $this->query($sql);
        
        return $this->connection->affected_rows;
    }
    
    /**
     * 获取记录数
     */
    public function count($table, $where = '1=1') {
        $sql = "SELECT COUNT(*) as total FROM `$table` WHERE $where";
        $result = $this->fetch_one($sql);
        return $result ? intval($result['total']) : 0;
    }
    
    /**
     * 转义字符串
     */
    public function escape_string($string) {
        return $this->connection->real_escape_string($string);
    }
    
    /**
     * 获取最后插入ID
     */
    public function insert_id() {
        return $this->connection->insert_id;
    }
    
    /**
     * 获取错误信息
     */
    public function get_error() {
        return $this->error;
    }
    
    /**
     * 获取最后执行的SQL
     */
    public function get_last_query() {
        return $this->last_query;
    }
    
    /**
     * 关闭连接
     */
    public function close() {
        if ($this->connection) {
            $this->connection->close();
        }
    }
    
    /**
     * 析构函数
     */
    public function __destruct() {
        $this->close();
    }
}
?>