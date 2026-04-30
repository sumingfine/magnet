cd `dirname $(realpath $0)`

screen_1='1_dht_spider.sh'
cmd1='sh 1_dht_spider.sh'

if screen -ls "$screen_1" | grep -q "No Sockets found"; then
    echo "窗口 ${screen_1} 不存在，正在创建..."
    screen -dmS "$screen_1"
    screen -x -S "$screen_1" -p 0 -X stuff "source /root/.bashrc\n"
    screen -x -S "$screen_1" -p 0 -X stuff "$cmd1\n"
else
    echo "窗口 ${screen_1} 已经存在。"
fi


screen_2='2_move_to_db.sh'
cmd2='sh 2_move_to_db.sh'

if screen -ls "$screen_2" | grep -q "No Sockets found"; then
    echo "窗口 ${screen_2} 不存在，正在创建..."
    screen -dmS "$screen_2"
    screen -x -S "$screen_2" -p 0 -X stuff "source /root/.bashrc\n"
    screen -x -S "$screen_2" -p 0 -X stuff "$cmd2\n"
else
    echo "窗口 ${screen_2} 已经存在。"
fi

screen -ls | grep -E "$screen_1|$screen_2" 
