<?php
/**
 * 磁力搜索首页
 */

require_once('common.php');

// 从 config.php 获取热门搜索关键词（人工配置）
$hot_keywords = isset($hot_keywords) ? $hot_keywords : array();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo SITE_NAME; ?> - 资源搜索引擎</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
        }
        
        .container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 20px;
        }
        
        .header {
            text-align: center;
            padding: 60px 20px 40px;
        }
        
        .logo {
            font-size: 48px;
            font-weight: bold;
            color: white;
            margin-bottom: 10px;
            text-shadow: 2px 2px 4px rgba(0,0,0,0.2);
        }
        
        .subtitle {
            color: rgba(255,255,255,0.9);
            font-size: 18px;
        }
        
        .search-box {
            max-width: 800px;
            margin: 40px auto;
            background: white;
            border-radius: 50px;
            padding: 5px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.2);
            display: flex;
        }
        
        .search-input {
            flex: 1;
            padding: 20px 25px;
            border: none;
            background: transparent;
            font-size: 18px;
            outline: none;
        }
        
        .search-button {
            padding: 15px 40px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            border-radius: 50px;
            font-size: 18px;
            cursor: pointer;
            transition: transform 0.2s;
        }
        
        .search-button:hover {
            transform: scale(1.05);
        }
        
        .hot-keywords {
            text-align: center;
            margin-top: 30px;
            color: white;
        }
        
        .hot-title {
            font-size: 14px;
            opacity: 0.8;
            margin-bottom: 15px;
        }
        
        .keywords {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 15px;
        }
        
        .keyword {
            color: white;
            text-decoration: none;
            padding: 8px 16px;
            background: rgba(255,255,255,0.2);
            border-radius: 20px;
            transition: all 0.3s;
            font-size: 14px;
        }
        
        .keyword:hover {
            background: rgba(255,255,255,0.3);
            transform: translateY(-2px);
        }
        
        .keyword-count {
            font-size: 11px;
            opacity: 0.7;
            margin-left: 5px;
        }
        
        .stats {
            text-align: center;
            margin-top: 60px;
            color: rgba(255,255,255,0.7);
            font-size: 14px;
        }
        
        @media (max-width: 768px) {
            .logo {
                font-size: 32px;
            }
            
            .search-box {
                margin: 20px;
                flex-direction: column;
                border-radius: 20px;
            }
            
            .search-input {
                padding: 15px;
            }
            
            .search-button {
                margin: 5px;
                padding: 12px;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <div class="logo">🔍 <?php echo SITE_NAME; ?></div>
            <div class="subtitle">免费、快速、全面的资源搜索引擎</div>
        </div>
        
        <form action="list.php" method="get">
            <div class="search-box">
                <input type="text" name="keyword" class="search-input" placeholder="请输入搜索关键词..." autocomplete="off" autofocus>
                <button type="submit" class="search-button">搜索</button>
            </div>
        </form>
        
        <?php if (!empty($hot_keywords)): ?>
        <div class="hot-keywords">
            <div class="hot-title">🔥 热门搜索</div>
            <div class="keywords">
                <?php 
                $display_count = 0;
                foreach ($hot_keywords as $kw):
                    if ($display_count >= HOT_KEYWORDS_COUNT) break;
                    $display_count++;
                ?>
                <a href="list.php?keyword=<?php echo urlencode($kw['keyword']); ?>" class="keyword">
                    <?php echo htmlspecialchars($kw['keyword']); ?>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
        
        <div class="stats">
            <p>免责声明：本站仅提供搜索引擎服务，不存储任何资源，搜索结果来自互联网。</p>
        </div>
    </div>
</body>
</html>