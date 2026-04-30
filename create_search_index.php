#!/usr/bin/env php
<?php
if(php_sapi_name() != 'cli'){
    exit('only cli');
}
/**
 * 创建Meilisearch索引并导入数据 - 支持断点续传（SQLite版本）
 * 命令行运行: php create_search_index.php        # 增量导入（从上次中断处继续）
 *            php create_search_index.php init    # 初始化模式（清空所有索引，从0开始重建）
 *            php create_search_index.php all     # 全量模式（更新/覆盖所有文档，基于数据库当前数据）
 */

require_once('common.php');

/**
 * 清理字符串中的无效 UTF-8 字符（兼容 PHP 5.6）
 * @param string $str 原始字符串
 * @return string 清理后的字符串
 */
function clean_utf8($str) {
    if (empty($str)) {
        return '';
    }
    
    // 方法1：使用 iconv 忽略无效字符（推荐，兼容性好）
    $str = @iconv('UTF-8', 'UTF-8//IGNORE', $str);
    
    // 如果 iconv 失败，尝试 mb_convert_encoding
    if ($str === false || empty($str)) {
        $str = @mb_convert_encoding($str, 'UTF-8', 'UTF-8');
    }
    
    // 如果还是失败，使用正则表达式清理
    if (empty($str)) {
        // 移除无效的 UTF-8 序列
        $str = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x80-\x9F]/u', '', $str);
    }
    
    // 移除控制字符（除了制表符、换行符、回车符）
    $str = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $str);
    
    return $str;
}

/**
 * 递归清理数组中的所有字符串
 * @param mixed $data 要清理的数据
 * @return mixed 清理后的数据
 */
function clean_utf8_recursive($data) {
    if (is_string($data)) {
        return clean_utf8($data);
    } elseif (is_array($data)) {
        foreach ($data as $key => $value) {
            $data[$key] = clean_utf8_recursive($value);
        }
        return $data;
    } else {
        return $data;
    }
}

/**
 * 安全地将数据编码为 JSON，处理无效 UTF-8
 * @param mixed $data 要编码的数据
 * @return string|false JSON 字符串或 false
 */
function safe_json_encode($data) {
    // 先递归清理所有字符串
    $clean_data = clean_utf8_recursive($data);
    
    // 尝试标准 JSON 编码
    $json = json_encode($clean_data);
    
    // 如果成功，直接返回
    if ($json !== false && json_last_error() === JSON_ERROR_NONE) {
        return $json;
    }
    
    // 如果失败，尝试使用 JSON_UNESCAPED_UNICODE（PHP 5.4+）
    if (defined('JSON_UNESCAPED_UNICODE')) {
        $json = json_encode($clean_data, JSON_UNESCAPED_UNICODE);
        if ($json !== false && json_last_error() === JSON_ERROR_NONE) {
            return $json;
        }
    }
    
    // 如果仍然失败，返回 false
    return false;
}

/**
 * 获取索引的文档数量
 * @param string $host Meilisearch主机
 * @param string $master_key 密钥
 * @param string $index_name 索引名
 * @return int 文档数量
 */
function get_document_count($host, $master_key, $index_name) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_TIMEOUT, 3);
    curl_setopt($ch, CURLOPT_URL, $host . "/stats");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Authorization: Bearer ' . $master_key
    ));
    $response = curl_exec($ch);
    curl_close($ch);
    $stats = json_decode($response, true);
    if (isset($stats['indexes'][$index_name]['numberOfDocuments'])) {
        return intval($stats['indexes'][$index_name]['numberOfDocuments']);
    }
    return 0;
}

/**
 * 删除索引中的所有文档（保留索引结构）
 * @param string $host Meilisearch主机
 * @param string $master_key 密钥
 * @param string $index_name 索引名
 * @return bool 是否成功
 */
function clear_all_documents($host, $master_key, $index_name) {
    echo "   正在清空索引中的所有文档...\n";
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $host . "/indexes/" . $index_name . "/documents");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Authorization: Bearer ' . $master_key
    ));
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($http_code == 202 || $http_code == 204) {
        echo "   ✓ 所有文档已删除\n";
        return true;
    } else {
        echo "   ✗ 删除文档失败: " . $response . "\n";
        return false;
    }
}

/**
 * 等待索引完成并验证文档数量
 * @param string $host Meilisearch主机
 * @param string $master_key 密钥
 * @param string $index_name 索引名
 * @param int $expected_count 期望的文档数量
 * @param int $timeout 超时时间（秒）
 * @return bool 是否成功
 */
function wait_for_indexing($host, $master_key, $index_name, $expected_count, $timeout = 60) {
    $start_time = time();
    $last_doc_count = 0;
    $check_count = 0;
    
    while (time() - $start_time < $timeout) {
        $doc_count = get_document_count($host, $master_key, $index_name);
        $check_count++;
        
        if ($doc_count >= $expected_count) {
            echo "\n     ✓ 索引已完成，文档数: {$doc_count}\n";
            return true;
        }else{
            echo "\r     索引文档数: {$doc_count} / {$expected_count} (检查次数: {$check_count})";
            if ($doc_count != $last_doc_count) {
                
                $last_doc_count = $doc_count;
            }

        }
        
        usleep(500000);
    }
    
    echo "\n     ⚠️ 等待超时 ({$timeout}秒)，当前文档数: {$last_doc_count}，期望: {$expected_count}\n";
    return false;
}

echo "开始创建Meilisearch索引...\n\n";

$host = MEILISEARCH_HOST;
$master_key = MEILISEARCH_MASTER_KEY;
$index_name = MEILISEARCH_INDEX;

// 检查命令行参数
$mode = isset($argv[1]) ? $argv[1] : '';
$init_mode = ($mode == 'init');
$all_mode = ($mode == 'all');

if ($init_mode) {
    echo "模式: 初始化模式（清空所有索引，从0开始重建）\n\n";
} elseif ($all_mode) {
    echo "模式: 全量更新模式（更新/覆盖所有文档，基于数据库当前数据）\n";
    echo "提示: 此模式会从数据库读取所有数据并更新到索引中（相同ID的文档会被覆盖）\n\n";
} else {
    echo "模式: 增量导入（从上次中断处继续，跳过已导入数据）\n";
    echo "提示: 使用 'php create_search_index.php init' 进行初始化重建\n";
    echo "      使用 'php create_search_index.php all' 进行全量更新\n\n";
}

// 确保缓存目录存在
if (!is_dir(CACHE_PATH)) {
    mkdir(CACHE_PATH, 0755, true);
    echo "创建缓存目录: " . CACHE_PATH . "\n";
}

// 记录进度文件路径
$progress_file = CACHE_PATH . 'meilisearch_progress.json';

/**
 * 读取导入进度
 */
function read_progress($progress_file) {
    if (!file_exists($progress_file)) {
        return array('last_id' => 0, 'total_imported' => 0);
    }
    
    $content = file_get_contents($progress_file);
    if ($content === false) {
        return array('last_id' => 0, 'total_imported' => 0);
    }
    
    $data = json_decode($content, true);
    if (!is_array($data)) {
        return array('last_id' => 0, 'total_imported' => 0);
    }
    
    return array(
        'last_id' => isset($data['last_id']) ? intval($data['last_id']) : 0,
        'total_imported' => isset($data['total_imported']) ? intval($data['total_imported']) : 0
    );
}

/**
 * 保存导入进度
 */
function save_progress($progress_file, $last_id, $total_imported) {
    $data = array(
        'last_id' => $last_id,
        'total_imported' => $total_imported,
        'last_update' => date('Y-m-d H:i:s')
    );
    $json = json_encode($data, JSON_PRETTY_PRINT);
    file_put_contents($progress_file, $json);
    return true;
}

/**
 * 从Meilisearch获取最后导入的ID和文档数
 */
function get_meilisearch_progress($host, $master_key, $index_name) {
    // 获取文档总数
    $total_docs = get_document_count($host, $master_key, $index_name);
    
    // 获取最大ID
    $search_data = array(
        'q' => '',
        'sort' => array('id:desc'),
        'limit' => 1
    );
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $host . "/indexes/" . $index_name . "/search");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($search_data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Content-Type: application/json',
        'Authorization: Bearer ' . $master_key
    ));
    $response = curl_exec($ch);
    curl_close($ch);
    
    $result = json_decode($response, true);
    $max_id = 0;
    if (isset($result['hits'][0]['id'])) {
        $max_id = intval($result['hits'][0]['id']);
    }
    
    return array('last_id' => $max_id, 'total_imported' => $total_docs);
}

// 1. 测试连接
echo "1. 测试Meilisearch连接...\n";
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $host . "/health");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 5);
$response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($http_code != 200) {
    die("✗ Meilisearch连接失败！请确保服务已启动。\n");
}
echo "   ✓ 连接成功\n\n";

// 2. 检查数据库
echo "2. 检查数据库数据...\n";
$db = new sqlite();
$total = $db->count('magnet');
echo "   数据库中有 " . $total . " 条记录\n";

if ($total == 0) {
    die("   ✗ 数据库中没有数据！请先运行数据导入脚本\n");
}

// 获取最小ID和最大ID
$min_id_result = $db->fetch_one("SELECT MIN(id) as min_id FROM magnet");
$max_id_result = $db->fetch_one("SELECT MAX(id) as max_id FROM magnet");
$min_db_id = $min_id_result ? intval($min_id_result['min_id']) : 0;
$max_db_id = $max_id_result ? intval($max_id_result['max_id']) : 0;
echo "   数据库ID范围: {$min_db_id} - {$max_db_id}\n";
echo "\n";

// 3. 根据模式处理索引
if ($init_mode) {
    // init模式：删除整个索引并重建
    echo "3. 初始化模式：删除旧索引...\n";
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $host . "/indexes/" . $index_name);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Authorization: Bearer ' . $master_key
    ));
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($http_code == 202 || $http_code == 204) {
        echo "   ✓ 索引已删除\n";
    } else {
        echo "   ⚠️ 索引不存在或删除失败，将继续创建新索引\n";
    }
    sleep(1);
    
    // 重置进度
    save_progress($progress_file, 0, 0);
    echo "   进度已重置\n";
    $start_id = 0;
    $already_imported = 0;
    
    // 创建新索引
    echo "   创建新索引...\n";
    $data = array(
        'uid' => $index_name,
        'primaryKey' => 'id'
    );
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $host . "/indexes");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Content-Type: application/json',
        'Authorization: Bearer ' . $master_key
    ));
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($http_code == 202 || $http_code == 201) {
        echo "   ✓ 索引创建请求已提交\n";
    } else {
        echo "   ✗ 索引创建失败: " . $response . "\n";
        exit;
    }
    sleep(1);
    
    // 验证索引创建
    $max_wait = 10;
    $waited = 0;
    $index_ready = false;
    
    while ($waited < $max_wait) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $host . "/indexes/" . $index_name);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Authorization: Bearer ' . $master_key
        ));
        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($http_code == 200) {
            echo "   ✓ 索引已就绪\n";
            $index_ready = true;
            break;
        }
        
        sleep(1);
        $waited++;
    }
    
    if (!$index_ready) {
        die("   ✗ 索引创建超时\n");
    }
    echo "\n";
    
    // 配置索引设置
    echo "4. 配置索引设置...\n";
    $settings = array(
        'searchableAttributes' => array('name', 'hash'),
        'displayedAttributes' => array('*'),
        'filterableAttributes' => array('file_count', 'total_size'),
        'sortableAttributes' => array('spider_time', 'total_size', 'id')
    );
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $host . "/indexes/" . $index_name . "/settings");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PATCH');
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($settings));
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Content-Type: application/json',
        'Authorization: Bearer ' . $master_key
    ));
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($http_code == 202) {
        echo "   ✓ 索引设置配置已提交\n";
    } else {
        echo "   ⚠️ 索引设置配置失败: " . $response . "\n";
    }
    sleep(1);
    echo "\n";
    
    // 全量导入所有数据
    $start_id = 0;
    $already_imported = 0;
    
} elseif ($all_mode) {
    // all模式：不删除索引，直接覆盖更新所有文档
    echo "3. 全量更新模式：检查索引...\n";
    
    // 检查索引是否存在
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $host . "/indexes/" . $index_name);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Authorization: Bearer ' . $master_key
    ));
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($http_code != 200) {
        echo "   索引不存在，将创建新索引...\n";
        
        // 创建索引
        $data = array(
            'uid' => $index_name,
            'primaryKey' => 'id'
        );
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $host . "/indexes");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $master_key
        ));
        $response = curl_exec($ch);
        curl_close($ch);
        echo "   ✓ 索引创建请求已提交\n";
        sleep(1);
        
        // 配置索引设置
        echo "   配置索引设置...\n";
        $settings = array(
            'searchableAttributes' => array('name', 'hash'),
            'displayedAttributes' => array('*'),
            'filterableAttributes' => array('file_count', 'total_size'),
            'sortableAttributes' => array('spider_time', 'total_size', 'id')
        );
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $host . "/indexes/" . $index_name . "/settings");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PATCH');
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($settings));
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $master_key
        ));
        $response = curl_exec($ch);
        curl_close($ch);
        echo "   ✓ 索引设置配置已提交\n";
        sleep(1);
    } else {
        echo "   ✓ 索引已存在，将更新所有文档（相同ID会被覆盖）\n";
    }
    
    // all模式：从0开始导入所有数据（覆盖更新）
    $start_id = 0;
    $already_imported = 0;
    save_progress($progress_file, $start_id, $already_imported);
    echo "   进度已重置，将导入所有数据（覆盖更新）\n";
    echo "\n";
    
} else {
    // 增量模式：检查索引是否存在
    echo "3. 增量模式：检查索引状态...\n";
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $host . "/indexes/" . $index_name);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Authorization: Bearer ' . $master_key
    ));
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($http_code != 200) {
        echo "   索引不存在，将创建新索引...\n";
        
        // 创建索引
        $data = array(
            'uid' => $index_name,
            'primaryKey' => 'id'
        );
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $host . "/indexes");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $master_key
        ));
        $response = curl_exec($ch);
        curl_close($ch);
        echo "   ✓ 索引创建请求已提交\n";
        sleep(1);
        
        // 配置索引设置
        echo "   配置索引设置...\n";
        $settings = array(
            'searchableAttributes' => array('name', 'hash'),
            'displayedAttributes' => array('*'),
            'filterableAttributes' => array('file_count', 'total_size'),
            'sortableAttributes' => array('spider_time', 'total_size', 'id')
        );
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $host . "/indexes/" . $index_name . "/settings");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PATCH');
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($settings));
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $master_key
        ));
        $response = curl_exec($ch);
        curl_close($ch);
        echo "   ✓ 索引设置配置已提交\n";
        sleep(1);
        
        // 重置进度
        $start_id = 0;
        $already_imported = 0;
        save_progress($progress_file, $start_id, $already_imported);
        echo "   进度已初始化\n";
    } else {
        echo "   ✓ 索引已存在\n";
        
        // 首先尝试从 Meilisearch 获取进度
        $meili_progress = get_meilisearch_progress($host, $master_key, $index_name);
        $meili_last_id = $meili_progress['last_id'];
        $meili_total = $meili_progress['total_imported'];
        
        echo "   Meilisearch 实际进度: 最大ID = {$meili_last_id}, 文档数 = {$meili_total}\n";
        
        // 读取本地进度文件
        if (file_exists($progress_file)) {
            $progress = read_progress($progress_file);
            $local_last_id = $progress['last_id'];
            $local_total = $progress['total_imported'];
            echo "   本地进度文件: 最大ID = {$local_last_id}, 已导入 = {$local_total}\n";
        } else {
            $local_last_id = 0;
            $local_total = 0;
            echo "   本地进度文件不存在\n";
        }
        
        // 以 Meilisearch 实际进度为准（更准确）
        if ($meili_last_id > 0) {
            $start_id = $meili_last_id;
            $already_imported = $meili_total;
            echo "   使用 Meilisearch 进度: 从 ID {$start_id} 之后继续\n";
        } else {
            $start_id = max($local_last_id, $meili_last_id);
            $already_imported = max($local_total, $meili_total);
            echo "   使用合并进度: 从 ID {$start_id} 之后继续\n";
        }
        
        // 保存进度到本地文件
        save_progress($progress_file, $start_id, $already_imported);
        echo "   进度已保存到本地文件\n";
        
        // 检查待导入数据
        $pending_count = $db->count('magnet', "id > " . intval($start_id));
        echo "   待导入数据: {$pending_count} 条 (ID > {$start_id})\n";
        
        if ($pending_count == 0) {
            echo "   没有新数据需要导入\n";
            echo "\n所有操作完成！\n";
            $db->close();
            exit;
        }
    }
    echo "\n";
}

// 4. 导入数据
echo "4. 开始导入数据...\n";

// 计算待导入数量
$new_count = $db->count('magnet', "id > " . intval($start_id));
echo "   本次需要导入: {$new_count} 条记录（ID > {$start_id}）\n\n";

$page_size = 1000;
$imported = $already_imported;
$batch_count = 0;
$current_id = $start_id;
$failed_batches = 0;

while (true) {
    $sql = "SELECT * FROM magnet WHERE id > " . intval($current_id) . " ORDER BY id LIMIT {$page_size}";
    $magnets = $db->fetch_all($sql);
    
    if (empty($magnets)) {
        break;
    }
    
    $batch_count++;
    $current_batch_size = count($magnets);
    $last_id = $magnets[count($magnets) - 1]['id'];
    
    $date = date("Y-m-d H:i:s");
    echo "   [$date] 批次 {$batch_count}: 处理 ID {$current_id} -> {$last_id} ({$current_batch_size} 条)...\n";
    
    $documents = array();
    foreach ($magnets as $magnet) {
        // 清理所有文本字段
        $hash = clean_utf8($magnet['hash']);
        $name_value = clean_utf8($magnet['name']);
        
        if (empty($name_value)) {
            $name_value = '未命名资源 - ' . substr($hash, 0, 16);
        }
        
        // 解析文件列表JSON
        $files = array();
        if (!empty($magnet['file_list'])) {
            $clean_file_list = clean_utf8($magnet['file_list']);
            $files = json_decode($clean_file_list, true);
            if (!is_array($files)) {
                $files = array();
            }
        }
        
        // 格式化文件列表（限制数量以控制文档大小）
        $formatted_files = array();
        foreach (array_slice($files, 0, 50) as $file) {
            $formatted_file = array(
                'path' => isset($file['path']) ? clean_utf8($file['path']) : '',
                'size' => isset($file['size']) ? intval($file['size']) : 0,
                'extension' => isset($file['extension']) ? clean_utf8($file['extension']) : ''
            );
            $formatted_files[] = $formatted_file;
        }
        
        $documents[] = array(
            'id' => intval($magnet['id']),
            'hash' => $hash,
            'name' => $name_value,
            'total_size' => intval($magnet['total_size']),
            'file_count' => intval($magnet['file_count']),
            'file_list' => $formatted_files,
            'spider_time' => intval($magnet['spider_time'])
        );
    }
    
    // 使用安全JSON编码函数
    $postData = safe_json_encode($documents);
    
    // 验证JSON编码是否成功
    if ($postData === false) {
        echo "     ✗ JSON编码失败，跳过此批次\n";
        $failed_batches++;
        $current_id = $last_id;
        if ($failed_batches >= 3) {
            echo "     连续失败3次，停止导入\n";
            break;
        }
        continue;
    }
    
    // 检查数据是否为空
    if (strlen($postData) == 0) {
        echo "     ✗ 编码后的JSON数据为空，跳过此批次\n";
        $failed_batches++;
        $current_id = $last_id;
        if ($failed_batches >= 3) {
            echo "     连续失败3次，停止导入\n";
            break;
        }
        continue;
    }
    
    $url = $host . "/indexes/" . $index_name . "/documents";
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Content-Type: application/json',
        'Authorization: Bearer ' . $master_key
    ));
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);
    curl_close($ch);
    
    // 检查cURL错误
    if ($curl_error) {
        echo "     ✗ cURL错误: " . $curl_error . "\n";
        $failed_batches++;
        $current_id = $last_id;
        if ($failed_batches >= 3) {
            echo "     连续失败3次，停止导入\n";
            break;
        }
        continue;
    }
    
    if ($http_code == 202) {
        $imported += $current_batch_size;
        $current_id = $last_id;
        echo "     ✓ 数据已提交 (累计: {$imported})\n";
        
        // 保存进度
        save_progress($progress_file, $current_id, $imported);
        echo "     [进度已保存: ID <= {$current_id}, 总计 {$imported} 条]\n";
        
        // 重置失败计数
        $failed_batches = 0;
        
        // 每10个批次等待一次索引完成
        if ($batch_count % 10 == 0) {
            echo "     等待索引完成...";
            wait_for_indexing($host, $master_key, $index_name, $imported, 600);
        }
    } else {
        echo "     ✗ 失败 (HTTP: {$http_code})\n";
        echo "      错误响应: " . substr($response, 0, 200) . "\n";
        $failed_batches++;
        $current_id = $last_id;
        if ($failed_batches >= 3) {
            echo "     连续失败3次，停止导入\n";
            break;
        }
    }
    
    echo "\n";
}

echo "\n   导入完成！本次成功导入: " . ($imported - $already_imported) . " 条\n";
echo "   累计总导入: {$imported} 条\n";

// 5. 最终验证
echo "\n5. 最终验证...\n";
$final_doc_count = get_document_count($host, $master_key, $index_name);
echo "   最终索引文档数: {$final_doc_count}\n";

if ($final_doc_count >= $imported) {
    echo "   ✓ 所有数据已同步完成！\n";
} else {
    echo "   ⚠️ 文档数不匹配，可能需要重新运行导入\n";
    echo "   提示: 索引可能还在处理中，请稍后再次运行 'php create_search_index.php' 继续导入\n";
}

// 6. 测试搜索
echo "\n6. 测试搜索...\n";
$search_data = array('q' => '', 'limit' => 0);
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $host . "/indexes/" . $index_name . "/search");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($search_data));
curl_setopt($ch, CURLOPT_HTTPHEADER, array(
    'Content-Type: application/json',
    'Authorization: Bearer ' . $master_key
));
$response = curl_exec($ch);
curl_close($ch);
$result = json_decode($response, true);
$search_total = isset($result['estimatedTotalHits']) ? $result['estimatedTotalHits'] : 0;

if ($search_total > 0) {
    echo "   ✓ 搜索成功！找到 " . number_format($search_total) . " 条结果\n";
} else {
    echo "   ⚠️ 搜索无结果（索引可能仍在处理中）\n";
}

echo "\n所有操作完成！\n";

// 显示最终进度
if (!$init_mode && !$all_mode) {
    if (file_exists($progress_file)) {
        $final_progress = read_progress($progress_file);
        echo "\n当前进度已保存: ID <= {$final_progress['last_id']}, 已导入 {$final_progress['total_imported']} 条\n";
    }
}

$db->close();
?>