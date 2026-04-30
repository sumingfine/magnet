#!/usr/bin/env php
<?php
if(php_sapi_name() != 'cli'){
    exit('only cli');
}
/**
 * 导入JSON文件到SQLite数据库
 * 支持智能过滤：如果包含视频文件，则只保留视频文件，丢弃图片和压缩文件
 * 命令行运行: php move_to_db.php
 */

require_once('common.php');

// 配置：超过此大小的JSON文件直接删除（单位：字节，1MB = 1048576字节）
define('MAX_FILE_SIZE', 1048576); // 1MB

// 配置：视频文件扩展名（优先级最高）
$video_extensions = array(
    'mp4', 'mkv', 'avi', 'mov', 'wmv', 'flv', 'webm', 'm4v', 'mpg', 'mpeg',
    'ts', 'm2ts', 'mts', 'vob', '3gp', '3g2', 'asf', 'rmvb', 'rm', 'divx'
);

// 配置：图片文件扩展名（当存在视频文件时会被过滤）
$image_extensions = array(
    'jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'ico', 'svg', 'tiff', 'tif',
    'psd', 'raw', 'heic', 'heif'
);

// 配置：压缩文件扩展名（当存在视频文件时会被过滤）
$archive_extensions = array(
    'zip', 'rar', '7z', 'tar', 'gz', 'bz2', 'xz', 'iso', 'tgz', 'tbz2',
    'cab', 'arj', 'lzh', 'zstd', 'lz4'
);

// 配置：始终跳过的文件扩展名（无论是否存在视频文件都跳过）
$skip_extensions = array(
    'url',      // URL快捷方式文件
    'chm',      // CHM帮助文档
    'html',     // HTML网页文件
    'htm',      // HTM网页文件
    'lnk',      // Windows快捷方式
    'desktop',  // Linux桌面文件
    'ini',      // 配置文件
    'txt',      // 文本文件
    'nfo',      // NFO信息文件
    'sfv',      // SFV校验文件
    'md5',      // MD5校验文件
    'sha1',     // SHA1校验文件
    'mht',
);

// 配置：文件列表中包含这些关键词的文件直接跳过（不保留）
$skip_file_keywords = array(
    'padding_file'  // 跳过文件路径中包含 padding_file 的文件
);

echo "========================================\n";
echo "   磁力文件导入工具 v5.0 (SQLite版本)\n";
echo "========================================\n\n";

echo "配置信息:\n";
echo "  数据库类型: SQLite\n";
echo "  数据库文件: " . DB_FILE . "\n";
echo "  数据表: magnet\n";
echo "  字段: id, hash, name, total_size, file_count, file_list, spider_time\n";
echo "  最大文件大小: " . round(MAX_FILE_SIZE / 1048576, 2) . " MB\n";
echo "  视频文件扩展名: " . implode(', ', $video_extensions) . "\n";
echo "  图片文件扩展名: " . implode(', ', $image_extensions) . "\n";
echo "  压缩文件扩展名: " . implode(', ', $archive_extensions) . "\n";
echo "  始终跳过的扩展名: " . implode(', ', $skip_extensions) . "\n";
echo "  跳过的文件关键词: " . implode(', ', $skip_file_keywords) . "\n";
echo "  监控目录: " . MAGNET_PATH . "\n\n";

// 检查目录是否存在
if (!is_dir(MAGNET_PATH)) {
    die("错误: 目录不存在 - " . MAGNET_PATH . "\n");
}

// 初始化数据库连接
$db = new sqlite();

echo "开始扫描目录: " . MAGNET_PATH . "\n\n";

// 获取所有JSON文件
$json_files = glob(MAGNET_PATH . "*.json");
$total_files = count($json_files);
$success_count = 0;
$error_count = 0;
$skipped_count = 0;
$deleted_count = 0;
$keyword_skipped_count = 0;
$video_filtered_count = 0;
$error_files = array();
$skipped_files = array();
$keyword_skipped_files = array();
$video_filtered_files = array();

echo "找到 " . $total_files . " 个JSON文件\n\n";

foreach ($json_files as $json_file) {
    $file_basename = basename($json_file);
    $file_size = filesize($json_file);
    
    // 检查文件大小
    if ($file_size > MAX_FILE_SIZE) {
        echo "⚠ 文件过大: {$file_basename} (" . round($file_size / 1048576, 2) . " MB) - 超过限制，直接删除\n";
        if (unlink($json_file)) {
            $deleted_count++;
            echo "   已删除\n";
        } else {
            echo "   删除失败\n";
            $error_count++;
        }
        continue;
    }
    
    echo "处理文件: " . $file_basename . " (" . round($file_size / 1024, 2) . " KB) ... \n";
    
    // 读取JSON文件内容
    $json_content = file_get_contents($json_file);
    if ($json_content === false) {
        echo "  读取失败\n";
        $error_count++;
        $error_files[] = $file_basename;
        continue;
    }
    
    // 解析JSON
    $data = json_decode($json_content, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        echo "  JSON解析失败: " . json_last_error_msg() . "\n";
        $error_count++;
        $error_files[] = $file_basename;
        continue;
    }
    
    // 验证必要字段
    if (empty($data['infohash'])) {
        echo "  缺少infohash字段，跳过\n";
        $error_count++;
        $error_files[] = $file_basename;
        continue;
    }
    
    // 原始文件统计
    $original_file_count = isset($data['file_count']) ? $data['file_count'] : 0;
    
    // 第一步：分析文件类型（同时检查关键词）
    $has_video = false;
    $has_keyword_file = false;  // 是否包含关键词文件
    $keyword_matched_files = array();  // 记录匹配关键词的文件
    $file_type_stats = array(
        'video' => 0,
        'image' => 0,
        'archive' => 0,
        'skip' => 0,
        'keep' => 0,
        'keyword_skip' => 0
    );
    
    if (isset($data['files']) && is_array($data['files'])) {
        foreach ($data['files'] as $file_item) {
            $path = isset($file_item['path']) ? $file_item['path'] : 
                    (isset($file_item['path_list'][0]) ? $file_item['path_list'][0] : '');
            
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            
            // 检查文件路径是否包含需要跳过的关键词
            $has_keyword = false;
            foreach ($skip_file_keywords as $keyword) {
                if (stripos($path, $keyword) !== false) {
                    $has_keyword = true;
                    $has_keyword_file = true;
                    $keyword_matched_files[] = $path;
                    break;
                }
            }
            
            if ($has_keyword) {
                $file_type_stats['keyword_skip']++;
            } elseif (in_array($extension, $video_extensions)) {
                $has_video = true;
                $file_type_stats['video']++;
            } elseif (in_array($extension, $image_extensions)) {
                $file_type_stats['image']++;
            } elseif (in_array($extension, $archive_extensions)) {
                $file_type_stats['archive']++;
            } elseif (in_array($extension, $skip_extensions)) {
                $file_type_stats['skip']++;
            }
        }
    }
    
    // 如果包含关键词文件，整个磁力链接跳过
    if ($has_keyword_file) {
        echo "  文件列表包含关键词文件，跳过导入\n";
        echo "  匹配关键词的文件:\n";
        foreach (array_slice($keyword_matched_files, 0, 5) as $matched_file) {
            echo "    - " . $matched_file . "\n";
        }
        if (count($keyword_matched_files) > 5) {
            echo "    ... 等共 " . count($keyword_matched_files) . " 个文件\n";
        }
        if (unlink($json_file)) {
            echo "  已删除JSON文件\n";
            $keyword_skipped_count++;
            $keyword_skipped_files[] = $file_basename;
        } else {
            echo "  JSON文件删除失败\n";
            $error_count++;
        }
        continue;
    }
    
    // 第二步：根据是否包含视频文件，决定过滤策略
    $filtered_files = array();
    $skipped_files_in_this = array();
    
    if (isset($data['files']) && is_array($data['files'])) {
        foreach ($data['files'] as $file_item) {
            $path = isset($file_item['path']) ? $file_item['path'] : 
                    (isset($file_item['path_list'][0]) ? $file_item['path_list'][0] : '');
            
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $should_keep = true;
            $skip_reason = '';
            
            // 始终跳过的文件（无论是否有视频）
            if (in_array($extension, $skip_extensions)) {
                $should_keep = false;
                $skip_reason = '始终跳过';
            }
            // 如果存在视频文件，则过滤图片和压缩文件
            elseif ($has_video) {
                if (in_array($extension, $image_extensions)) {
                    $should_keep = false;
                    $skip_reason = '存在视频，跳过图片';
                    $file_type_stats['image']--;
                } elseif (in_array($extension, $archive_extensions)) {
                    $should_keep = false;
                    $skip_reason = '存在视频，跳过压缩包';
                    $file_type_stats['archive']--;
                } elseif (in_array($extension, $video_extensions)) {
                    $should_keep = true;
                    $file_type_stats['keep']++;
                } else {
                    $should_keep = true;
                    $file_type_stats['keep']++;
                }
            } else {
                $should_keep = true;
                $file_type_stats['keep']++;
            }
            
            if ($should_keep) {
                $filtered_files[] = array(
                    'path' => $path,
                    'size' => isset($file_item['size']) ? $file_item['size'] : 0,
                    'extension' => $extension
                );
            } else {
                $skipped_files_in_this[] = array('path' => $path, 'reason' => $skip_reason);
            }
        }
    }
    
    // 如果所有文件都被过滤了，跳过这个磁力链接
    if (empty($filtered_files)) {
        echo "  所有文件都被过滤，跳过导入\n";
        if (!empty($skipped_files_in_this)) {
            echo "  跳过的文件: " . count($skipped_files_in_this) . " 个\n";
        }
        if (unlink($json_file)) {
            echo "  已删除JSON文件\n";
        }
        $skipped_count++;
        $skipped_files[] = $file_basename;
        continue;
    }
    
    // 更新文件数量
    $filtered_file_count = count($filtered_files);
    
    // 获取爬取时间（timestamp字段）
    $spider_time = isset($data['timestamp']) ? intval($data['timestamp']) : time();
    
    // 准备主表数据
    $magnet_data = array(
        'hash' => $data['infohash'],
        'name' => isset($data['name']) ? $data['name'] : '',
        'total_size' => isset($data['total_size']) ? $data['total_size'] : 0,
        'file_count' => $filtered_file_count,
        'file_list' => json_encode($filtered_files, JSON_UNESCAPED_UNICODE),
        'spider_time' => $spider_time
    );
    
    // 检查是否已存在
    $existing = $db->fetch_one("SELECT id FROM magnet WHERE hash = '" . $db->escape_string($data['infohash']) . "'");
    
    if ($existing) {
        // 更新现有记录
        $db->update('magnet', $magnet_data, "hash = '" . $db->escape_string($data['infohash']) . "'");
        $is_update = true;
    } else {
        // 插入新记录
        $db->insert('magnet', $magnet_data);
        $is_update = false;
    }
    
    // 输出导入结果
    $action = $is_update ? "更新" : "新增";
    
    // 构建过滤信息
    $filter_details = array();
    $total_skipped = $original_file_count - $filtered_file_count;
    
    if ($total_skipped > 0) {
        if ($has_video) {
            $filter_details[] = "存在视频文件，已过滤图片和压缩包";
            $video_filtered_count++;
            $video_filtered_files[] = array(
                'name' => $file_basename,
                'video_count' => $file_type_stats['video']
            );
        }
        $filter_details[] = "共过滤 {$total_skipped} 个文件";
    }
    
    $filter_info = !empty($filter_details) ? " (" . implode(", ", $filter_details) . ")" : "";
    
    echo "  ✓ {$action}成功，保留文件数: {$filtered_file_count}{$filter_info}\n";
    
    // 显示文件类型统计
    if ($has_video) {
        echo "    文件统计: 视频: {$file_type_stats['video']} | 保留其他: {$file_type_stats['keep']}";
        if ($file_type_stats['image'] > 0 || $file_type_stats['archive'] > 0) {
            echo " | 已过滤: ";
            if ($file_type_stats['image'] > 0) echo "图片 {$file_type_stats['image']} ";
            if ($file_type_stats['archive'] > 0) echo "压缩包 {$file_type_stats['archive']} ";
        }
        echo "\n";
    }
    
    if (!empty($skipped_files_in_this) && count($skipped_files_in_this) <= 5) {
        foreach ($skipped_files_in_this as $skipped) {
            echo "    - 跳过: {$skipped['path']} ({$skipped['reason']})\n";
        }
    } elseif (!empty($skipped_files_in_this)) {
        echo "    跳过的文件示例: \n";
        for ($i = 0; $i < 3; $i++) {
            echo "    - 跳过: {$skipped_files_in_this[$i]['path']} ({$skipped_files_in_this[$i]['reason']})\n";
        }
        echo "    ... 等共 " . count($skipped_files_in_this) . " 个文件\n";
    }
    
    // 删除JSON文件
    if (unlink($json_file)) {
        $success_count++;
    } else {
        echo "    警告: JSON文件删除失败\n";
        $success_count++;
    }
}

// 输出统计信息
echo "\n========================================\n";
echo "           处理完成\n";
echo "========================================\n";
echo "成功导入: " . $success_count . " 个文件\n";
echo "跳过导入: " . $skipped_count . " 个文件（所有文件被过滤）\n";
echo "关键词跳过: " . $keyword_skipped_count . " 个文件（文件列表包含关键词）\n";
echo "删除大文件: " . $deleted_count . " 个文件（超过大小限制）\n";
echo "智能过滤: " . $video_filtered_count . " 个磁力（因包含视频，过滤了图片和压缩包）\n";
echo "失败: " . $error_count . " 个文件\n";

if (!empty($keyword_skipped_files)) {
    echo "\n关键词跳过的文件列表（文件列表包含padding_file等）:\n";
    foreach ($keyword_skipped_files as $file) {
        echo "  - " . $file . "\n";
    }
}

if (!empty($skipped_files)) {
    echo "\n跳过的文件列表（所有文件被过滤）:\n";
    foreach ($skipped_files as $file) {
        echo "  - " . $file . "\n";
    }
}

if (!empty($video_filtered_files) && count($video_filtered_files) <= 20) {
    echo "\n智能过滤的磁力列表:\n";
    foreach ($video_filtered_files as $item) {
        echo "  - {$item['name']} (视频数: {$item['video_count']})\n";
    }
} elseif (!empty($video_filtered_files)) {
    echo "\n智能过滤的磁力数量: " . count($video_filtered_files) . " 个\n";
}

if (!empty($error_files)) {
    echo "\n失败的文件列表:\n";
    foreach ($error_files as $file) {
        echo "  - " . $file . "\n";
    }
}

// 显示数据库统计
echo "\n数据库统计：\n";
$magnet_count = $db->count('magnet');
echo "  磁力链接总数: " . number_format($magnet_count) . "\n";
echo "  数据库文件: " . DB_FILE . "\n";
if (file_exists(DB_FILE)) {
    echo "  数据库大小: " . round(filesize(DB_FILE) / 1048576, 2) . " MB\n";
}

$db->close();
echo "\n";
?>