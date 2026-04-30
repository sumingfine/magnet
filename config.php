<?php
/**
 * 配置文件
 * 所有系统配置都在这里修改
 */

// 路径配置
define('ROOT_PATH', dirname(__FILE__));                    // 根目录路径
define('MAGNET_PATH', ROOT_PATH . '/dhtspider/magnet/');   // 磁力文件目录
define('LOG_PATH', ROOT_PATH . '/logs/');                  // 日志目录
define('CACHE_PATH', ROOT_PATH . '/cache/');               // 缓存目录
define('DATA_PATH', ROOT_PATH . '/data/');                 // 数据目录

// 数据库配置 - SQLite
define('DB_TYPE', 'sqlite');                // 数据库类型: sqlite
define('DB_FILE', ROOT_PATH . '/data/magnet.db');  // SQLite数据库文件路径

// Meilisearch 配置
define('MEILISEARCH_HOST', 'http://127.0.0.1:7700');  // Meilisearch主机地址
define('MEILISEARCH_MASTER_KEY', 'dhtspider');         // Master Key
define('MEILISEARCH_INDEX', 'magnets');               // 索引名称
define('MEILISEARCH_TIMEOUT', 30);                    // 超时时间(秒)

// 搜索字段配置
define('SEARCH_FIELDS', 'name,hash');                 // 可搜索字段
define('SEARCH_PRIMARY_FIELD', 'hash');               // 主搜索字段

// 热门搜索关键词配置（人工设置）
$hot_keywords = array(
    array('keyword' => '电影'),
    array('keyword' => '电视剧'),
    array('keyword' => '纪录片'),
    array('keyword' => '综艺'),
    array('keyword' => '动画'),
);

// 系统配置
define('SITE_NAME', '磁力搜索');      // 网站名称
define('SITE_URL', 'http://localhost'); // 网站URL
define('SITE_KEYWORDS', '磁力搜索,BT搜索,资源搜索'); // 网站关键词
define('SITE_DESCRIPTION', '免费、快速、全面的资源搜索引擎'); // 网站描述

// 分页配置
define('PAGE_SIZE', 20);              // 每页显示数量
define('MAX_PAGES', 100);             // 最大页码数

// 搜索配置
define('SEARCH_TIMEOUT', 30);         // 搜索超时时间(秒)
define('HOT_KEYWORDS_COUNT', 10);     // 热门关键词显示数量
define('CACHE_TIME', 3600);           // 缓存时间(秒)

// 功能开关
define('ENABLE_MEILISEARCH', true);   // 是否使用Meilisearch

// 数据库连接配置
define('DB_PERSISTENT', false);        // 是否使用持久连接（SQLite忽略）
define('DB_RECONNECT', true);          // 是否自动重连

// 时区设置
define('TIMEZONE', 'Asia/Shanghai');   // 时区

// 调试模式
define('DEBUG_MODE', false);          // 是否开启调试模式
?>