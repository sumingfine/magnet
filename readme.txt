推荐系统 rockylinux9
PHP版本兼容5.6-8.5
Python版本在3.9下通过验证，其他未测试

部署
1，安装PY依赖
pip3 install bencodepy psutil setproctitle
2，安装Meilisearch
步骤见最后面，直接用二进制可能会遇到glibc版本不合要求的问题，编译安装解决。
3，安装数据库结构
config.php中修改下数据库信息，运行create_db.php
4，运行后台脚本
后台脚本使用screen命令运行，要先装screen
运行start_screen_cmd.sh启动窗口运行后台脚本

注意
dht_spider.py中的max_workers和max_node_qsize影响硬件使用率和抓取效率，自行调整




# 1. 安装 Rust 工具链
curl --proto '=https' --tlsv1.2 -sSf https://sh.rustup.rs | sh
# 安装过程中选择默认选项 (1)
source ~/.cargo/env

# 2. 安装编译依赖
dnf groupinstall "Development Tools" -y

# 3. 从 GitHub 克隆 Meilisearch 源码并编译
git clone https://github.com/meilisearch/meilisearch.git
cd meilisearch
cargo build --release

# 4. 编译完成后，二进制文件位于 ./target/release/meilisearch
# 将其移动到系统路径
cp target/release/meilisearch /usr/local/bin/
chmod 755 /usr/local/bin/meilisearch
chown root:root /usr/local/bin/meilisearch

# 创建专用用户和目录 (出于安全考虑)
useradd --system --shell /bin/false --home /var/lib/meilisearch meilisearch
mkdir -p /var/lib/meilisearch /var/log/meilisearch /etc/meilisearch
chown -R meilisearch:meilisearch /var/lib/meilisearch /var/log/meilisearch

# 创建服务文件
tee /etc/systemd/system/meilisearch.service > /dev/null <<EOF
[Unit]
Description=Meilisearch
After=network.target

[Service]
Type=simple
User=meilisearch
Group=meilisearch
WorkingDirectory=/var/lib/meilisearch
ExecStart=/usr/local/bin/meilisearch --http-addr 127.0.0.1:7700 --db-path /var/lib/meilisearch --master-key dhtspider
Restart=on-failure
RestartSec=5

PrivateTmp=no
PrivateDevices=no
ProtectSystem=no
ProtectHome=no
NoNewPrivileges=no
ReadWritePaths=/

[Install]
WantedBy=multi-user.target
EOF

# 服务管理
systemctl daemon-reload

systemctl restart meilisearch
systemctl enable meilisearch
systemctl status meilisearch
