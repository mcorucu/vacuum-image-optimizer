#!/bin/sh
set -eu
id="$1"
touch "/tmp/vio124-s02c-bulk-http-ready-$id"
while [ ! -f /tmp/vio124-s02c-bulk-http-release ]; do sleep 0.01; done
cookie=$(cat /tmp/vio124-s02c-cookie)
nonce=$(cat /tmp/vio124-s02c-nonce)
status=$(curl -sS --connect-timeout 5 --max-time 40 -o "/tmp/vio124-s02c-bulk-http-response-$id" -w '%{http_code}' -H "Cookie: $cookie" --data-urlencode 'action=vacimg_process_batch' --data-urlencode "nonce=$nonce" http://127.0.0.1/wp-admin/admin-ajax.php)
printf '%s\n' "$status" > "/tmp/vio124-s02c-bulk-http-status-$id"
touch "/tmp/vio124-s02c-bulk-http-done-$id"
