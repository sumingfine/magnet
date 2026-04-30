<?php
/**
 * Meilisearch 操作类
 * 兼容 PHP 5.6 - 8.5
 */

class meilisearch {
    private $host;
    private $master_key;
    private $index_name;
    private $timeout;
    
    /**
     * 构造函数
     */
    public function __construct($host = null, $master_key = null, $index_name = null, $timeout = null) {
        $this->host = $host === null ? MEILISEARCH_HOST : $host;
        $this->master_key = $master_key === null ? MEILISEARCH_MASTER_KEY : $master_key;
        $this->index_name = $index_name === null ? MEILISEARCH_INDEX : $index_name;
        $this->timeout = $timeout === null ? MEILISEARCH_TIMEOUT : $timeout;
    }
    
    /**
     * 执行API请求
     */
    private function request($method, $endpoint, $data = null) {
        $url = $this->host . $endpoint;
        $ch = curl_init();
        
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        
        $headers = array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->master_key
        );
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        
        if ($data !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }
        
        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        
        if ($error) {
            return array('error' => $error, 'http_code' => $http_code);
        }
        
        return array(
            'data' => json_decode($response, true),
            'http_code' => $http_code
        );
    }
    
    /**
     * 测试连接
     */
    public function health() {
        $result = $this->request('GET', '/health');
        return isset($result['http_code']) && $result['http_code'] == 200;
    }
    
    /**
     * 创建索引
     */
    public function create_index($primary_key = 'infohash') {
        $data = array(
            'uid' => $this->index_name,
            'primaryKey' => $primary_key
        );
        return $this->request('POST', '/indexes', $data);
    }
    
    /**
     * 删除索引
     */
    public function delete_index() {
        return $this->request('DELETE', '/indexes/' . $this->index_name);
    }
    
    /**
     * 获取索引信息
     */
    public function get_index() {
        return $this->request('GET', '/indexes/' . $this->index_name);
    }
    
    /**
     * 添加文档
     */
    public function add_documents($documents) {
        return $this->request('POST', '/indexes/' . $this->index_name . '/documents', $documents);
    }
    
    /**
     * 更新文档
     */
    public function update_documents($documents) {
        return $this->request('PUT', '/indexes/' . $this->index_name . '/documents', $documents);
    }
    
    /**
     * 删除文档
     */
    public function delete_document($document_id) {
        return $this->request('DELETE', '/indexes/' . $this->index_name . '/documents/' . $document_id);
    }
    
    /**
     * 搜索
     */
    public function search($query, $limit = 20, $offset = 0, $filters = null, $sort = null) {
        $data = array(
            'q' => $query,
            'limit' => $limit,
            'offset' => $offset,
            'attributesToHighlight' => array('name', 'files.path'),
            'highlightPreTag' => '<mark>',
            'highlightPostTag' => '</mark>'
        );
        
        if ($filters) {
            $data['filter'] = $filters;
        }
        
        if ($sort) {
            $data['sort'] = $sort;
        }
        
        return $this->request('POST', '/indexes/' . $this->index_name . '/search', $data);
    }
    
    /**
     * 更新索引设置
     */
    public function update_settings($settings) {
        return $this->request('PATCH', '/indexes/' . $this->index_name . '/settings', $settings);
    }
    
    /**
     * 获取索引设置
     */
    public function get_settings() {
        return $this->request('GET', '/indexes/' . $this->index_name . '/settings');
    }
    
    /**
     * 清空索引
     */
    public function clear_index() {
        return $this->request('DELETE', '/indexes/' . $this->index_name . '/documents');
    }
    
    /**
     * 获取任务状态
     */
    public function get_task($task_id) {
        return $this->request('GET', '/tasks/' . $task_id);
    }
}
?>