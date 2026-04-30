#!/usr/bin/env php
<?php
if(php_sapi_name() != 'cli'){
    exit('only cli');
}
/**
 * 创建数据库表 - SQLite版本
 * 命令行运行: php create_db.php
 */

require_once('common.php');

echo "========================================\n";
echo "   创建SQLite数据库\n";
echo "========================================\n\n";

// 确保数据目录存在
if (!is_dir(DATA_PATH)) {
    mkdir(DATA_PATH, 0777, true);
    echo "创建数据目录: " . DATA_PATH . "\n";
}

// 初始化数据库连接
$db = new sqlite();

// 创建磁力表
if ($db->create_magnet_table()) {
    echo "✓ 表 magnet 创建成功\n";
} else {
    echo "✗ 表 magnet 创建失败\n";
    exit(1);
}

echo "\n========================================\n";
echo "数据库创建完成！\n";
echo "========================================\n";
echo "数据库类型: SQLite\n";
echo "数据库文件: " . DB_FILE . "\n";
echo "文件大小: " . (file_exists(DB_FILE) ? round(filesize(DB_FILE) / 1024, 2) . " KB" : "0 KB") . "\n";
chmod(DB_FILE, 0666);

// 显示表信息
echo "\n数据库表结构:\n";
$tables = $db->fetch_all("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name");
foreach ($tables as $table) {
    echo "  - " . $table['name'] . "\n";
}

$db->close();

echo "\n完成！\n";
?>