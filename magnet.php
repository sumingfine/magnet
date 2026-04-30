<?php
/**
 * 磁力详情页
 */

require_once('common.php');

$hash = isset($_GET['hash']) ? safe_input($_GET['hash']) : '';
$hash = strtolower($hash);

if (empty($hash) || !preg_match('/^[a-f0-9]{40}$/', $hash)) {
    die('无效的信息哈希值');
}

// 获取磁力详情
$db = new sqlite();
$magnet = $db->fetch_one("SELECT * FROM magnet WHERE hash = '" . $db->escape_string($hash) . "'");

if (!$magnet) {
    die('未找到该磁力链接');
}

// 解析文件列表JSON
$files = array();
if (!empty($magnet['file_list'])) {
    $files = json_decode($magnet['file_list'], true);
    if (!is_array($files)) {
        $files = array();
    }
}

// 生成磁力链接
$magnet_link = "magnet:?xt=urn:btih:" . $hash;

// 爬取时间格式化
$spider_time = isset($magnet['spider_time']) ? date('Y-m-d H:i:s', $magnet['spider_time']) : '未知';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($magnet['name']); ?> - 磁力详情</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: #f5f5f5;
        }
        
        .header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            padding: 20px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .header-content {
            max-width: 1200px;
            margin: 0 auto;
            display: flex;
            align-items: center;
            gap: 20px;
        }
        
        .logo {
            font-size: 24px;
            font-weight: bold;
            color: white;
            text-decoration: none;
        }
        
        .back-link {
            color: white;
            text-decoration: none;
            padding: 8px 16px;
            background: rgba(255,255,255,0.2);
            border-radius: 5px;
            transition: background 0.3s;
        }
        
        .back-link:hover {
            background: rgba(255,255,255,0.3);
        }
        
        .container {
            max-width: 1200px;
            margin: 20px auto;
            padding: 0 20px;
        }
        
        .detail-card {
            background: white;
            border-radius: 8px;
            padding: 30px;
            margin-bottom: 20px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .title {
            font-size: 24px;
            font-weight: 600;
            margin-bottom: 20px;
            color: #333;
            word-break: break-all;
        }
        
        .info-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 15px;
            margin-bottom: 30px;
            padding: 20px;
            background: #f9f9f9;
            border-radius: 8px;
        }
        
        .info-item {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        
        .info-label {
            font-weight: 600;
            color: #666;
            min-width: 80px;
        }
        
        .info-value {
            color: #333;
            word-break: break-all;
        }
        
        .magnet-link {
            background: #f0f0f0;
            padding: 15px;
            border-radius: 8px;
            margin-bottom: 30px;
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
        }
        
        .magnet-url {
            flex: 1;
            font-family: monospace;
            font-size: 12px;
            word-break: break-all;
            color: #666;
        }
        
        .copy-btn, .download-btn {
            padding: 10px 20px;
            border: none;
            border-radius: 5px;
            cursor: pointer;
            font-size: 14px;
            transition: all 0.3s;
        }
        
        .copy-btn {
            background: #667eea;
            color: white;
        }
        
        .copy-btn:hover {
            background: #5a67d8;
        }
        
        .download-btn {
            background: #48bb78;
            color: white;
            text-decoration: none;
            display: inline-block;
        }
        
        .download-btn:hover {
            background: #38a169;
        }
        
        .file-section {
            margin-top: 20px;
        }
        
        .file-section h3 {
            margin-bottom: 15px;
            color: #333;
        }
        
        .file-table {
            width: 100%;
            border-collapse: collapse;
        }
        
        .file-table th,
        .file-table td {
            padding: 12px;
            text-align: left;
            border-bottom: 1px solid #e0e0e0;
        }
        
        .file-table th {
            background: #f5f5f5;
            font-weight: 600;
            color: #666;
        }
        
        .file-table tr:hover {
            background: #f9f9f9;
        }
        
        .file-icon {
            font-size: 20px;
        }
        
        .file-name {
            font-family: monospace;
            font-size: 13px;
        }
        
        .toast {
            position: fixed;
            bottom: 20px;
            right: 20px;
            background: #333;
            color: white;
            padding: 10px 20px;
            border-radius: 5px;
            z-index: 1000;
            animation: fadeInOut 2s ease;
        }
        
        @keyframes fadeInOut {
            0% { opacity: 0; transform: translateY(20px); }
            15% { opacity: 1; transform: translateY(0); }
            85% { opacity: 1; transform: translateY(0); }
            100% { opacity: 0; transform: translateY(20px); }
        }
        
        @media (max-width: 768px) {
            .info-grid {
                grid-template-columns: 1fr;
            }
            
            .file-table {
                font-size: 12px;
            }
            
            .file-table th,
            .file-table td {
                padding: 8px;
            }
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="header-content">
            <a href="index.php" class="logo">🔍 <?php echo SITE_NAME; ?></a>
            <a href="javascript:history.back()" class="back-link">← 返回</a>
        </div>
    </div>
    
    <div class="container">
        <div class="detail-card">
            <h1 class="title"><?php echo htmlspecialchars($magnet['name']); ?></h1>
            
            <div class="info-grid">
                <div class="info-item">
                    <span class="info-label">📁 文件数量:</span>
                    <span class="info-value"><?php echo $magnet['file_count']; ?> 个</span>
                </div>
                <div class="info-item">
                    <span class="info-label">💾 总大小:</span>
                    <span class="info-value"><?php echo format_size($magnet['total_size']); ?></span>
                </div>
                <div class="info-item">
                    <span class="info-label">🕷️ 爬取时间:</span>
                    <span class="info-value"><?php echo $spider_time; ?></span>
                </div>
            </div>
            
            <div class="magnet-link">
                <div class="magnet-url" id="magnetUrl"><?php echo htmlspecialchars($magnet_link); ?></div>
                <button class="copy-btn" onclick="copyMagnet()">📋 复制链接</button>
                <a href="<?php echo htmlspecialchars($magnet_link); ?>" class="download-btn">⬇️ 打开磁力链接</a>
            </div>
            
            <?php if (!empty($files)): ?>
            <div class="file-section">
                <h3>📄 文件列表</h3>
                <table class="file-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>图标</th>
                            <th>文件名</th>
                            <th>大小</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($files as $index => $file): ?>
                        <tr>
                            <td><?php echo $index + 1; ?></td>
                            <td class="file-icon"><?php echo get_file_icon($file['path']); ?></td>
                            <td class="file-name"><?php echo htmlspecialchars($file['path']); ?></td>
                            <td><?php echo format_size($file['size']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
    
    <script>
        function copyMagnet() {
            const magnetUrl = document.getElementById('magnetUrl').innerText;
            navigator.clipboard.writeText(magnetUrl).then(function() {
                showToast('✅ 磁力链接已复制到剪贴板');
            }, function() {
                showToast('❌ 复制失败，请手动复制');
            });
        }
        
        function showToast(message) {
            const toast = document.createElement('div');
            toast.className = 'toast';
            toast.textContent = message;
            document.body.appendChild(toast);
            setTimeout(function() {
                toast.remove();
            }, 2000);
        }
    </script>
</body>
</html>
<?php $db->close(); ?>