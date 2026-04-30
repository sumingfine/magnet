<?php
/**
 * 公共函数库
 * 兼容 PHP 5.6 - 8.5
 */

/**
 * 格式化文件大小
 */
function format_size($size) {
    if ($size >= 1073741824) {
        return round($size / 1073741824, 2) . ' GB';
    } elseif ($size >= 1048576) {
        return round($size / 1048576, 2) . ' MB';
    } elseif ($size >= 1024) {
        return round($size / 1024, 2) . ' KB';
    } else {
        return $size . ' B';
    }
}

/**
 * 格式化时间戳
 */
function format_time($timestamp) {
    return date('Y-m-d H:i:s', $timestamp);
}

/**
 * 获取文件扩展名
 */
function get_file_extension($filename) {
    return strtolower(pathinfo($filename, PATHINFO_EXTENSION));
}

/**
 * 安全过滤输入
 */
function safe_input($data) {
    $data = trim($data);
    $data = stripslashes($data);
    $data = htmlspecialchars($data, ENT_QUOTES, 'UTF-8');
    return $data;
}

/**
 * 生成搜索高亮
 */
function highlight_keyword($text, $keyword) {
    if (empty($keyword)) {
        return $text;
    }
    $keyword = preg_quote($keyword, '/');
    return preg_replace("/($keyword)/i", '<mark class="highlight">$1</mark>', $text);
}

/**
 * 获取文件图标
 */
function get_file_icon($filename) {
    $ext = get_file_extension($filename);
    $icons = array(
        'mp4' => '🎬', 'avi' => '🎬', 'mkv' => '🎬', 'mov' => '🎬', 'wmv' => '🎬',
        'mp3' => '🎵', 'wav' => '🎵', 'flac' => '🎵', 'aac' => '🎵',
        'jpg' => '🖼️', 'jpeg' => '🖼️', 'png' => '🖼️', 'gif' => '🖼️', 'bmp' => '🖼️',
        'pdf' => '📄', 'doc' => '📄', 'docx' => '📄', 'txt' => '📄',
        'zip' => '🗜️', 'rar' => '🗜️', '7z' => '🗜️', 'tar' => '🗜️',
        'exe' => '⚙️', 'msi' => '⚙️',
        'torrent' => '🔗', 'url' => '🔗'
    );
    return isset($icons[$ext]) ? $icons[$ext] : '📁';
}

/**
 * 截取字符串
 */
function truncate_string($string, $length = 100, $suffix = '...') {
    if (mb_strlen($string, 'UTF-8') <= $length) {
        return $string;
    }
    return mb_substr($string, 0, $length, 'UTF-8') . $suffix;
}
?>