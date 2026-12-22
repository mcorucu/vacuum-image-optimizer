#!/bin/sh
set -eu
role="$1"
if [ "$role" = first ]; then token=$(cat /tmp/vio124-s02c-cron-token); else token=s02c-non-owner; fi
status=$(curl -sS --connect-timeout 5 --max-time 20 --get --data-urlencode "doing_wp_cron=$token" -o "/tmp/vio124-s02c-cron-$role-body" -w '%{http_code}' http://127.0.0.1/wp-cron.php)
printf '%s\n' "$status" > "/tmp/vio124-s02c-cron-$role-status"
touch "/tmp/vio124-s02c-cron-$role-done"
