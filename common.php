<?php
/**
 * 统一配置文件 - 区分 CLI 和 Web 模式
 * 兼容 PHP 5.6 - 8.5
 */

// 检测运行模式
define('IS_CLI', php_sapi_name() == 'cli');
define('IS_WEB', !IS_CLI);

// 加载配置文件
require_once(dirname(__FILE__) . '/config.php');

// 时区设置
date_default_timezone_set(TIMEZONE);

// ==================== Web 模式专属设置 ====================
if (IS_WEB) {
    // GZIP 压缩（仅 Web 模式）
    ob_start();
    
    // 设置 HTTP 头
    header('Content-Type: text/html; charset=utf-8');
    header('X-Powered-By: Magnet Search System');
    
    // 安全头
    header('X-Frame-Options: SAMEORIGIN');
    header('X-XSS-Protection: 1; mode=block');
    header('X-Content-Type-Options: nosniff');
    
    // 禁用页面缓存（适用于动态搜索页面）
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');
} else {
    // CLI 模式：禁用输出缓冲
    while (ob_get_level()) {
        ob_end_clean();
    }
    // 设置 CLI 模式下的内存限制
    ini_set('memory_limit', '512M');
    ini_set('max_execution_time', 0);
}

// ==================== 通用设置 ====================

// 创建必要目录
$dirs = array(MAGNET_PATH, LOG_PATH, CACHE_PATH, DATA_PATH);
foreach ($dirs as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
        chmod($dir, 0777);
    }
}

// 设置默认内存限制
if (DEBUG_MODE) {
    ini_set('memory_limit', '256M');
    if (IS_WEB) {
        ini_set('max_execution_time', 300);
    }
} else {
    ini_set('memory_limit', '128M');
    if (IS_WEB) {
        ini_set('max_execution_time', 60);
    }
}

// 使用 spl_autoload_register 替代 __autoload（兼容 PHP 5.6 - 8.5）
spl_autoload_register(function($class_name) {
    $file = ROOT_PATH . '/' . str_replace('_', '/', $class_name) . '.class.php';
    if (file_exists($file)) {
        require_once($file);
    }
});

// 包含函数文件
require_once(ROOT_PATH . '/function.php');

// 初始化数据库连接（如果需要）
if (!defined('SKIP_DB_INIT')) {
    // 使用SQLite
    $db = new sqlite();
}

// ==================== 日志函数 ====================

/**
 * 记录日志 - 兼容 CLI 和 Web
 * @param string $message 日志消息
 * @param string $level 日志级别 (info, error, warning, debug)
 */
function write_log($message, $level = 'info') {
    $log_file = LOG_PATH . 'app.log';
    $timestamp = date('Y-m-d H:i:s');
    $log_line = "[$timestamp] [$level] $message" . PHP_EOL;
    
    // 错误日志也输出到 stderr（CLI 模式）
    if (IS_CLI && in_array($level, array('error', 'warning'))) {
        file_put_contents('php://stderr', $log_line);
    }
    
    // 写入日志文件
    file_put_contents($log_file, $log_line, FILE_APPEND | LOCK_EX);
    
    // 调试模式下输出到屏幕
    if (DEBUG_MODE) {
        if (IS_CLI) {
            echo $log_line;
        } else {
            echo "<!-- " . htmlspecialchars($log_line) . " -->\n";
        }
    }
}

/**
 * 调试输出 - CLI 模式直接输出，Web 模式输出到注释
 * @param mixed $data 要输出的数据
 * @param string $label 标签
 */
function debug_output($data, $label = 'DEBUG') {
    if (!DEBUG_MODE) {
        return;
    }
    
    $output = print_r($data, true);
    $lines = explode("\n", $output);
    
    if (IS_CLI) {
        echo "\n[{$label}]\n";
        foreach ($lines as $line) {
            echo "  " . $line . "\n";
        }
    } else {
        echo "\n<!-- [{$label}] -->\n";
        foreach ($lines as $line) {
            echo "<!--   " . htmlspecialchars($line) . " -->\n";
        }
    }
}

/**
 * 输出成功消息
 * @param string $message 消息内容
 */
function success_msg($message) {
    if (IS_CLI) {
        echo "\033[32m✓ {$message}\033[0m\n";
    } else {
        echo "<div class='success'>✓ {$message}</div>\n";
    }
}

/**
 * 输出错误消息
 * @param string $message 消息内容
 */
function error_msg($message) {
    if (IS_CLI) {
        echo "\033[31m✗ {$message}\033[0m\n";
    } else {
        echo "<div class='error'>✗ {$message}</div>\n";
    }
}

/**
 * 输出警告消息
 * @param string $message 消息内容
 */
function warning_msg($message) {
    if (IS_CLI) {
        echo "\033[33m⚠ {$message}\033[0m\n";
    } else {
        echo "<div class='warning'>⚠ {$message}</div>\n";
    }
}

/**
 * 输出信息消息
 * @param string $message 消息内容
 */
function info_msg($message) {
    if (IS_CLI) {
        echo "\033[36mℹ {$message}\033[0m\n";
    } else {
        echo "<div class='info'>ℹ {$message}</div>\n";
    }
}

/**
 * 输出分隔线
 * @param string $title 标题（可选）
 */
function hr($title = '') {
    $line = str_repeat('─', 60);
    if (IS_CLI) {
        if ($title) {
            echo "\n{$line}\n【{$title}】\n{$line}\n";
        } else {
            echo "\n{$line}\n";
        }
    } else {
        if ($title) {
            echo "\n<hr><h3>{$title}</h3>\n";
        } else {
            echo "\n<hr>\n";
        }
    }
}

/**
 * 输出表格（CLI 模式使用 ASCII 表格，Web 模式使用 HTML 表格）
 * @param array $headers 表头
 * @param array $rows 数据行
 */
function output_table($headers, $rows) {
    if (empty($rows)) {
        echo "无数据\n";
        return;
    }
    
    if (IS_CLI) {
        // CLI 模式：ASCII 表格
        $col_widths = array();
        foreach ($headers as $i => $header) {
            $col_widths[$i] = strlen($header);
            foreach ($rows as $row) {
                if (isset($row[$i])) {
                    $len = strlen($row[$i]);
                    if ($len > $col_widths[$i]) {
                        $col_widths[$i] = $len;
                    }
                }
            }
            $col_widths[$i] = min($col_widths[$i], 40);
        }
        
        echo "+";
        foreach ($col_widths as $width) {
            echo str_repeat("-", $width + 2) . "+";
        }
        echo "\n|";
        foreach ($headers as $i => $header) {
            echo " " . str_pad($header, $col_widths[$i]) . " |";
        }
        echo "\n+";
        foreach ($col_widths as $width) {
            echo str_repeat("-", $width + 2) . "+";
        }
        echo "\n";
        
        foreach ($rows as $row) {
            echo "|";
            foreach ($headers as $i => $header) {
                $value = isset($row[$i]) ? $row[$i] : '';
                echo " " . str_pad($value, $col_widths[$i]) . " |";
            }
            echo "\n";
        }
        
        echo "+";
        foreach ($col_widths as $width) {
            echo str_repeat("-", $width + 2) . "+";
        }
        echo "\n";
    } else {
        // Web 模式：HTML 表格
        echo "<table border='1' cellpadding='8' cellspacing='0' style='border-collapse: collapse;'>\n";
        echo "<thead><tr>";
        foreach ($headers as $header) {
            echo "<th style='background: #333; color: white;'>" . htmlspecialchars($header) . "</th>";
        }
        echo "</tr></thead>\n<tbody>\n";
        foreach ($rows as $row) {
            echo "<tr>";
            foreach ($headers as $i => $header) {
                $value = isset($row[$i]) ? $row[$i] : '';
                echo "<td>" . htmlspecialchars($value) . "</td>";
            }
            echo "</tr>\n";
        }
        echo "</tbody></table>\n";
    }
}

/**
 * 进度条显示（主要用于 CLI 模式）
 * @param int $current 当前进度
 * @param int $total 总数
 * @param string $message 消息
 */
function show_progress($current, $total, $message = '') {
    if (!IS_CLI) {
        return;
    }
    
    $percent = round($current / $total * 100, 1);
    $bar_length = 50;
    $filled = round($bar_length * $current / $total);
    $empty = $bar_length - $filled;
    
    $bar = str_repeat('█', $filled) . str_repeat('░', $empty);
    
    echo "\r  {$bar} {$percent}%  {$message} ({$current}/{$total})";
    if ($current == $total) {
        echo "\n";
    }
}

/**
 * 确认提示（CLI 模式）
 * @param string $question 问题
 * @param bool $default 默认值
 * @return bool
 */
function confirm($question, $default = false) {
    if (!IS_CLI) {
        return $default;
    }
    
    $default_text = $default ? '[Y/n]' : '[y/N]';
    echo $question . " {$default_text}: ";
    $input = trim(fgets(STDIN));
    
    if (empty($input)) {
        return $default;
    }
    
    return in_array(strtolower($input), array('y', 'yes'));
}

/**
 * 安全退出
 * @param string $message 退出消息
 * @param int $code 退出代码
 */
function safe_exit($message = '', $code = 0) {
    if ($message) {
        if (IS_CLI) {
            echo $message . "\n";
        } else {
            echo "<div class='message'>" . htmlspecialchars($message) . "</div>\n";
        }
    }
    
    if (IS_WEB) {
        while (ob_get_level()) {
            ob_end_flush();
        }
    }
    
    exit($code);
}

// 注册关闭函数
function shutdown_handler() {
    if (IS_WEB) {
        while (ob_get_level()) {
            ob_end_flush();
        }
    }
}
register_shutdown_function('shutdown_handler');

// 记录启动日志（调试模式）
if (DEBUG_MODE) {
    write_log("Application started in " . (IS_CLI ? "CLI" : "Web") . " mode", "debug");
}
?>