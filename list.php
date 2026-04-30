<?php
/**
 * 搜索结果列表页 - Meilisearch版本
 */

require_once('common.php');

// 获取搜索关键词
$keyword = isset($_GET['keyword']) ? trim($_GET['keyword']) : '';
$page = isset($_GET['page']) ? intval($_GET['page']) : 1;
$page = max(1, $page);
$offset = ($page - 1) * PAGE_SIZE;

// 如果没有关键词，跳转到首页
if (empty($keyword)) {
    header('Location: index.php');
    exit;
}

// 使用 Meilisearch 搜索
$results = array();
$total = 0;

$host = MEILISEARCH_HOST;
$master_key = MEILISEARCH_MASTER_KEY;
$index_name = MEILISEARCH_INDEX;

// 构建搜索请求
$search_data = array(
    'q' => $keyword,
    'limit' => PAGE_SIZE,
    'offset' => $offset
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
curl_setopt($ch, CURLOPT_TIMEOUT, SEARCH_TIMEOUT);

$response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curl_error = curl_error($ch);
curl_close($ch);

if ($http_code == 200 && $response) {
    $data = json_decode($response, true);
    if (is_array($data)) {
        $total = isset($data['estimatedTotalHits']) ? intval($data['estimatedTotalHits']) : 0;
        if ($total == 0 && isset($data['total'])) {
            $total = intval($data['total']);
        }
        $results = isset($data['hits']) ? $data['hits'] : array();
    }
} else {
    error_log("Meilisearch search failed: HTTP $http_code, Error: $curl_error, Keyword: $keyword");
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>搜索: <?php echo htmlspecialchars($keyword); ?> - <?php echo SITE_NAME; ?></title>
    <meta name="keywords" content="<?php echo htmlspecialchars($keyword); ?>,<?php echo SITE_KEYWORDS; ?>">
    <meta name="description" content="搜索<?php echo htmlspecialchars($keyword); ?>的相关资源">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: #f5f5f5; }
        .header { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); padding: 20px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); position: sticky; top: 0; z-index: 100; }
        .header-content { max-width: 1200px; margin: 0 auto; display: flex; align-items: center; gap: 20px; flex-wrap: wrap; }
        .logo { font-size: 24px; font-weight: bold; color: white; text-decoration: none; }
        .search-form { flex: 1; display: flex; max-width: 600px; }
        .search-input { flex: 1; padding: 12px 20px; border: none; border-radius: 30px 0 0 30px; font-size: 16px; outline: none; }
        .search-button { padding: 12px 25px; background: white; border: none; border-radius: 0 30px 30px 0; color: #667eea; font-weight: bold; cursor: pointer; }
        .search-button:hover { background: #f0f0f0; }
        .container { max-width: 1200px; margin: 20px auto; padding: 0 20px; }
        .stats-info { padding: 15px 0; color: #666; border-bottom: 1px solid #e0e0e0; margin-bottom: 20px; }
        .result-item { background: white; border-radius: 8px; padding: 20px; margin-bottom: 15px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); transition: transform 0.2s; }
        .result-item:hover { transform: translateY(-2px); box-shadow: 0 5px 15px rgba(0,0,0,0.1); }
        .result-title { font-size: 18px; font-weight: 600; margin-bottom: 10px; }
        .result-title a { color: #333; text-decoration: none; }
        .result-title a:hover { color: #667eea; }
        .result-info { display: flex; gap: 20px; margin-bottom: 10px; font-size: 13px; color: #999; flex-wrap: wrap; }
        .result-info span { display: inline-flex; align-items: center; gap: 5px; }
        .result-files { margin-top: 10px; padding-top: 10px; border-top: 1px solid #f0f0f0; font-size: 13px; color: #666; }
        .file-list { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 5px; }
        .file-item { background: #f5f5f5; padding: 4px 10px; border-radius: 4px; font-size: 12px; }
        .pagination { display: flex; justify-content: center; gap: 10px; margin-top: 30px; padding: 20px; flex-wrap: wrap; }
        .pagination a, .pagination span { padding: 8px 15px; background: white; border-radius: 5px; text-decoration: none; color: #667eea; }
        .pagination a:hover { background: #667eea; color: white; }
        .pagination .current { background: #667eea; color: white; }
        .no-results { text-align: center; padding: 60px 20px; background: white; border-radius: 8px; }
        .engine-badge { display: inline-block; background: #4caf50; color: white; padding: 2px 8px; border-radius: 4px; font-size: 11px; margin-left: 10px; }
        @media (max-width: 768px) { .header-content { flex-direction: column; } .search-form { width: 100%; } }
    </style>
</head>
<body>
    <div class="header">
        <div class="header-content">
            <a href="index.php" class="logo">🔍 <?php echo SITE_NAME; ?></a>
            <form action="list.php" method="get" class="search-form">
                <input type="text" name="keyword" class="search-input" value="<?php echo htmlspecialchars($keyword); ?>" placeholder="请输入搜索关键词...">
                <button type="submit" class="search-button">搜索</button>
            </form>
        </div>
    </div>
    
    <div class="container">
        <div class="stats-info">
            找到约 <?php echo number_format($total); ?> 条结果 
            <span class="engine-badge">Meilisearch</span>
        </div>
        
        <?php if ($total > 0 && !empty($results)): ?>
            <?php foreach ($results as $result): ?>
                <?php
                // 解析文件列表JSON
                $files = array();
                if (isset($result['file_list']) && !empty($result['file_list'])) {
                    if (is_string($result['file_list'])) {
                        $files = json_decode($result['file_list'], true);
                        if (!is_array($files)) {
                            $files = array();
                        }
                    } elseif (is_array($result['file_list'])) {
                        $files = $result['file_list'];
                    }
                }
                ?>
                <div class="result-item">
                    <div class="result-title">
                        <a href="magnet.php?hash=<?php echo urlencode($result['hash']); ?>">
                            <?php echo htmlspecialchars(isset($result['name']) ? $result['name'] : '未知'); ?>
                        </a>
                    </div>
                    <div class="result-info">
                        <span>📁 <?php echo isset($result['file_count']) ? $result['file_count'] : 0; ?> 个文件</span>
                        <span>💾 <?php echo format_size(isset($result['total_size']) ? $result['total_size'] : 0); ?></span>
                        <span>🔗 <?php echo substr($result['hash'], 0, 16); ?>...</span>
                    </div>
                    <?php if (!empty($files)): ?>
                    <div class="result-files">
                        <div>📄 文件列表:</div>
                        <div class="file-list">
                            <?php
                            $display_files = array_slice($files, 0, 5);
                            foreach ($display_files as $file):
                                $file_path = isset($file['path']) ? $file['path'] : '';
                            ?>
                            <div class="file-item">
                                <?php echo get_file_icon($file_path); ?> <?php echo truncate_string($file_path, 40); ?>
                                (<?php echo format_size(isset($file['size']) ? $file['size'] : 0); ?>)
                            </div>
                            <?php endforeach; ?>
                            <?php if (count($files) > 5): ?>
                            <div class="file-item">... 还有 <?php echo count($files) - 5; ?> 个文件</div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            
            <?php
            $total_pages = ceil($total / PAGE_SIZE);
            if ($total_pages > 1):
            ?>
            <div class="pagination">
                <?php if ($page > 1): ?>
                <a href="?keyword=<?php echo urlencode($keyword); ?>&page=<?php echo $page - 1; ?>">上一页</a>
                <?php endif; ?>
                
                <?php
                $start_page = max(1, $page - 2);
                $end_page = min($total_pages, $page + 2);
                for ($i = $start_page; $i <= $end_page; $i++):
                ?>
                    <?php if ($i == $page): ?>
                    <span class="current"><?php echo $i; ?></span>
                    <?php else: ?>
                    <a href="?keyword=<?php echo urlencode($keyword); ?>&page=<?php echo $i; ?>"><?php echo $i; ?></a>
                    <?php endif; ?>
                <?php endfor; ?>
                
                <?php if ($page < $total_pages): ?>
                <a href="?keyword=<?php echo urlencode($keyword); ?>&page=<?php echo $page + 1; ?>">下一页</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        <?php else: ?>
            <div class="no-results">
                <h2>😔 没有找到相关结果</h2>
                <p>建议您尝试其他关键词或检查拼写是否正确</p>
                <p style="font-size: 12px; color: #999; margin-top: 20px;">
                    例如: <a href="?keyword=mp4">mp4</a> | 
                    <a href="?keyword=zip">zip</a> | 
                    <a href="?keyword=mkv">mkv</a>
                </p>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>