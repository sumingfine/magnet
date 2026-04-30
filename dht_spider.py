#!/usr/bin/env python
# encoding: utf-8

import socket
import threading
from hashlib import sha1
from random import randint
from socket import inet_ntoa
from threading import Timer, Thread
from collections import deque
import queue
import math
from struct import pack, unpack
from time import sleep, time
import os
import json
import psutil
from datetime import datetime

# 适配 bencodepy
try:
    import bencodepy
    def bencode(data):
        return bencodepy.encode(data)
    def bdecode(data):
        return bencodepy.decode(data)
except ImportError:
    print("错误: 请先安装 bencodepy (pip install bencodepy)")
    exit(1)

BOOTSTRAP_NODES = (
    ("router.bittorrent.com", 6881),
    ("dht.transmissionbt.com", 6881),
    ("router.utorrent.com", 6881)
)
TID_LENGTH = 2
RE_JOIN_DHT_INTERVAL = 3
TOKEN_LENGTH = 2

BT_PROTOCOL = b"BitTorrent protocol"
BT_MSG_ID = 20
EXT_HANDSHAKE_ID = 0

# ========== 配置参数 ==========
# 保存设置
SAVE_TORRENT_FILE = False  # 是否保存原始种子文件
SAVE_JSON_FILE = True       # 是否保存JSON格式

# 线程和队列配置
MAX_WORKERS = 2000          # 下载线程数
MAX_NODE_QSIZE = 100000     # 节点队列大小

# 超时和重试配置
METADATA_TIMEOUT = 15       # 下载元数据超时时间（秒）
RECVALL_TIMEOUT = 5         # recvall 超时时间（秒）
METADATA_MAX_RETRIES = 3    # 最大重试次数
RETRY_DELAY = 2             # 重试延迟（秒）
# =============================

# 去重配置
DOWNLOAD_LOG_FILE = './dhtspider/magnet_download_log.txt'
downloaded_cache = set()
cache_lock = threading.Lock()

# 全局统计
stats_lock = threading.Lock()
stats = {
    'queries': 0,
    'nodes': 0,
    'announces': 0,
    'downloads': 0,
    'start_time': time()
}

# 全局变量引用
dht_server = None
master_instance = None

def load_downloaded_cache():
    """启动时加载已下载记录到内存"""
    global downloaded_cache
    if os.path.exists(DOWNLOAD_LOG_FILE):
        try:
            with open(DOWNLOAD_LOG_FILE, 'r') as f:
                for line in f:
                    infohash = line.strip()
                    if infohash:
                        downloaded_cache.add(infohash)
            print(f"已加载 {len(downloaded_cache):,} 条下载记录")
        except Exception as e:
            print(f"加载下载记录失败: {e}")
    else:
        print("未找到下载记录文件，将创建新文件")

def is_already_downloaded(infohash):
    """检查是否已经下载过"""
    mag_hash = infohash.hex() if isinstance(infohash, bytes) else infohash
    with cache_lock:
        return mag_hash in downloaded_cache

def mark_as_downloaded(infohash):
    """标记为已下载，同时写入文件和内存"""
    mag_hash = infohash.hex() if isinstance(infohash, bytes) else infohash
    with cache_lock:
        if mag_hash not in downloaded_cache:
            downloaded_cache.add(mag_hash)
            try:
                with open(DOWNLOAD_LOG_FILE, 'a') as f:
                    f.write(mag_hash + '\n')
                return True
            except Exception as e:
                return False
    return False

def update_stat(key):
    with stats_lock:
        stats[key] = stats.get(key, 0) + 1

def entropy(length):
    return bytes([randint(0, 255) for _ in range(length)])

def random_id():
    hash_obj = sha1()
    hash_obj.update(entropy(20))
    return hash_obj.digest()

def send_packet(the_socket, msg):
    the_socket.send(msg)

def send_message(the_socket, msg):
    msg_len = pack(">I", len(msg))
    send_packet(the_socket, msg_len + msg)

def send_handshake(the_socket, infohash):
    bt_header = bytes([len(BT_PROTOCOL)]) + BT_PROTOCOL
    ext_bytes = b"\x00\x00\x00\x00\x00\x10\x00\x00"
    peer_id = random_id()
    packet = bt_header + ext_bytes + infohash + peer_id
    send_packet(the_socket, packet)

def check_handshake(packet, self_infohash):
    try:
        bt_header_len = packet[0]
        if bt_header_len != len(BT_PROTOCOL):
            return False
        
        bt_header = packet[1:bt_header_len+1]
        if bt_header != BT_PROTOCOL:
            return False

        infohash = packet[bt_header_len+9:bt_header_len+29]
        return infohash == self_infohash
    except Exception:
        return False

def send_ext_handshake(the_socket):
    msg = bytes([BT_MSG_ID, EXT_HANDSHAKE_ID]) + bencode({"m": {"ut_metadata": 1}})
    send_message(the_socket, msg)

def request_metadata(the_socket, ut_metadata, piece):
    msg = bytes([BT_MSG_ID, ut_metadata]) + bencode({"msg_type": 0, "piece": piece})
    send_message(the_socket, msg)

def get_ut_metadata(data):
    ut_metadata = b"ut_metadata"
    index = data.index(ut_metadata) + len(ut_metadata) + 1
    end = data.find(b"e", index)
    return int(data[index:end])

def get_metadata_size(data):
    metadata_size = b"metadata_size"
    start = data.index(metadata_size) + len(metadata_size) + 1
    end = data.find(b"e", start)
    return int(data[start:end])

def recvall(the_socket, timeout=RECVALL_TIMEOUT):
    the_socket.setblocking(0)
    total_data = []
    begin = time()

    while True:
        if total_data and time() - begin > timeout:
            break
        elif time() - begin > timeout * 2:
            break
        try:
            data = the_socket.recv(8192)
            if data:
                total_data.append(data)
                begin = time()
        except Exception:
            sleep(0.01)
    return b"".join(total_data)

def format_size(size_bytes):
    """格式化文件大小"""
    if size_bytes == 0:
        return "0 B"
    size_names = ["B", "KB", "MB", "GB", "TB"]
    i = int(math.floor(math.log(size_bytes, 1024)))
    p = math.pow(1024, i)
    s = round(size_bytes / p, 2)
    return f"{s} {size_names[i]}"

def parse_torrent_info(torrent_data):
    """解析种子信息，必须获取到文件列表"""
    try:
        decoded = bdecode(torrent_data)
        info = decoded.get(b'info', {})
        
        # 获取名称
        name = ""
        if b'name' in info:
            name = info[b'name'].decode('utf-8', errors='ignore')
        
        if not name:
            return None, 0, []
        
        # 获取文件列表
        files = []
        total_size = 0
        
        # 单文件模式
        if b'length' in info:
            file_size = info[b'length']
            files.append({
                'path': name,
                'size': file_size,
                'path_list': [name]
            })
            total_size = file_size
        
        # 多文件模式
        elif b'files' in info:
            for file_info in info[b'files']:
                path_parts = []
                for part in file_info[b'path']:
                    path_parts.append(part.decode('utf-8', errors='ignore'))
                
                file_path = '/'.join(path_parts)
                file_size = file_info[b'length']
                
                files.append({
                    'path': file_path,
                    'size': file_size,
                    'path_list': path_parts
                })
                total_size += file_size
        
        # 验证是否有文件列表
        if len(files) == 0:
            return None, 0, []
        
        return name, total_size, files
        
    except Exception as e:
        return None, 0, []

def save_metadata_json(infohash, torrent_data):
    """保存JSON格式的磁力信息，必须包含文件列表"""
    if not SAVE_JSON_FILE:
        return False
    
    mag_hash = infohash.hex()
    json_dir = './dhtspider/magnet/'
    
    if not os.path.exists(json_dir):
        try:
            os.makedirs(json_dir)
        except:
            return False
    
    json_path = os.path.join(json_dir, mag_hash + '.json')
    
    # 快速检查是否已存在
    if os.path.exists(json_path):
        return False
    
    # 解析种子信息（必须包含文件列表）
    name, total_size, files = parse_torrent_info(torrent_data)
    
    # 验证是否获取到有效的文件列表
    if not name or len(files) == 0:
        print(f"[跳过] 无法获取文件列表: {mag_hash[:16]}...")
        return False
    
    # 保存JSON
    output_data = {
        'infohash': mag_hash,
        'name': name,
        'total_size': total_size,
        'file_count': len(files),
        'files': files,
        'timestamp': time()
    }
    
    try:
        with open(json_path, 'w', encoding='utf-8') as f:
            json.dump(output_data, f, ensure_ascii=False, indent=2)
        
        # 实时输出
        size_str = format_size(total_size)
        print(f"[磁力] {name[:60]} | {size_str} | {len(files)}个文件 | {mag_hash[:16]}...")
        
        # 标记为已下载
        mark_as_downloaded(infohash)
        
        return True
    except Exception as e:
        print(f"[错误] 保存失败 {mag_hash[:16]}: {e}")
        return False

def download_metadata(address, infohash, timeout=METADATA_TIMEOUT):
    """下载种子元数据 - 支持重试"""
    mag_hash = infohash.hex()
    
    # 检查是否已下载过
    if is_already_downloaded(infohash):
        return
    
    # 快速检查JSON文件是否已存在（兼容旧数据）
    if SAVE_JSON_FILE:
        json_path = f'./dhtspider/magnet/{mag_hash}.json'
        if os.path.exists(json_path):
            # 如果文件存在但记录中没有，补上记录
            mark_as_downloaded(infohash)
            return
    
    # 重试循环
    for retry in range(METADATA_MAX_RETRIES):
        the_socket = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        try:
            the_socket.settimeout(timeout)
            the_socket.connect(address)

            send_handshake(the_socket, infohash)
            packet = the_socket.recv(4096)

            if not check_handshake(packet, infohash):
                if retry < METADATA_MAX_RETRIES - 1:
                    sleep(RETRY_DELAY)
                    continue
                return

            send_ext_handshake(the_socket)
            packet = the_socket.recv(4096)

            if b"ut_metadata" not in packet or b"metadata_size" not in packet:
                if retry < METADATA_MAX_RETRIES - 1:
                    sleep(RETRY_DELAY)
                    continue
                return

            ut_metadata = get_ut_metadata(packet)
            metadata_size = get_metadata_size(packet)

            metadata_pieces = []
            pieces_count = int(math.ceil(metadata_size / (16.0 * 1024)))
            
            for piece in range(pieces_count):
                request_metadata(the_socket, ut_metadata, piece)
                packet = recvall(the_socket, timeout)
                try:
                    if b"ee" in packet:
                        start = packet.index(b"ee") + 2
                        metadata_pieces.append(packet[start:])
                    else:
                        metadata_pieces.append(packet)
                except:
                    continue

            full_metadata = b"".join(metadata_pieces)
            
            if len(full_metadata) > 0:
                torrent_content = b"d4:info" + full_metadata + b"e"
                
                # 保存JSON（会自动验证文件列表）
                if SAVE_JSON_FILE:
                    saved = save_metadata_json(infohash, torrent_content)
                    if saved:
                        update_stat('downloads')
                
                # 可选保存种子文件
                if SAVE_TORRENT_FILE:
                    torrent_dir = './dhtspider/torrent/'
                    if not os.path.exists(torrent_dir):
                        os.makedirs(torrent_dir)
                    torrent_path = os.path.join(torrent_dir, mag_hash + ".torrent")
                    with open(torrent_path, 'wb') as f:
                        f.write(torrent_content)
                
                # 成功，退出重试循环
                return
            else:
                if retry < METADATA_MAX_RETRIES - 1:
                    sleep(RETRY_DELAY)
                    continue
                
        except Exception:
            if retry < METADATA_MAX_RETRIES - 1:
                sleep(RETRY_DELAY)
                continue
        finally:
            the_socket.close()

def decode_nodes(nodes):
    n = []
    if len(nodes) % 26 != 0:
        return n

    for i in range(0, len(nodes), 26):
        nid = nodes[i:i+20]
        ip = inet_ntoa(nodes[i+20:i+24])
        port = unpack("!H", nodes[i+24:i+26])[0]
        n.append((nid, ip, port))
    return n

def get_neighbor(target, nid, end=10):
    return target[:end] + nid[end:]

class KNode:
    __slots__ = ('nid', 'ip', 'port')
    def __init__(self, nid, ip, port):
        self.nid = nid
        self.ip = ip
        self.port = port

class DHTClient(Thread):
    def __init__(self, max_node_qsize):
        super().__init__()
        self.daemon = True
        self.max_node_qsize = max_node_qsize
        self.nid = random_id()
        self.nodes = deque(maxlen=max_node_qsize)

    def send_krpc(self, msg, address):
        try:
            self.ufd.sendto(bencode(msg), address)
        except:
            pass

    def send_find_node(self, address, nid=None):
        nid = get_neighbor(nid, self.nid) if nid else self.nid
        tid = entropy(TID_LENGTH)
        msg = {
            "t": tid,
            "y": "q",
            "q": "find_node",
            "a": {
                "id": nid,
                "target": random_id()
            }
        }
        self.send_krpc(msg, address)
        update_stat('queries')

    def join_DHT(self):
        for address in BOOTSTRAP_NODES:
            self.send_find_node(address)

    def re_join_DHT(self):
        if len(self.nodes) == 0:
            self.join_DHT()
        Timer(RE_JOIN_DHT_INTERVAL, self.re_join_DHT).start()

    def auto_send_find_node(self):
        wait = 1.0 / max(self.max_node_qsize, 1)
        while True:
            try:
                node = self.nodes.popleft()
                self.send_find_node((node.ip, node.port), node.nid)
            except IndexError:
                pass
            sleep(wait)


class DHTServer(DHTClient):
    def __init__(self, master, bind_ip, bind_port, max_node_qsize):
        super().__init__(max_node_qsize)
        self.master = master
        self.bind_ip = bind_ip
        self.bind_port = bind_port
        self.process_request_actions = {
            b"get_peers": self.on_get_peers_request,
            b"announce_peer": self.on_announce_peer_request,
        }
        self.ufd = socket.socket(socket.AF_INET, socket.SOCK_DGRAM, socket.IPPROTO_UDP)
        self.ufd.setsockopt(socket.SOL_SOCKET, socket.SO_RCVBUF, 256 * 1024 * 1024)
        self.ufd.bind((self.bind_ip, self.bind_port))

    def run(self):
        self.re_join_DHT()
        while True:
            try:
                (data, address) = self.ufd.recvfrom(65536)
                msg = bdecode(data)
                self.on_message(msg, address)
            except:
                pass

    def on_message(self, msg, address):
        try:
            y = msg.get(b"y")
            if y == b"r":
                if b"nodes" in msg.get(b"r", {}):
                    self.process_find_node_response(msg, address)
            elif y == b"q":
                action = msg.get(b"q")
                if action in self.process_request_actions:
                    self.process_request_actions[action](msg, address)
        except:
            pass

    def process_find_node_response(self, msg, address):
        nodes = decode_nodes(msg[b"r"][b"nodes"])
        with threading.Lock():
            for node in nodes:
                (nid, ip, port) = node
                if len(nid) != 20 or ip == self.bind_ip:
                    continue
                self.nodes.append(KNode(nid, ip, port))
                update_stat('nodes')

    def on_get_peers_request(self, msg, address):
        try:
            infohash = msg[b"a"][b"info_hash"]
            tid = msg[b"t"]
            token = infohash[:TOKEN_LENGTH]
            
            # 构建 nodes 字符串 - 返回一些我们已知的节点
            nodes_str = b""
            # 从节点列表中取最多 8 个节点返回
            with threading.Lock():
                node_list = list(self.nodes)
            for node in node_list[:8]:
                if node.ip and node.port:
                    try:
                        nodes_str += node.nid + socket.inet_aton(node.ip) + pack("!H", node.port)
                    except:
                        pass
            
            msg_reply = {
                "t": tid,
                "y": "r",
                "r": {
                    "id": get_neighbor(infohash, self.nid),
                    "nodes": nodes_str,
                    "token": token
                }
            }
            self.send_krpc(msg_reply, address)
        except:
            pass

    def on_announce_peer_request(self, msg, address):
        try:
            a = msg[b"a"]
            infohash = a[b"info_hash"]
            token = a[b"token"]
            
            if infohash[:TOKEN_LENGTH] == token:
                port = a.get(b"port", address[1])
                if a.get(b"implied_port", 0) != 0:
                    port = address[1]
                self.master.log(infohash, (address[0], port))
                update_stat('announces')
        except:
            pass
        finally:
            self.ok(msg, address)

    def ok(self, msg, address):
        try:
            tid = msg[b"t"]
            nid = msg[b"a"][b"id"]
            msg_reply = {
                "t": tid,
                "y": "r",
                "r": {
                    "id": get_neighbor(nid, self.nid)
                }
            }
            self.send_krpc(msg_reply, address)
        except:
            pass



class Master(Thread):
    def __init__(self, max_workers=MAX_WORKERS):
        super().__init__()
        self.daemon = True
        self.queue = queue.Queue()
        self.max_workers = max_workers
        
        # 启动工作线程池
        self.workers = []
        for _ in range(max_workers):
            t = threading.Thread(target=self.worker)
            t.daemon = True
            t.start()
            self.workers.append(t)

    def worker(self):
        """工作线程"""
        while True:
            try:
                address, infohash = self.queue.get(timeout=1)
                download_metadata(address, infohash)
            except queue.Empty:
                continue
            except Exception:
                pass

    def run(self):
        while True:
            sleep(1)

    def log(self, infohash, address=None):
        self.queue.put([address, infohash])

def stats_reporter():
    """统计报告线程 - 每60秒输出一次，所有信息在同一行"""
    last_queries = 0
    last_announces = 0
    last_downloads = 0
    last_nodes = 0
    
    while True:
        sleep(60)
        
        current_time = time()
        elapsed = current_time - stats['start_time']
        
        with stats_lock:
            queries = stats['queries']
            announces = stats['announces']
            downloads = stats['downloads']
            nodes = stats['nodes']
        
        # 计算速率
        query_rate = (queries - last_queries) / 60
        announce_rate = (announces - last_announces) / 60
        download_rate = (downloads - last_downloads) / 60
        node_rate = (nodes - last_nodes) / 60
        
        last_queries = queries
        last_announces = announces
        last_downloads = downloads
        last_nodes = nodes
        
        # 格式化时间
        time_str = datetime.now().strftime("%H:%M:%S")
        elapsed_str = f"{int(elapsed//3600):02d}:{int((elapsed%3600)//60):02d}:{int(elapsed%60):02d}"
        
        # 计算成功率和平均Announce
        success_info = ""
        if announces > 0 and downloads > 0:
            success_rate = (downloads / announces) * 100
            avg_announce = announces / downloads
            success_info = f" 成功率:{success_rate:.2f}% 平均Ann/下载:{avg_announce:.1f}"
        elif announces > 0:
            success_info = f" 成功率:0.00%"
        
        # 队列状态
        queue_info = ""
        if dht_server and master_instance:
            queue_info = f" 节点队列:{len(dht_server.nodes):,}/{dht_server.max_node_qsize:,} 下载队列:{master_instance.queue.qsize():,}"
        
        # 输出所有信息在同一行 - 使用青色
        print(f"\33[36m[{time_str}] 运行时长:{elapsed_str} 查询:{queries:,}({query_rate:.1f}/s) Announce:{announces:,}({announce_rate:.1f}/s) 下载:{downloads:,}({download_rate:.1f}/s) 节点:{nodes:,}{success_info}{queue_info}\33[0m")

if __name__ == "__main__":
    # 创建保存目录
    if SAVE_JSON_FILE:
        os.makedirs('./dhtspider/magnet/', exist_ok=True)
    if SAVE_TORRENT_FILE:
        os.makedirs('./dhtspider/torrent/', exist_ok=True)
    
    # 加载已下载记录
    load_downloaded_cache()
    
    # 启动主控
    master_instance = Master(max_workers=MAX_WORKERS)
    master_instance.start()
    
    # 启动DHT节点
    dht_server = DHTServer(master_instance, "0.0.0.0", randint(5000, 65535), max_node_qsize=MAX_NODE_QSIZE)
    dht_server.start()
    
    # 启动节点扫描线程
    find_thread = Thread(target=dht_server.auto_send_find_node)
    find_thread.daemon = True
    find_thread.start()
    
    # 启动统计线程
    stats_thread = Thread(target=stats_reporter)
    stats_thread.daemon = True
    stats_thread.start()
    
    print("\n" + "="*60)
    print("DHT 磁力爬虫已启动 - 高性能版")
    print("="*60)
    print(f"配置:")
    print(f"  - 保存JSON: {SAVE_JSON_FILE}")
    print(f"  - 保存种子文件: {SAVE_TORRENT_FILE}")
    print(f"  - 下载线程数: {MAX_WORKERS}")
    print(f"  - 节点队列大小: {MAX_NODE_QSIZE}")
    print(f"  - UDP缓冲区: 256MB")
    print(f"  - 统计输出间隔: 60秒")
    print(f"  - 去重记录文件: {DOWNLOAD_LOG_FILE}")
    print(f"  - 已加载记录: {len(downloaded_cache):,} 条")
    print(f"  - 验证规则: 必须包含完整文件列表")
    print(f"\n超时和重试配置:")
    print(f"  - 元数据超时: {METADATA_TIMEOUT}秒")
    print(f"  - recvall超时: {RECVALL_TIMEOUT}秒")
    print(f"  - 最大重试次数: {METADATA_MAX_RETRIES}")
    print(f"  - 重试延迟: {RETRY_DELAY}秒")
    print("\n实时输出抓取的磁力信息...")
    print("按 Ctrl+C 停止\n")
    
    try:
        while True:
            sleep(10)
    except KeyboardInterrupt:
        print("\n\n" + "="*60)
        print("最终统计")
        print("="*60)
        print(f"  总查询次数:     {stats['queries']:>12,} 次")
        print(f"  发现节点数:     {stats['nodes']:>12,} 个")
        print(f"  收到Announce:   {stats['announces']:>12,} 次")
        print(f"  成功下载磁力:   {stats['downloads']:>12,} 个")
        print(f"  去重记录数:     {len(downloaded_cache):>12,} 条")
        
        if stats['announces'] > 0:
            success_rate = (stats['downloads'] / stats['announces']) * 100
            print(f"  下载成功率:     {success_rate:>11.2f}%")
        
        if stats['downloads'] > 0:
            avg_announce = stats['announces'] / stats['downloads']
            print(f"  平均Ann/下载:   {avg_announce:>11.1f}")
        
        # 统计JSON文件数
        if SAVE_JSON_FILE and os.path.exists('./dhtspider/magnet/'):
            json_files = [f for f in os.listdir('./dhtspider/magnet/') if f.endswith('.json')]
            json_count = len(json_files)
            print(f"  JSON文件数:     {json_count:>12,} 个")
            
            # 计算总大小
            if json_files:
                total_size = sum(os.path.getsize(os.path.join('./dhtspider/magnet/', f)) 
                               for f in json_files)
                print(f"  JSON总大小:     {total_size/(1024*1024):>11.2f} MB")
        
        print("="*60)
        print()